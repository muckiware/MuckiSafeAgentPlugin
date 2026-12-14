<?php declare(strict_types=1);
/**
 * MuckiSafeAgentPlugin
 *
 * @category   SW6 Plugin
 * @package    MuckiSafeAgent
 * @copyright  Copyright (c) 2026 by Muckiware
 * @license    MIT
 * @author     Muckiware
 *
 */
namespace MuckiSafeAgentPlugin\Service\Setup;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use MuckiSafeAgentPlugin\Core\Job\JobStatus;
use MuckiSafeAgentPlugin\Service\Action\ActionConfigurator;
use MuckiSafeAgentPlugin\Service\Action\ActionDraft;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Writes the phase actions of a setup through ActionConfigurator (the single
 * action write path). Actions are updated in place, created when missing and
 * deactivated instead of deleted, so the job history stays intact.
 */
final class SetupActionWriter
{
    /** Job states in which the action is still in use. */
    public const ACTIVE_JOB_STATUSES = [
        JobStatus::Queued->value,
        JobStatus::Claimed->value,
        JobStatus::Running->value,
        JobStatus::CancelRequested->value,
    ];

    public function __construct(
        private readonly Connection $connection,
        private readonly ActionConfigurator $actions,
        private readonly ActionNameAllocator $allocator
    ) {
    }

    /**
     * @param array<string, string> $actionIds phase => action id
     * @throws SetupException job_running with `phase.<phase>` fields
     */
    public function assertNoActiveJobs(array $actionIds): void
    {
        if ($actionIds === []) {
            return;
        }
        $busy = array_flip(array_map('strval', $this->connection->fetchFirstColumn(
            'SELECT DISTINCT LOWER(HEX(`agent_action_id`)) FROM `muwa_agent_job` WHERE `agent_action_id` IN (:ids) AND `status` IN (:statuses)',
            ['ids' => array_map(Uuid::fromHexToBytes(...), array_values($actionIds)), 'statuses' => self::ACTIVE_JOB_STATUSES],
            ['ids' => ArrayParameterType::BINARY, 'statuses' => ArrayParameterType::STRING]
        )));
        $fields = [];
        foreach ($actionIds as $phase => $actionId) {
            if (isset($busy[$actionId])) {
                $fields[] = 'phase.' . $phase;
            }
        }
        if ($fields !== []) {
            throw new SetupException(SetupException::JOB_RUNNING, 'A job of this setup is still running.', $fields);
        }
    }

    /**
     * @param array<string, PhaseAction> $phaseActions
     * @param array<string, string> $currentIds phase => action id before this save
     * @return array<string, string> phase => action id
     */
    public function sync(SetupDraft $draft, SetupInput $input, array $phaseActions, array $currentIds): array
    {
        $actionIds = [];
        foreach ($phaseActions as $phase => $action) {
            $actionIds[$phase] = $this->savePhase($draft, $input, $action, $currentIds[$phase] ?? null);
        }

        return $actionIds;
    }

    /** Disables the action with its stored definition; a missing action is ignored. */
    public function deactivate(string $actionId): void
    {
        $row = $this->connection->fetchAssociative(
            'SELECT `technical_name`, `label`, `definition`, `default_timeout_seconds`, `max_timeout_seconds`, `idempotency_class` '
            . 'FROM `muwa_agent_action` WHERE `id` = UNHEX(:id)',
            ['id' => $actionId]
        );
        if ($row === false) {
            return;
        }
        $this->actions->save(ActionDraft::fromPayload([
            'id' => $actionId,
            'technicalName' => (string) $row['technical_name'],
            'label' => (string) $row['label'],
            'enabled' => false,
            'definition' => (string) $row['definition'],
            'defaultTimeoutSeconds' => (int) $row['default_timeout_seconds'],
            'maxTimeoutSeconds' => (int) $row['max_timeout_seconds'],
            'idempotencyClass' => (string) $row['idempotency_class'],
        ]));
    }

