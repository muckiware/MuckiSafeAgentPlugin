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
namespace MuckiSafeAgentPlugin\Service\Hook;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use MuckiSafeAgentPlugin\Service\Secret\AgentDeleter;

/**
 * Deletes a finished backup run together with its jobs (FK ON DELETE CASCADE).
 * A running run or one with open jobs is rejected, so agents never lose a job
 * they could still claim, heartbeat or complete.
 */
class BackupRunDeleter
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function delete(string $id): void
    {
        if (!preg_match('/^[0-9a-f]{32}$/D', $id)) {
            throw new \InvalidArgumentException('Invalid backup run id.');
        }
        $this->connection->transactional(function () use ($id): void {
            $this->assertDeletable($id);
            $this->connection->executeStatement('DELETE FROM `muwa_agent_backup_run` WHERE `id` = UNHEX(:id)', ['id' => $id]);
        });
    }

    private function assertDeletable(string $id): void
    {
        $status = $this->connection->fetchOne(
            'SELECT `status` FROM `muwa_agent_backup_run` WHERE `id` = UNHEX(:id) FOR UPDATE',
            ['id' => $id]
        );
        if ($status === false) {
            throw BackupRunDeletionException::notFound();
        }
        if ($status === 'running') {
            throw BackupRunDeletionException::running();
        }
        if ((int) $this->connection->fetchOne(
            'SELECT EXISTS(SELECT 1 FROM `muwa_agent_job` WHERE `backup_run_id` = UNHEX(:id) AND `status` IN (:statuses))',
            ['id' => $id, 'statuses' => AgentDeleter::ACTIVE_JOB_STATUSES],
            ['statuses' => ArrayParameterType::STRING]
        ) === 1) {
            throw BackupRunDeletionException::hasActiveJobs();
        }
    }
}
