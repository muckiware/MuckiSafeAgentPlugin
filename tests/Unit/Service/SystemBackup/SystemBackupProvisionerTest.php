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
namespace MuckiSafeAgentPlugin\tests\Unit\Service\SystemBackup;

use Doctrine\DBAL\Connection;
use MuckiFacilityPlugin\Core\PasswordSource;
use MuckiFacilityPlugin\Entity\BackupRepositorySettings;
use MuckiFacilityPlugin\Exception\RepositoryTakeoverException;
use MuckiFacilityPlugin\Schedule\ScheduleCalculator;
use MuckiFacilityPlugin\Schedule\ScheduleConfiguration;
use MuckiFacilityPlugin\Services\Content\BackupRepository;
use MuckiFacilityPlugin\Services\RepositoryTakeover;
use MuckiRestic\Entity\Result\ResultEntity;
use MuckiSafeAgentPlugin\Core\Content\SystemBackup\SystemBackupCollection;
use MuckiSafeAgentPlugin\Core\Content\SystemBackup\SystemBackupDefinition;
use MuckiSafeAgentPlugin\Core\Content\SystemBackup\SystemBackupEntity;
use MuckiSafeAgentPlugin\Exception\SystemBackupException;
use MuckiSafeAgentPlugin\Service\SystemBackup\HostEnvironment;
use MuckiSafeAgentPlugin\Service\SystemBackup\SystemBackupDefaults;
use MuckiSafeAgentPlugin\Service\SystemBackup\SystemBackupProvisioner;
use MuckiSafeAgentPlugin\Service\SystemBackup\SystemBackupSetupRequest;
use MuckiSafeAgentPlugin\Service\SystemBackup\SystemBackupWriteContext;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\FieldVisibility;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\DataAbstractionLayer\Search\IdSearchResult;
use Shopware\Core\Framework\Uuid\Uuid;

final class SystemBackupProvisionerTest extends TestCase
{
    private const PASSWORD = 'S3cr3t-Pa55word-xyz';

    /** @var list<string> */
    private array $calls = [];

    /** @var list<array{payload: list<array<string, mixed>>, scope: string, marked: bool}> */
    private array $repositoryUpdates = [];

    /** @var list<array{payload: list<array<string, mixed>>, scope: string}> */
    private array $systemBackupCreates = [];

    /** @var list<array<string, mixed>> */
    private array $scheduleWrites = [];

    /** @var list<array<string, mixed>> */
    private array $systemBackupDeletes = [];

    private ?BackupRepositorySettings $createdSettings = null;

    /** @var list<string> */
    private array $existingHostPaths = [];

    private ?SystemBackupEntity $storedSystemBackup = null;

    /** @var list<array<string, mixed>> */
    private array $systemBackupUpdates = [];

    private bool $facilityRepositoryExists = true;
    private bool $facilityRepositoryRemote = false;

    private ?\Throwable $takeoverFailure = null;

    private ?\Throwable $repositoryUpdateFailure = null;

    /** @var array<string, mixed>|null */
    private ?array $takeoverArguments = null;

