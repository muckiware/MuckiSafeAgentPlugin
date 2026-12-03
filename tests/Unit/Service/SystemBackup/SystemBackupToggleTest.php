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

use MuckiFacilityPlugin\Core\Content\BackupRepository\BackupRepositoryCollection;
use MuckiFacilityPlugin\Core\Content\BackupRepository\BackupRepositoryEntity;
use MuckiFacilityPlugin\Core\Content\BackupSchedule\BackupScheduleCollection;
use MuckiFacilityPlugin\Core\Content\BackupSchedule\BackupScheduleEntity;
use Doctrine\DBAL\Connection;
use MuckiFacilityPlugin\Schedule\ScheduleCalculator;
use MuckiFacilityPlugin\Schedule\ScheduleConfiguration;
use MuckiSafeAgentPlugin\Core\Content\SystemBackup\SystemBackupCollection;
use MuckiSafeAgentPlugin\Core\Content\SystemBackup\SystemBackupEntity;
use MuckiSafeAgentPlugin\Exception\SystemBackupException;
use MuckiSafeAgentPlugin\Service\SystemBackup\HostEnvironment;
use MuckiSafeAgentPlugin\Service\SystemBackup\SystemBackupToggle;
use MuckiSafeAgentPlugin\Service\SystemBackup\SystemBackupWriteContext;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityCollection;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityWrittenContainerEvent;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\EntitySearchResult;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;

final class SystemBackupToggleTest extends TestCase
{
    private const KEY = 'MuckiSafeAgentPlugin.config.systemBackupEnabled';

    private bool $hostMounted = true;

    /** @var array<string, mixed> */
    private array $config = [];

    /** @var list<SystemBackupEntity> */
    private array $systemBackups = [];

    /** @var array<string, BackupRepositoryEntity> */
    private array $repositories = [];

    /** @var array<string, BackupScheduleEntity> */
    private array $schedules = [];

    /** @var list<array{payload: list<array<string, mixed>>, scope: string, marked: bool}> */
    private array $repositoryUpdates = [];

    /** @var list<array<string, mixed>> */
    private array $systemBackupUpdates = [];

    /** @var list<array{string, bool, string, string}> */
    private array $configureCalls = [];

    /** @var list<string> */
    private array $events = [];

    private ?\Throwable $configureFailure = null;

    public function testDisableRemembersAndSwitchesOff(): void
    {
        $repositoryId = $this->addBackup(active: true, scheduleEnabled: true);

        $this->toggle()->disable();

        self::assertCount(1, $this->repositoryUpdates);
        self::assertSame([['id' => $repositoryId, 'active' => false]], $this->repositoryUpdates[0]['payload']);
        self::assertTrue($this->repositoryUpdates[0]['marked']);
        self::assertSame(Context::SYSTEM_SCOPE, $this->repositoryUpdates[0]['scope']);
        self::assertSame([[$repositoryId, false, '15 4 * * *', 'Europe/Berlin']], $this->configureCalls);
        self::assertSame(
            [['id' => $this->systemBackups[0]->getId(), 'savedActive' => true, 'savedScheduleEnabled' => true]],
            $this->systemBackupUpdates
        );
        self::assertFalse($this->config[self::KEY]);
        self::assertFalse($this->toggle()->isEnabled());
    }

    public function testDisableKeepsExistingMemoryWhenAlreadyOff(): void
    {
        $this->addBackup(active: false, scheduleEnabled: false, savedActive: true, savedScheduleEnabled: true);

        $this->toggle()->disable();

        self::assertSame([], $this->systemBackupUpdates);
    }

    public function testDisableWithoutScheduleRowRemembersFalseAndCreatesNone(): void
    {
        $this->addBackup(active: true, scheduleEnabled: null);

        $this->toggle()->disable();

        self::assertSame([], $this->configureCalls);
        self::assertFalse($this->systemBackupUpdates[0]['savedScheduleEnabled']);
        self::assertTrue($this->systemBackupUpdates[0]['savedActive']);
    }

