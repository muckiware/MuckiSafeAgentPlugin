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
 * Ships the built-in "timemachine" setup template. The seed migration has
 * already run on existing installations, so its seed() is called again here;
 * a user template with the same name stays untouched.
 */
final class Migration1798502400AddTimeMachineSetupTemplate extends MigrationStep
{
    public function getCreationTimestamp(): int
    {
        return 1798502400;
    }

    public function update(Connection $connection): void
    {
        Migration1796400100SeedSetupTemplates::seed($connection);
    }

    public function updateDestructive(Connection $connection): void
    {
    }
}