    public function testNewCreatesRepositoryAppliesDefaultsAndLinks(): void
    {
        $id = $this->provisioner()->setup($this->request('new', 'etc', '/etc'), true);

        self::assertSame(
            ['prepareStoredPassword', 'initRepository', 'createBackupRepository', 'repositoryUpdate', 'configure', 'systemBackupCreate'],
            $this->calls
        );

        $settings = $this->createdSettings;
        self::assertInstanceOf(BackupRepositorySettings::class, $settings);
        $repositoryId = $settings->getBackupRepositoryId();
        self::assertTrue(Uuid::isValid($repositoryId));
        self::assertSame('/var/backups/muckisafe/host-etc', $settings->getRepositoryPath());
        self::assertSame('/var/restores/muckisafe/host-etc', $settings->getRestorePath());
        self::assertSame([], $settings->getBackupPaths(), 'host source must only be written with the marked context');

        self::assertCount(1, $this->repositoryUpdates);
        $payload = $this->repositoryUpdates[0]['payload'][0];
        self::assertTrue($this->repositoryUpdates[0]['marked']);
        self::assertSame(Context::SYSTEM_SCOPE, $this->repositoryUpdates[0]['scope']);
        self::assertSame($repositoryId, $payload['id']);
        self::assertSame('Host /etc', $payload['name']);
        self::assertCount(1, $payload['backupPaths']);
        self::assertTrue(Uuid::isValid($payload['backupPaths'][0]['id']));
        unset($payload['backupPaths'][0]['id']);
        self::assertSame([['isDefault' => false, 'backupPath' => '/host/etc', 'compress' => true, 'position' => 0]], $payload['backupPaths']);
        self::assertSame([], $payload['excludePatterns']);
        self::assertSame(7, $payload['forgetDaily']);
        self::assertSame(4, $payload['forgetWeekly']);
        self::assertSame(6, $payload['forgetMonthly']);
        self::assertSame(0, $payload['forgetYearly']);
        self::assertSame('test-host', $payload['hostname']);
        self::assertSame('noneDatabase', $payload['type']);
        self::assertTrue($payload['active']);

        self::assertCount(1, $this->scheduleWrites);
        self::assertSame(Uuid::fromHexToBytes($repositoryId), $this->scheduleWrites[0]['repositoryId']);
        self::assertSame(1, $this->scheduleWrites[0]['enabled']);
        self::assertSame('30 2 * * *', $this->scheduleWrites[0]['cronExpression']);
        self::assertSame('UTC', $this->scheduleWrites[0]['timezone']);

        self::assertCount(1, $this->systemBackupCreates);
        $row = $this->systemBackupCreates[0]['payload'][0];
        self::assertSame(Context::SYSTEM_SCOPE, $this->systemBackupCreates[0]['scope']);
        self::assertSame($id, $row['id']);
        self::assertSame('etc', $row['setKey']);
        self::assertSame('/etc', $row['hostPath']);
        self::assertSame($repositoryId, $row['backupRepositoryId']);
        self::assertTrue($row['provisioned']);
    }

    public function testNewWithSwitchOffCreatesInactiveRepositoryAndDisabledSchedule(): void
    {
        $this->provisioner()->setup($this->request('new', 'var', '/var'), false);

        $payload = $this->repositoryUpdates[0]['payload'][0];
        self::assertFalse($payload['active']);
        self::assertContains('/host/var/lib/docker', $payload['excludePatterns']);
        self::assertSame(0, $this->scheduleWrites[0]['enabled']);
        self::assertSame('0 3 * * *', $this->scheduleWrites[0]['cronExpression']);
    }

    public function testSetupWhileSwitchOffRemembersActivation(): void
    {
        $this->provisioner()->setup($this->request('new', 'etc', '/etc'), false);

        $row = $this->systemBackupCreates[0]['payload'][0];
        self::assertTrue($row['savedActive']);
        self::assertTrue($row['savedScheduleEnabled']);
        self::assertFalse($this->repositoryUpdates[0]['payload'][0]['active']);
        self::assertSame(0, $this->scheduleWrites[0]['enabled']);
    }

    public function testSetupWhileSwitchOnStoresNoMemory(): void
    {
        $this->provisioner()->setup($this->request('new', 'etc', '/etc'), true);

        self::assertArrayNotHasKey('savedActive', $this->systemBackupCreates[0]['payload'][0]);
    }

    public function testLinkWhileSwitchOffStoresNoMemory(): void
    {
        $request = new SystemBackupSetupRequest('link', 'etc', '/etc', null, null, null, null, Uuid::randomHex());

        $this->provisioner()->setup($request, false);

        self::assertArrayNotHasKey('savedActive', $this->systemBackupCreates[0]['payload'][0]);
    }

