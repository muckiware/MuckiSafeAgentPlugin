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
 * marker, updates a marker or a link in muwa_agent_system_backup.
 * Repository, restore and dump paths must never reach /host, for every
 * repository and in every context (marker included). Applies in every scope.
 */
final class SystemBackupHostSourceGuardSubscriber implements EventSubscriberInterface
{
    public const ERROR_CODE = 'MUWA_AGENT_HOST_SOURCE_FORBIDDEN';
    public const VIOLATION_MESSAGE = self::ERROR_CODE . ': Backup paths below /host are reserved for the system backup of MuckiSafe Agent.';
    public const PATH_FIELD_VIOLATION_MESSAGE = self::ERROR_CODE . ': Repository, restore and dump paths must not reach /host.';

    private const REPOSITORY_ENTITY = 'muwa_backup_repository';

    /** storage name => property path */
    private const PATH_FIELDS = [
        'db_dump_path' => '/dbDumpPath',
        'restore_path' => '/restorePath',
        'repository_path' => '/repositoryPath',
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

        $denied = [];
        foreach ($flagged as $index => $command) {
            if ($command instanceof UpdateCommand && isset($linked[$this->repositoryId($command)])) {
                continue;
            }
            $denied[$index] = true;
        }

        return $denied;
    }

    /** @return list<string> property paths of path fields that reach /host */
    private function forbiddenPathFields(WriteCommand $command): array
    {
        $payload = $command->getPayload();
        $forbidden = [];
        foreach (self::PATH_FIELDS as $field => $propertyPath) {
            if (\array_key_exists($field, $payload) && self::pathFieldReachesHost($payload[$field])) {
                $forbidden[] = $propertyPath;
            }
        }

        return $forbidden;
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
        $payload = $command->getPayload();
        if (!\array_key_exists('backup_paths', $payload)) {
            return false;
        }
        $value = $payload['backup_paths'];
        if ($value === null) {
            return false;
        }
        $entries = \is_string($value) ? json_decode($value, true) : $value;
        if (!\is_array($entries)) {
            return true;
        }
        foreach ($entries as $entry) {
            $path = \is_array($entry) ? ($entry['backupPath'] ?? null) : null;
            if (!\is_string($path) || HostPath::isUnderHost($path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<WriteCommand> $commands
     *
     * @return array<string, true> set of linked repository ids (binary)
     */
    private function linkedRepositoryIds(array $commands): array
    {
        $ids = array_values(array_filter(array_map(fn (WriteCommand $c): string => $this->repositoryId($c), $commands), static fn (string $id): bool => $id !== ''));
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

    private function repositoryId(WriteCommand $command): string
    {
        $id = $command->getPrimaryKey()['id'] ?? '';

        return \is_string($id) ? $id : '';
    }
}
