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
namespace MuckiSafeAgentPlugin\Service\Job;

use Doctrine\DBAL\Connection;
use MuckiSafeAgentPlugin\Core\Job\IdempotencyClass;
use MuckiSafeAgentPlugin\Core\Job\JobKind;
use MuckiSafeAgentPlugin\Core\Job\JobPhase;
use MuckiSafeAgentPlugin\Service\Action\ActionDefinitionDecoder;
use MuckiSafeAgentPlugin\Service\Action\ActionValidator;
use MuckiSafeAgentPlugin\Service\Action\ParameterValidator;
use MuckiSafeAgentPlugin\Service\Rollback\RollbackActiveException;
use MuckiSafeAgentPlugin\Service\Rollback\RollbackSwitch;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;

/** Creates an immutable queued job snapshot from trusted server-side inputs. */
final class JobCreator
{
    private const PHASES = ['pre', 'post', 'finally'];
    private const PREPARE_MAX_ATTEMPTS = 3;

    public function __construct(
        private readonly Connection $connection,
        private readonly ActionDefinitionDecoder $definitionDecoder,
        private readonly ActionValidator $actionValidator,
        private readonly ParameterValidator $parameterValidator
    ) {
    }

    public function create(
        string $backupRunId,
        string $actionId,
        string $facilityRepositoryId,
        string $targetHostId,
        string $phase,
        \DateTimeImmutable $availableAt,
        \DateTimeImmutable $phaseDeadline,
        int $maxAttempts,
        string $idempotencyKey
    ): string {
        $this->assertHexIds([$backupRunId, $actionId, $facilityRepositoryId, $targetHostId]);

        return $this->persist(new JobSpec(
            JobKind::Hook,
            $backupRunId,
            $facilityRepositoryId,
            $actionId,
            $targetHostId,
            $phase,
            $availableAt,
            $phaseDeadline,
            $maxAttempts,
            $idempotencyKey
        ));
    }

    /** Creates a prepare job: no backup run, no repository, always phase "pre". */
    public function createPrepare(
        string $actionId,
        string $targetHostId,
        PrepareWindow $window,
        string $idempotencyKey
    ): string {
        $this->assertHexIds([$actionId, $targetHostId]);

        return $this->persist(new JobSpec(
            JobKind::Prepare,
            null,
            null,
            $actionId,
            $targetHostId,
            JobPhase::Pre->value,
            $window->availableAt,
            $window->phaseDeadline,
            self::PREPARE_MAX_ATTEMPTS,
            $idempotencyKey
        ));
    }

    /** @param list<string> $ids */
    private function assertHexIds(array $ids): void
    {
        foreach ($ids as $id) {
            if (preg_match('/^[0-9a-f]{32}$/D', $id) !== 1) {
                throw new \InvalidArgumentException('Job identifiers must be lowercase hexadecimal UUIDs.');
            }
        }
    }

    private function persist(JobSpec $spec): string
    {
        if (!in_array($spec->phase, self::PHASES, true)) {
            throw new \InvalidArgumentException('Unsupported job phase.');
        }
        if ($spec->maxAttempts < 1 || $spec->maxAttempts > 2147483647) {
            throw new \InvalidArgumentException('maxAttempts is out of range.');
        }
        if ($spec->idempotencyKey === '' || strlen($spec->idempotencyKey) > 255) {
            throw new \InvalidArgumentException('Invalid idempotency key.');
        }
        $times = $this->deadlines($spec);

        return $this->inTransaction(fn (): string => $this->insertJob($spec, $times));
    }

    /**
     * Normalises the times to UTC whole seconds and derives the execution and stop deadlines.
     *
     * @return array{available_at: \DateTimeImmutable, phase_deadline: \DateTimeImmutable, execution_deadline: \DateTimeImmutable, stop_deadline: \DateTimeImmutable}
     */
    private function deadlines(JobSpec $spec): array
    {
        $phaseDeadline = $spec->phaseDeadline->setTimezone(new \DateTimeZone('UTC'));
        $phaseDeadline = $phaseDeadline->setTime(
            (int) $phaseDeadline->format('H'),
            (int) $phaseDeadline->format('i'),
            (int) $phaseDeadline->format('s'),
            0
        );
        $availableAt = $spec->availableAt->setTimezone(new \DateTimeZone('UTC'));
        $executionDeadline = $phaseDeadline->modify('-15 seconds');
        if ($availableAt >= $executionDeadline) {
            throw new \InvalidArgumentException('Availability must precede the execution deadline.');
        }

        return [
            'available_at' => $availableAt,
            'phase_deadline' => $phaseDeadline,
            'execution_deadline' => $executionDeadline,
            'stop_deadline' => $phaseDeadline->modify('-10 seconds'),
        ];
    }

