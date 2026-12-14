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
use MuckiSafeAgentPlugin\tests\Integration\Migration\SetupTables;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseHelper\TestBrowser;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

/**
 * Backup paths reaching /host are reserved for system backups. A role holding
 * the generic Facility write privileges must not be able to read the host.
 */
final class SystemBackupHostSourceGuardHttpTest extends TestCase
{
    use KernelTestBehaviour;
    use AdminApiTestBehaviour;

    private const PRIVILEGES = [
        'muwa_backup_repository:read',
        'muwa_backup_repository:create',
        'muwa_backup_repository:update',
        'muwa_backup_repository:delete',
    ];

    private Connection $connection;
    private string $repositoryId;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        (new Migration1796298149CreateSystemBackup())->update($this->connection);
        SetupTables::restore($this->connection); // the guard reads muwa_agent_setup

        $this->repositoryId = Uuid::randomHex();
        $this->repository()->create([[
            'id' => $this->repositoryId,
            'name' => 'host-guard-test',
            'type' => 'local',
            'repositoryPassword' => 'test-only',
            'passwordSource' => 'manual',
            'preBackupCommandType' => 'none',
            'preBackupCommandArguments' => '',
            'postBackupCommandType' => 'none',
            'postBackupCommandArguments' => '',
            'repositoryPath' => '/var/backups/host-guard-test',
            'backupPaths' => [['id' => Uuid::randomHex(), 'isDefault' => true, 'backupPath' => '/var/www/html/files', 'compress' => false, 'position' => 0]],
        ]], Context::createDefaultContext()->scope(Context::SYSTEM_SCOPE, static fn (Context $c): Context => $c));
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement('DELETE FROM `muwa_agent_system_backup` WHERE `backup_repository_id` = UNHEX(:id)', ['id' => $this->repositoryId]);
        $this->connection->executeStatement('DELETE FROM `muwa_backup_repository` WHERE `id` = UNHEX(:id)', ['id' => $this->repositoryId]);
        SetupTables::drop($this->connection); // back to the run state of tests/bootstrap.php
    }

    public function testHostSourceIsRejectedWithCodeInDetail(): void
    {
        $browser = $this->browserWithPermissions(self::PRIVILEGES);

        $browser->jsonRequest('PATCH', '/api/muwa-backup-repository/' . $this->repositoryId, [
            'backupPaths' => [['id' => Uuid::randomHex(), 'isDefault' => true, 'backupPath' => '/host/etc', 'compress' => false, 'position' => 0]],
        ]);

        $content = (string) $browser->getResponse()->getContent();
        self::assertSame(Response::HTTP_BAD_REQUEST, $browser->getResponse()->getStatusCode(), $content);
        self::assertStringContainsString('MUWA_AGENT_HOST_SOURCE_FORBIDDEN', $content);
        self::assertStringNotContainsString('/host/etc', (string) $this->connection->fetchOne(
            'SELECT `backup_paths` FROM `muwa_backup_repository` WHERE `id` = UNHEX(:id)',
            ['id' => $this->repositoryId]
        ));
    }

    public function testHostDumpPathIsRejected(): void
    {
        $browser = $this->browserWithPermissions(self::PRIVILEGES);

        $browser->jsonRequest('PATCH', '/api/muwa-backup-repository/' . $this->repositoryId, [
            'dbDumpPath' => '/host/etc',
        ]);

        $content = (string) $browser->getResponse()->getContent();
        self::assertSame(Response::HTTP_BAD_REQUEST, $browser->getResponse()->getStatusCode(), $content);
        self::assertStringContainsString('MUWA_AGENT_HOST_SOURCE_FORBIDDEN', $content);
        self::assertStringContainsString('/dbDumpPath', $content);
        self::assertNotSame('/host/etc', $this->connection->fetchOne(
            'SELECT `db_dump_path` FROM `muwa_backup_repository` WHERE `id` = UNHEX(:id)',
            ['id' => $this->repositoryId]
        ));
    }

    public function testNormalPathStillWorks(): void
    {
        $browser = $this->browserWithPermissions(self::PRIVILEGES);

        $browser->jsonRequest('PATCH', '/api/muwa-backup-repository/' . $this->repositoryId, [
            'backupPaths' => [['id' => Uuid::randomHex(), 'isDefault' => true, 'backupPath' => '/var/www/html/files', 'compress' => false, 'position' => 0]],
        ]);

        self::assertSame(Response::HTTP_NO_CONTENT, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
    }

    public function testHostSourceAllowedForLinkedRepository(): void
    {
        $this->connection->executeStatement(
            'INSERT INTO `muwa_agent_system_backup` (`id`, `set_key`, `host_path`, `backup_repository_id`, `provisioned`, `created_at`)
             VALUES (:id, :setKey, :hostPath, UNHEX(:repositoryId), 0, NOW(3))',
            ['id' => Uuid::randomBytes(), 'setKey' => 'custom', 'hostPath' => '/guard-test-' . $this->repositoryId, 'repositoryId' => $this->repositoryId]
        );
        $browser = $this->browserWithPermissions(self::PRIVILEGES);

        $browser->jsonRequest('PATCH', '/api/muwa-backup-repository/' . $this->repositoryId, [
            'backupPaths' => [['id' => Uuid::randomHex(), 'isDefault' => false, 'backupPath' => '/host/etc', 'compress' => true, 'position' => 0]],
        ]);

        self::assertSame(Response::HTTP_NO_CONTENT, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
        $stored = json_decode((string) $this->connection->fetchOne(
            'SELECT `backup_paths` FROM `muwa_backup_repository` WHERE `id` = UNHEX(:id)',
            ['id' => $this->repositoryId]
        ), true);
        self::assertSame('/host/etc', $stored[0]['backupPath'] ?? null);
    }

    private function repository(): EntityRepository
    {
        $repository = self::getContainer()->get('muwa_backup_repository.repository');
        self::assertInstanceOf(EntityRepository::class, $repository);

        return $repository;
    }

    /** @param list<string> $permissions */
    private function browserWithPermissions(array $permissions): TestBrowser
    {
        $browser = KernelLifecycleManager::createBrowser(self::getKernel(), false);
        $browser->followRedirects();
        $browser->setServerParameters(['HTTP_ACCEPT' => ['application/vnd.api+json,application/json']]);
        $this->connection->executeStatement(
            'DELETE FROM `user` WHERE `email` = :email',
            ['email' => Hasher::hash($permissions) . '@example.com']
        );
        $this->authorizeBrowser($browser, [], $permissions);

        return $browser;
    }
}
