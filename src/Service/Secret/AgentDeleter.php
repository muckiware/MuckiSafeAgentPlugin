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
namespace MuckiSafeAgentPlugin\Service\Secret;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Deletes a revoked agent host together with its finished job history.
 * Repository hooks and open jobs block the deletion; nonces cascade and
 * setups bound to the agent lose their binding (FK ON DELETE SET NULL).
 */
class AgentDeleter
{
    public const ACTIVE_JOB_STATUSES = ['queued', 'claimed', 'running', 'cancel_requested'];

    public function __construct(
        private readonly Connection $connection,
        private readonly SecretWriteGuard $writeGuard
    ) {
    }

    public function delete(string $id): void
    {
        if (!preg_match('/^[0-9a-f]{32}$/D', $id)) {
            throw new \InvalidArgumentException('Invalid agent id.');
        }
        $this->writeGuard->synchronizedWithoutVersion(
            fn () => $this->connection->transactional(function () use ($id): void {
                $this->assertDeletable($id);
                // Two statements instead of OR so that each one uses its own index.
                $this->connection->executeStatement('DELETE FROM `muwa_agent_job` WHERE `target_agent_id` = UNHEX(:id)', ['id' => $id]);
                $this->connection->executeStatement('DELETE FROM `muwa_agent_job` WHERE `completion_agent_id` = UNHEX(:id)', ['id' => $id]);
                $this->connection->executeStatement('DELETE FROM `muwa_agent_host` WHERE `id` = UNHEX(:id)', ['id' => $id]);
            })
        );
    }

    private function assertDeletable(string $id): void
    {
        $revokedAt = $this->connection->fetchAssociative(
            'SELECT `revoked_at` FROM `muwa_agent_host` WHERE `id` = UNHEX(:id) FOR UPDATE',
            ['id' => $id]
        );
        if (!is_array($revokedAt)) {
            throw AgentDeletionException::notFound();
        }
        if ($revokedAt['revoked_at'] === null) {
            throw AgentDeletionException::notRevoked();
        }
        if ((int) $this->connection->fetchOne(
            'SELECT EXISTS(SELECT 1 FROM `muwa_agent_repository_hook` WHERE `agent_host_id` = UNHEX(:id))',
            ['id' => $id]
        ) === 1) {
            throw AgentDeletionException::hasHooks();
        }
        if ((int) $this->connection->fetchOne(
            'SELECT EXISTS(SELECT 1 FROM `muwa_agent_job` WHERE `target_agent_id` = UNHEX(:id) AND `status` IN (:statuses))',
            ['id' => $id, 'statuses' => self::ACTIVE_JOB_STATUSES],
            ['statuses' => ArrayParameterType::STRING]
        ) === 1) {
            throw AgentDeletionException::hasActiveJobs();
        }
    }
}
