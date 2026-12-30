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

use MuckiFacilityPlugin\Core\PasswordSource;
use MuckiFacilityPlugin\Entity\BackupRepositorySettings;
use MuckiFacilityPlugin\Exception\RepositoryTakeoverException;
use MuckiFacilityPlugin\Schedule\ScheduleConfiguration;
use MuckiFacilityPlugin\Services\Content\BackupRepository;
use MuckiFacilityPlugin\Services\RepositoryTakeover;
use MuckiSafeAgentPlugin\Core\Content\SystemBackup\SystemBackupDefinition;
use MuckiSafeAgentPlugin\Core\Content\SystemBackup\SystemBackupEntity;
use MuckiSafeAgentPlugin\Exception\SystemBackupException;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Sets up system backups as normal Facility repositories (new, takeover or
 * link), writes the presets once and records the link in
 * muwa_agent_system_backup. Facility customizations are never overwritten,
 * except by an explicit reapplyDefaults().
 *
 * Every write uses a fresh context created here; only that context carries
 * the SystemBackupWriteContext mark that unlocks /host sources.
 */
final class SystemBackupProvisioner
{
    private const FIXED_HOST_PATHS = [
        SystemBackupDefinition::SET_ETC => '/etc',
        SystemBackupDefinition::SET_VAR => '/var',
    ];
    /** Pseudo/runtime filesystems that are never a custom host path (nor anything below). */
    private const FORBIDDEN_CUSTOM_ROOTS = ['/proc', '/sys', '/dev', '/run'];
    private const MODES = [
        SystemBackupSetupRequest::MODE_NEW,
        SystemBackupSetupRequest::MODE_TAKEOVER,
        SystemBackupSetupRequest::MODE_LINK,
    ];

    /**
     * @param EntityRepository<\MuckiFacilityPlugin\Core\Content\BackupRepository\BackupRepositoryCollection> $backupRepositoryRepository
     * @param EntityRepository<\MuckiSafeAgentPlugin\Core\Content\SystemBackup\SystemBackupCollection> $systemBackupRepository
     */
    public function __construct(
        private readonly BackupRepository $facilityRepositories,
        private readonly RepositoryTakeover $repositoryTakeover,
        private readonly ScheduleConfiguration $scheduleConfiguration,
        private readonly EntityRepository $backupRepositoryRepository,
        private readonly EntityRepository $systemBackupRepository,
        private readonly SystemBackupDefaults $defaults,
    ) {
    }

    /**
     * @return string id of the muwa_agent_system_backup row
     *
     * @throws SystemBackupException
     */
    public function setup(SystemBackupSetupRequest $request, bool $systemBackupEnabled): string
    {
        $hostPath = $this->validate($request);

        if ($request->mode === SystemBackupSetupRequest::MODE_LINK) {
            $repositoryId = (string) $request->linkRepositoryId;
            if (!$this->facilityRepositories->exists($repositoryId)) {
                throw new SystemBackupException(SystemBackupException::LINK_NOT_FOUND, 'The selected backup repository does not exist.');
            }
            if ($this->facilityRepositories->isRemoteRepository($repositoryId)) {
                throw new SystemBackupException(SystemBackupException::LINK_REMOTE_REPOSITORY, 'System backups need a repository in a local folder; a repository on an SFTP server or in an S3 bucket cannot be linked.');
            }

            return $this->storeSystemBackup($request->setKey, $hostPath, $repositoryId, false);
        }

        $preset = $this->defaults->forSet($request->setKey, $hostPath);
        $repositoryId = $request->mode === SystemBackupSetupRequest::MODE_NEW
            ? $this->createRepository($request, $preset)
            : $this->takeoverRepository($request);

        try {
            $this->applyDefaults($repositoryId, $preset, $systemBackupEnabled);
        } catch (\Throwable $e) {
            $this->storeSystemBackup($request->setKey, $hostPath, $repositoryId, true, !$systemBackupEnabled);
            throw new SystemBackupException(
                SystemBackupException::INCOMPLETE,
                'The backup repository was created, but the presets could not be applied. Apply the presets again.',
                $e
            );
        }

        return $this->storeSystemBackup($request->setKey, $hostPath, $repositoryId, true, !$systemBackupEnabled);
    }