    public function testTakeoverAppliesDefaults(): void
    {
        $this->provisioner()->setup($this->request('takeover', 'custom', '/opt/foo/', null), true);

        self::assertSame(['takeover', 'repositoryUpdate', 'configure', 'systemBackupCreate'], $this->calls);
        self::assertNotNull($this->takeoverArguments);
        self::assertTrue(Uuid::isValid($this->takeoverArguments['id']));
        self::assertSame('/var/backups/muckisafe/host-etc', $this->takeoverArguments['path']);
        self::assertSame(self::PASSWORD, $this->takeoverArguments['password']);
        self::assertSame('/var/restores/muckisafe/host-etc', $this->takeoverArguments['restorePath']);

        $payload = $this->repositoryUpdates[0]['payload'][0];
        self::assertSame($this->takeoverArguments['id'], $payload['id']);
        self::assertSame('Host /opt/foo', $payload['name']);
        self::assertSame('/host/opt/foo', $payload['backupPaths'][0]['backupPath']);
        self::assertSame('30 3 * * *', $this->scheduleWrites[0]['cronExpression']);

        $row = $this->systemBackupCreates[0]['payload'][0];
        self::assertSame('/opt/foo', $row['hostPath']);
        self::assertSame('custom', $row['setKey']);
        self::assertTrue($row['provisioned']);
    }

    public function testLinkWritesNoDefaults(): void
    {
        $linkId = Uuid::randomHex();
        $request = new SystemBackupSetupRequest('link', 'etc', '/etc', null, null, null, null, $linkId);

        $this->provisioner()->setup($request, true);

        self::assertSame(['exists', 'systemBackupCreate'], $this->calls);
        self::assertSame([], $this->repositoryUpdates);
        self::assertSame([], $this->scheduleWrites);
        $row = $this->systemBackupCreates[0]['payload'][0];
        self::assertSame($linkId, $row['backupRepositoryId']);
        self::assertFalse($row['provisioned']);
    }

    public function testLinkRejectsRemoteRepository(): void
    {
        $this->facilityRepositoryRemote = true;
        $request = new SystemBackupSetupRequest('link', 'etc', '/etc', null, null, null, null, Uuid::randomHex());

        $this->assertErrorCode(SystemBackupException::LINK_REMOTE_REPOSITORY, fn () => $this->provisioner()->setup($request, true));
        self::assertSame([], $this->systemBackupCreates);
    }

    public function testLinkRejectsUnknownRepository(): void
    {
        $this->facilityRepositoryExists = false;
        $request = new SystemBackupSetupRequest('link', 'etc', '/etc', null, null, null, null, Uuid::randomHex());

        $this->assertErrorCode(SystemBackupException::LINK_NOT_FOUND, fn () => $this->provisioner()->setup($request, true));
        self::assertSame([], $this->systemBackupCreates);
    }

    public function testTakeoverFailureStoresNothing(): void
    {
        $this->takeoverFailure = new RepositoryTakeoverException(RepositoryTakeoverException::ACCESS_FAILED, 'Access to the repository failed');

        $this->assertErrorCode(
            'MUWA_TAKEOVER_ACCESS_FAILED',
            fn () => $this->provisioner()->setup($this->request('takeover', 'etc', '/etc', null), true)
        );
        self::assertSame([], $this->systemBackupCreates);
        self::assertSame([], $this->repositoryUpdates);
        self::assertSame([], $this->scheduleWrites);
    }

    public function testFailureAfterFacilityCreateStillStoresRow(): void
    {
        $this->repositoryUpdateFailure = new \RuntimeException('write failed');

        $this->assertErrorCode(
            SystemBackupException::INCOMPLETE,
            fn () => $this->provisioner()->setup($this->request('new', 'etc', '/etc'), true)
        );
        self::assertCount(1, $this->systemBackupCreates);
        self::assertTrue($this->systemBackupCreates[0]['payload'][0]['provisioned']);
    }

    public function testRejectsRepositoryPathUnderHost(): void
    {
        $request = new SystemBackupSetupRequest('new', 'etc', '/etc', '/host/var/backups/x', self::PASSWORD, self::PASSWORD, '/var/restores/x', null);

        $this->assertErrorCode(SystemBackupException::REPOSITORY_UNDER_HOST, fn () => $this->provisioner()->setup($request, true));
        self::assertSame([], $this->calls);
    }

