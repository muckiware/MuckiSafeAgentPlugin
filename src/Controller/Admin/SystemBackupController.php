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
namespace MuckiSafeAgentPlugin\Controller\Admin;

use MuckiFacilityPlugin\Core\Content\BackupRepository\BackupRepositoryEntity;
use MuckiSafeAgentPlugin\Core\Content\SystemBackup\SystemBackupEntity;
use MuckiSafeAgentPlugin\Core\Defaults as PluginDefaults;
use MuckiSafeAgentPlugin\Exception\MissingPrivilegeException;
use MuckiSafeAgentPlugin\Exception\SystemBackupException;
use MuckiSafeAgentPlugin\Service\Plugin\FacilityDependencyGuard;
use MuckiSafeAgentPlugin\Service\Setup\ReadAccessUpgrade;
use MuckiSafeAgentPlugin\Service\Setup\SetupReadAccessOverview;
use MuckiSafeAgentPlugin\Service\SystemBackup\SystemBackupHostBrowser;
use MuckiSafeAgentPlugin\Service\SystemBackup\SystemBackupProbe;
use MuckiSafeAgentPlugin\Service\SystemBackup\SystemBackupProvisioner;
use MuckiSafeAgentPlugin\Service\SystemBackup\SystemBackupSetupRequest;
use MuckiSafeAgentPlugin\Service\SystemBackup\SystemBackupStatus;
use MuckiSafeAgentPlugin\Service\SystemBackup\SystemBackupToggle;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsAnyFilter;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Admin API of the host system backup. The provisioner, toggle and probe
 * depend on Facility services (registered with on-invalid="null"), so they are
 * resolved lazily from a service locator, and only after the Facility guard
 * has confirmed that Facility is available.
 */
#[Route(defaults: ['_routeScope' => ['administration']])]
final class SystemBackupController
{
    public const MISSING_PRIVILEGE = 'MUWA_MISSING_PRIVILEGE';
    public const OPERATION_FAILED = 'MUWA_AGENT_SYSTEM_BACKUP_OPERATION_FAILED';

    private const BASE = '/api/_action/muwa/agent/system-backup';
    private const PRIVILEGE = 'muwa_agent.system_backup';
    private const SETUP_STRING_FIELDS = ['mode', 'setKey', 'hostPath', 'repositoryPath', 'password', 'passwordRepeat', 'restorePath', 'linkRepositoryId'];
    private const SET_ORDER = ['etc' => 0, 'var' => 1];

