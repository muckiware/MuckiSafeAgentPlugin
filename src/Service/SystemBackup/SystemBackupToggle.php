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
namespace MuckiSafeAgentPlugin\Service\SystemBackup;

use MuckiFacilityPlugin\Core\Content\BackupRepository\BackupRepositoryEntity;
use MuckiFacilityPlugin\Core\Content\BackupSchedule\BackupScheduleEntity;
use MuckiFacilityPlugin\Schedule\ScheduleConfiguration;
use MuckiSafeAgentPlugin\Core\Content\SystemBackup\SystemBackupEntity;
use MuckiSafeAgentPlugin\Exception\SystemBackupException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Global switch of the host system backup. Switching off remembers the
 * state of each linked Facility repository (active, schedule enabled) and
 * switches it off; switching on restores exactly that state, so a Facility
 * setting is never overridden. Sets without an existing repository are skipped.
 */
final class SystemBackupToggle
{
    public const CONFIG_KEY = 'MuckiSafeAgentPlugin.config.systemBackupEnabled';

    /**
     * @param EntityRepository<\MuckiSafeAgentPlugin\Core\Content\SystemBackup\SystemBackupCollection> $systemBackupRepository
     * @param EntityRepository<\MuckiFacilityPlugin\Core\Content\BackupRepository\BackupRepositoryCollection> $backupRepositoryRepository
     * @param EntityRepository<\MuckiFacilityPlugin\Core\Content\BackupSchedule\BackupScheduleCollection> $backupScheduleRepository
     */
    public function __construct(
        private readonly SystemConfigService $systemConfig,
        private readonly HostEnvironment $environment,
        private readonly EntityRepository $systemBackupRepository,
        private readonly EntityRepository $backupRepositoryRepository,
        private readonly EntityRepository $backupScheduleRepository,
        private readonly ScheduleConfiguration $scheduleConfiguration,
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->systemConfig->getBool(self::CONFIG_KEY);
    }

    /**
     * NULL saved fields mean "not touched by the switch": such sets are left alone.
     *
     * @throws SystemBackupException
     */
    public function enable(): void
    {
        if (!$this->environment->isHostMounted()) {
            throw new SystemBackupException(
                SystemBackupException::HOST_NOT_MOUNTED,
                'The host file system is not mounted at /host; the system backup cannot be switched on.'
            );
        }
        if ($this->isEnabled()) {
            return;
        }

        $restored = [];
        foreach ($this->linkedSets() as [$systemBackup, $repository, $schedule]) {
            $savedActive = $systemBackup->getSavedActive();
            if ($savedActive === null) {
                continue;
            }
            $this->setActive($repository->getId(), $savedActive);
            if ($schedule instanceof BackupScheduleEntity) {
                $this->configureSchedule($schedule, $systemBackup->getSavedScheduleEnabled() ?? $savedActive);
            }
            $restored[] = $systemBackup;
        }
        // The memory is only cleared once every set is restored, so a retry after a failure still has it.
        foreach ($restored as $systemBackup) {
            $this->saveMemory($systemBackup, null, null);
        }

        $this->systemConfig->set(self::CONFIG_KEY, true);
    }

    public function disable(): void
    {
        $this->systemConfig->set(self::CONFIG_KEY, false);

        foreach ($this->linkedSets() as [$systemBackup, $repository, $schedule]) {
            // An existing memory belongs to an earlier switch-off and must survive (idempotent, retry-safe).
            if ($systemBackup->getSavedActive() !== null) {
                continue;
            }
            $this->saveMemory(
                $systemBackup,
                $repository->isActive(),
                $schedule instanceof BackupScheduleEntity && $schedule->isEnabled()
            );
            $this->setActive($repository->getId(), false);
            if ($schedule instanceof BackupScheduleEntity) {
                $this->configureSchedule($schedule, false);
            }
        }
    }

    /**
     * @return list<array{SystemBackupEntity, BackupRepositoryEntity, ?BackupScheduleEntity}>
     */
    private function linkedSets(): array
    {
        $systemBackups = [];
        foreach ($this->systemBackupRepository->search(new Criteria(), Context::createDefaultContext())->getEntities() as $systemBackup) {
            if ($systemBackup instanceof SystemBackupEntity && $systemBackup->getBackupRepositoryId() !== null) {
                $systemBackups[] = $systemBackup;
            }
        }
        if ($systemBackups === []) {
            return [];
        }
        $ids = array_map(static fn (SystemBackupEntity $s): string => (string) $s->getBackupRepositoryId(), $systemBackups);

        $repositories = $this->loadByIds($this->backupRepositoryRepository, 'id', $ids);
        $schedules = [];
        foreach ($this->loadByIds($this->backupScheduleRepository, 'backupRepositoryId', $ids) as $schedule) {
            if ($schedule instanceof BackupScheduleEntity) {
                $schedules[$schedule->getBackupRepositoryId()] = $schedule;
            }
        }

        $sets = [];
        foreach ($systemBackups as $systemBackup) {
            $repositoryId = (string) $systemBackup->getBackupRepositoryId();
            $repository = $repositories[$repositoryId] ?? null;
            if ($repository instanceof BackupRepositoryEntity) {
                $sets[] = [$systemBackup, $repository, $schedules[$repositoryId] ?? null];
            }
        }

        return $sets;
    }

    /**
     * @param EntityRepository<\MuckiFacilityPlugin\Core\Content\BackupRepository\BackupRepositoryCollection>|EntityRepository<\MuckiFacilityPlugin\Core\Content\BackupSchedule\BackupScheduleCollection> $repository
     * @param list<string> $ids
     *
     * @return array<string, object>
     */
    private function loadByIds(EntityRepository $repository, string $field, array $ids): array
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsAnyFilter($field, $ids));
        $criteria->setLimit(500);

        $result = [];
        foreach ($repository->search($criteria, Context::createDefaultContext())->getEntities() as $entity) {
            $result[$entity->getUniqueIdentifier()] = $entity;
        }

        return $result;
    }

    private function setActive(string $repositoryId, bool $active): void
    {
        SystemBackupScope::run(function (Context $context) use ($repositoryId, $active): void {
            $this->backupRepositoryRepository->update([['id' => $repositoryId, 'active' => $active]], $context);
        }, true);
    }

    /** Cron and time zone are passed on unchanged from the schedule that was read. */
    private function configureSchedule(BackupScheduleEntity $schedule, bool $enabled): void
    {
        $this->scheduleConfiguration->configure(
            $schedule->getBackupRepositoryId(),
            $enabled,
            $schedule->getCronExpression(),
            $schedule->getTimezone()
        );
    }

    private function saveMemory(SystemBackupEntity $systemBackup, ?bool $active, ?bool $scheduleEnabled): void
    {
        SystemBackupScope::run(function (Context $context) use ($systemBackup, $active, $scheduleEnabled): void {
            $this->systemBackupRepository->update([[
                'id' => $systemBackup->getId(),
                'savedActive' => $active,
                'savedScheduleEnabled' => $scheduleEnabled,
            ]], $context);
        });
    }
}