    public function testRejectsRestorePathUnderHost(): void
    {
        $request = new SystemBackupSetupRequest('takeover', 'etc', '/etc', '/var/backups/x', self::PASSWORD, null, '/host/../host/tmp', null);

        $this->assertErrorCode(SystemBackupException::REPOSITORY_UNDER_HOST, fn () => $this->provisioner()->setup($request, true));
        self::assertSame([], $this->calls);
    }

    public function testRejectsDuplicateHostPath(): void
    {
        $this->existingHostPaths = ['/opt/foo'];

        $this->assertErrorCode(
            SystemBackupException::DUPLICATE_HOST_PATH,
            fn () => $this->provisioner()->setup($this->request('new', 'custom', '/opt//foo'), true)
        );
        self::assertSame([], $this->calls);
    }

    public function testRejectsPasswordMismatch(): void
    {
        $request = new SystemBackupSetupRequest('new', 'etc', '/etc', '/var/backups/x', self::PASSWORD, 'other', '/var/restores/x', null);

        $this->assertErrorCode(SystemBackupException::PASSWORD_MISMATCH, fn () => $this->provisioner()->setup($request, true));
        self::assertSame([], $this->calls);
    }

    /**
     * @return iterable<string, array{SystemBackupSetupRequest}>
     */
    public static function invalidRequests(): iterable
    {
        $pw = self::PASSWORD;
        yield 'unknown mode' => [new SystemBackupSetupRequest('copy', 'etc', '/etc', '/var/b', $pw, $pw, '/var/r', null)];
        yield 'unknown set' => [new SystemBackupSetupRequest('new', 'home', '/home', '/var/b', $pw, $pw, '/var/r', null)];
        yield 'etc with other path' => [new SystemBackupSetupRequest('new', 'etc', '/var', '/var/b', $pw, $pw, '/var/r', null)];
        yield 'var with other path' => [new SystemBackupSetupRequest('new', 'var', '/var/log', '/var/b', $pw, $pw, '/var/r', null)];
        yield 'custom etc' => [new SystemBackupSetupRequest('new', 'custom', '/etc/', '/var/b', $pw, $pw, '/var/r', null)];
        yield 'custom var' => [new SystemBackupSetupRequest('new', 'custom', '/var', '/var/b', $pw, $pw, '/var/r', null)];
        yield 'custom host' => [new SystemBackupSetupRequest('new', 'custom', '/host', '/var/b', $pw, $pw, '/var/r', null)];
        yield 'custom below host' => [new SystemBackupSetupRequest('new', 'custom', '/host/opt', '/var/b', $pw, $pw, '/var/r', null)];
        yield 'relative host path' => [new SystemBackupSetupRequest('new', 'custom', 'opt/foo', '/var/b', $pw, $pw, '/var/r', null)];
        yield 'root host path' => [new SystemBackupSetupRequest('new', 'custom', '/', '/var/b', $pw, $pw, '/var/r', null)];
        yield 'custom proc' => [new SystemBackupSetupRequest('new', 'custom', '/proc', '/var/b', $pw, $pw, '/var/r', null)];
        yield 'custom below sys' => [new SystemBackupSetupRequest('new', 'custom', '/sys/kernel', '/var/b', $pw, $pw, '/var/r', null)];
        yield 'custom dev' => [new SystemBackupSetupRequest('new', 'custom', '/dev/', '/var/b', $pw, $pw, '/var/r', null)];
        yield 'custom below run' => [new SystemBackupSetupRequest('new', 'custom', '/run/docker.sock', '/var/b', $pw, $pw, '/var/r', null)];
        yield 'custom run via dot dot' => [new SystemBackupSetupRequest('new', 'custom', '/opt/../run', '/var/b', $pw, $pw, '/var/r', null)];
        yield 'missing repository path' => [new SystemBackupSetupRequest('new', 'etc', '/etc', null, $pw, $pw, '/var/r', null)];
        yield 'missing restore path' => [new SystemBackupSetupRequest('new', 'etc', '/etc', '/var/b', $pw, $pw, ' ', null)];
        yield 'missing password' => [new SystemBackupSetupRequest('takeover', 'etc', '/etc', '/var/b', '', null, '/var/r', null)];
        yield 'same repository and restore path' => [new SystemBackupSetupRequest('new', 'etc', '/etc', '/var/b', $pw, $pw, '/var/b/', null)];
        yield 'link without id' => [new SystemBackupSetupRequest('link', 'etc', '/etc', null, null, null, null, null)];
        yield 'link with invalid id' => [new SystemBackupSetupRequest('link', 'etc', '/etc', null, null, null, null, 'nope')];
    }

