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
use MuckiSafeAgentPlugin\Service\Job\JobCreator;
use MuckiSafeAgentPlugin\Service\Job\JobReaper;
use MuckiSafeAgentPlugin\Service\Job\PrepareWindow;
use MuckiSafeAgentPlugin\Service\Rollback\RollbackActiveException;
use MuckiSafeAgentPlugin\Service\Wakeup\WakeupWriter;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Starts and reports the prepare job (read access) of a setup on a chosen
 * agent. Known, accepted residual risk: the busy check and the job creation
 * are not atomic; two simultaneous starts may both pass.
 */
final class SetupPrepareExecutor
{
    private const FALLBACK_TIMEOUT_SECONDS = 600;
    /**
     * Floor of the job's phase budget, deliberately above the 45 s the setup validator allows for the
     * default timeout: JobCreator takes 15 s off the phase deadline for the execution deadline, and the
     * agent also needs claim latency and completion time within that window.
     */
    private const MIN_TIMEOUT_SECONDS = 60;
    private const REVOKE_CAPABILITY = 'filesystem.acl.revoke';

    public function __construct(
        private readonly Connection $connection,
        private readonly SetupConfigurator $configurator,
        private readonly JobCreator $jobCreator,
        private readonly WakeupWriter $wakeupWriter,
        private readonly JobReaper $jobReaper
    ) {
    }

    /** @return string hex job id */
    public function start(string $setupId, string $agentHostId, MaintenancePurpose $purpose = MaintenancePurpose::Prepare): string
    {
        // Order matters: everything before ensureMaintenanceAction is read-only, so rejected requests leave no writes.
        $this->assertSetupExists($setupId);
        $this->assertAgentCapable($agentHostId, $purpose);
        $actionId = $this->configurator->ensureMaintenanceAction($setupId, $purpose)
            ?? throw new SetupException(SetupException::MAINTENANCE_NOT_AVAILABLE, 'The maintenance job is not available for this setup.');
        $this->assertNotBusy($actionId, $agentHostId);
        $now = $this->serverNow();
        try {
            $jobId = $this->jobCreator->createPrepare(
                $actionId,
                $agentHostId,
                new PrepareWindow($now, $now->modify('+' . $this->timeoutSeconds($setupId) . ' seconds')),
                'prepare:' . $setupId . ':' . Uuid::randomHex()
            );
        } catch (RollbackActiveException $exception) {
            throw new SetupException(SetupException::ROLLBACK_ACTIVE, 'Agent rollback is active.', [], $exception);
        } catch (\InvalidArgumentException $exception) {
            throw new SetupException(SetupException::AGENT_UNAVAILABLE, 'The agent cannot run the prepare job.', [], $exception);
        }
        $this->wakeupWriter->signal($jobId);

        return $jobId;
    }

    /** @return array{status: string, claimed: bool, resultCode: ?string, resultSummary: ?string, finishedAt: ?string, stepReports: array<mixed>} */
    public function status(string $jobId): array
    {
        // Nothing else reaps while the agent is offline: an unclaimed job must still reach timed_out here.
        $this->jobReaper->reap();
        $row = $this->connection->fetchAssociative(
            'SELECT `status`, `claimed_at`, `result_code`, `result_summary`, `finished_at`, `step_reports` FROM `muwa_agent_job` '
            . "WHERE `id` = UNHEX(:id) AND `kind` = 'prepare'",
            ['id' => $jobId]
        );
        if ($row === false) {
            throw new SetupException(SetupException::PREPARE_JOB_NOT_FOUND, 'Prepare job not found.');
        }

        return [
            'status' => (string) $row['status'],
            'claimed' => $row['claimed_at'] !== null,
            'resultCode' => $row['result_code'] === null ? null : (string) $row['result_code'],
            'resultSummary' => $row['result_summary'] === null ? null : (string) $row['result_summary'],
            'finishedAt' => $row['finished_at'] === null
                ? null
                : (new \DateTimeImmutable((string) $row['finished_at'], new \DateTimeZone('UTC')))->format(\DATE_ATOM),
            'stepReports' => $this->decodeReports($row['step_reports']),
        ];
    }

    /** @return array<mixed> */
    private function decodeReports(mixed $raw): array
    {
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    private function assertSetupExists(string $setupId): void
    {
        if ($this->connection->fetchOne('SELECT 1 FROM `muwa_agent_setup` WHERE `id` = UNHEX(:id)', ['id' => $setupId]) === false) {
            throw new SetupException(SetupException::SETUP_NOT_FOUND, 'Setup not found.');
        }
    }

    /** Purposes using filesystem.acl.revoke need an agent that reports it; prepare is never gated. */
    private function assertAgentCapable(string $agentHostId, MaintenancePurpose $purpose): void
    {
        if ($purpose === MaintenancePurpose::Prepare) {
            return;
        }
        $raw = $this->connection->fetchOne('SELECT `capabilities` FROM `muwa_agent_host` WHERE `id` = UNHEX(:id)', ['id' => $agentHostId]);
        $capabilities = is_string($raw) ? json_decode($raw, true) : null;
        if ($raw === false) {
            throw new SetupException(SetupException::AGENT_UNAVAILABLE, 'The agent cannot run the maintenance job.');
        }
        if (!is_array($capabilities) || !in_array(self::REVOKE_CAPABILITY, $capabilities, true)) {
            throw new SetupException(SetupException::AGENT_OUTDATED, 'The agent does not support this maintenance job.');
        }
    }

    private function assertNotBusy(string $actionId, string $agentHostId): void
    {
        if ($this->hasActiveJob('`agent_action_id` = UNHEX(:id)', $actionId)) {
            throw new SetupException(SetupException::PREPARE_RUNNING, 'A prepare job of this setup is already active.');
        }
        if ($this->hasActiveJob('`target_agent_id` = UNHEX(:id)', $agentHostId)) {
            throw new SetupException(SetupException::AGENT_BUSY, 'The agent has an active job.');
        }
    }

    private function hasActiveJob(string $condition, string $id): bool
    {
        return $this->connection->fetchOne(
            'SELECT 1 FROM `muwa_agent_job` WHERE ' . $condition . ' AND `status` IN (:statuses) LIMIT 1',
            ['id' => $id, 'statuses' => SetupActionWriter::ACTIVE_JOB_STATUSES],
            ['statuses' => ArrayParameterType::STRING]
        ) !== false;
    }

    private function timeoutSeconds(string $setupId): int
    {
        $options = $this->connection->fetchOne('SELECT `options` FROM `muwa_agent_setup` WHERE `id` = UNHEX(:id)', ['id' => $setupId]);
        $decoded = is_string($options) ? json_decode($options, true) : null;
        $seconds = is_array($decoded) ? ($decoded['defaultTimeoutSeconds'] ?? null) : null;

        return is_int($seconds) ? max(self::MIN_TIMEOUT_SECONDS, $seconds) : self::FALLBACK_TIMEOUT_SECONDS;
    }

    private function serverNow(): \DateTimeImmutable
    {
        return new \DateTimeImmutable((string) $this->connection->fetchOne('SELECT UTC_TIMESTAMP(3)'), new \DateTimeZone('UTC'));
    }
}