    public function testEnableRestoresRememberedState(): void
    {
        $inactive = $this->addBackup(active: false, scheduleEnabled: false, savedActive: false, savedScheduleEnabled: false);
        $active = $this->addBackup(active: false, scheduleEnabled: false, savedActive: true, savedScheduleEnabled: true);

        $this->toggle()->enable();

        $updates = [];
        foreach ($this->repositoryUpdates as $update) {
            self::assertTrue($update['marked']);
            $updates[$update['payload'][0]['id']] = $update['payload'][0]['active'];
        }
        self::assertSame([$inactive => false, $active => true], $updates);
        self::assertSame(
            [[$inactive, false, '15 4 * * *', 'Europe/Berlin'], [$active, true, '15 4 * * *', 'Europe/Berlin']],
            $this->configureCalls
        );
        foreach ($this->systemBackupUpdates as $update) {
            self::assertNull($update['savedActive']);
            self::assertNull($update['savedScheduleEnabled']);
        }
        self::assertCount(2, $this->systemBackupUpdates);
        self::assertTrue($this->config[self::KEY]);
    }

    public function testEnableLeavesUntouchedSetsAlone(): void
    {
        $this->addBackup(active: false, scheduleEnabled: false);

        $this->toggle()->enable();

        self::assertSame([], $this->repositoryUpdates);
        self::assertSame([], $this->configureCalls);
        self::assertSame([], $this->systemBackupUpdates);
        self::assertTrue($this->config[self::KEY]);
    }

    public function testEnableTwiceKeepsFacilityDeactivation(): void
    {
        $this->addBackup(active: true, scheduleEnabled: true, savedActive: true, savedScheduleEnabled: true);
        $toggle = $this->toggle();
        $toggle->enable();
        $this->repositoryUpdates = [];
        $this->configureCalls = [];

        $toggle->enable();

        self::assertSame([], $this->repositoryUpdates);
        self::assertSame([], $this->configureCalls);
    }

    public function testEnableRetryAfterPartialFailureKeepsRememberedState(): void
    {
        $first = $this->addBackup(active: false, scheduleEnabled: false, savedActive: true, savedScheduleEnabled: true);
        $second = $this->addBackup(active: false, scheduleEnabled: false, savedActive: false, savedScheduleEnabled: false);
        $this->configureFailure = new \RuntimeException('schedule write failed');
        $toggle = $this->toggle();

        try {
            $toggle->enable();
            self::fail('Expected failure');
        } catch (\RuntimeException) {
        }
        self::assertSame([], $this->systemBackupUpdates, 'memory must not be cleared before all sets are restored');
        self::assertArrayNotHasKey(self::KEY, $this->config);

        $this->repositoryUpdates = [];
        $toggle->enable();

        $updates = [];
        foreach ($this->repositoryUpdates as $update) {
            $updates[$update['payload'][0]['id']] = $update['payload'][0]['active'];
        }
        self::assertSame([$first => true, $second => false], $updates);
        self::assertCount(2, $this->systemBackupUpdates);
    }

    public function testDisableTwiceKeepsFirstRememberedState(): void
    {
        $this->addBackup(active: false, scheduleEnabled: false, savedActive: false, savedScheduleEnabled: false);
        $this->addBackup(active: true, scheduleEnabled: true);
        $toggle = $this->toggle();

        $toggle->disable();
        $toggle->disable();

        self::assertCount(1, $this->systemBackupUpdates, 'only the untouched set is remembered, once');
        self::assertCount(1, $this->repositoryUpdates);
    }

    public function testDisableSetsKeyFalseBeforeTouchingSets(): void
    {
        $this->addBackup(active: true, scheduleEnabled: true);

        $this->toggle()->disable();

        self::assertSame('config:false', $this->events[0]);
        self::assertContains('repositoryUpdate', $this->events);
    }

