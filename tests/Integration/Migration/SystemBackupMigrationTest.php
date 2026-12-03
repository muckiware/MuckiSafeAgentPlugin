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

require_once dirname(__DIR__, 3) . '/src/Migration/Migration1796298149CreateSystemBackup.php';

use Doctrine\DBAL\Connection;
use MuckiSafeAgentPlugin\Migration\Migration1796298149CreateSystemBackup;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;

final class SystemBackupMigrationTest extends TestCase
{
    use KernelTestBehaviour;

    private Connection $connection;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $this->dropTable();
        (new Migration1796298149CreateSystemBackup())->update($this->connection);
    }

    protected function tearDown(): void
    {
        $this->dropTable();
    }

    public function testTableAndColumnsExist(): void
    {
        $columns = [];
        foreach ($this->connection->fetchAllAssociative('SHOW COLUMNS FROM `' . Migration1796298149CreateSystemBackup::TABLE_NAME . '`') as $column) {
            $columns[(string) $column['Field']] = [strtolower((string) $column['Type']), (string) $column['Null']];
        }

        self::assertSame([
            'id' => ['binary(16)', 'NO'],
            'set_key' => ['varchar(16)', 'NO'],
            'host_path' => ['varchar(255)', 'NO'],
            'backup_repository_id' => ['binary(16)', 'YES'],
            'provisioned' => ['tinyint(1)', 'NO'],
            'saved_active' => ['tinyint(1)', 'YES'],
            'saved_schedule_enabled' => ['tinyint(1)', 'YES'],
            'created_at' => ['datetime(3)', 'NO'],
            'updated_at' => ['datetime(3)', 'YES'],
        ], $columns);
    }

    public function testHostPathIsUnique(): void
    {
        $unique = $this->connection->fetchAllAssociative(
            'SHOW INDEX FROM `' . Migration1796298149CreateSystemBackup::TABLE_NAME . '` WHERE Column_name = \'host_path\' AND Non_unique = 0'
        );
        self::assertNotEmpty($unique, 'host_path needs a unique index');

        $insert = 'INSERT INTO `muwa_agent_system_backup` (`id`, `set_key`, `host_path`, `provisioned`, `created_at`) VALUES (:id, \'etc\', \'/etc\', 0, NOW(3))';
        $this->connection->executeStatement($insert, ['id' => random_bytes(16)]);
        $this->expectException(\Doctrine\DBAL\Exception\UniqueConstraintViolationException::class);
        $this->connection->executeStatement($insert, ['id' => random_bytes(16)]);
    }

    public function testBackupRepositoryIdIsIndexed(): void
    {
        $rows = $this->connection->fetchAllAssociative(
            'SHOW INDEX FROM `' . Migration1796298149CreateSystemBackup::TABLE_NAME . '` WHERE Column_name = \'backup_repository_id\''
        );
        self::assertNotEmpty($rows);
    }

    public function testHasNoForeignKeyToFacility(): void
    {
        $count = (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND REFERENCED_TABLE_NAME IS NOT NULL',
            ['t' => Migration1796298149CreateSystemBackup::TABLE_NAME]
        );
        self::assertSame(0, $count);
    }

    public function testIsIdempotent(): void
    {
        (new Migration1796298149CreateSystemBackup())->update($this->connection);
        self::assertTrue($this->connection->createSchemaManager()->tablesExist([Migration1796298149CreateSystemBackup::TABLE_NAME]));
    }

    private function dropTable(): void
    {
        $this->connection->executeStatement('DROP TABLE IF EXISTS `' . Migration1796298149CreateSystemBackup::TABLE_NAME . '`');
    }
}
