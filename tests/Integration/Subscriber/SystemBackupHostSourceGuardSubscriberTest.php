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

use Doctrine\DBAL\Connection;
use MuckiSafeAgentPlugin\Service\Setup\SetupWriteContext;
use MuckiSafeAgentPlugin\Subscriber\SystemBackupHostSourceGuardSubscriber;
use MuckiSafeAgentPlugin\tests\Integration\Migration\SetupTables;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Write\WriteException;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Task 10 (spec 5.3): setups in read mode `capability` may keep their own
 * /host sources in the bound Facility repository. Marked setup writes pass;
 * an unmarked update passes only if every /host path is one of the stored
 * own sources of a bound capability setup.
 */
final class SystemBackupHostSourceGuardSubscriberTest extends TestCase
{
    use KernelTestBehaviour;

    private Connection $connection;
    private string $repositoryId;
    /** @var list<string> */
    private array $setupIds = [];
    /** @var list<string> further repositories created by a test */
    private array $otherRepositoryIds = [];

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        SetupTables::restore($connection);
        $this->repositoryId = Uuid::randomHex();
    }

    protected function tearDown(): void
    {
        foreach ($this->setupIds as $setupId) {
            $this->connection->executeStatement('DELETE FROM `muwa_agent_setup` WHERE `id` = UNHEX(:id)', ['id' => $setupId]);
        }
        foreach ([$this->repositoryId, ...$this->otherRepositoryIds] as $repositoryId) {
            $this->connection->executeStatement('DELETE FROM `muwa_backup_repository` WHERE `id` = UNHEX(:id)', ['id' => $repositoryId]);
        }
        SetupTables::drop($this->connection); // back to the run state of tests/bootstrap.php
    }

    public function testMarkedSetupWritePasses(): void
    {
        $this->insertRepository([self::entry('/var/www/html/files', 0, true)]);
        $context = Context::createDefaultContext();
        SetupWriteContext::mark($context);

        $this->update(['backupPaths' => [self::entry('/var/www/html/files', 0, true), self::entry('/host/srv/a', 1)]], $context);

        self::assertSame(['/var/www/html/files', '/host/srv/a'], $this->storedPaths());
    }

    public function testUnchangedSetupSourcesPassUnmarkedUpdate(): void
    {
        $own = [self::entry('/host/srv/a', 1), self::entry('/host/srv/b', 2)];
        $this->insertRepository([self::entry('/var/www/html/files', 0, true), ...$own]);
        $this->insertSetup('capability', [$own[0]['id']]);
        $this->insertSetup('capability', [$own[1]['id']]);

        // Facility re-sends the whole list; entry ids may be rebuilt, only paths count.
        $this->update(['name' => 'renamed', 'backupPaths' => [
            self::entry('/var/www/html/files', 0, true),
            self::entry('/var/www/html/media', 1),
            self::entry('/host/srv/a', 2),
            self::entry('/host/srv/b', 3),
        ]]);

        self::assertSame(['/var/www/html/files', '/var/www/html/media', '/host/srv/a', '/host/srv/b'], $this->storedPaths());
    }

    public function testForeignHostPathOnSetupRepositoryIsRejected(): void
    {
        $own = self::entry('/host/srv/a', 1);
        $foreignHost = self::entry('/host/etc', 2);
        $this->insertRepository([self::entry('/var/www/html/files', 0, true), $own, $foreignHost]);
        $this->insertSetup('capability', [$own['id']]);

        $this->assertHostSourceRejected(['backupPaths' => [self::entry('/host/srv/a', 0), self::entry('/host/root', 1)]]);
        // Present in the row but not owned by the setup: not trusted.
        $this->assertHostSourceRejected(['backupPaths' => [self::entry('/host/srv/a', 0), self::entry('/host/etc', 1)]]);
        // Not the exact stored string.
        $this->assertHostSourceRejected(['backupPaths' => [self::entry('/host/srv/a/', 0)]]);
        $this->assertHostSourceRejected(['backupPaths' => [self::entry('/host/srv/a/../../etc', 0)]]);
    }

    public function testAclSetupRepositoryGetsNoHostPaths(): void
    {
        $own = self::entry('/host/srv/a', 1);
        $this->insertRepository([self::entry('/var/www/html/files', 0, true), $own]);
        $this->insertSetup('acl', [$own['id']]);

        $this->assertHostSourceRejected(['backupPaths' => [self::entry('/var/www/html/files', 0, true), self::entry('/host/srv/a', 1)]]);
    }

    public function testStoredSftpRepositoryMayUseHostLikeRepositoryPath(): void
    {
        $this->insertRepository([self::entry('/var/www/html/files', 0, true)]);
        $this->connection->executeStatement("UPDATE `muwa_backup_repository` SET `location_type` = 'sftp' WHERE `id` = UNHEX(:id)", ['id' => $this->repositoryId]);

        $this->update(['repositoryPath' => '/host/backups'], Context::createDefaultContext()->scope(Context::SYSTEM_SCOPE, static fn (Context $c): Context => $c));

        self::assertSame('/host/backups', $this->connection->fetchOne('SELECT `repository_path` FROM `muwa_backup_repository` WHERE `id` = UNHEX(:id)', ['id' => $this->repositoryId]));
    }

    public function testSwitchingStoredHostSftpRepositoryToLocalIsRejected(): void
    {
        $this->insertRepository([self::entry('/var/www/html/files', 0, true)]);
        $this->connection->executeStatement("UPDATE `muwa_backup_repository` SET `location_type` = 'sftp', `repository_path` = '/host/backups' WHERE `id` = UNHEX(:id)", ['id' => $this->repositoryId]);
        $system = Context::createDefaultContext()->scope(Context::SYSTEM_SCOPE, static fn (Context $c): Context => $c);

        try {
            $this->update(['locationType' => 'local'], $system);
            self::fail('Expected the switch to local over a /host path to be rejected.');
        } catch (WriteException $exception) {
            self::assertStringContainsString(SystemBackupHostSourceGuardSubscriber::PATH_FIELD_VIOLATION_MESSAGE, $this->messages($exception));
        }
        self::assertSame('sftp', $this->connection->fetchOne('SELECT `location_type` FROM `muwa_backup_repository` WHERE `id` = UNHEX(:id)', ['id' => $this->repositoryId]));

        $this->update(['locationType' => 's3'], $system);
        self::assertSame('s3', $this->connection->fetchOne('SELECT `location_type` FROM `muwa_backup_repository` WHERE `id` = UNHEX(:id)', ['id' => $this->repositoryId]));
    }

    public function testStoredLocalRepositoryStillRejectsHostRepositoryPath(): void
    {
        $this->insertRepository([self::entry('/var/www/html/files', 0, true)]);

        try {
            $this->update(['repositoryPath' => '/host/backups'], Context::createDefaultContext());
            self::fail('Expected the repository path below /host to be rejected.');
        } catch (WriteException $exception) {
            self::assertStringContainsString(SystemBackupHostSourceGuardSubscriber::PATH_FIELD_VIOLATION_MESSAGE, $this->messages($exception));
        }
    }

    public function testRestorePathUnderHostStillRejectedWithSetupMarker(): void
    {
        $this->insertRepository([self::entry('/var/www/html/files', 0, true)]);
        $context = Context::createDefaultContext();
        SetupWriteContext::mark($context);

        try {
            $this->update(['restorePath' => '/host/tmp'], $context);
            self::fail('Expected the restore path below /host to be rejected.');
        } catch (WriteException $exception) {
            self::assertStringContainsString(SystemBackupHostSourceGuardSubscriber::PATH_FIELD_VIOLATION_MESSAGE, $this->messages($exception));
        }
        self::assertNull($this->connection->fetchOne('SELECT `restore_path` FROM `muwa_backup_repository` WHERE `id` = UNHEX(:id)', ['id' => $this->repositoryId]));
    }

    public function testUnmarkedInsertWithSourceOfBoundRepositoryIsRejected(): void
    {
        $own = self::entry('/host/srv/a', 0);
        $this->insertRepository([$own]);
        $this->insertSetup('capability', [$own['id']]);
        $newId = Uuid::randomHex();
        $this->otherRepositoryIds[] = $newId;

        try {
            $this->repository()->create([[
                'id' => $newId,
                'name' => 'guard-test-copy-' . $newId,
                'type' => 'local',
                'repositoryPassword' => 'test-only',
                'passwordSource' => 'manual',
                'preBackupCommandType' => 'none',
                'preBackupCommandArguments' => '',
                'postBackupCommandType' => 'none',
                'postBackupCommandArguments' => '',
                'repositoryPath' => '/var/backups/guard-test-' . $newId,
                'backupPaths' => [self::entry('/host/srv/a', 0)],
            ]], Context::createDefaultContext());
            self::fail('Expected the insert with a /host backup path to be rejected.');
        } catch (WriteException $exception) {
            self::assertStringContainsString(SystemBackupHostSourceGuardSubscriber::VIOLATION_MESSAGE, $this->messages($exception));
        }
        self::assertFalse($this->connection->fetchOne('SELECT 1 FROM `muwa_backup_repository` WHERE `id` = UNHEX(:id)', ['id' => $newId]));
    }

    public function testBatchUpdateRejectsUnboundRepositoryAndWritesNothing(): void
    {
        $own = self::entry('/host/srv/a', 1);
        $this->insertRepository([self::entry('/var/www/html/files', 0, true), $own]);
        $this->insertSetup('capability', [$own['id']]);
        $unboundId = Uuid::randomHex();
        $this->otherRepositoryIds[] = $unboundId;
        $this->insertRepository([self::entry('/var/www/html/files', 0, true)], $unboundId);

        try {
            $this->repository()->update([
                ['id' => $this->repositoryId, 'name' => 'bound-renamed', 'backupPaths' => [self::entry('/var/www/html/files', 0, true), self::entry('/host/srv/a', 1)]],
                ['id' => $unboundId, 'name' => 'unbound-renamed', 'backupPaths' => [self::entry('/host/srv/a', 0)]],
            ], Context::createDefaultContext());
            self::fail('Expected the /host backup path of the unbound repository to be rejected.');
        } catch (WriteException $exception) {
            self::assertStringContainsString('[/1/backupPaths] ' . SystemBackupHostSourceGuardSubscriber::VIOLATION_MESSAGE, $this->messages($exception));
            self::assertStringNotContainsString('[/0/backupPaths]', $this->messages($exception));
        }
        self::assertSame(['/var/www/html/files', '/host/srv/a'], $this->storedPaths());
        self::assertSame(['/var/www/html/files'], $this->storedPaths($unboundId));
        self::assertSame(
            ['guard-test-' . $this->repositoryId, 'guard-test-' . $unboundId],
            [$this->storedName($this->repositoryId), $this->storedName($unboundId)]
        );
    }

    /** @param array<string, mixed> $data */
    private function assertHostSourceRejected(array $data): void
    {
        $before = $this->storedPaths();
        try {
            $this->update($data);
            self::fail('Expected the /host backup path to be rejected.');
        } catch (WriteException $exception) {
            self::assertStringContainsString(
                'MUWA_AGENT_HOST_SOURCE_FORBIDDEN: Backup paths below /host are reserved for the system backup or setups of MuckiSafe Agent.',
                $this->messages($exception)
            );
        }
        self::assertSame($before, $this->storedPaths());
    }

    /** @param array<string, mixed> $data */
    private function update(array $data, ?Context $context = null): void
    {
        $context ??= Context::createDefaultContext();
        $this->repository()->update([['id' => $this->repositoryId, ...$data]], $context);
    }

    private function repository(): EntityRepository
    {
        $repository = self::getContainer()->get('muwa_backup_repository.repository');
        self::assertInstanceOf(EntityRepository::class, $repository);

        return $repository;
    }

    private function storedName(string $repositoryId): string
    {
        return (string) $this->connection->fetchOne('SELECT `name` FROM `muwa_backup_repository` WHERE `id` = UNHEX(:id)', ['id' => $repositoryId]);
    }

    private function messages(WriteException $exception): string
    {
        $messages = [$exception->getMessage()];
        foreach ($exception->getExceptions() as $inner) {
            $messages[] = $inner->getMessage();
        }

        return implode("\n", $messages);
    }

    /** @return array{id: string, isDefault: bool, backupPath: string, compress: bool, position: int} */
    private static function entry(string $path, int $position, bool $isDefault = false): array
    {
        return ['id' => Uuid::randomHex(), 'isDefault' => $isDefault, 'backupPath' => $path, 'compress' => true, 'position' => $position];
    }

    /** @param list<string> $backupPathIds */
    private function insertSetup(string $readMode, array $backupPathIds): void
    {
        $id = Uuid::randomHex();
        $this->setupIds[] = $id;
        $this->connection->insert('muwa_agent_setup', [
            'id' => Uuid::fromHexToBytes($id),
            'name' => 'guard-test',
            'short_name' => 'g' . substr($id, 0, 20),
            'blueprint' => '{}',
            '`values`' => '{}',
            'options' => '{}',
            'action_ids' => '[]',
            'hook_ids' => '[]',
            'facility_repository_id' => Uuid::fromHexToBytes($this->repositoryId),
            'read_mode' => $readMode,
            'backup_path_ids' => json_encode($backupPathIds, JSON_THROW_ON_ERROR),
            'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s.v'),
        ]);
    }

    /** @param list<array<string, mixed>> $entries */
    private function insertRepository(array $entries, ?string $repositoryId = null): void
    {
        $repositoryId ??= $this->repositoryId;
        $this->connection->insert('muwa_backup_repository', [
            'id' => Uuid::fromHexToBytes($repositoryId),
            'name' => 'guard-test-' . $repositoryId,
            'type' => 'local',
            'repository_path' => '/tmp/guard-test-' . $repositoryId,
            'repository_password' => 'unused',
            'pre_backup_command_type' => 'none',
            'pre_backup_command_arguments' => '',
            'post_backup_command_type' => 'none',
            'post_backup_command_arguments' => '',
            'backup_paths' => json_encode($entries, JSON_THROW_ON_ERROR),
            'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s.v'),
        ]);
    }

    /** @return list<string> */
    private function storedPaths(?string $repositoryId = null): array
    {
        $json = $this->connection->fetchOne('SELECT `backup_paths` FROM `muwa_backup_repository` WHERE `id` = UNHEX(:id)', ['id' => $repositoryId ?? $this->repositoryId]);

        return array_column(json_decode((string) $json, true, 8, JSON_THROW_ON_ERROR), 'backupPath');
    }
}
