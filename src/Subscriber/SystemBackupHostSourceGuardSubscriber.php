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

namespace MuckiSafeAgentPlugin\Subscriber;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use MuckiSafeAgentPlugin\Core\Content\SystemBackup\SystemBackupDefinition;
use MuckiSafeAgentPlugin\Service\Setup\ReadMode;
use MuckiSafeAgentPlugin\Service\Setup\SetupWriteContext;
use MuckiSafeAgentPlugin\Service\SystemBackup\HostPath;
use MuckiSafeAgentPlugin\Service\SystemBackup\SystemBackupWriteContext;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\UpdateCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Command\WriteCommand;
use Shopware\Core\Framework\DataAbstractionLayer\Write\Validation\PreWriteValidationEvent;
use Shopware\Core\Framework\Validation\WriteConstraintViolationException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;

/**
 * Every MuckiSafe container can read the whole host under /host. Only the
 * system backups managed by this plugin and the setups in read mode
 * `capability` (SetupSourceWriter, SetupWriteContext marker) may therefore
 * give a Facility repository backup paths that reach /host: inserts need a
 * marker, updates a marker, a link in muwa_agent_system_backup, or a bound
 * capability setup whose stored own sources (the entries of the current row
 * listed in muwa_agent_setup.backup_path_ids) contain every /host path of the
 * payload exactly (Facility re-sends the whole list when saving).
 * Repository, restore and dump paths must never reach /host, for every
 * repository and in every context (marker included). Applies in every scope.
 */
final class SystemBackupHostSourceGuardSubscriber implements EventSubscriberInterface
{
    public const ERROR_CODE = 'MUWA_AGENT_HOST_SOURCE_FORBIDDEN';
    public const VIOLATION_MESSAGE = self::ERROR_CODE . ': Backup paths below /host are reserved for the system backup or setups of MuckiSafe Agent.';
    public const PATH_FIELD_VIOLATION_MESSAGE = self::ERROR_CODE . ': Repository, restore and dump paths must not reach /host.';

    private const REPOSITORY_ENTITY = 'muwa_backup_repository';
    private const SETUP_TABLE = 'muwa_agent_setup';

    private const REPOSITORY_PATH_FIELD = 'repository_path';
    private const LOCATION_FIELD = 'location_type';
    /** muwa_backup_repository.location_type values whose repository_path is not a local folder */
    private const REMOTE_LOCATIONS = ['sftp', 's3'];

