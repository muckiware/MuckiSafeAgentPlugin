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
 * Setup wizard storage: reusable setup templates and the setups created from
 * them. A setup keeps a blueprint snapshot, so deleting its template only
 * detaches it (template_id SET NULL). facility_repository_id deliberately has
 * no foreign key: the plugin keeps no cross-plugin FKs to Facility tables.
 */
final class Migration1796400000CreateSetup extends MigrationStep
{
    public const TEMPLATE_TABLE = 'muwa_agent_setup_template';
    public const SETUP_TABLE = 'muwa_agent_setup';

    public function getCreationTimestamp(): int
    {
        return 1796400000;
    }

    public function update(Connection $connection): void
    {
        $connection->executeStatement(<<<'SQL'
CREATE TABLE IF NOT EXISTS `muwa_agent_setup_template` (
    `id` BINARY(16) NOT NULL,
    `technical_name` VARCHAR(64) NOT NULL,
    `label` VARCHAR(255) NOT NULL,
    `description` LONGTEXT NULL,
    `built_in` TINYINT(1) NOT NULL DEFAULT 0,
    `blueprint` JSON NOT NULL,
    `created_at` DATETIME(3) NOT NULL,
    `updated_at` DATETIME(3) NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq.muwa_agent_setup_template.technical_name` (`technical_name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);

        $connection->executeStatement(<<<'SQL'
CREATE TABLE IF NOT EXISTS `muwa_agent_setup` (
    `id` BINARY(16) NOT NULL,
    `name` VARCHAR(255) NOT NULL,
    `short_name` VARCHAR(40) NOT NULL,
    `template_id` BINARY(16) NULL,
    `blueprint` JSON NOT NULL,
    `values` JSON NOT NULL,
    `options` JSON NOT NULL,
    `action_ids` JSON NOT NULL,
    `hook_ids` JSON NOT NULL,
    `facility_repository_id` BINARY(16) NULL,
    `agent_host_id` BINARY(16) NULL,
    `policy_hash` CHAR(64) NULL,
    `created_at` DATETIME(3) NOT NULL,
    `updated_at` DATETIME(3) NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq.muwa_agent_setup.short_name` (`short_name`),
    KEY `idx.muwa_agent_setup.template_id` (`template_id`),
    KEY `idx.muwa_agent_setup.agent_host_id` (`agent_host_id`),
    CONSTRAINT `fk.muwa_agent_setup.template_id` FOREIGN KEY (`template_id`) REFERENCES `muwa_agent_setup_template` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
    CONSTRAINT `fk.muwa_agent_setup.agent_host_id` FOREIGN KEY (`agent_host_id`) REFERENCES `muwa_agent_host` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
SQL);
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
