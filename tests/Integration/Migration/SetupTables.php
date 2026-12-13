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
namespace MuckiSafeAgentPlugin\tests\Integration\Migration;

require_once dirname(__DIR__, 3) . '/src/Migration/Migration1795132800CreateAgentSchema.php';
require_once dirname(__DIR__, 3) . '/src/Migration/Migration1796400000CreateSetup.php';
require_once dirname(__DIR__, 3) . '/src/Migration/Migration1796400100SeedSetupTemplates.php';
require_once dirname(__DIR__, 3) . '/src/Migration/Migration1796500000AddPrepareJobs.php';
require_once dirname(__DIR__, 3) . '/src/Migration/Migration1796600000AddCapabilityReadAccess.php';

use Doctrine\DBAL\Connection;
use MuckiSafeAgentPlugin\Migration\Migration1795132800CreateAgentSchema;
use MuckiSafeAgentPlugin\Migration\Migration1796400000CreateSetup;
use MuckiSafeAgentPlugin\Migration\Migration1796400100SeedSetupTemplates;
use MuckiSafeAgentPlugin\Migration\Migration1796500000AddPrepareJobs;
use MuckiSafeAgentPlugin\Migration\Migration1796600000AddCapabilityReadAccess;

/**
 * Integration tests share the real test database. Tests that drop the setup
 * tables use this helper so the database ends in the migrated state
 * (both setup tables present, built-in templates seeded).
 */
final class SetupTables
{
    public static function drop(Connection $connection): void
    {
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        $connection->executeStatement('DROP TABLE IF EXISTS `' . Migration1796400000CreateSetup::SETUP_TABLE . '`');
        $connection->executeStatement('DROP TABLE IF EXISTS `' . Migration1796400000CreateSetup::TEMPLATE_TABLE . '`');
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=1');
    }

    /** Recreates the setup tables (and the host table they reference) and seeds the built-ins. */
    public static function restore(Connection $connection): void
    {
        (new Migration1795132800CreateAgentSchema())->update($connection);
        (new Migration1796400000CreateSetup())->update($connection);
        Migration1796400100SeedSetupTemplates::seed($connection);
        (new Migration1796500000AddPrepareJobs())->update($connection);
        (new Migration1796600000AddCapabilityReadAccess())->update($connection);
    }
}
