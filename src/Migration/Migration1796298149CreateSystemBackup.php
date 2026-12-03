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

/**
 * Links one host system backup set (e.g. /etc) to one Facility backup
 * repository. backup_repository_id deliberately has no foreign key: the plugin
 * keeps no cross-plugin FKs to Facility tables. host_path is VARCHAR(255) so a
 * UNIQUE index fits the utf8mb4 index length limit.
 */
final class Migration1796298149CreateSystemBackup extends MigrationStep
{
    public const TABLE_NAME = 'muwa_agent_system_backup';

    public function getCreationTimestamp(): int
    {
        return 1796298149;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(<<<'SQL'
CREATE TABLE IF NOT EXISTS `muwa_agent_system_backup` (
    `id` BINARY(16) NOT NULL,
    `set_key` VARCHAR(16) NOT NULL,
    `host_path` VARCHAR(255) NOT NULL,
    `backup_repository_id` BINARY(16) NULL,
    `provisioned` TINYINT(1) NOT NULL DEFAULT 0,
    `saved_active` TINYINT(1) NULL,
    `saved_schedule_enabled` TINYINT(1) NULL,
    `created_at` DATETIME(3) NOT NULL,
    `updated_at` DATETIME(3) NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq.muwa_agent_system_backup.host_path` (`host_path`),
    KEY `idx.muwa_agent_system_backup.backup_repository_id` (`backup_repository_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
