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
namespace MuckiSafeAgentPlugin\tests\Integration\Plugin;

require_once dirname(__DIR__, 3) . '/src/Migration/Migration1795132800CreateAgentSchema.php';
require_once dirname(__DIR__, 3) . '/src/Migration/Migration1795305600CreateSecretState.php';
require_once dirname(__DIR__, 3) . '/src/Migration/Migration1795478400CreateRollbackState.php';
require_once dirname(__DIR__, 3) . '/src/Migration/Migration1796298149CreateSystemBackup.php';
require_once dirname(__DIR__, 3) . '/src/Migration/Migration1796400000CreateSetup.php';
require_once dirname(__DIR__, 3) . '/src/MuckiSafeAgentPlugin.php';

use Doctrine\DBAL\Connection;
use MuckiSafeAgentPlugin\Migration\Migration1795132800CreateAgentSchema;
use MuckiSafeAgentPlugin\Migration\Migration1795305600CreateSecretState;
use MuckiSafeAgentPlugin\Migration\Migration1795478400CreateRollbackState;
use MuckiSafeAgentPlugin\Migration\Migration1796298149CreateSystemBackup;
use MuckiSafeAgentPlugin\Migration\Migration1796400000CreateSetup;
use MuckiSafeAgentPlugin\MuckiSafeAgentPlugin;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;

final class UninstallTest extends TestCase
{
    use KernelTestBehaviour;

    private Connection $connection;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $this->dropSchema();
        (new Migration1795132800CreateAgentSchema())->update($this->connection);
        (new Migration1795305600CreateSecretState())->update($this->connection);
        (new Migration1795478400CreateRollbackState())->update($this->connection);
        (new Migration1796298149CreateSystemBackup())->update($this->connection);
        (new Migration1796400000CreateSetup())->update($this->connection);
    }

    protected function tearDown(): void
    {
        $this->dropSchema();
    }

    public function testKeepUserDataPreservesEveryAgentTable(): void
    {
        $this->uninstall(true);

        foreach (Migration1795132800CreateAgentSchema::TABLES as $table) {
            self::assertTrue($this->connection->createSchemaManager()->tablesExist([$table]), $table . ' must be preserved');
        }
        self::assertTrue($this->connection->createSchemaManager()->tablesExist([Migration1795305600CreateSecretState::TABLE_NAME]));
        self::assertTrue($this->connection->createSchemaManager()->tablesExist([Migration1795478400CreateRollbackState::TABLE_NAME]));
        self::assertTrue($this->connection->createSchemaManager()->tablesExist([Migration1796298149CreateSystemBackup::TABLE_NAME]));
        self::assertTrue($this->connection->createSchemaManager()->tablesExist([Migration1796400000CreateSetup::SETUP_TABLE, Migration1796400000CreateSetup::TEMPLATE_TABLE]));
    }

    public function testUninstallWithoutKeepUserDataDropsEveryAgentTable(): void
    {
        // A setup row referencing a host (FK) must not block the uninstall.
        $hostId = random_bytes(16);
        $this->connection->executeStatement(
            'INSERT INTO `muwa_agent_host` (`id`, `name`, `enabled`, `key_id`, `secret_ciphertext`, `secret_nonce`, `secret_key_version`, `capabilities`, `created_at`) '
            . 'VALUES (:id, \'h\', 1, :keyId, \'x\', :nonce, 1, \'[]\', NOW(3))',
            ['id' => $hostId, 'keyId' => bin2hex(random_bytes(8)), 'nonce' => random_bytes(24)]
        );
        $this->connection->executeStatement(
            'INSERT INTO `muwa_agent_setup` (`id`, `name`, `short_name`, `agent_host_id`, `blueprint`, `values`, `options`, `action_ids`, `hook_ids`, `created_at`) '
            . 'VALUES (:id, \'N\', \'s\', :h, \'{}\', \'{}\', \'{}\', \'[]\', \'[]\', NOW(3))',
            ['id' => random_bytes(16), 'h' => $hostId]
        );

        $this->uninstall(false);

        foreach (Migration1795132800CreateAgentSchema::TABLES as $table) {
            self::assertFalse($this->connection->createSchemaManager()->tablesExist([$table]), $table . ' must be dropped');
        }
        self::assertFalse($this->connection->createSchemaManager()->tablesExist([Migration1795305600CreateSecretState::TABLE_NAME]));
        self::assertFalse($this->connection->createSchemaManager()->tablesExist([Migration1795478400CreateRollbackState::TABLE_NAME]));
        self::assertFalse($this->connection->createSchemaManager()->tablesExist([Migration1796298149CreateSystemBackup::TABLE_NAME]));
        self::assertFalse($this->connection->createSchemaManager()->tablesExist([Migration1796400000CreateSetup::SETUP_TABLE]));
        self::assertFalse($this->connection->createSchemaManager()->tablesExist([Migration1796400000CreateSetup::TEMPLATE_TABLE]));
    }

    private function uninstall(bool $keepUserData): void
    {
        $context = $this->createMock(UninstallContext::class);
        $context->method('keepUserData')->willReturn($keepUserData);

        $plugin = new MuckiSafeAgentPlugin(true, dirname(__DIR__, 3));
        $plugin->setContainer(self::getContainer());
        $plugin->uninstall($context);
    }

    private function dropSchema(): void
    {
        $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (Migration1795132800CreateAgentSchema::TABLES as $table) {
            $this->connection->executeStatement('DROP TABLE IF EXISTS `' . $table . '`');
        }
        $this->connection->executeStatement('DROP TABLE IF EXISTS `' . Migration1795305600CreateSecretState::TABLE_NAME . '`');
        $this->connection->executeStatement('DROP TABLE IF EXISTS `' . Migration1795478400CreateRollbackState::TABLE_NAME . '`');
        $this->connection->executeStatement('DROP TABLE IF EXISTS `' . Migration1796298149CreateSystemBackup::TABLE_NAME . '`');
        $this->connection->executeStatement('DROP TABLE IF EXISTS `' . Migration1796400000CreateSetup::SETUP_TABLE . '`');
        $this->connection->executeStatement('DROP TABLE IF EXISTS `' . Migration1796400000CreateSetup::TEMPLATE_TABLE . '`');
        $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS=1');
    }
}