    public function testEnableKeepsCronAndTimezone(): void
    {
        $this->addBackup(active: false, scheduleEnabled: false, savedActive: true, savedScheduleEnabled: true);

        $this->toggle()->enable();

        self::assertSame('15 4 * * *', $this->configureCalls[0][2]);
        self::assertSame('Europe/Berlin', $this->configureCalls[0][3]);
    }

    public function testEnableDoesNotCreateScheduleForRepositoryWithoutOne(): void
    {
        $this->addBackup(active: false, scheduleEnabled: null, savedActive: true, savedScheduleEnabled: false);

        $this->toggle()->enable();

        self::assertSame([], $this->configureCalls);
        self::assertTrue($this->repositoryUpdates[0]['payload'][0]['active']);
    }

    public function testEnableSkipsMissingRepository(): void
    {
        $missing = $this->addBackup(active: true, scheduleEnabled: true, savedActive: true, savedScheduleEnabled: true);
        unset($this->repositories[$missing]);
        $this->addBackup(active: false, scheduleEnabled: false, repositoryId: null, savedActive: true, savedScheduleEnabled: true);
        $kept = $this->addBackup(active: false, scheduleEnabled: false, savedActive: true, savedScheduleEnabled: true);

        $this->toggle()->enable();

        self::assertCount(1, $this->repositoryUpdates);
        self::assertSame($kept, $this->repositoryUpdates[0]['payload'][0]['id']);
        self::assertCount(1, $this->systemBackupUpdates, 'sets without a repository keep their saved fields');
        self::assertTrue($this->config[self::KEY]);
    }

    public function testDisableSkipsMissingRepository(): void
    {
        $this->addBackup(active: true, scheduleEnabled: true, repositoryId: null);

        $this->toggle()->disable();

        self::assertSame([], $this->repositoryUpdates);
        self::assertSame([], $this->systemBackupUpdates);
        self::assertFalse($this->config[self::KEY]);
    }

    public function testEnableRejectedWithoutHostMount(): void
    {
        $this->hostMounted = false;
        $this->addBackup(active: false, scheduleEnabled: false, savedActive: true, savedScheduleEnabled: true);

        try {
            $this->toggle()->enable();
            self::fail('Expected SystemBackupException');
        } catch (SystemBackupException $e) {
            self::assertSame('MUWA_AGENT_SYSTEM_BACKUP_HOST_NOT_MOUNTED', $e->getErrorCode());
        }
        self::assertSame([], $this->repositoryUpdates);
        self::assertSame([], $this->configureCalls);
        self::assertArrayNotHasKey(self::KEY, $this->config);
    }

    private function addBackup(
        bool $active,
        ?bool $scheduleEnabled,
        ?string $repositoryId = '',
        ?bool $savedActive = null,
        ?bool $savedScheduleEnabled = null,
    ): ?string {
        $repositoryId = $repositoryId === '' ? Uuid::randomHex() : $repositoryId;

        $backup = new SystemBackupEntity();
        $backup->setId(Uuid::randomHex());
        $backup->setUniqueIdentifier($backup->getId());
        $backup->setBackupRepositoryId($repositoryId);
        $backup->setSavedActive($savedActive);
        $backup->setSavedScheduleEnabled($savedScheduleEnabled);
        $this->systemBackups[] = $backup;

        if ($repositoryId === null) {
            return null;
        }
        $repository = new BackupRepositoryEntity();
        $repository->setId($repositoryId);
        $repository->setUniqueIdentifier($repositoryId);
        $repository->setActive($active);
        $this->repositories[$repositoryId] = $repository;

        if ($scheduleEnabled !== null) {
            $schedule = new BackupScheduleEntity();
            $schedule->setId(Uuid::randomHex());
            $schedule->setUniqueIdentifier($schedule->getId());
            $schedule->setBackupRepositoryId($repositoryId);
            $schedule->setEnabled($scheduleEnabled);
            $schedule->setCronExpression('15 4 * * *');
            $schedule->setTimezone('Europe/Berlin');
            $this->schedules[$repositoryId] = $schedule;
        }

        return $repositoryId;
    }

