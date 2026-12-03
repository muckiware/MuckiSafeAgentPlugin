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
namespace MuckiSafeAgentPlugin\tests\Integration\Subscriber;

require_once dirname(__DIR__, 3) . '/src/Migration/Migration1796298149CreateSystemBackup.php';

use Doctrine\DBAL\Connection;
use MuckiSafeAgentPlugin\Migration\Migration1796298149CreateSystemBackup;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * There is no foreign key to the Facility table: deleting a Facility
 * repository must still clear the link, otherwise the stale id would keep the
 * /host guard open for a client-chosen id on create.
 */
final class SystemBackupRepositoryDeletedSubscriberTest extends TestCase
{
    use KernelTestBehaviour;

    private Connection $connection;
    private string $repositoryId;
    private string $systemBackupId;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        (new Migration1796298149CreateSystemBackup())->update($this->connection);

        $this->repositoryId = Uuid::randomHex();
        $this->systemBackupId = Uuid::randomHex();
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement('DELETE FROM `muwa_agent_system_backup` WHERE `id` = UNHEX(:id)', ['id' => $this->systemBackupId]);
        $this->connection->executeStatement('DELETE FROM `muwa_backup_repository` WHERE `id` = UNHEX(:id)', ['id' => $this->repositoryId]);
    }

    public function testDeletingFacilityRepositoryClearsLink(): void
    {
        $system = Context::createDefaultContext()->scope(Context::SYSTEM_SCOPE, static fn (Context $c): Context => $c);
        $this->repository('muwa_backup_repository.repository')->create([[
            'id' => $this->repositoryId,
            'name' => 'deleted-subscriber-test',
            'type' => 'noneDatabase',
            'repositoryPassword' => 'test-only',
            'passwordSource' => 'manual',
            'preBackupCommandType' => 'none',
            'preBackupCommandArguments' => '',
            'postBackupCommandType' => 'none',
            'postBackupCommandArguments' => '',
            'repositoryPath' => '/var/backups/deleted-subscriber-test',
            'backupPaths' => [],
        ]], $system);
        $this->repository('muwa_agent_system_backup.repository')->create([[
            'id' => $this->systemBackupId,
            'setKey' => 'custom',
            'hostPath' => '/deleted-subscriber-' . $this->systemBackupId,
            'backupRepositoryId' => $this->repositoryId,
            'provisioned' => true,
        ]], $system);

        $this->repository('muwa_backup_repository.repository')->delete([['id' => $this->repositoryId]], $system);

        $row = $this->connection->fetchAssociative(
            'SELECT `backup_repository_id` FROM `muwa_agent_system_backup` WHERE `id` = UNHEX(:id)',
            ['id' => $this->systemBackupId]
        );
        self::assertIsArray($row, 'the system backup row must stay');
        self::assertNull($row['backup_repository_id']);
    }

    private function repository(string $id): EntityRepository
    {
        $repository = self::getContainer()->get($id);
        self::assertInstanceOf(EntityRepository::class, $repository);

        return $repository;
    }
}