    /** storage name => property path */
    private const PATH_FIELDS = [
        'db_dump_path' => '/dbDumpPath',
        'restore_path' => '/restorePath',
        self::REPOSITORY_PATH_FIELD => '/repositoryPath',
    ];

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [PreWriteValidationEvent::class => 'onPreWriteValidation'];
    }

    public function onPreWriteValidation(PreWriteValidationEvent $event): void
    {
        $commands = $event->getCommandsForEntity(self::REPOSITORY_ENTITY);
        $context = $event->getContext();
        $hostSourceDenied = $this->hostSourceDenied($commands, SystemBackupWriteContext::isMarked($context) || SetupWriteContext::isMarked($context));

        foreach ($commands as $index => $command) {
            $violations = new ConstraintViolationList();
            if (isset($hostSourceDenied[$index])) {
                $violations->add($this->violation(self::VIOLATION_MESSAGE, '/backupPaths'));
            }
            foreach ($this->forbiddenPathFields($command) as $propertyPath) {
                $violations->add($this->violation(self::PATH_FIELD_VIOLATION_MESSAGE, $propertyPath));
            }
            if ($violations->count() > 0) {
                $event->getExceptions()->add(new WriteConstraintViolationException($violations, $command->getPath()));
            }
        }
    }

    /**
     * @param array<int, WriteCommand> $commands
     *
     * @return array<int, true> indexes of commands whose /host backup paths are not allowed
     */
    private function hostSourceDenied(array $commands, bool $marked): array
    {
        if ($marked) {
            return [];
        }
        $flagged = array_filter($commands, fn (WriteCommand $command): bool => $this->reachesHost($command));
        $updates = array_values(array_filter($flagged, static fn (WriteCommand $command): bool => $command instanceof UpdateCommand));
        $linked = $this->linkedRepositoryIds($updates);
        $unlinked = array_values(array_filter($updates, fn (WriteCommand $command): bool => !isset($linked[$this->repositoryId($command)])));
        $trusted = $this->setupSourcePaths($unlinked);

        $denied = [];
        foreach ($flagged as $index => $command) {
            if ($command instanceof UpdateCommand && $this->updateAllowed($command, $linked, $trusted)) {
                continue;
            }
            $denied[$index] = true;
        }

        return $denied;
    }

    /**
     * @param array<string, true> $linked
     * @param array<string, array<string, true>> $trusted
     */
    private function updateAllowed(UpdateCommand $command, array $linked, array $trusted): bool
    {
        $id = $this->repositoryId($command);
        if (isset($linked[$id])) {
            return true;
        }
        $paths = self::hostPaths($command);
        if ($paths === null || !isset($trusted[$id])) {
            return false;
        }
        foreach ($paths as $path) {
            if (!isset($trusted[$id][$path])) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> property paths of path fields that reach /host */
    private function forbiddenPathFields(WriteCommand $command): array
    {
        $payload = $command->getPayload();
        $forbidden = [];
        foreach (self::PATH_FIELDS as $field => $propertyPath) {
            if (!\array_key_exists($field, $payload) || !self::pathFieldReachesHost($payload[$field])) {
                continue;
            }
            // On sftp/s3 repositories repository_path is a remote path or bucket prefix, not a folder of this host.
            if ($field === self::REPOSITORY_PATH_FIELD && $this->isRemoteLocation($command)) {
                continue;
            }
            $forbidden[] = $propertyPath;
        }
        if ($this->switchesToLocalOverHostPath($command)) {
            $forbidden[] = self::PATH_FIELDS[self::REPOSITORY_PATH_FIELD];
        }

        return $forbidden;
    }

    /**
     * An update that sets a non-remote location_type without a new
     * repository_path turns the stored path into a local one: judge it again.
     */
    private function switchesToLocalOverHostPath(WriteCommand $command): bool
    {
        $payload = $command->getPayload();
        if (!$command instanceof UpdateCommand || !\array_key_exists(self::LOCATION_FIELD, $payload) || \array_key_exists(self::REPOSITORY_PATH_FIELD, $payload)) {
            return false;
        }
        if (\is_string($payload[self::LOCATION_FIELD]) && \in_array($payload[self::LOCATION_FIELD], self::REMOTE_LOCATIONS, true)) {
            return false;
        }
        if ($this->repositoryId($command) === '') {
            return false;
        }
        $stored = $this->connection->fetchOne(
            'SELECT `' . self::REPOSITORY_PATH_FIELD . '` FROM `' . self::REPOSITORY_ENTITY . '` WHERE `id` = :id',
            ['id' => $this->repositoryId($command)]
        );

        return self::pathFieldReachesHost($stored === false ? null : $stored);
    }

    /**
     * Location of the written repository: the payload wins, an update without
     * location_type reads the stored value, an insert without it is local.
     * Anything but exactly sftp or s3 counts as local (fail closed).
     */
    private function isRemoteLocation(WriteCommand $command): bool
    {
        $payload = $command->getPayload();
        if (\array_key_exists(self::LOCATION_FIELD, $payload)) {
            $location = $payload[self::LOCATION_FIELD];
        } elseif ($command instanceof UpdateCommand && $this->repositoryId($command) !== '') {
            $location = $this->connection->fetchOne(
                'SELECT `' . self::LOCATION_FIELD . '` FROM `' . self::REPOSITORY_ENTITY . '` WHERE `id` = :id',
                ['id' => $this->repositoryId($command)]
            );
        } else {
            return false;
        }

        return \is_string($location) && \in_array($location, self::REMOTE_LOCATIONS, true);
    }

    /**
     * Control characters fail closed. The rest is judged after trim() (DAL
     * stores the untrimmed value, Facility trims it before use): empty and
     * relative values without ".." are fine (Facility resolves them against the
     * project dir); relative values with ".." fail closed; absolute values are
     * checked against /host (including "/").
     */
    private static function pathFieldReachesHost(mixed $value): bool
    {
        if ($value === null) {
            return false;
        }
        if (!\is_string($value) || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
            return true;
        }
        $value = trim($value);
        if ($value === '') {
            return false;
        }
        if ($value[0] === '/') {
            return HostPath::isUnderHost($value);
        }

        return \in_array('..', explode('/', $value), true);
    }

    private function violation(string $message, string $propertyPath): ConstraintViolation
    {
        return new ConstraintViolation($message, $message, [], null, $propertyPath, null, null, self::ERROR_CODE);
    }

    private function reachesHost(WriteCommand $command): bool
    {
        $paths = self::hostPaths($command);

        return $paths === null || $paths !== [];
    }

    /**
     * @return list<string>|null backup paths of the payload that reach /host
     *                           (raw); null when the value is undecodable or an
     *                           entry has no string path (fail closed)
     */
    private static function hostPaths(WriteCommand $command): ?array
    {
        $value = $command->getPayload()['backup_paths'] ?? null;
        if ($value === null) {
            return [];
        }
        $entries = \is_string($value) ? json_decode($value, true) : $value;
        if (!\is_array($entries)) {
            return null;
        }
        $paths = [];
        foreach ($entries as $entry) {
            $path = \is_array($entry) ? ($entry['backupPath'] ?? null) : null;
            if (!\is_string($path)) {
                return null;
            }
            if (HostPath::isUnderHost($path)) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * Stored own sources of the capability setups bound to the repositories:
     * backup paths of the entries in the current row (before the write) whose
     * id the setup stored in backup_path_ids. Several setups: union.
     *
     * @param list<WriteCommand> $commands
     *
     * @return array<string, array<string, true>> repository id (binary) => set of trusted paths
     */
    private function setupSourcePaths(array $commands): array
    {
        $ids = $this->repositoryIds($commands);
        if ($ids === []) {
            return [];
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT s.`facility_repository_id` AS `repository_id`, s.`backup_path_ids`, r.`backup_paths`
             FROM `' . self::SETUP_TABLE . '` s
             INNER JOIN `' . self::REPOSITORY_ENTITY . '` r ON r.`id` = s.`facility_repository_id`
             WHERE s.`facility_repository_id` IN (:ids) AND BINARY s.`read_mode` = :readMode',
            ['ids' => $ids, 'readMode' => ReadMode::Capability->value],
            ['ids' => ArrayParameterType::BINARY]
        );
        $trusted = [];
        foreach ($rows as $row) {
            $key = (string) $row['repository_id'];
            $trusted[$key] = ($trusted[$key] ?? []) + array_fill_keys(self::ownedPaths($row['backup_paths'], $row['backup_path_ids']), true);
        }

        return $trusted;
    }

    /** @return list<string> backup paths of the entries whose id is in the owned id list */
    private static function ownedPaths(mixed $entriesJson, mixed $idsJson): array
    {
        $entries = \is_string($entriesJson) ? json_decode($entriesJson, true) : null;
        $ids = \is_string($idsJson) ? json_decode($idsJson, true) : null;
        if (!\is_array($entries) || !\is_array($ids)) {
            return [];
        }
        $paths = [];
        foreach ($entries as $entry) {
            $id = \is_array($entry) ? ($entry['id'] ?? null) : null;
            $path = \is_array($entry) ? ($entry['backupPath'] ?? null) : null;
            if (\is_string($id) && \is_string($path) && \in_array($id, $ids, true)) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * @param list<WriteCommand> $commands
     *
     * @return array<string, true> set of linked repository ids (binary)
     */
    private function linkedRepositoryIds(array $commands): array
    {
        $ids = $this->repositoryIds($commands);
        if ($ids === []) {
            return [];
        }
        $rows = $this->connection->fetchFirstColumn(
            'SELECT `backup_repository_id` FROM `' . SystemBackupDefinition::ENTITY_NAME . '` WHERE `backup_repository_id` IN (:ids)',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::BINARY]
        );

        return array_fill_keys(array_map('strval', $rows), true);
    }

    /**
     * @param list<WriteCommand> $commands
     *
     * @return list<string> non-empty binary repository ids
     */
    private function repositoryIds(array $commands): array
    {
        return array_values(array_filter(array_map(fn (WriteCommand $c): string => $this->repositoryId($c), $commands), static fn (string $id): bool => $id !== ''));
    }

    private function repositoryId(WriteCommand $command): string
    {
        $id = $command->getPrimaryKey()['id'] ?? '';

        return \is_string($id) ? $id : '';
    }
}