    private function toggle(): SystemBackupToggle
    {
        $environment = $this->createMock(HostEnvironment::class);
        $environment->method('isHostMounted')->willReturnCallback(fn (): bool => $this->hostMounted);

        $systemConfig = $this->createMock(SystemConfigService::class);
        $systemConfig->method('getBool')->willReturnCallback(fn (string $key): bool => (bool) ($this->config[$key] ?? false));
        $systemConfig->method('set')->willReturnCallback(function (string $key, mixed $value): void {
            $this->config[$key] = $value;
            $this->events[] = 'config:' . var_export($value, true);
        });

        // ScheduleConfiguration is final: use the real class on a recording connection.
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturn(1);
        $connection->method('executeStatement')->willReturnCallback(function (string $sql, array $params): int {
            if ($this->configureFailure !== null) {
                $failure = $this->configureFailure;
                $this->configureFailure = null;
                throw $failure;
            }
            $this->configureCalls[] = [
                Uuid::fromBytesToHex($params['repositoryId']),
                $params['enabled'] === 1,
                $params['cronExpression'],
                $params['timezone'],
            ];

            return 1;
        });
        $schedule = new ScheduleConfiguration($connection, new ScheduleCalculator());

        $systemBackupRepository = $this->createMock(EntityRepository::class);
        $systemBackupRepository->method('search')->willReturnCallback(
            fn (Criteria $c, Context $ctx): EntitySearchResult => $this->searchResult('muwa_agent_system_backup', new SystemBackupCollection($this->systemBackups), $c, $ctx)
        );
        $systemBackupRepository->method('update')->willReturnCallback(function (array $payload, Context $context) {
            foreach ($payload as $row) {
                $this->systemBackupUpdates[] = $row;
                foreach ($this->systemBackups as $entity) {
                    if ($entity->getId() === $row['id']) {
                        $entity->setSavedActive($row['savedActive']);
                        $entity->setSavedScheduleEnabled($row['savedScheduleEnabled']);
                    }
                }
            }

            return $this->createMock(EntityWrittenContainerEvent::class);
        });

        $backupRepositoryRepository = $this->createMock(EntityRepository::class);
        $backupRepositoryRepository->method('search')->willReturnCallback(
            fn (Criteria $c, Context $ctx): EntitySearchResult => $this->searchResult('muwa_backup_repository', new BackupRepositoryCollection(array_values($this->repositories)), $c, $ctx)
        );
        $backupRepositoryRepository->method('update')->willReturnCallback(function (array $payload, Context $context) {
            $this->events[] = 'repositoryUpdate';
            $this->repositoryUpdates[] = [
                'payload' => $payload,
                'scope' => $context->getScope(),
                'marked' => SystemBackupWriteContext::isMarked($context),
            ];

            return $this->createMock(EntityWrittenContainerEvent::class);
        });

        $scheduleRepository = $this->createMock(EntityRepository::class);
        $scheduleRepository->method('search')->willReturnCallback(
            fn (Criteria $c, Context $ctx): EntitySearchResult => $this->searchResult('muwa_backup_schedule', new BackupScheduleCollection(array_values($this->schedules)), $c, $ctx)
        );

        return new SystemBackupToggle(
            $systemConfig,
            $environment,
            $systemBackupRepository,
            $backupRepositoryRepository,
            $scheduleRepository,
            $schedule
        );
    }

    private function searchResult(string $entityName, EntityCollection $collection, Criteria $criteria, Context $context): EntitySearchResult
    {
        return new EntitySearchResult($collection->first()?->getApiAlias() ?? $entityName, $collection->count(), $collection, null, $criteria, $context);
    }
}