    /**
     * Writes the presets and schedule again (explicit user action), only for
     * system backups this plugin created or took over.
     *
     * @throws SystemBackupException
     */
    public function reapplyDefaults(string $systemBackupId, bool $systemBackupEnabled): void
    {
        $systemBackup = $this->loadSystemBackup($systemBackupId);
        if (!$systemBackup->getProvisioned()) {
            throw new SystemBackupException(SystemBackupException::NOT_PROVISIONED, 'Presets are only applied to system backups created or taken over by MuckiSafe Agent.');
        }
        $repositoryId = $systemBackup->getBackupRepositoryId();
        if ($repositoryId === null || !$this->facilityRepositories->exists($repositoryId)) {
            throw new SystemBackupException(SystemBackupException::REPOSITORY_MISSING, 'The backup repository of this system backup no longer exists.');
        }

        $preset = $this->defaults->forSet($systemBackup->getSetKey(), $systemBackup->getHostPath());
        $this->applyDefaults($repositoryId, $preset, $systemBackupEnabled);
        if (!$systemBackupEnabled) {
            $this->rememberActivation($systemBackup->getId());
        }
    }

    /**
     * Deletes only the link; the Facility repository stays a normal repository.
     *
     * @throws SystemBackupException
     */
    public function release(string $systemBackupId): void
    {
        $systemBackup = $this->loadSystemBackup($systemBackupId);

        $this->inSystemScope(function (Context $context) use ($systemBackup): void {
            $this->systemBackupRepository->delete([['id' => $systemBackup->getId()]], $context);
        });
    }

    /**
     * @return string normalized host path
     *
     * @throws SystemBackupException
     */
    private function validate(SystemBackupSetupRequest $request): string
    {
        if (!\in_array($request->mode, self::MODES, true)) {
            throw new SystemBackupException(SystemBackupException::INVALID_INPUT, 'Unknown setup mode.');
        }
        $hostPath = $this->validateHostPath($request->setKey, $request->hostPath);

        if ($request->mode === SystemBackupSetupRequest::MODE_LINK) {
            if (!Uuid::isValid((string) $request->linkRepositoryId)) {
                throw new SystemBackupException(SystemBackupException::INVALID_INPUT, 'Missing or invalid backup repository id.');
            }
        } else {
            $this->validateRepositoryPaths($request);
            $this->validatePassword($request);
        }

        $this->assertHostPathFree($hostPath);

        return $hostPath;
    }

    /**
     * @throws SystemBackupException
     */
    private function validateHostPath(string $setKey, string $hostPath): string
    {
        try {
            $normalized = HostPath::normalize($hostPath);
        } catch (\InvalidArgumentException $e) {
            throw new SystemBackupException(SystemBackupException::INVALID_INPUT, $e->getMessage(), $e);
        }

        if (isset(self::FIXED_HOST_PATHS[$setKey])) {
            if ($normalized !== self::FIXED_HOST_PATHS[$setKey]) {
                throw new SystemBackupException(SystemBackupException::INVALID_INPUT, 'The host path does not match the backup set.');
            }

            return $normalized;
        }
        if ($setKey !== SystemBackupDefinition::SET_CUSTOM) {
            throw new SystemBackupException(SystemBackupException::INVALID_INPUT, 'Unknown backup set.');
        }
        if (\in_array($normalized, self::FIXED_HOST_PATHS, true) || HostPath::isUnderHost($normalized)) {
            throw new SystemBackupException(SystemBackupException::INVALID_INPUT, 'This host path is reserved.');
        }
        foreach (self::FORBIDDEN_CUSTOM_ROOTS as $root) {
            if (HostPath::isAtOrBelow($normalized, $root)) {
                throw new SystemBackupException(SystemBackupException::INVALID_INPUT, 'Pseudo filesystems (/proc, /sys, /dev, /run) cannot be backed up.');
            }
        }

        return $normalized;
    }

    /**
     * @throws SystemBackupException
     */
    private function validateRepositoryPaths(SystemBackupSetupRequest $request): void
    {
        $repositoryPath = $this->requirePath($request->repositoryPath, 'Repository path');
        $restorePath = $this->requirePath($request->restorePath, 'Restore path');

        if ($repositoryPath === $restorePath) {
            throw new SystemBackupException(SystemBackupException::INVALID_INPUT, 'Repository path and restore path must be different.');
        }
    }