    #[DataProvider('invalidRequests')]
    public function testRejectsInvalidInput(SystemBackupSetupRequest $request): void
    {
        $this->assertErrorCode(SystemBackupException::INVALID_INPUT, fn () => $this->provisioner()->setup($request, true));
        self::assertSame([], $this->calls);
    }

    public function testPasswordNeverInExceptionMessage(): void
    {
        $requests = [
            new SystemBackupSetupRequest('new', 'etc', '/etc', '/var/b', self::PASSWORD, self::PASSWORD . 'x', '/var/r', null),
            new SystemBackupSetupRequest('new', 'etc', '/etc', '/host/b', self::PASSWORD, self::PASSWORD, '/var/r', null),
        ];
        foreach ($requests as $request) {
            try {
                $this->provisioner()->setup($request, true);
                self::fail('Exception expected');
            } catch (SystemBackupException $e) {
                self::assertStringNotContainsString(self::PASSWORD, $e->getMessage());
            }
        }

        $failing = $this->createMock(BackupRepository::class);
        $failing->method('prepareStoredPassword')->willReturn('stored');
        $failing->method('initRepository')->willThrowException(new \RuntimeException('restic failed for ' . self::PASSWORD));
        try {
            $this->provisioner($failing)->setup($this->request('new', 'etc', '/etc'), true);
            self::fail('Exception expected');
        } catch (SystemBackupException $e) {
            self::assertSame(SystemBackupException::REPOSITORY_CREATE_FAILED, $e->getErrorCode());
            self::assertStringNotContainsString(self::PASSWORD, $e->getMessage());
            self::assertSame('restic failed for ***', $e->getMessage());
        }
        self::assertSame([], $this->systemBackupCreates);

        $trace = (new \ReflectionMethod(SystemBackupSetupRequest::class, '__construct'))->getParameters();
        foreach ($trace as $parameter) {
            if (\in_array($parameter->getName(), ['password', 'passwordRepeat'], true)) {
                self::assertNotSame([], $parameter->getAttributes(\SensitiveParameter::class), $parameter->getName());
            }
        }
    }

    public function testReapplyDefaultsOnlyForProvisioned(): void
    {
        $repositoryId = Uuid::randomHex();
        $this->storedSystemBackup = $this->systemBackup('var', '/var', $repositoryId, false);

        $this->assertErrorCode(
            SystemBackupException::NOT_PROVISIONED,
            fn () => $this->provisioner()->reapplyDefaults($this->storedSystemBackup->getId(), true)
        );
        self::assertSame([], $this->repositoryUpdates);
        self::assertSame([], $this->scheduleWrites);

        $this->storedSystemBackup = $this->systemBackup('var', '/var', $repositoryId, true);
        $this->provisioner()->reapplyDefaults($this->storedSystemBackup->getId(), false);

        $payload = $this->repositoryUpdates[0]['payload'][0];
        self::assertSame($repositoryId, $payload['id']);
        self::assertSame('Host /var', $payload['name']);
        self::assertFalse($payload['active']);
        self::assertTrue($this->repositoryUpdates[0]['marked']);
        self::assertSame(0, $this->scheduleWrites[0]['enabled']);
        self::assertSame('0 3 * * *', $this->scheduleWrites[0]['cronExpression']);
    }

