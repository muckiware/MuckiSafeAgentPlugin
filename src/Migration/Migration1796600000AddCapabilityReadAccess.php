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

/** Adds the read mode and path/action selections of a setup, job step reports and the run's read gap counter. */
final class Migration1796600000AddCapabilityReadAccess extends MigrationStep
{
    private const COLUMNS = [
        ['muwa_agent_setup', 'read_mode', 'VARCHAR(16) NOT NULL DEFAULT \'acl\'', 'prepare_action_id'],
        ['muwa_agent_setup', 'backup_path_ids', 'JSON NULL', 'read_mode'],
        ['muwa_agent_setup', 'maintenance_action_ids', 'JSON NULL', 'backup_path_ids'],
        ['muwa_agent_job', 'step_reports', 'JSON NULL', 'stderr_tail'],
        ['muwa_agent_backup_run', 'read_gap_count', 'INT NULL', 'primary_error_summary'],
    ];

    public function getCreationTimestamp(): int
    {
        return 1796600000;
    }

    public function update(Connection $connection): void
    {
        foreach (self::COLUMNS as [$table, $column, $definition, $after]) {
            if (!$this->hasTable($connection, $table) || $this->hasColumn($connection, $table, $column)) {
                continue;
            }
            $position = $this->hasColumn($connection, $table, $after) ? ' AFTER `' . $after . '`' : '';
            $connection->executeStatement(
                'ALTER TABLE `' . $table . '` ADD COLUMN `' . $column . '` ' . $definition . $position
            );
        }
    }

    public function updateDestructive(Connection $connection): void
    {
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
        return (bool) $connection->fetchOne(
            'SELECT COUNT(*) FROM information_schema.COLUMNS '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = :column',
            ['table' => $table, 'column' => $column]
        );
    }
}
