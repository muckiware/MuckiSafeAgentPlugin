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
use MuckiSafeAgentPlugin\Core\Job\JobPhase;
use MuckiSafeAgentPlugin\Service\Hook\LegacyHookConflictGuard;
use MuckiSafeAgentPlugin\Service\Hook\RepositoryHookConfigurator;
use MuckiSafeAgentPlugin\Service\Hook\RepositoryHookDraft;
use Shopware\Core\Framework\Context;

/**
 * Binds the setup actions to a Facility repository through
 * RepositoryHookConfigurator. That configurator silently replaces the hook of
 * a repository phase, so the conflict check against hooks of other owners
 * happens here, before any write.
 *
 * Ownership: a hook belongs to the setup only while its id is in the setup's
 * hookIds AND it still points to the setup's action of that phase (or, when
 * that phase has no action, to any of the setup's actions). A hook re-pointed
 * elsewhere (e.g. in the hook modal, which updates in place) is foreign: it
 * is a conflict on save and is never deleted, only forgotten.
 */
final class SetupHookWriter
{
    public function __construct(
        private readonly Connection $connection,
        private readonly RepositoryHookConfigurator $hooks,
        private readonly LegacyHookConflictGuard $legacyGuard
    ) {
    }

    /**
     * @param array{facilityRepositoryId: string, agentHostId: string} $target
     * @param list<string> $phases phases that need a hook
     * @param array{hookIds: array<string, string>, actionIds: array<string, string>} $owner stored hook and action ids (phase => id)
     * @throws SetupException hook_conflict with `hooks.<phase>` fields
     */
    public function assertNoConflict(array $target, array $phases, array $owner, Context $context): void
    {
        $this->legacyGuard->assertNoConflict($target['facilityRepositoryId'], $context);
        if ($phases === []) {
            return;
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT h.`phase`, LOWER(HEX(h.`id`)) AS `id`, LOWER(HEX(h.`agent_action_id`)) AS `action`, a.`technical_name` '
            . 'FROM `muwa_agent_repository_hook` h LEFT JOIN `muwa_agent_action` a ON a.`id` = h.`agent_action_id` '
            . 'WHERE h.`facility_repository_id` = UNHEX(:repositoryId) AND h.`phase` IN (:phases) ORDER BY h.`phase` FOR UPDATE',
            ['repositoryId' => $target['facilityRepositoryId'], 'phases' => $phases],
            ['phases' => ArrayParameterType::STRING]
        );
        $conflicts = array_values(array_filter($rows, static fn (array $row): bool => !in_array($row['id'], $owner['hookIds'], true)
            || !self::pointsToOwnAction((string) $row['action'], (string) $row['phase'], $owner['actionIds'])));
        if ($conflicts === []) {
            return;
        }
        $details = array_map(static fn (array $row): string => $row['phase'] . ' (' . ($row['technical_name'] ?? '?') . ')', $conflicts);
        throw new SetupException(
            SetupException::HOOK_CONFLICT,
            'The repository already has hooks of another owner: ' . implode(', ', $details) . '.',
            array_map(static fn (array $row): string => 'hooks.' . $row['phase'], $conflicts)
        );
    }

    /**
     * One hook per phase; the budget is the action default timeout, capped
     * at the phase maximum (finally: 600).
     *
     * @param array{facilityRepositoryId: string, agentHostId: string} $target
     * @param array<string, string> $actionIds phase => action id
     * @param array<string, mixed> $options normalized setup options
     * @return array<string, string> phase => hook id
     */
    public function attach(array $target, array $actionIds, array $options, Context $context): array
    {
        $hookIds = [];
        foreach ($actionIds as $phase => $actionId) {
            $jobPhase = JobPhase::from($phase);
            $hookIds[$phase] = $this->hooks->save(RepositoryHookDraft::fromPayload($target + [
                'phase' => $phase,
                'agentActionId' => $actionId,
                'timeoutSeconds' => min((int) $options['defaultTimeoutSeconds'], $jobPhase->maxBudgetSeconds()),
                'failOnError' => (bool) $options['failOnError'],
                'enabled' => true,
            ]), $context);
        }

        return $hookIds;
    }

    /**
     * Deletes the setup's hook of a phase. Nothing happens when it is already
     * gone (e.g. removed by hand) or was re-pointed to an action that is not
     * the setup's (then it is foreign now); the caller drops it from hookIds
     * either way.
     *
     * @param array<string, string> $actionIds the setup's phase => action id
     */
    public function detach(string $phase, string $hookId, array $actionIds, Context $context): void
    {
        $actionId = $this->connection->fetchOne(
            'SELECT LOWER(HEX(`agent_action_id`)) FROM `muwa_agent_repository_hook` WHERE `id` = UNHEX(:id) FOR UPDATE',
            ['id' => $hookId]
        );
        if ($actionId === false || !self::pointsToOwnAction((string) $actionId, $phase, $actionIds)) {
            return;
        }
        $this->hooks->delete($hookId, $context);
    }

    /** @param array<string, string> $actionIds phase => action id */
    private static function pointsToOwnAction(string $actionId, string $phase, array $actionIds): bool
    {
        if (isset($actionIds[$phase])) {
            return $actionIds[$phase] === $actionId;
        }

        return in_array($actionId, $actionIds, true);
    }
}
