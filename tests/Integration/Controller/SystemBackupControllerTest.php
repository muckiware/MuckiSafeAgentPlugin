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
namespace MuckiSafeAgentPlugin\tests\Integration\Controller;

use Doctrine\DBAL\Connection;
use MuckiSafeAgentPlugin\Controller\Admin\SystemBackupController;
use MuckiSafeAgentPlugin\Migration\Migration1796298149CreateSystemBackup;
use MuckiSafeAgentPlugin\Service\Plugin\FacilityDependencyGuard;
use MuckiSafeAgentPlugin\Service\SystemBackup\SystemBackupStatus;
use MuckiSafeAgentPlugin\Service\SystemBackup\HostEnvironment;
use MuckiSafeAgentPlugin\tests\Integration\Migration\SetupTables;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\NullLogger;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseHelper\TestBrowser;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin API of the host system backup: ACL (route + Facility privileges),
 * error mapping, response shape and the rule that no password is ever echoed.
 */
final class SystemBackupControllerTest extends TestCase
{
    use KernelTestBehaviour;
    use AdminApiTestBehaviour;

    private const BASE = '/api/_action/muwa/agent/system-backup';
    private const PASSWORD = 'S3cret-Pass-Word-Marker';

    private Connection $connection;
    /** @var list<string> */
    private array $repositoryIds = [];
    private bool $usesSetups = false;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        (new Migration1796298149CreateSystemBackup())->update($connection);
        $this->connection->executeStatement('DELETE FROM `muwa_agent_system_backup`');
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement('DELETE FROM `muwa_agent_system_backup`');
        foreach ($this->repositoryIds as $id) {
            $this->connection->executeStatement('DELETE FROM `muwa_backup_repository` WHERE `id` = UNHEX(:id)', ['id' => $id]);
        }
        if ($this->usesSetups) {
            $this->connection->executeStatement('DELETE FROM `muwa_agent_setup`');
        }
    }

    public function testStatusListsCapabilitySetupsWithoutCapability(): void
    {
        $this->usesSetups = true;
        SetupTables::restore($this->connection);
        $this->connection->executeStatement('DELETE FROM `muwa_agent_setup`');
        $capabilityId = $this->insertSetup('cap-missing', 'capability', ['sameHost' => false], ['widenMode' => []]);
        $this->insertSetup('acl-legacy', 'acl', ['sameHost' => true], ['keep' => 3]);

        $browser = $this->browserWithPermissions(['muwa_agent.viewer']);
        $browser->jsonRequest('GET', self::BASE);
        $readAccess = $this->json($browser, Response::HTTP_OK)['readAccess'];

        self::assertSame(['unprotectedCount', 'capabilityWithoutCapability'], array_keys($readAccess));
        self::assertSame(1, $readAccess['unprotectedCount']);
        self::assertCount(1, $readAccess['capabilityWithoutCapability']);
        $entry = $readAccess['capabilityWithoutCapability'][0];
        self::assertSame(['id', 'name', 'reasons'], array_keys($entry));
        self::assertSame($capabilityId, $entry['id']);
        self::assertSame('Setup cap-missing', $entry['name']);
        self::assertSame('sameHost', $entry['reasons'][0]);
    }

    public function testViewerCanReadState(): void
    {
        $repositoryId = $this->insertRepository('Host /etc', [['backupPath' => '/host/etc']]);
        $this->insertSchedule($repositoryId);
        $incompleteId = $this->insertRepository('Host /var', [['backupPath' => '/var/www']]);
        $this->insertSchedule($incompleteId);
        $this->insertSystemBackup('var', '/var', $incompleteId, true);
        $this->insertSystemBackup('etc', '/etc', $repositoryId, true);
        $this->insertSystemBackup('custom', '/srv', Uuid::randomHex(), false);

        $browser = $this->browserWithPermissions(['muwa_agent.viewer']);
        $browser->jsonRequest('GET', self::BASE);
        $body = $this->json($browser, Response::HTTP_OK);

        self::assertFalse($body['enabled']);
        self::assertSame(['hostMounted', 'capability', 'noNewPrivileges', 'repositoryMount'], array_keys($body['status']));
        self::assertSame(['etc', 'var', 'custom'], array_column($body['sets'], 'setKey'));
        [$etc, $var, $custom] = $body['sets'];
        self::assertSame(['id', 'setKey', 'hostPath', 'backupRepositoryId', 'repositoryName', 'repositoryMissing', 'provisioned', 'incomplete', 'lastBackupAt'], array_keys($etc));
        self::assertStringStartsWith('Host /etc', (string) $etc['repositoryName']);
        self::assertFalse($etc['repositoryMissing']);
        self::assertFalse($etc['incomplete']);
        self::assertTrue($var['incomplete']);
        self::assertTrue($custom['repositoryMissing']);
        self::assertFalse($custom['incomplete']);
        self::assertNull($custom['repositoryName']);
        self::assertSame(
            ['repositoryPath' => '/var/backups/muckisafe/host-etc', 'restorePath' => '/var/restores/muckisafe/host-etc'],
            $body['suggestions']['etc']
        );
        self::assertSame('/var/backups/muckisafe/host-var', $body['suggestions']['var']['repositoryPath']);
        self::assertSame('/var/backups/muckisafe/host-{name}', $body['customPattern']['repositoryPath']);
        self::assertSame('/var/restores/muckisafe/host-{name}', $body['customPattern']['restorePath']);
    }

    public function testIncompleteCoversMissingScheduleAndSimilarPrefix(): void
    {
        $completeId = $this->insertRepository('Host /srv', [['backupPath' => '/host']]);
        $this->insertSchedule($completeId);
        $withoutScheduleId = $this->insertRepository('Host /opt', [['backupPath' => '/host/opt']]);
        $prefixOnlyId = $this->insertRepository('Host /root', [['backupPath' => '/hostfoo/root']]);
        $this->insertSchedule($prefixOnlyId);
        $this->insertSystemBackup('custom', '/a-complete', $completeId, true);
        $this->insertSystemBackup('custom', '/b-without-schedule', $withoutScheduleId, true);
        $this->insertSystemBackup('custom', '/c-prefix-only', $prefixOnlyId, true);

        $browser = $this->browserWithPermissions(['muwa_agent.viewer']);
        $browser->jsonRequest('GET', self::BASE);
        $body = $this->json($browser, Response::HTTP_OK);

        self::assertSame([false, true, true], array_column($body['sets'], 'incomplete'));
    }

    public function testSetupRequiresSystemBackupPrivilege(): void
    {
        $browser = $this->browserWithPermissions(['muwa_agent.viewer', 'muwa_backup_repository:create']);
        $browser->jsonRequest('POST', self::BASE . '/setup', $this->setupPayload());

        self::assertContains($browser->getResponse()->getStatusCode(), [Response::HTTP_UNAUTHORIZED, Response::HTTP_FORBIDDEN]);
        self::assertSame(0, $this->systemBackupCount());
    }

    public function testSetupRequiresFacilityCreatePrivilege(): void
    {
        $browser = $this->browserWithPermissions(['muwa_agent.system_backup']);
        $browser->jsonRequest('POST', self::BASE . '/setup', $this->setupPayload());

        $body = $this->json($browser, Response::HTTP_FORBIDDEN);
        self::assertSame('MUWA_MISSING_PRIVILEGE', $body['errors'][0]['code']);
        self::assertSame(0, $this->systemBackupCount());
    }

    public function testSetupValidationError(): void
    {
        $browser = $this->browserWithPermissions(['muwa_agent.system_backup', 'muwa_backup_repository:create']);
        $browser->jsonRequest('POST', self::BASE . '/setup', array_merge($this->setupPayload(), ['passwordRepeat' => 'different']));

        $body = $this->json($browser, Response::HTTP_BAD_REQUEST);
        self::assertSame('MUWA_AGENT_SYSTEM_BACKUP_PASSWORD_MISMATCH', $body['errors'][0]['code']);
        self::assertArrayHasKey('detail', $body['errors'][0]);

        $browser->jsonRequest('POST', self::BASE . '/setup', array_merge($this->setupPayload(), ['hostPath' => 42]));
        $body = $this->json($browser, Response::HTTP_BAD_REQUEST);
        self::assertSame('MUWA_AGENT_SYSTEM_BACKUP_INVALID_INPUT', $body['errors'][0]['code']);
    }

    public function testResponseNeverContainsPassword(): void
    {
        $browser = $this->browserWithPermissions(['muwa_agent.system_backup', 'muwa_backup_repository:create', 'muwa_backup_repository:update', 'muwa_agent.viewer']);

        $browser->jsonRequest('POST', self::BASE . '/setup', array_merge($this->setupPayload(), ['passwordRepeat' => 'different']));
        self::assertStringNotContainsString(self::PASSWORD, (string) $browser->getResponse()->getContent());
        self::assertStringNotContainsString('different', (string) $browser->getResponse()->getContent());

        // Success path: link mode carries no password; the takeover with a wrong one must not echo it either.
        $repositoryId = $this->insertRepository('Linked', []);
        $browser->jsonRequest('POST', self::BASE . '/setup', [
            'mode' => 'link', 'setKey' => 'etc', 'hostPath' => '/etc', 'linkRepositoryId' => $repositoryId,
            'password' => self::PASSWORD, 'passwordRepeat' => self::PASSWORD,
        ]);
        $body = $this->json($browser, Response::HTTP_OK);
        self::assertSame(['id'], array_keys($body));
        self::assertStringNotContainsString(self::PASSWORD, (string) $browser->getResponse()->getContent());

        $browser->jsonRequest('GET', self::BASE);
        self::assertStringNotContainsString(self::PASSWORD, (string) $browser->getResponse()->getContent());
        self::assertStringNotContainsStringIgnoringCase('password', (string) $browser->getResponse()->getContent());
    }

    public function testToggleWithoutHostMountReturns400(): void
    {
        $browser = $this->browserWithPermissions(['muwa_agent.system_backup', 'muwa_backup_repository:update']);
        $browser->jsonRequest('POST', self::BASE . '/toggle', ['enabled' => true]);

        $body = $this->json($browser, Response::HTTP_BAD_REQUEST);
        self::assertSame('MUWA_AGENT_SYSTEM_BACKUP_HOST_NOT_MOUNTED', $body['errors'][0]['code']);

        $browser->jsonRequest('POST', self::BASE . '/toggle', ['enabled' => 'yes']);
        self::assertSame(Response::HTTP_BAD_REQUEST, $browser->getResponse()->getStatusCode());

        $browser->jsonRequest('POST', self::BASE . '/toggle', ['enabled' => false]);
        self::assertSame(['enabled' => false], $this->json($browser, Response::HTTP_OK));
    }

    public function testToggleRequiresFacilityUpdatePrivilege(): void
    {
        $browser = $this->browserWithPermissions(['muwa_agent.system_backup']);
        $browser->jsonRequest('POST', self::BASE . '/toggle', ['enabled' => false]);

        self::assertSame('MUWA_MISSING_PRIVILEGE', $this->json($browser, Response::HTTP_FORBIDDEN)['errors'][0]['code']);
    }

    public function testReleaseDeletesOnlyTheLinkAndUnknownIdIs404(): void
    {
        $repositoryId = $this->insertRepository('Keep me', []);
        $id = $this->insertSystemBackup('etc', '/etc', $repositoryId, false);
        $browser = $this->browserWithPermissions(['muwa_agent.system_backup']);

        $browser->jsonRequest('DELETE', self::BASE . '/' . $id);
        self::assertSame(Response::HTTP_NO_CONTENT, $browser->getResponse()->getStatusCode(), (string) $browser->getResponse()->getContent());
        self::assertSame(0, $this->systemBackupCount());
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `muwa_backup_repository` WHERE `id` = UNHEX(:id)', ['id' => $repositoryId]));

        $browser->jsonRequest('DELETE', self::BASE . '/' . Uuid::randomHex());
        self::assertSame('MUWA_AGENT_SYSTEM_BACKUP_NOT_FOUND', $this->json($browser, Response::HTTP_NOT_FOUND)['errors'][0]['code']);
    }

    public function testReapplyOfLinkedSetIsRejected(): void
    {
        $id = $this->insertSystemBackup('etc', '/etc', $this->insertRepository('Linked', []), false);
        $browser = $this->browserWithPermissions(['muwa_agent.system_backup', 'muwa_backup_repository:update']);

        $browser->jsonRequest('POST', self::BASE . '/' . $id . '/reapply');
        self::assertSame('MUWA_AGENT_SYSTEM_BACKUP_NOT_PROVISIONED', $this->json($browser, Response::HTTP_BAD_REQUEST)['errors'][0]['code']);
    }

    public function testProbeReturnsResultShape(): void
    {
        $browser = $this->browserWithPermissions(['muwa_agent.system_backup']);
        $browser->jsonRequest('POST', self::BASE . '/probe');

        $body = $this->json($browser, Response::HTTP_OK);
        self::assertSame(['readable', 'exitCode', 'message'], array_keys($body));
    }

    public function testHostDirectoriesRequiresSystemBackupPrivilege(): void
    {
        $browser = $this->browserWithPermissions(['muwa_agent.viewer']);
        $browser->jsonRequest('POST', self::BASE . '/host-directories', ['path' => '/']);

        self::assertContains($browser->getResponse()->getStatusCode(), [Response::HTTP_UNAUTHORIZED, Response::HTTP_FORBIDDEN]);
    }

    public function testHostDirectoriesRejectsInvalidInput(): void
    {
        $browser = $this->browserWithPermissions(['muwa_agent.system_backup']);
        $browser->jsonRequest('POST', self::BASE . '/host-directories', ['path' => ['/etc']]);

        self::assertSame('MUWA_AGENT_SYSTEM_BACKUP_INVALID_INPUT', $this->json($browser, Response::HTTP_BAD_REQUEST)['errors'][0]['code']);
    }

    public function testHostDirectoriesAnswersListingOrHostNotMounted(): void
    {
        $browser = $this->browserWithPermissions(['muwa_agent.system_backup']);
        $browser->jsonRequest('POST', self::BASE . '/host-directories', ['path' => '/etc']);

        if (!is_dir('/host')) {
            self::assertSame('MUWA_AGENT_SYSTEM_BACKUP_HOST_NOT_MOUNTED', $this->json($browser, Response::HTTP_BAD_REQUEST)['errors'][0]['code']);

            return;
        }
        self::assertSame(['path', 'parent', 'directories', 'truncated'], array_keys($this->json($browser, Response::HTTP_OK)));
    }

    public function testEveryRouteAnswers503WhenFacilityIsUnavailable(): void
    {
        $plugins = $this->createStub(EntityRepository::class);
        $plugins->method('search')->willReturn(new EntitySearchResult('plugin', 0, new \Shopware\Core\Framework\Plugin\PluginCollection(), null, new \Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria(), Context::createDefaultContext()));
        $container = $this->createMock(ContainerInterface::class);
        $container->expects(self::never())->method('get');
        $controller = new SystemBackupController(new NullLogger(), new FacilityDependencyGuard($plugins), new SystemBackupStatus(new HostEnvironment()), $container);
        $context = Context::createDefaultContext();

        $responses = [
            $controller->state($context),
            $controller->probe($context),
            $controller->hostDirectories(new \Symfony\Component\HttpFoundation\Request()),
            $controller->release(Uuid::randomHex(), $context),
        ];
        foreach ($responses as $response) {
            self::assertSame(Response::HTTP_SERVICE_UNAVAILABLE, $response->getStatusCode());
            self::assertSame('facility_unavailable', json_decode((string) $response->getContent(), true)['errors'][0]['code']);
        }
    }

    /** @return array<string, mixed> */
    private function setupPayload(): array
    {
        return [
            'mode' => 'new', 'setKey' => 'etc', 'hostPath' => '/etc',
            'repositoryPath' => '/var/backups/muckisafe/host-etc', 'restorePath' => '/var/restores/muckisafe/host-etc',
            'password' => self::PASSWORD, 'passwordRepeat' => self::PASSWORD,
        ];
    }

    /** @param list<array<string, mixed>> $paths */
    private function insertRepository(string $name, array $paths): string
    {
        $id = Uuid::randomHex();
        $this->connection->insert('muwa_backup_repository', [
            'id' => Uuid::fromHexToBytes($id),
            'name' => $name . ' ' . $id,
            'type' => 'local',
            'repository_path' => '/tmp/sysbackup-ctrl-' . $id,
            'repository_password' => 'unused',
            'backup_paths' => json_encode($paths, JSON_THROW_ON_ERROR),
            'pre_backup_command_type' => 'none',
            'pre_backup_command_arguments' => '',
            'post_backup_command_type' => 'none',
            'post_backup_command_arguments' => '',
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);
        $this->repositoryIds[] = $id;

        return $id;
    }

    private function insertSchedule(string $repositoryId): void
    {
        $this->connection->insert('muwa_backup_schedule', [
            'id' => Uuid::randomBytes(),
            'backup_repository_id' => Uuid::fromHexToBytes($repositoryId),
            'enabled' => 0,
            'cron_expression' => '30 2 * * *',
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);
    }

    private function insertSystemBackup(string $setKey, string $hostPath, string $repositoryId, bool $provisioned): string
    {
        $id = Uuid::randomHex();
        $this->connection->insert('muwa_agent_system_backup', [
            'id' => Uuid::fromHexToBytes($id),
            'set_key' => $setKey,
            'host_path' => $hostPath,
            'backup_repository_id' => Uuid::fromHexToBytes($repositoryId),
            'provisioned' => (int) $provisioned,
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);

        return $id;
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $options
     */
    private function insertSetup(string $shortName, string $readMode, array $values, array $options): string
    {
        $id = Uuid::randomHex();
        $this->connection->executeStatement(
            'INSERT INTO `muwa_agent_setup` (`id`, `name`, `short_name`, `blueprint`, `values`, `options`, `action_ids`, `hook_ids`, `read_mode`, `created_at`) '
            . 'VALUES (UNHEX(:id), :name, :shortName, \'{}\', :values, :options, \'{}\', \'{}\', :readMode, NOW(3))',
            [
                'id' => $id,
                'name' => 'Setup ' . $shortName,
                'shortName' => $shortName,
                'values' => json_encode($values, JSON_THROW_ON_ERROR),
                'options' => json_encode($options, JSON_THROW_ON_ERROR),
                'readMode' => $readMode,
            ]
        );

        return $id;
    }

    private function systemBackupCount(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `muwa_agent_system_backup`');
    }

    /** @return array<string, mixed> */
    private function json(TestBrowser $browser, int $status): array
    {
        $content = (string) $browser->getResponse()->getContent();
        self::assertSame($status, $browser->getResponse()->getStatusCode(), $content);
        $payload = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        return $payload;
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