    /**
     * Maintenance actions of a setup (prepare, gap check, revoke; see
     * MaintenancePurpose), kept outside the phase actions. Each one is
     * saved/updated (active) or, without an action, the current one is
     * deactivated.
     *
     * @param array<string, PhaseAction|null> $actions purpose value => action
     * @param array<string, string|null> $currentIds purpose value => action id before this save
     * @return array<string, string|null> purpose value => id of the active action
     */
    public function syncMaintenance(SetupIdentity $setup, SetupInput $input, array $actions, array $currentIds): array
    {
        $ids = [];
        foreach ($actions as $key => $action) {
            $part = MaintenancePurpose::from((string) $key)->technicalPart();
            $currentId = $currentIds[$key] ?? null;
            if ($action === null) {
                if ($currentId !== null) {
                    $this->deactivate($currentId);
                }
                $ids[$key] = null;
                continue;
            }
            $ids[$key] = $this->persist($this->identity($setup->shortName, $part, $currentId), $this->label($setup->name, $part), $action, $input);
        }

        return $ids;
    }

    /**
     * A maintenance job in flight blocks removing its action or changing its definition.
     *
     * @param array<string, string|null> $currentIds purpose value => action id
     * @param array<string, PhaseAction|null> $actions purpose value => new action
     * @throws SetupException job_running with fields `phase.<purpose>`
     */
    public function assertMaintenanceEditable(array $currentIds, array $actions): void
    {
        $affected = [];
        foreach ($actions as $key => $action) {
            $currentId = $currentIds[$key] ?? null;
            if ($currentId === null || ($action !== null && $this->sameDefinition($currentId, $action->definition))) {
                continue;
            }
            $affected[$key] = $currentId;
        }
        $this->assertNoActiveJobs($affected);
    }

    private function sameDefinition(string $actionId, string $definition): bool
    {
        $stored = $this->connection->fetchOne('SELECT `definition` FROM `muwa_agent_action` WHERE `id` = UNHEX(:id)', ['id' => $actionId]);

        return is_string($stored)
            && self::sortKeys(json_decode($stored, true)) === self::sortKeys(json_decode($definition, true));
    }

    /** Key order is irrelevant: the stored definition is canonical (sorted keys), the builder output is not. */
    private static function sortKeys(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $value = array_map(self::sortKeys(...), $value);
        if (!array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    private function savePhase(SetupDraft $draft, SetupInput $input, PhaseAction $action, ?string $currentId): string
    {
        $part = $action->phase->value;

        return $this->persist($this->identity($draft->shortName, $part, $currentId), $this->label($draft->name, $part), $action, $input);
    }

    /** @return array{id?: string, technicalName: string} */
    private function identity(string $shortName, string $part, ?string $currentId): array
    {
        $technicalName = $currentId === null ? false : $this->connection->fetchOne(
            'SELECT `technical_name` FROM `muwa_agent_action` WHERE `id` = UNHEX(:id)',
            ['id' => $currentId]
        );

        return is_string($technicalName)
            ? ['id' => $currentId, 'technicalName' => $technicalName]
            : ['technicalName' => $this->allocator->allocate($shortName, $part)];
    }

    /** @param array{id?: string, technicalName: string} $identity */
    private function persist(array $identity, string $label, PhaseAction $action, SetupInput $input): string
    {
        return $this->actions->save(ActionDraft::fromPayload($identity + [
            'label' => $label,
            'enabled' => true,
            'definition' => $action->definition,
            'defaultTimeoutSeconds' => $input->options['defaultTimeoutSeconds'],
            'maxTimeoutSeconds' => $input->options['maxTimeoutSeconds'],
            'idempotencyClass' => $action->idempotencyClass->value,
        ]));
    }

    /** `<name> (<phase>)`, the name shortened so the label fits the 255 character column. */
    private function label(string $name, string $phase): string
    {
        $suffix = ' (' . $phase . ')';

        return rtrim(mb_substr($name, 0, SetupDraft::NAME_MAX_LENGTH - mb_strlen($suffix))) . $suffix;
    }
}