    /** @param callable(): string $work */
    private function inTransaction(callable $work): string
    {
        $this->connection->beginTransaction();
        try {
            $result = $work();
            $this->connection->commit();

            return $result;
        } catch (\Throwable $exception) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            throw $exception;
        }
    }

    /** @param array<string, \DateTimeImmutable> $times */
    private function insertJob(JobSpec $spec, array $times): string
    {
        $now = $this->lockedServerNow($times['execution_deadline']);
        $snapshot = $this->snapshotAction($spec->actionId, $spec->targetHostId);
        $jobId = Uuid::randomHex();
        $this->connection->insert(
            'muwa_agent_job',
            $this->jobRow($jobId, $spec, $snapshot) + $this->formatTimes($times, $now)
        );

        return $jobId;
    }

    /** @return array<string, mixed> */
    private function jobRow(string $jobId, JobSpec $spec, ActionSnapshot $snapshot): array
    {
        $row = [
            'id' => Uuid::fromHexToBytes($jobId),
            'backup_run_id' => $spec->backupRunId === null ? null : Uuid::fromHexToBytes($spec->backupRunId),
            'agent_action_id' => Uuid::fromHexToBytes($spec->actionId),
            'facility_repository_id' => $spec->facilityRepositoryId === null ? null : Uuid::fromHexToBytes($spec->facilityRepositoryId),
            'phase' => $spec->phase,
            'action_definition' => $snapshot->canonicalDefinition,
            'action_hash' => $snapshot->hash,
            'payload' => '{}',
            'idempotency_class' => $snapshot->idempotencyClass->value,
            'idempotency_key' => $spec->idempotencyKey,
            'status' => 'queued',
            'target_agent_id' => Uuid::fromHexToBytes($spec->targetHostId),
            'lease_version' => 0,
            'attempt' => 0,
            'max_attempts' => $spec->maxAttempts,
        ];
        if ($spec->kind !== JobKind::Hook) {
            // Hook jobs rely on the column default ('hook'), which keeps pre-migration schemas insertable.
            $row['kind'] = $spec->kind->value;
        }

        return $row;
    }

    /** Must run inside the transaction: serialized against AgentRollback::start(), no job during a rollback. */
    private function lockedServerNow(\DateTimeImmutable $executionDeadline): \DateTimeImmutable
    {
        if (RollbackSwitch::isActive($this->connection, true)) {
            throw new RollbackActiveException('Agent rollback is active: no job is created.');
        }
        $now = new \DateTimeImmutable((string) $this->connection->fetchOne('SELECT UTC_TIMESTAMP(3)'), new \DateTimeZone('UTC'));
        if ($executionDeadline <= $now) {
            throw new \InvalidArgumentException('Execution deadline must be in the future.');
        }

        return $now;
    }

    /**
     * @param array<string, \DateTimeImmutable> $times
     *
     * @return array<string, string>
     */
    private function formatTimes(array $times, \DateTimeImmutable $now): array
    {
        $columns = ['created_at' => $now->format(Defaults::STORAGE_DATE_TIME_FORMAT)];
        foreach ($times as $column => $time) {
            $columns[$column] = $time->format(Defaults::STORAGE_DATE_TIME_FORMAT);
        }

        return $columns;
    }

    /** Locks host and action, checks capabilities and the stored hash. */
    private function snapshotAction(string $actionId, string $targetHostId): ActionSnapshot
    {
        $hostCapabilities = $this->lockHostCapabilities($targetHostId);

        return $this->verifiedSnapshot($hostCapabilities, $this->lockAction($actionId));
    }

    /** @return list<string> */
    private function lockHostCapabilities(string $targetHostId): array
    {
        $host = $this->connection->fetchAssociative(
            'SELECT `capabilities` FROM `muwa_agent_host` '
            . 'WHERE `id` = UNHEX(:id) AND `enabled` = 1 AND `revoked_at` IS NULL FOR UPDATE',
            ['id' => $targetHostId]
        );
        if ($host === false) {
            throw new \InvalidArgumentException('Target host is unavailable.');
        }

        return $this->decodeStringList((string) $host['capabilities'], 'host capabilities');
    }

    /** @return array<string, mixed> */
    private function lockAction(string $actionId): array
    {
        $action = $this->connection->fetchAssociative(
            'SELECT `definition`, `definition_hash`, `required_capabilities`, `idempotency_class` '
            . 'FROM `muwa_agent_action` '
            . 'WHERE `id` = UNHEX(:id) AND `enabled` = 1 FOR UPDATE',
            ['id' => $actionId]
        );
        if ($action === false) {
            throw new \InvalidArgumentException('Action is unavailable.');
        }

        return $action;
    }

    /**
     * @param list<string> $hostCapabilities
     * @param array<string, mixed> $action
     */
    private function verifiedSnapshot(array $hostCapabilities, array $action): ActionSnapshot
    {
        $requiredCapabilities = $this->decodeStringList((string) $action['required_capabilities'], 'action capabilities');
        if (array_diff($requiredCapabilities, $hostCapabilities) !== []) {
            throw new \InvalidArgumentException('Target host lacks a required capability.');
        }
        $idempotencyClass = IdempotencyClass::tryFrom((string) $action['idempotency_class']);
        if ($idempotencyClass === null) {
            throw new \InvalidArgumentException('Action idempotency class is invalid.');
        }

        $definition = $this->definitionDecoder->decode((string) $action['definition']);
        $canonical = $this->actionValidator->canonicalize($definition);
        $hash = hash('sha256', $canonical, true);
        if (!hash_equals($hash, (string) $action['definition_hash'])) {
            throw new \InvalidArgumentException('Stored action hash does not match its canonical definition.');
        }
        $this->parameterValidator->validate(new \stdClass());

        return new ActionSnapshot($canonical, $hash, $idempotencyClass);
    }

    /** @return list<string> */
    private function decodeStringList(string $json, string $name): array
    {
        try {
            $values = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \InvalidArgumentException('Invalid ' . $name . '.', 0, $exception);
        }
        if (!is_array($values) || !array_is_list($values)) {
            throw new \InvalidArgumentException('Invalid ' . $name . '.');
        }
        foreach ($values as $value) {
            if (!is_string($value)) {
                throw new \InvalidArgumentException('Invalid ' . $name . '.');
            }
        }

        return $values;
    }
}