    public function testReapplyDefaultsRejectsMissingRepository(): void
    {
        $this->storedSystemBackup = $this->systemBackup('etc', '/etc', null, true);

        $this->assertErrorCode(
            SystemBackupException::REPOSITORY_MISSING,
            fn () => $this->provisioner()->reapplyDefaults($this->storedSystemBackup->getId(), true)
        );
        self::assertSame([], $this->repositoryUpdates);
    }

    public function testReapplyDefaultsRejectsUnknownId(): void
    {
        $this->assertErrorCode(
            SystemBackupException::NOT_FOUND,
            fn () => $this->provisioner()->reapplyDefaults(Uuid::randomHex(), true)
        );
    }

    public function testReleaseKeepsFacilityRepository(): void
    {
        $this->storedSystemBackup = $this->systemBackup('etc', '/etc', Uuid::randomHex(), true);

        $this->provisioner()->release($this->storedSystemBackup->getId());

        self::assertSame([['id' => $this->storedSystemBackup->getId()]], $this->systemBackupDeletes);
        self::assertSame([], $this->repositoryUpdates);
        self::assertSame([], $this->scheduleWrites);
        self::assertNotContains('removeBackupRepository', $this->calls);
    }

    private function request(string $mode, string $setKey, string $hostPath, ?string $repeat = self::PASSWORD): SystemBackupSetupRequest
    {
        return new SystemBackupSetupRequest(
            $mode,
            $setKey,
            $hostPath,
            '/var/backups/muckisafe/host-etc',
            self::PASSWORD,
            $repeat,
            '/var/restores/muckisafe/host-etc',
            null
        );
    }

    private function assertErrorCode(string $code, callable $callback): void
    {
        try {
            $callback();
        } catch (SystemBackupException $e) {
            self::assertSame($code, $e->getErrorCode(), $e->getMessage());
            self::assertStringNotContainsString(self::PASSWORD, $e->getMessage());

            return;
        }
        self::fail('SystemBackupException ' . $code . ' expected');
    }

    private function systemBackup(string $setKey, string $hostPath, ?string $repositoryId, bool $provisioned): SystemBackupEntity
    {
        $entity = new SystemBackupEntity();
        $entity->setId(Uuid::randomHex());
        $entity->setUniqueIdentifier($entity->getId());
        $entity->internalSetEntityData(SystemBackupDefinition::ENTITY_NAME, new FieldVisibility([]));
        $entity->setSetKey($setKey);
        $entity->setHostPath($hostPath);
        $entity->setBackupRepositoryId($repositoryId);
        $entity->setProvisioned($provisioned);

        return $entity;
    }

    private function provisioner(?BackupRepository $facility = null): SystemBackupProvisioner
    {
        $environment = $this->createMock(HostEnvironment::class);
        $environment->method('hostname')->willReturn('test-host');
        $environment->method('mountSourceUnder')->willReturn(null);

        return new SystemBackupProvisioner(
            $facility ?? $this->facility(),
            $this->takeover(),
            $this->scheduleConfiguration(),
            $this->backupRepositoryRepository(),
            $this->systemBackupRepository(),
            new SystemBackupDefaults($environment),
        );
    }

    private function facility(): BackupRepository
    {
        $facility = $this->createMock(BackupRepository::class);
        $facility->method('prepareStoredPassword')->willReturnCallback(function (string $value, PasswordSource $source): string {
            self::assertSame(PasswordSource::ENCRYPTED, $source);
            $this->calls[] = 'prepareStoredPassword';

            return 'stored:' . strlen($value);
        });
        $facility->method('initRepository')->willReturnCallback(function (BackupRepositorySettings $settings): ResultEntity {
            self::assertSame(self::PASSWORD, $settings->getRepositoryPassword());
            $this->calls[] = 'initRepository';

            return $this->createMock(ResultEntity::class);
        });
        $facility->method('createBackupRepository')->willReturnCallback(
            function (BackupRepositorySettings $settings, string $stored, PasswordSource $source): void {
                self::assertSame('stored:' . strlen(self::PASSWORD), $stored);
                self::assertSame(PasswordSource::ENCRYPTED, $source);
                $this->calls[] = 'createBackupRepository';
                $this->createdSettings = $settings;
            }
        );
        $facility->method('exists')->willReturnCallback(function (): bool {
            $this->calls[] = 'exists';

            return $this->facilityRepositoryExists;
        });
        $facility->method('isRemoteRepository')->willReturnCallback(fn (): bool => $this->facilityRepositoryRemote);
        $facility->method('removeBackupRepository')->willReturnCallback(function (): void {
            $this->calls[] = 'removeBackupRepository';
        });

        return $facility;
    }

