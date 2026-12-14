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
require_once __DIR__ . '/SetupTables.php';

use Doctrine\DBAL\Connection;
use MuckiSafeAgentPlugin\Migration\Migration1795132800CreateAgentSchema;
use MuckiSafeAgentPlugin\Migration\Migration1796400000CreateSetup;
use MuckiSafeAgentPlugin\Migration\Migration1796500000AddPrepareJobs;
use MuckiSafeAgentPlugin\Migration\Migration1796600000AddCapabilityReadAccess;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

final class CapabilityReadAccessMigrationTest extends TestCase
{
    use KernelTestBehaviour;

    private const COLUMNS = [
        ['muwa_agent_setup', 'read_mode'],
        ['muwa_agent_setup', 'backup_path_ids'],
        ['muwa_agent_setup', 'maintenance_action_ids'],
        ['muwa_agent_job', 'step_reports'],
        ['muwa_agent_backup_run', 'read_gap_count'],
    ];

    private Connection $connection;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        SetupTables::drop($connection);
        $this->dropAgentTables();
        (new Migration1795132800CreateAgentSchema())->update($connection);
        (new Migration1796400000CreateSetup())->update($connection);
        (new Migration1796500000AddPrepareJobs())->update($connection);
    }

    protected function tearDown(): void
    {
        SetupTables::drop($this->connection);
        $this->dropAgentTables();
    }

    public function testColumnsExistAfterUpdateAndExistingSetupsDefaultToAcl(): void
    {
        $setupId = $this->insertLegacySetup();
        foreach (self::COLUMNS as [$table, $column]) {
            self::assertFalse($this->hasColumn($table, $column), $table . '.' . $column);
        }

        (new Migration1796600000AddCapabilityReadAccess())->update($this->connection);

        foreach (self::COLUMNS as [$table, $column]) {
            self::assertTrue($this->hasColumn($table, $column), $table . '.' . $column);
        }
        self::assertSame('acl', $this->connection->fetchOne(
            'SELECT `read_mode` FROM `muwa_agent_setup` WHERE `id` = :id',
            ['id' => $setupId]
        ));
        self::assertSame('NO', $this->nullable('muwa_agent_setup', 'read_mode'));
        foreach (array_slice(self::COLUMNS, 1) as [$table, $column]) {
            self::assertSame('YES', $this->nullable($table, $column), $column);
        }
    }

    public function testMigrationIsIdempotent(): void
    {
        $migration = new Migration1796600000AddCapabilityReadAccess();
        $migration->update($this->connection);
        $migration->update($this->connection);

        foreach (self::COLUMNS as [$table, $column]) {
            self::assertTrue($this->hasColumn($table, $column), $table . '.' . $column);
        }
    }

    private function dropAgentTables(): void
    {
        $this->connection->executeStatement(
            'DROP TABLE IF EXISTS `muwa_agent_nonce`, `muwa_agent_job`, `muwa_agent_backup_run`, '
            . '`muwa_agent_repository_hook`, `muwa_agent_action`, `muwa_agent_host`'
        );
    }

    private function insertLegacySetup(): string
    {
        $id = Uuid::randomBytes();
        $this->connection->executeStatement(
            'INSERT INTO `muwa_agent_setup` (`id`, `name`, `short_name`, `blueprint`, `values`, `options`, `action_ids`, '
            . '`hook_ids`, `created_at`) VALUES (:id, \'Legacy\', \'legacy\', \'{}\', \'{}\', \'{}\', \'[]\', \'[]\', '
            . '\'2030-01-02 03:04:05.000\')',
            ['id' => $id]
        );

        return $id;
    }

    private function hasColumn(string $table, string $column): bool
    {
        return $this->nullable($table, $column) !== null;
    }

    private function nullable(string $table, string $column): ?string
    {
        $value = $this->connection->fetchOne(
            'SELECT IS_NULLABLE FROM information_schema.COLUMNS '
            . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = :column',
            ['table' => $table, 'column' => $column]
        );

        return $value === false ? null : (string) $value;
    }
}
