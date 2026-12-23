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
namespace MuckiSafeAgentPlugin\Service\Action;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use MuckiSafeAgentPlugin\Service\Job\JobCreator;
use MuckiSafeAgentPlugin\Service\Job\PrepareWindow;
use MuckiSafeAgentPlugin\Service\Rollback\RollbackActiveException;
use MuckiSafeAgentPlugin\Service\Setup\SetupActionWriter;
use MuckiSafeAgentPlugin\Service\Setup\SetupException;
use MuckiSafeAgentPlugin\Service\Wakeup\WakeupWriter;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * "Leserechte jetzt setzen" for a manually created action (the setup wizard
 * has its own prepare action per setup). The chosen acl.read grants become a
 * derived action `read-access-<source action id>` (one per source action,
 * reused and updated on every start) that runs as a prepare job on the chosen
 * agent; its status is polled through the generic prepare job route.
 * Known, accepted residual risk as in SetupPrepareExecutor: the busy check
 * and the job creation are not atomic.
 */
final class ActionReadAccessExecutor
{
    public const TECHNICAL_NAME_PREFIX = 'read-access-';
    private const LABEL_SUFFIX = ' (read access)';
    private const LABEL_MAX_LENGTH = 255;
    private const MIN_TIMEOUT_SECONDS = 60;

    public function __construct(
        private readonly Connection $connection,
        private readonly ActionConfigurator $configurator,
        private readonly ReadAccessDefinitionBuilder $builder,
        private readonly JobCreator $jobCreator,
        private readonly WakeupWriter $wakeupWriter
    ) {
    }

    /** @return string hex job id */
    public function start(string $actionId, string $agentHostId, mixed $grants): string
    {
        // Everything before saving the derived action is read-only: rejected requests leave no writes.
        $source = $this->sourceAction($actionId);
        $definition = $this->builder->build($grants);
        $derivedId = $this->derivedActionId($actionId);
        $this->assertNotBusy($derivedId, $agentHostId);
        $derivedId = $this->saveDerivedAction($actionId, $derivedId, $source, $definition);
        $now = $this->serverNow();
        try {
            $jobId = $this->jobCreator->createPrepare(
                $derivedId,
                $agentHostId,
                new PrepareWindow($now, $now->modify('+' . max(self::MIN_TIMEOUT_SECONDS, $source['defaultTimeout']) . ' seconds')),
                'read-access:' . $actionId . ':' . Uuid::randomHex()
            );
        } catch (RollbackActiveException $exception) {
            throw new SetupException(SetupException::ROLLBACK_ACTIVE, 'Agent rollback is active.', [], $exception);
        } catch (\InvalidArgumentException $exception) {
            throw new SetupException(SetupException::AGENT_UNAVAILABLE, 'The agent cannot run the prepare job.', [], $exception);
        }
        $this->wakeupWriter->signal($jobId);

        return $jobId;
    }

    public static function technicalName(string $sourceActionId): string
    {
        return self::TECHNICAL_NAME_PREFIX . $sourceActionId;
    }

    /** @return array{label: string, defaultTimeout: int, maxTimeout: int} */
    private function sourceAction(string $actionId): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT `label`, `default_timeout_seconds`, `max_timeout_seconds` FROM `muwa_agent_action` WHERE `id` = UNHEX(:id)',
            ['id' => $actionId]
        );
        if ($row === false) {
            throw ActionConfigurationException::notFound();
        }

        return [
            'label' => (string) $row['label'],
            'defaultTimeout' => (int) $row['default_timeout_seconds'],
            'maxTimeout' => (int) $row['max_timeout_seconds'],
        ];
    }

    private function derivedActionId(string $actionId): ?string
    {
        $id = $this->connection->fetchOne(
            'SELECT LOWER(HEX(`id`)) FROM `muwa_agent_action` WHERE `technical_name` = :name',
            ['name' => self::technicalName($actionId)]
        );

        return is_string($id) ? $id : null;
    }

    /** @param array{label: string, defaultTimeout: int, maxTimeout: int} $source */
    private function saveDerivedAction(string $actionId, ?string $derivedId, array $source, string $definition): string
    {
        $payload = [
            'technicalName' => self::technicalName($actionId),
            'label' => rtrim(mb_substr($source['label'], 0, self::LABEL_MAX_LENGTH - mb_strlen(self::LABEL_SUFFIX))) . self::LABEL_SUFFIX,
            'enabled' => true,
            'definition' => $definition,
            'defaultTimeoutSeconds' => $source['defaultTimeout'],
            'maxTimeoutSeconds' => $source['maxTimeout'],
            'idempotencyClass' => 'safe',
        ];

        return $this->configurator->save(ActionDraft::fromPayload($derivedId === null ? $payload : ['id' => $derivedId] + $payload));
    }

    private function assertNotBusy(?string $derivedId, string $agentHostId): void
    {
        if ($derivedId !== null && $this->hasActiveJob('`agent_action_id` = UNHEX(:id)', $derivedId)) {
            throw new SetupException(SetupException::PREPARE_RUNNING, 'A read access job of this action is already active.');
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

    private function serverNow(): \DateTimeImmutable
    {
        return new \DateTimeImmutable((string) $this->connection->fetchOne('SELECT UTC_TIMESTAMP(3)'), new \DateTimeZone('UTC'));
    }
}
