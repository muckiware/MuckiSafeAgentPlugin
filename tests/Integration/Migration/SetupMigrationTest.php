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


use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use MuckiSafeAgentPlugin\Migration\Migration1795132800CreateAgentSchema;
use MuckiSafeAgentPlugin\Migration\Migration1796400000CreateSetup;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;

final class SetupMigrationTest extends TestCase
{
    use KernelTestBehaviour;

    private Connection $connection;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $this->dropTables();
        // The setup table references muwa_agent_host (created idempotently, left in place).
        (new Migration1795132800CreateAgentSchema())->update($this->connection);
        (new Migration1796400000CreateSetup())->update($this->connection);
    }

    protected function tearDown(): void
    {
        $this->dropTables();
    }

    public function testCreatesBothTables(): void
    {
        self::assertSame([
            'id' => ['binary(16)', 'NO'],
            'technical_name' => ['varchar(64)', 'NO'],
            'label' => ['varchar(255)', 'NO'],
            'description' => ['longtext', 'YES'],
            'built_in' => ['tinyint(1)', 'NO'],
            'blueprint' => ['json', 'NO'],
            'created_at' => ['datetime(3)', 'NO'],
            'updated_at' => ['datetime(3)', 'YES'],
        ], $this->columns(Migration1796400000CreateSetup::TEMPLATE_TABLE));

        self::assertSame([
            'id' => ['binary(16)', 'NO'],
            'name' => ['varchar(255)', 'NO'],
            'short_name' => ['varchar(40)', 'NO'],
            'template_id' => ['binary(16)', 'YES'],
            'blueprint' => ['json', 'NO'],
            'values' => ['json', 'NO'],
            'options' => ['json', 'NO'],
            'action_ids' => ['json', 'NO'],
            'hook_ids' => ['json', 'NO'],
            'facility_repository_id' => ['binary(16)', 'YES'],
            'agent_host_id' => ['binary(16)', 'YES'],
            'policy_hash' => ['char(64)', 'YES'],
            'created_at' => ['datetime(3)', 'NO'],
            'updated_at' => ['datetime(3)', 'YES'],
        ], $this->columns(Migration1796400000CreateSetup::SETUP_TABLE));
    }

    public function testShortNameIsUnique(): void
    {
        $this->insertSetup('dup');
        $this->expectException(UniqueConstraintViolationException::class);
        $this->insertSetup('dup');
    }

    public function testTechnicalNameIsUnique(): void
    {
        $this->insertTemplate('dup');
        $this->expectException(UniqueConstraintViolationException::class);
        $this->insertTemplate('dup');
    }

    public function testDeletingTemplateDetachesSetup(): void
    {
        $templateId = $this->insertTemplate('tpl');
        $this->insertSetup('s1', $templateId);

        $this->connection->executeStatement('DELETE FROM `muwa_agent_setup_template` WHERE `id` = :id', ['id' => $templateId]);

        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `muwa_agent_setup`'));
        self::assertNull($this->connection->fetchOne('SELECT `template_id` FROM `muwa_agent_setup` WHERE `short_name` = \'s1\''));
    }

    public function testDeletingAgentHostDetachesSetup(): void
    {
        $hostId = random_bytes(16);
        $this->connection->executeStatement(
            'INSERT INTO `muwa_agent_host` (`id`, `name`, `enabled`, `key_id`, `secret_ciphertext`, `secret_nonce`, `secret_key_version`, `capabilities`, `created_at`) '
            . 'VALUES (:id, \'h\', 1, :keyId, \'x\', :nonce, 1, \'[]\', NOW(3))',
            ['id' => $hostId, 'keyId' => bin2hex(random_bytes(8)), 'nonce' => random_bytes(24)]
        );
        $this->insertSetup('s2', null, $hostId);

        $this->connection->executeStatement('DELETE FROM `muwa_agent_host` WHERE `id` = :id', ['id' => $hostId]);

        self::assertNull($this->connection->fetchOne('SELECT `agent_host_id` FROM `muwa_agent_setup` WHERE `short_name` = \'s2\''));
    }

    public function testMigrationIsIdempotent(): void
    {
        $migration = new Migration1796400000CreateSetup();
        $migration->update($this->connection);
        $migration->update($this->connection);

        self::assertTrue($this->connection->createSchemaManager()->tablesExist([
            Migration1796400000CreateSetup::TEMPLATE_TABLE,
            Migration1796400000CreateSetup::SETUP_TABLE,
        ]));
    }

    /** @return array<string, array{string, string}> */
    private function columns(string $table): array
    {
        $columns = [];
        foreach ($this->connection->fetchAllAssociative('SHOW COLUMNS FROM `' . $table . '`') as $column) {
            $columns[(string) $column['Field']] = [strtolower((string) $column['Type']), (string) $column['Null']];
        }

        return $columns;
    }

    private function insertTemplate(string $technicalName): string
    {
        $id = random_bytes(16);
        $this->connection->executeStatement(
            'INSERT INTO `muwa_agent_setup_template` (`id`, `technical_name`, `label`, `built_in`, `blueprint`, `created_at`) VALUES (:id, :n, \'L\', 0, \'{}\', NOW(3))',
            ['id' => $id, 'n' => $technicalName]
        );

        return $id;
    }

    private function insertSetup(string $shortName, ?string $templateId = null, ?string $hostId = null): void
    {
        $this->connection->executeStatement(
            'INSERT INTO `muwa_agent_setup` (`id`, `name`, `short_name`, `template_id`, `agent_host_id`, `blueprint`, `values`, `options`, `action_ids`, `hook_ids`, `created_at`) '
            . 'VALUES (:id, \'N\', :s, :t, :h, \'{}\', \'{}\', \'{}\', \'[]\', \'[]\', NOW(3))',
            ['id' => random_bytes(16), 's' => $shortName, 't' => $templateId, 'h' => $hostId]
        );
    }

    private function dropTables(): void
    {
        $this->connection->executeStatement('DROP TABLE IF EXISTS `' . Migration1796400000CreateSetup::SETUP_TABLE . '`');
        $this->connection->executeStatement('DROP TABLE IF EXISTS `' . Migration1796400000CreateSetup::TEMPLATE_TABLE . '`');
    }
}