    /** Service locator keys, see services.xml. */
    public const SERVICE_PROVISIONER = 'provisioner';
    public const SERVICE_TOGGLE = 'toggle';
    public const SERVICE_PROBE = 'probe';
    public const SERVICE_HOST_BROWSER = 'hostBrowser';
    public const SERVICE_SYSTEM_BACKUPS = 'systemBackups';
    public const SERVICE_REPOSITORIES = 'repositories';
    public const SERVICE_STATS = 'stats';
    public const SERVICE_READ_ACCESS_UPGRADE = 'readAccessUpgrade';
    public const SERVICE_READ_ACCESS_OVERVIEW = 'readAccessOverview';

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly FacilityDependencyGuard $guard,
        private readonly SystemBackupStatus $status,
        private readonly ContainerInterface $services
    ) {
    }

    #[Route(path: self::BASE, name: 'api.action.muwa.agent.system_backup.state', defaults: [PlatformRequest::ATTRIBUTE_ACL => ['muwa_agent.viewer']], methods: ['GET'])]
    public function state(Context $context): JsonResponse
    {
        return $this->handle(function () use ($context): JsonResponse {
            $toggle = $this->service(self::SERVICE_TOGGLE, SystemBackupToggle::class);
            $stats = $this->service(self::SERVICE_STATS, EntityRepository::class);
            $systemBackups = $this->service(self::SERVICE_SYSTEM_BACKUPS, EntityRepository::class);
            $repositories = $this->service(self::SERVICE_REPOSITORIES, EntityRepository::class);

            return $this->noStore([
                'enabled' => $toggle->isEnabled(),
                'status' => $this->status->collect(),
                'sets' => $this->sets($systemBackups, $repositories, $stats, $context),
                'readAccess' => $this->readAccess(),
                'suggestions' => [
                    'etc' => ['repositoryPath' => '/var/backups/muckisafe/host-etc', 'restorePath' => '/var/restores/muckisafe/host-etc'],
                    'var' => ['repositoryPath' => '/var/backups/muckisafe/host-var', 'restorePath' => '/var/restores/muckisafe/host-var'],
                ],
                // Naming rule for custom sets: host-<slug of the host path>; the admin computes {name}.
                'customPattern' => [
                    'repositoryPath' => '/var/backups/muckisafe/host-{name}',
                    'restorePath' => '/var/restores/muckisafe/host-{name}',
                ],
            ]);
        });
    }

    #[Route(path: self::BASE . '/setup', name: 'api.action.muwa.agent.system_backup.setup', defaults: [PlatformRequest::ATTRIBUTE_ACL => [self::PRIVILEGE]], methods: ['POST'])]
    public function setup(Request $request, Context $context): JsonResponse
    {
        return $this->handle(function () use ($request, $context): JsonResponse {
            $setupRequest = $this->setupRequest($request);
            $this->requirePrivilege($context, $setupRequest->mode === SystemBackupSetupRequest::MODE_LINK ? 'muwa_backup_repository:update' : 'muwa_backup_repository:create');
            $toggle = $this->service(self::SERVICE_TOGGLE, SystemBackupToggle::class);
            $id = $this->service(self::SERVICE_PROVISIONER, SystemBackupProvisioner::class)->setup($setupRequest, $toggle->isEnabled());

            return $this->noStore(['id' => $id]);
        });
    }

    #[Route(path: self::BASE . '/toggle', name: 'api.action.muwa.agent.system_backup.toggle', defaults: [PlatformRequest::ATTRIBUTE_ACL => [self::PRIVILEGE]], methods: ['POST'])]
    public function toggle(Request $request, Context $context): JsonResponse
    {
        return $this->handle(function () use ($request, $context): JsonResponse {
            $this->requirePrivilege($context, 'muwa_backup_repository:update');
            $enabled = $this->payload($request)['enabled'] ?? null;
            if (!\is_bool($enabled)) {
                throw new SystemBackupException(SystemBackupException::INVALID_INPUT, 'Field "enabled" must be a boolean.');
            }
            $toggle = $this->service(self::SERVICE_TOGGLE, SystemBackupToggle::class);
            $enabled ? $toggle->enable() : $toggle->disable();

            return $this->noStore(['enabled' => $toggle->isEnabled()]);
        });
    }

    #[Route(path: self::BASE . '/probe', name: 'api.action.muwa.agent.system_backup.probe', defaults: [PlatformRequest::ATTRIBUTE_ACL => [self::PRIVILEGE]], methods: ['POST'])]
    public function probe(Context $context): JsonResponse
    {
        return $this->handle(fn (): JsonResponse => $this->noStore($this->service(self::SERVICE_PROBE, SystemBackupProbe::class)->run()));
    }

    /** Folder browser for the custom host path; paths in the host view (without /host). */
    #[Route(path: self::BASE . '/host-directories', name: 'api.action.muwa.agent.system_backup.host_directories', defaults: [PlatformRequest::ATTRIBUTE_ACL => [self::PRIVILEGE]], methods: ['POST'])]
    public function hostDirectories(Request $request): JsonResponse
    {
        return $this->handle(function () use ($request): JsonResponse {
            $path = $this->payload($request)['path'] ?? null;
            if ($path !== null && !\is_string($path)) {
                throw new SystemBackupException(SystemBackupException::INVALID_INPUT, 'Field "path" must be a string.');
            }

            return $this->noStore($this->service(self::SERVICE_HOST_BROWSER, SystemBackupHostBrowser::class)->listDirectories($path));
        });
    }

    #[Route(path: self::BASE . '/{id}/reapply', name: 'api.action.muwa.agent.system_backup.reapply', defaults: [PlatformRequest::ATTRIBUTE_ACL => [self::PRIVILEGE]], methods: ['POST'])]
    public function reapply(string $id, Context $context): JsonResponse
    {
        return $this->handle(function () use ($id, $context): JsonResponse {
            $this->requirePrivilege($context, 'muwa_backup_repository:update');
            $toggle = $this->service(self::SERVICE_TOGGLE, SystemBackupToggle::class);
            $this->service(self::SERVICE_PROVISIONER, SystemBackupProvisioner::class)->reapplyDefaults($id, $toggle->isEnabled());

            return $this->noContent();
        });
    }

    #[Route(path: self::BASE . '/{id}', name: 'api.action.muwa.agent.system_backup.release', defaults: [PlatformRequest::ATTRIBUTE_ACL => [self::PRIVILEGE]], methods: ['DELETE'])]
    public function release(string $id, Context $context): JsonResponse
    {
        return $this->handle(function () use ($id): JsonResponse {
            $this->service(self::SERVICE_PROVISIONER, SystemBackupProvisioner::class)->release($id);

            return $this->noContent();
        });
    }

    /**
     * Setup warnings (spec 5.6/5.9): setups without the update protection and
     * `capability` setups whose conditions are no longer met.
     *
     * @return array{unprotectedCount: int, capabilityWithoutCapability: list<array{id: string, name: string, reasons: list<string>}>}
     */
    private function readAccess(): array
    {
        return [
            'unprotectedCount' => $this->service(self::SERVICE_READ_ACCESS_UPGRADE, ReadAccessUpgrade::class)->unprotectedCount(),
            'capabilityWithoutCapability' => $this->service(self::SERVICE_READ_ACCESS_OVERVIEW, SetupReadAccessOverview::class)->capabilityWithoutCapability(),
        ];
    }

    /** @param \Closure(): JsonResponse $operation */
    private function handle(\Closure $operation): JsonResponse
    {
        if (!$this->guard->isFacilityAvailable()) {
            return $this->error(FacilityDependencyGuard::STATE_FACILITY_UNAVAILABLE, 'MuckiFacilityPlugin is not available.', Response::HTTP_SERVICE_UNAVAILABLE);
        }

        try {
            return $operation();
        } catch (SystemBackupException $exception) {
            $status = $exception->getErrorCode() === SystemBackupException::NOT_FOUND ? Response::HTTP_NOT_FOUND : Response::HTTP_BAD_REQUEST;

            return $this->error($exception->getErrorCode(), $exception->getMessage(), $status);
        } catch (MissingPrivilegeException $exception) {
            return $this->error(self::MISSING_PRIVILEGE, $exception->getMessage(), Response::HTTP_FORBIDDEN);
        } catch (\Throwable $exception) {
            // Class only: the message of an unexpected failure is not under our control.
            $this->logger->error('System backup operation failed: ' . $exception::class, PluginDefaults::DEFAULT_LOGGER_CONFIG);

            return $this->error(self::OPERATION_FAILED, 'The operation failed.', Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $key, string $class): object
    {
        $service = $this->services->get($key);
        \assert($service instanceof $class);

        return $service;
    }

    private function requirePrivilege(Context $context, string $privilege): void
    {
        if (!$context->isAllowed($privilege)) {
            throw new MissingPrivilegeException(sprintf('Missing privilege "%s".', $privilege));
        }
    }

    /**
     * Passwords are read once, straight into the DTO; nothing of the payload is echoed.
     *
     * @throws SystemBackupException
     */
    private function setupRequest(Request $request): SystemBackupSetupRequest
    {
        $payload = $this->payload($request);
        $values = [];
        foreach (self::SETUP_STRING_FIELDS as $field) {
            $value = $payload[$field] ?? null;
            if ($value !== null && !\is_string($value)) {
                throw new SystemBackupException(SystemBackupException::INVALID_INPUT, sprintf('Field "%s" must be a string.', $field));
            }
            $values[$field] = $value;
        }

        return new SystemBackupSetupRequest(
            (string) $values['mode'],
            (string) $values['setKey'],
            (string) $values['hostPath'],
            $values['repositoryPath'],
            $values['password'],
            $values['passwordRepeat'],
            $values['restorePath'],
            $values['linkRepositoryId']
        );
    }

    /**
     * @return array<mixed>
     *
     * @throws SystemBackupException
     */
    private function payload(Request $request): array
    {
        try {
            $payload = $request->toArray();
        } catch (\Throwable) {
            throw new SystemBackupException(SystemBackupException::INVALID_INPUT, 'Invalid request body.');
        }
        if ($payload !== [] && array_is_list($payload)) {
            throw new SystemBackupException(SystemBackupException::INVALID_INPUT, 'Invalid request body.');
        }

        return $payload;
    }

    /**
     * Stored rows only, sorted etc, var, then custom by host path.
     *
     * @param EntityRepository<\MuckiSafeAgentPlugin\Core\Content\SystemBackup\SystemBackupCollection> $systemBackups
     * @param EntityRepository<\MuckiFacilityPlugin\Core\Content\BackupRepository\BackupRepositoryCollection> $repositories
     * @param EntityRepository<\MuckiFacilityPlugin\Core\Content\BackupRepository\Stats\BackupRepositoryStatsCollection> $stats
     *
     * @return list<array<string, mixed>>
     */
    private function sets(EntityRepository $systemBackups, EntityRepository $repositories, EntityRepository $stats, Context $context): array
    {
        $rows = [];
        foreach ($systemBackups->search(new Criteria(), $context)->getEntities() as $row) {
            if ($row instanceof SystemBackupEntity) {
                $rows[] = $row;
            }
        }
        usort($rows, static fn (SystemBackupEntity $a, SystemBackupEntity $b): int => [self::SET_ORDER[$a->getSetKey()] ?? 2, $a->getHostPath()] <=> [self::SET_ORDER[$b->getSetKey()] ?? 2, $b->getHostPath()]);

        $ids = array_values(array_filter(array_map(static fn (SystemBackupEntity $r): ?string => $r->getBackupRepositoryId(), $rows)));
        $repositoryById = $this->repositoriesWithSchedule($repositories, $ids, $context);
        $lastBackup = $this->lastBackupAt($stats, $ids, $context);

        return array_map(function (SystemBackupEntity $row) use ($repositoryById, $lastBackup): array {
            $repositoryId = $row->getBackupRepositoryId();
            $repository = $repositoryId !== null ? ($repositoryById[$repositoryId] ?? null) : null;

            return [
                'id' => $row->getId(),
                'setKey' => $row->getSetKey(),
                'hostPath' => $row->getHostPath(),
                'backupRepositoryId' => $repositoryId,
                'repositoryName' => $repository?->getName(),
                'repositoryMissing' => $repository === null,
                'provisioned' => $row->getProvisioned(),
                'incomplete' => $row->getProvisioned() && $repository !== null && !$this->isComplete($repository),
                'lastBackupAt' => $repositoryId !== null ? ($lastBackup[$repositoryId] ?? null) : null,
            ];
        }, $rows);
    }

    /** A provisioned set needs a /host backup path and a Facility schedule row. */
    private function isComplete(BackupRepositoryEntity $repository): bool
    {
        return $repository->getSchedule() !== null && $this->hasHostSource($repository);
    }

    private function hasHostSource(BackupRepositoryEntity $repository): bool
    {
        foreach ($repository->getBackupPaths() as $path) {
            $backupPath = \is_array($path) ? ($path['backupPath'] ?? null) : null;
            if (\is_string($backupPath) && ($backupPath === '/host' || str_starts_with($backupPath, '/host/'))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param EntityRepository<\MuckiFacilityPlugin\Core\Content\BackupRepository\BackupRepositoryCollection> $repository
     * @param list<string> $ids
     *
     * @return array<string, BackupRepositoryEntity>
     */
    private function repositoriesWithSchedule(EntityRepository $repository, array $ids, Context $context): array
    {
        if ($ids === []) {
            return [];
        }
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsAnyFilter('id', $ids));
        $criteria->addAssociation('schedule');
        $result = [];
        foreach ($repository->search($criteria, $context)->getEntities() as $entity) {
            if ($entity instanceof BackupRepositoryEntity) {
                $result[$entity->getId()] = $entity;
            }
        }

        return $result;
    }

    /**
     * Source: Facility's muwa_backup_repository_stats row (refreshed after each
     * backup run); its updatedAt, else createdAt. Null when no stats exist.
     *
     * @param EntityRepository<\MuckiFacilityPlugin\Core\Content\BackupRepository\Stats\BackupRepositoryStatsCollection> $stats
     * @param list<string> $ids
     *
     * @return array<string, string>
     */
    private function lastBackupAt(EntityRepository $stats, array $ids, Context $context): array
    {
        if ($ids === []) {
            return [];
        }
        $criteria = new Criteria();
        $criteria->addFilter(new EqualsAnyFilter('backupRepositoryId', $ids));
        $result = [];
        foreach ($stats->search($criteria, $context)->getEntities() as $entity) {
            $time = $entity->getUpdatedAt() ?? $entity->getCreatedAt();
            $repositoryId = $entity->get('backupRepositoryId');
            if ($time !== null && \is_string($repositoryId)) {
                $result[$repositoryId] = $time->format(\DATE_ATOM);
            }
        }

        return $result;
    }

    private function error(string $code, string $detail, int $status): JsonResponse
    {
        return $this->noStore(['errors' => [['code' => $code, 'detail' => $detail]]], $status);
    }

    private function noContent(): JsonResponse
    {
        $response = new JsonResponse(null, Response::HTTP_NO_CONTENT);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->removeCacheControlDirective('private');

        return $response;
    }

    /** @param array<string, mixed> $payload */
    private function noStore(array $payload, int $status = Response::HTTP_OK): JsonResponse
    {
        $response = new JsonResponse($payload, $status);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->removeCacheControlDirective('private');

        return $response;
    }
}
