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
namespace MuckiSafeAgentPlugin\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Migration\MigrationStep;

/** Adds prepare jobs (agent jobs without backup run / repository) and the setup prepare action. */
final class Migration1796500000AddPrepareJobs extends MigrationStep
{
    private const JOB_TABLE = 'muwa_agent_job';
    private const SETUP_TABLE = 'muwa_agent_setup';

    public function getCreationTimestamp(): int
    {
        return 1796500000;
    }

    public function update(Connection $connection): void
    {
        if ($this->hasTable($connection, self::JOB_TABLE)) {
            $this->migrateJobTable($connection);
        }
        if ($this->hasTable($connection, self::SETUP_TABLE)
            && !$this->hasColumn($connection, self::SETUP_TABLE, 'prepare_action_id')) {
            $connection->executeStatement(
                'ALTER TABLE `muwa_agent_setup` ADD COLUMN `prepare_action_id` BINARY(16) NULL AFTER `hook_ids`'
            );
        }
    }

    public function updateDestructive(Connection $connection): void
    {
    }

    private function migrateJobTable(Connection $connection): void
    {
        foreach (['backup_run_id', 'facility_repository_id'] as $column) {
            if ($this->columnNullable($connection, self::JOB_TABLE, $column) === false) {
                $connection->executeStatement(
                    'ALTER TABLE `muwa_agent_job` MODIFY COLUMN `' . $column . '` BINARY(16) NULL'
                );
            }
        }

        if (!$this->hasColumn($connection, self::JOB_TABLE, 'kind')) {
            $connection->executeStatement(
                'ALTER TABLE `muwa_agent_job` ADD COLUMN `kind` VARCHAR(16) NOT NULL DEFAULT \'hook\' AFTER `phase`'
            );
        }

        if (!(bool) $connection->fetchOne(
            'SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS '
            . 'WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = :table '
            . 'AND CONSTRAINT_NAME = :name AND CONSTRAINT_TYPE = \'CHECK\'',
            ['table' => self::JOB_TABLE, 'name' => 'chk_agent_job_kind']
        )) {
            $connection->executeStatement(
                'ALTER TABLE `muwa_agent_job` ADD CONSTRAINT `chk_agent_job_kind` '
                . 'CHECK (BINARY `kind` IN (\'hook\', \'prepare\'))'
            );
        }

        // No CHECK for the kind combinations: backup_run_id carries an FK with ON DELETE CASCADE (error 3823).
        $this->createTriggerOnce($connection, 'muwa_agent_job_kind_before_insert', <<<'SQL'
CREATE TRIGGER `muwa_agent_job_kind_before_insert`
BEFORE INSERT ON `muwa_agent_job`
FOR EACH ROW
BEGIN
    IF (BINARY NEW.`kind` = 'hook' AND (NEW.`backup_run_id` IS NULL OR NEW.`facility_repository_id` IS NULL))
       OR (BINARY NEW.`kind` = 'prepare' AND (NEW.`backup_run_id` IS NOT NULL
           OR NEW.`facility_repository_id` IS NOT NULL OR BINARY NEW.`phase` <> 'pre')) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Job kind does not match run, repository or phase';
    END IF;
END
SQL);
        // The trigger of the first 0.8.0 builds only guarded `kind`: replace it if it lacks the run/repository check.
        $this->dropImmutableTriggerWithoutAssociation($connection);
        $this->createTriggerOnce($connection, 'muwa_agent_job_kind_immutable_before_update', <<<'SQL'
CREATE TRIGGER `muwa_agent_job_kind_immutable_before_update`
BEFORE UPDATE ON `muwa_agent_job`
FOR EACH ROW
BEGIN
    IF NOT (OLD.`kind` <=> NEW.`kind`)
       OR NOT (OLD.`backup_run_id` <=> NEW.`backup_run_id`)
       OR NOT (OLD.`facility_repository_id` <=> NEW.`facility_repository_id`) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Immutable job field cannot be changed';
    END IF;
END
SQL);
    }

    private function dropImmutableTriggerWithoutAssociation(Connection $connection): void
    {
        $statement = $connection->fetchOne(
            'SELECT ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = :name',
            ['name' => 'muwa_agent_job_kind_immutable_before_update']
        );
        if (is_string($statement) && !str_contains($statement, 'backup_run_id')) {
            $connection->executeStatement('DROP TRIGGER IF EXISTS `muwa_agent_job_kind_immutable_before_update`');
        }
    }

    private function createTriggerOnce(Connection $connection, string $name, string $sql): void
    {
        if ((bool) $connection->fetchOne(
            'SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = :name',
            ['name' => $name]
        )) {
            return;
        }
        $connection->executeStatement($sql);
    }

    private function hasTable(Connection $connection, string $table): bool
    {
        return (bool) $connection->fetchOne(
            'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table',
            ['table' => $table]
        );
    }

    private function hasColumn(Connection $connection, string $table, string $column): bool
    {
        return $this->columnNullable($connection, $table, $column) !== null;
    }

    private function columnNullable(Connection $connection, string $table, string $column): ?bool
    {
        $nullable = $connection->fetchOne(
            'SELECT IS_NULLABLE FROM information_schema.COLUMNS '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = :column',
            ['table' => $table, 'column' => $column]
        );

        return $nullable === false ? null : strtoupper((string) $nullable) === 'YES';
    }
}