    /**
     * @return string normalized path
     *
     * @throws SystemBackupException
     */
    private function requirePath(?string $path, string $label): string
    {
        $path = trim((string) $path);
        if ($path === '') {
            throw new SystemBackupException(SystemBackupException::INVALID_INPUT, $label . ' must not be empty.');
        }
        if (HostPath::isUnderHost($path)) {
            throw new SystemBackupException(SystemBackupException::REPOSITORY_UNDER_HOST, $label . ' must be an absolute path outside /host.');
        }

        try {
            return HostPath::normalize($path);
        } catch (\InvalidArgumentException $e) {
            throw new SystemBackupException(SystemBackupException::INVALID_INPUT, $label . ' is invalid.', $e);
        }
    }

    /**
     * @throws SystemBackupException
     */
    private function validatePassword(SystemBackupSetupRequest $request): void
    {
        $password = (string) $request->password;
        if (trim($password) === '') {
            throw new SystemBackupException(SystemBackupException::INVALID_INPUT, 'Repository password must not be empty.');
        }
        if ($request->mode !== SystemBackupSetupRequest::MODE_NEW) {
            return;
        }
        if ($request->passwordRepeat === null || !hash_equals($password, $request->passwordRepeat)) {
            throw new SystemBackupException(SystemBackupException::PASSWORD_MISMATCH, 'The passwords do not match.');
        }
    }

    /**
     * @throws SystemBackupException
     */
    private function assertHostPathFree(string $hostPath): void
    {
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsFilter('hostPath', $hostPath));
        $criteria->setLimit(1);

