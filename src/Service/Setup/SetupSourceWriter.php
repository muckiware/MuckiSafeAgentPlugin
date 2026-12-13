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
namespace MuckiSafeAgentPlugin\Service\Setup;

use Doctrine\DBAL\Connection;
use MuckiSafeAgentPlugin\Service\Hook\HookConfigurationException;
use MuckiSafeAgentPlugin\Service\SystemBackup\HostPath;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Spec 5.3/5.4: in read mode `capability` the MuckiSafe container reads the
 * setup's data through the read-only host mount, so the setup gives its bound
 * Facility repository `/host<path>` backup paths. The setup owns exactly the
 * entries whose ids it stored (`backup_path_ids`); every other entry is
 * foreign and kept unchanged and in order. Own entries follow with
 * consecutive positions. Writes go through the DAL (Facility's validation
 * and the host source guard run) in a fresh context carrying the
 * SetupWriteContext mark; callers run inside the setup transaction.
 */
final class SetupSourceWriter
{
    private const TABLE = 'muwa_backup_repository';

    /**
     * @param EntityRepository<\MuckiFacilityPlugin\Core\Content\BackupRepository\BackupRepositoryCollection>|null $backupRepositoryRepository null when Facility is inactive
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly ?EntityRepository $backupRepositoryRepository
    ) {
    }

    /**
     * Host paths (without /host) to back up: every blueprint folder
     * (regardless of grantRead) plus an own dump path; a path at or below
     * another one is dropped; sorted.
     *
     * @return list<string>
     */
    public static function sourcePaths(SetupInput $input): array
    {
        $paths = [];
        $folders = is_array($input->values['folders'] ?? null) ? $input->values['folders'] : [];
        foreach ($input->blueprint->folders as $folder) {
            $paths[] = HostPath::normalize((string) ($folders[$folder->key]['path'] ?? ''));
        }
        $database = $input->blueprint->database;
        if ($database->hasDump() && !$database->dumpsIntoFolder()) {
            $paths[] = HostPath::normalize((string) ($input->values['dumpPath'] ?? ''));
        }

        return self::topPaths($paths);
    }

    /**
     * Backup paths (`/host<path>`) of the given own entries, in stored order;
     * empty when the repository is gone or none of them is left.
     *
     * @param list<string> $ownedEntryIds
     * @return list<string>
     */
    public function ownPaths(string $repositoryId, array $ownedEntryIds): array
    {
        $entries = $ownedEntryIds === [] ? null : $this->entries($repositoryId);
        if ($entries === null) {
            return [];
        }
        [, $own] = self::split($entries, $ownedEntryIds);

        return array_values(array_map(static fn (array $entry): string => (string) ($entry['backupPath'] ?? ''), $own));
    }

    /**
     * Replaces the own entries by one entry per host path (an unchanged path
     * keeps its entry id).
     *
     * @param list<string> $hostPaths
     * @param list<string> $ownedEntryIds
     * @return list<string> ids of the own entries now stored
     * @throws HookConfigurationException facility_repository_not_found
     */
    public function write(string $repositoryId, array $hostPaths, array $ownedEntryIds): array
    {
        $entries = $this->entries($repositoryId);
        if ($entries === null) {
            throw new HookConfigurationException(HookConfigurationException::FACILITY_REPOSITORY_NOT_FOUND, 'The Facility repository does not exist.', ['hooks.facilityRepositoryId']);
        }
        [$foreign, $own] = self::split($entries, $ownedEntryIds);
        $ownIdsByPath = array_column($own, 'id', 'backupPath');
        $position = self::nextPosition($foreign);
        $written = [];
        foreach ($hostPaths as $hostPath) {
            $source = HostPath::toSource($hostPath);
            $written[] = ['id' => (string) ($ownIdsByPath[$source] ?? Uuid::randomHex()), 'isDefault' => false, 'backupPath' => $source, 'compress' => true, 'position' => $position++];
        }
        $this->update($repositoryId, [...$foreign, ...$written]);

        return array_column($written, 'id');
    }

    /**
     * Drops the given entries (the own ones, or foreign ones a conversion
     * replaces). Nothing happens when there are none or the repository is gone.
     *
     * @param list<string> $entryIds
     */
    public function remove(string $repositoryId, array $entryIds): void
    {
        $entries = $entryIds === [] ? null : $this->entries($repositoryId);
        if ($entries === null) {
            return;
        }
        [$foreign, $own] = self::split($entries, $entryIds);
        if ($own !== []) {
            $this->update($repositoryId, $foreign);
        }
    }

    /**
     * Current backup path entries of a repository, locked for the running
     * transaction (null: repository missing).
     *
     * @return list<array<mixed>>|null
     */
    public function entries(string $repositoryId): ?array
    {
        $json = $this->connection->fetchOne(
            'SELECT `backup_paths` FROM `' . self::TABLE . '` WHERE `id` = UNHEX(:id) FOR UPDATE',
            ['id' => $repositoryId]
        );
        if ($json === false) {
            return null;
        }
        $entries = $json === null ? [] : json_decode((string) $json, true, 512, JSON_THROW_ON_ERROR);

        return is_array($entries) ? array_values(array_filter($entries, 'is_array')) : [];
    }

    /** @param list<array<mixed>> $entries */
    private function update(string $repositoryId, array $entries): void
    {
        if ($this->backupRepositoryRepository === null) {
            throw new \LogicException('MuckiFacilityPlugin is not available.');
        }
        $context = Context::createDefaultContext();
        SetupWriteContext::mark($context);
        $payload = [['id' => $repositoryId, 'backupPaths' => $entries]];
        $context->scope(Context::SYSTEM_SCOPE, fn (Context $scoped) => $this->backupRepositoryRepository->update($payload, $scoped));
    }

    /**
     * @param list<array<mixed>> $entries
     * @param list<string> $ownedEntryIds
     * @return array{0: list<array<mixed>>, 1: list<array<mixed>>} foreign, own
     */
    private static function split(array $entries, array $ownedEntryIds): array
    {
        $foreign = [];
        $own = [];
        foreach ($entries as $entry) {
            if (in_array($entry['id'] ?? null, $ownedEntryIds, true)) {
                $own[] = $entry;
                continue;
            }
            $foreign[] = $entry;
        }

        return [$foreign, $own];
    }

    /** @param list<array<mixed>> $entries */
    private static function nextPosition(array $entries): int
    {
        $positions = array_map(static fn (array $entry): int => is_numeric($entry['position'] ?? null) ? (int) $entry['position'] : -1, $entries);

        return $positions === [] ? 0 : max($positions) + 1;
    }

    /**
     * @param list<string> $paths normalized absolute paths
     * @return list<string>
     */
    private static function topPaths(array $paths): array
    {
        $paths = array_values(array_unique($paths));
        sort($paths, SORT_STRING);
        $top = [];
        foreach ($paths as $path) {
            $nested = array_filter($top, static fn (string $kept): bool => HostPath::isAtOrBelow($path, $kept));
            if ($nested === []) {
                $top[] = $path;
            }
        }

        return $top;
    }
}