    private function takeover(): RepositoryTakeover
    {
        $takeover = $this->createMock(RepositoryTakeover::class);
        $takeover->method('takeover')->willReturnCallback(
            function (string $id, string $path, string $password, string $restorePath): int {
                $this->calls[] = 'takeover';
                if ($this->takeoverFailure !== null) {
                    throw $this->takeoverFailure;
                }
                $this->takeoverArguments = ['id' => $id, 'path' => $path, 'password' => $password, 'restorePath' => $restorePath];

                return 3;
            }
        );

        return $takeover;
    }

    private function scheduleConfiguration(): ScheduleConfiguration
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturn(1);
        $connection->method('executeStatement')->willReturnCallback(function (string $sql, array $params): int {
            $this->calls[] = 'configure';
            $this->scheduleWrites[] = $params;

            return 1;
        });

        return new ScheduleConfiguration($connection, new ScheduleCalculator());
    }

    private function backupRepositoryRepository(): EntityRepository
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('update')->willReturnCallback(function (array $payload, Context $context) {
            $this->calls[] = 'repositoryUpdate';
            if ($this->repositoryUpdateFailure !== null) {
                throw $this->repositoryUpdateFailure;
            }
            $this->repositoryUpdates[] = ['payload' => $payload, 'scope' => $context->getScope(), 'marked' => SystemBackupWriteContext::isMarked($context)];

            return $this->createMock(\Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent::class);
        });

        return $repository;
    }

    private function systemBackupRepository(): EntityRepository
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('searchIds')->willReturnCallback(function (Criteria $criteria, Context $context): IdSearchResult {
            $filters = $criteria->getFilters();
            $hostPath = $filters !== [] && method_exists($filters[0], 'getValue') ? $filters[0]->getValue() : null;
            $data = \in_array($hostPath, $this->existingHostPaths, true)
                ? [['primaryKey' => Uuid::randomHex(), 'data' => []]]
                : [];

            return new IdSearchResult(\count($data), $data, $criteria, $context);
        });
        $repository->method('search')->willReturnCallback(function (Criteria $criteria, Context $context): EntitySearchResult {
            $entities = [];
            if ($this->storedSystemBackup !== null && \in_array($this->storedSystemBackup->getId(), $criteria->getIds(), true)) {
                $entities[] = $this->storedSystemBackup;
            }
            $collection = new SystemBackupCollection($entities);

            return new EntitySearchResult(SystemBackupDefinition::ENTITY_NAME, $collection->count(), $collection, null, $criteria, $context);
        });
        $repository->method('create')->willReturnCallback(function (array $payload, Context $context) {
            $this->calls[] = 'systemBackupCreate';
            $this->systemBackupCreates[] = ['payload' => $payload, 'scope' => $context->getScope()];

            return $this->createMock(\Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent::class);
        });
        $repository->method('update')->willReturnCallback(function (array $payload, Context $context) {
            $this->systemBackupUpdates = array_merge($this->systemBackupUpdates, $payload);

            return $this->createMock(\Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent::class);
        });
        $repository->method('delete')->willReturnCallback(function (array $ids, Context $context) {
            self::assertSame(Context::SYSTEM_SCOPE, $context->getScope());
            $this->calls[] = 'systemBackupDelete';
            $this->systemBackupDeletes = array_merge($this->systemBackupDeletes, $ids);

            return $this->createMock(\Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent::class);
        });

        return $repository;
    }
}