        if ($this->systemBackupRepository->searchIds($criteria, Context::createDefaultContext())->getTotal() > 0) {
            throw new SystemBackupException(SystemBackupException::DUPLICATE_HOST_PATH, 'A system backup for this host path already exists.');
        }
    }

    /**
     * prepareStoredPassword runs before restic init, so a missing Facility
     * secret fails before a repository is written to disk (Facility order).
     *
     * @throws SystemBackupException
     */
    private function createRepository(SystemBackupSetupRequest $request, SystemBackupPreset $preset): string
    {
        $password = (string) $request->password;
        $settings = $this->createSettings(Uuid::randomHex(), $request, $preset);

        try {
            $storedPassword = $this->facilityRepositories->prepareStoredPassword($password, PasswordSource::ENCRYPTED);
            $this->facilityRepositories->initRepository($settings);
            $this->facilityRepositories->createBackupRepository($settings, $storedPassword, PasswordSource::ENCRYPTED);
        } catch (\Throwable $e) {
            throw $this->createFailed($e, $password);
        }

        return $settings->getBackupRepositoryId();
    }

    /**
     * Plain Facility record without backup paths: Facility writes it with its
     * own unmarked context, the /host source follows in applyDefaults().
     */
    private function createSettings(string $repositoryId, SystemBackupSetupRequest $request, SystemBackupPreset $preset): BackupRepositorySettings
    {
        $settings = new BackupRepositorySettings();
        $settings->setBackupRepositoryId($repositoryId);
        $settings->setActive(false);
        $settings->setName($preset->name);
        $settings->setBackupType($preset->backupType);
        $settings->setRepositoryPath(HostPath::normalize(trim((string) $request->repositoryPath)));
        $settings->setRepositoryPassword((string) $request->password);
        $settings->setRestorePath(HostPath::normalize(trim((string) $request->restorePath)));
        $settings->setDbDumpPath(null);
        $settings->setForgetDaily(0);
        $settings->setForgetWeekly(0);
        $settings->setForgetMonthly(0);
        $settings->setForgetYearly(0);
        $settings->setBackupPaths([]);
        $settings->setDatabaseConnectionId(null);

        return $settings;
    }

    /**
     * Facility/restic message without the password (defense in depth); no
     * previous exception is attached, its text is not under our control.
     */
    private function createFailed(\Throwable $e, #[\SensitiveParameter] string $password): SystemBackupException
    {
        $detail = trim(str_replace($password, '***', $e->getMessage()));
        // Only the reason: the admin snippet already says that creating failed.
        return new SystemBackupException(SystemBackupException::REPOSITORY_CREATE_FAILED, mb_substr($detail, 0, 300));
    }

    /**
     * Facility takeover errors keep their MUWA_TAKEOVER_* code; their messages
     * never contain the password (Facility contract).
     *
     * @throws SystemBackupException
     */
    private function takeoverRepository(SystemBackupSetupRequest $request): string
    {
        $repositoryId = Uuid::randomHex();
        $password = (string) $request->password;

        try {
            $this->repositoryTakeover->takeover(
                $repositoryId,
                HostPath::normalize(trim((string) $request->repositoryPath)),
                $password,
                HostPath::normalize(trim((string) $request->restorePath))
            );
        } catch (RepositoryTakeoverException $e) {
            throw new SystemBackupException($e->getErrorCode(), $e->getMessage(), $e);
        } catch (\Throwable $e) {
            throw $this->createFailed($e, $password);
        }

        return $repositoryId;
    }

    private function applyDefaults(string $repositoryId, SystemBackupPreset $preset, bool $systemBackupEnabled): void
    {
        $payload = [
            'id' => $repositoryId,
            'name' => $preset->name,
            'backupPaths' => [[
                'id' => Uuid::randomHex(),
                'isDefault' => false,
                'backupPath' => $preset->source,
                'compress' => true,
                'position' => 0,
            ]],
            'excludePatterns' => $preset->excludePatterns,
            'forgetDaily' => $preset->forgetDaily,
            'forgetWeekly' => $preset->forgetWeekly,
            'forgetMonthly' => $preset->forgetMonthly,
            'forgetYearly' => $preset->forgetYearly,
            'type' => $preset->backupType,
            'active' => $systemBackupEnabled,
        ];
        // An empty hostname keeps Facility's value (default or the one taken over from the snapshots).
        if ($preset->hostname !== '') {
            $payload['hostname'] = $preset->hostname;
        }

        $this->inSystemScope(function (Context $context) use ($payload): void {
            $this->backupRepositoryRepository->update([$payload], $context);
        }, true);
        $this->scheduleConfiguration->configure($repositoryId, $systemBackupEnabled, $preset->cronExpression, $preset->timezone);
    }

    private function storeSystemBackup(string $setKey, string $hostPath, string $repositoryId, bool $provisioned, bool $rememberActivation = false): string
    {
        $id = Uuid::randomHex();
        $payload = [
            'id' => $id,
            'setKey' => $setKey,
            'hostPath' => $hostPath,
            'backupRepositoryId' => $repositoryId,
            'provisioned' => $provisioned,
        ];
        if ($rememberActivation) {
            // Created inactive while the switch is off: the next enable() activates it.
            $payload['savedActive'] = true;
            $payload['savedScheduleEnabled'] = true;
        }

        $this->inSystemScope(function (Context $context) use ($payload): void {
            $this->systemBackupRepository->create([$payload], $context);
        });

        return $id;
    }

    private function rememberActivation(string $systemBackupId): void
    {
        $this->inSystemScope(function (Context $context) use ($systemBackupId): void {
            $this->systemBackupRepository->update([[
                'id' => $systemBackupId,
                'savedActive' => true,
                'savedScheduleEnabled' => true,
            ]], $context);
        });
    }

    /**
     * @throws SystemBackupException
     */
    private function loadSystemBackup(string $systemBackupId): SystemBackupEntity
    {
        $systemBackup = null;
        if (Uuid::isValid($systemBackupId)) {
            $systemBackup = $this->systemBackupRepository
                ->search(new Criteria([$systemBackupId]), Context::createDefaultContext())
                ->first();
        }
        if (!$systemBackup instanceof SystemBackupEntity) {
            throw new SystemBackupException(SystemBackupException::NOT_FOUND, 'System backup not found.');
        }

        return $systemBackup;
    }

    /**
     * Fresh context owned by this service; the mark is never put on a caller's context.
     *
     * @param \Closure(Context): void $callback
     */
    private function inSystemScope(\Closure $callback, bool $markHostSourceWrite = false): void
    {
        SystemBackupScope::run($callback, $markHostSourceWrite);
    }
}
