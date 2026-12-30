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
namespace MuckiSafeAgentPlugin\tests\Integration\Service\SystemBackup;

require_once dirname(__DIR__, 4) . '/src/Migration/Migration1796298149CreateSystemBackup.php';

use Doctrine\DBAL\Connection;
use MuckiSafeAgentPlugin\Exception\SystemBackupException;
use MuckiSafeAgentPlugin\Migration\Migration1796298149CreateSystemBackup;
use MuckiSafeAgentPlugin\Service\SystemBackup\SystemBackupProvisioner;
use MuckiSafeAgentPlugin\Service\SystemBackup\SystemBackupSetupRequest;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Container wiring and the real DAL writes of the link/release path (no restic needed).
 */
final class SystemBackupProvisionerLinkTest extends TestCase
{
    use KernelTestBehaviour;

    private Connection $connection;
    private string $repositoryId;
    private string $hostPath;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        (new Migration1796298149CreateSystemBackup())->update($this->connection);

        $this->repositoryId = Uuid::randomHex();
        $this->hostPath = '/opt/link-test-' . $this->repositoryId;
        $repository = self::getContainer()->get('muwa_backup_repository.repository');
        self::assertInstanceOf(EntityRepository::class, $repository);
        $repository->create([[
            'id' => $this->repositoryId,
            'name' => 'provisioner-link-test',
            'type' => 'noneDatabase',
            'repositoryPassword' => 'test-only',
            'passwordSource' => 'manual',
            'preBackupCommandType' => 'none',
            'preBackupCommandArguments' => '',
            'postBackupCommandType' => 'none',
            'postBackupCommandArguments' => '',
            'repositoryPath' => '/var/backups/provisioner-link-test',
            'backupPaths' => [],
        ]], Context::createDefaultContext()->scope(Context::SYSTEM_SCOPE, static fn (Context $c): Context => $c));
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement('DELETE FROM `muwa_agent_system_backup` WHERE `host_path` = :path', ['path' => $this->hostPath]);
        $this->connection->executeStatement('DELETE FROM `muwa_backup_repository` WHERE `id` = UNHEX(:id)', ['id' => $this->repositoryId]);
    }

    public function testLinkAndReleaseKeepFacilityRepository(): void
    {
        $provisioner = self::getContainer()->get(SystemBackupProvisioner::class);
        self::assertInstanceOf(SystemBackupProvisioner::class, $provisioner);

        $id = $provisioner->setup(
            new SystemBackupSetupRequest('link', 'custom', $this->hostPath, null, null, null, null, $this->repositoryId),
            true
        );

        $row = $this->connection->fetchAssociative(
            'SELECT LOWER(HEX(`backup_repository_id`)) AS repository_id, `provisioned`, `set_key` FROM `muwa_agent_system_backup` WHERE `id` = UNHEX(:id)',
            ['id' => $id]
        );
        self::assertSame(['repository_id' => $this->repositoryId, 'provisioned' => 0, 'set_key' => 'custom'], $row === false ? null : [
            'repository_id' => $row['repository_id'],
            'provisioned' => (int) $row['provisioned'],
            'set_key' => $row['set_key'],
        ]);

        $provisioner->release($id);

        self::assertFalse($this->connection->fetchOne('SELECT 1 FROM `muwa_agent_system_backup` WHERE `id` = UNHEX(:id)', ['id' => $id]));
        self::assertSame('1', (string) $this->connection->fetchOne('SELECT 1 FROM `muwa_backup_repository` WHERE `id` = UNHEX(:id)', ['id' => $this->repositoryId]));
    }

    public function testLinkToRemoteRepositoryIsRejected(): void
    {
        $this->connection->executeStatement("UPDATE `muwa_backup_repository` SET `location_type` = 'sftp' WHERE `id` = UNHEX(:id)", ['id' => $this->repositoryId]);
        $provisioner = self::getContainer()->get(SystemBackupProvisioner::class);
        self::assertInstanceOf(SystemBackupProvisioner::class, $provisioner);

        try {
            $provisioner->setup(
                new SystemBackupSetupRequest('link', 'custom', $this->hostPath, null, null, null, null, $this->repositoryId),
                true
            );
            self::fail('Expected the link to a remote repository to be rejected.');
        } catch (SystemBackupException $exception) {
            self::assertSame(SystemBackupException::LINK_REMOTE_REPOSITORY, $exception->getErrorCode());
        }
        self::assertFalse($this->connection->fetchOne('SELECT 1 FROM `muwa_agent_system_backup` WHERE `host_path` = :path', ['path' => $this->hostPath]));
    }
}
