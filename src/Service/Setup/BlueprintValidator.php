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

use MuckiSafeAgentPlugin\Service\Setup\Blueprint\Blueprint;
use MuckiSafeAgentPlugin\Service\Setup\Blueprint\ContainerCommand;
use MuckiSafeAgentPlugin\Service\Setup\Blueprint\Database;
use MuckiSafeAgentPlugin\Service\Setup\Blueprint\FieldReader;
use MuckiSafeAgentPlugin\Service\Setup\Blueprint\Folder;
use MuckiSafeAgentPlugin\Service\Setup\Blueprint\HealthCheck;
use MuckiSafeAgentPlugin\Service\Setup\Blueprint\Runtime;

/**
 * Validates the structure of a setup template (spec §5.2) and builds the
 * typed Blueprint. Field errors are collected first; the cross-field rules
 * run only on a structurally valid blueprint. Rejections are
 * SetupException(INVALID_BLUEPRINT) with the dotted field paths.
 */
final class BlueprintValidator
{
    /** Default database/user names; the host values are checked again later. */
    public const DATABASE_IDENTIFIER_PATTERN = '/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,62}$/D';
    public const LABEL_MAX_LENGTH = 255;
    public const NOTICE_MAX_LENGTH = 2000;
    public const MAX_RELATIVE_PATHS = 64;
    public const MAX_EXPECTED_STATUSES = 16;
    public const HTTP_PATH_MAX_LENGTH = 2048;

    private const KEYS = ['version', 'runtime', 'database', 'containerCommand', 'folders', 'foldersExtendable', 'healthCheck', 'notice'];
    private const RUNTIME_KEYS = ['kind', 'stopDuringBackup', 'defaultUnit'];
    private const DATABASE_KEYS = ['engine', 'defaultDatabase', 'defaultUser', 'dumpLocation'];
    private const COMMAND_KEYS = ['argv', 'timeoutSeconds', 'outputFolderKey', 'outputDirectory', 'outputSuffix'];
    private const FOLDER_KEYS = ['key', 'label', 'recursive', 'grantRead', 'requiredRelativePaths', 'largeTree'];
    private const HEALTH_KEYS = ['phase', 'defaultPath', 'expectedStatuses', 'locations', 'jsonFields'];

    /** @param array<mixed> $raw the `blueprint` object of a template */
    public function validate(array $raw): Blueprint
    {
        $reader = new FieldReader();
        $reader->rejectUnknown($raw, self::KEYS, '');
        if (($raw['version'] ?? null) !== Blueprint::VERSION) {
            $reader->fail('version');
        }
        $runtime = $this->runtime($reader, $raw);
        $database = $this->database($reader, $raw);
        $command = $this->containerCommand($reader, $raw);
        $folders = $this->folders($reader, $raw);
        $extendable = $reader->bool($raw, 'foldersExtendable', '');
        $healthCheck = $this->healthCheck($reader, $raw);
        $notice = $reader->string($raw, 'notice', '', self::isText(self::NOTICE_MAX_LENGTH), false);
        if ($reader->errorCount() > 0 || $runtime === null || $database === null || $folders === null || $extendable === null) {
            throw SetupException::invalidBlueprint($reader->errors());
        }
        $blueprint = new Blueprint(Blueprint::VERSION, $runtime, $database, $command, $folders, $extendable, $healthCheck, $notice);
        $this->checkCrossRules($blueprint);

        return $blueprint;
    }

    /** @param array<mixed> $raw */
    private function runtime(FieldReader $reader, array $raw): ?Runtime
    {
        $data = $reader->object($raw, 'runtime', '', self::RUNTIME_KEYS);
        if ($data === null) {
            return null;
        }
        $before = $reader->errorCount();
        $kind = $reader->string($data, 'kind', 'runtime', static fn (string $value): bool => in_array($value, Runtime::KINDS, true));
        $stop = $reader->bool($data, 'stopDuringBackup', 'runtime');
        $unit = $reader->string($data, 'defaultUnit', 'runtime', PolicyRules::isUnit(...), false);
        if ($kind !== Runtime::KIND_SYSTEMD && array_key_exists('defaultUnit', $data)) {
            $reader->fail('runtime.defaultUnit');
        }
        if ($kind === Runtime::KIND_NONE && $stop === true) {
            $reader->fail('runtime.stopDuringBackup');
        }
        if ($reader->errorCount() > $before || $kind === null || $stop === null) {
            return null;
        }

        return new Runtime($kind, $stop, $unit);
    }

    /** @param array<mixed> $raw */
    private function database(FieldReader $reader, array $raw): ?Database
    {
        $data = $reader->object($raw, 'database', '', self::DATABASE_KEYS);
        if ($data === null) {
            return null;
        }
        $engine = $reader->string($data, 'engine', 'database', static fn (string $value): bool => in_array($value, Database::ENGINES, true));
        if ($engine === Database::ENGINE_NONE) {
            foreach (['defaultDatabase', 'defaultUser', 'dumpLocation'] as $key) {
                if (array_key_exists($key, $data)) {
                    $reader->fail('database.' . $key);
                }
            }

            return new Database($engine);
        }
        $isIdentifier = static fn (string $value): bool => preg_match(self::DATABASE_IDENTIFIER_PATTERN, $value) === 1;
        $name = $reader->string($data, 'defaultDatabase', 'database', $isIdentifier, false);
        $user = $reader->string($data, 'defaultUser', 'database', $isIdentifier, false);
        $dumpLocation = $this->dumpLocation($reader, $data);
        if ($engine === null || $dumpLocation === null) {
            return null;
        }

        return new Database($engine, $name, $user, $dumpLocation);
    }

    /**
     * @param array<mixed> $database
     * @return array{kind: string, folderKey?: string, directory?: string}|null
     */
    private function dumpLocation(FieldReader $reader, array $database): ?array
    {
        $prefix = 'database.dumpLocation';
        $data = $reader->object($database, 'dumpLocation', 'database', ['kind', 'folderKey', 'directory']);
        if ($data === null) {
            return null;
        }
        $isKind = static fn (string $value): bool => in_array($value, [Database::DUMP_OWN, Database::DUMP_FOLDER], true);
        $kind = $reader->string($data, 'kind', $prefix, $isKind);
        if ($kind === Database::DUMP_OWN) {
            $reader->rejectUnknown($data, ['kind'], $prefix);

            return ['kind' => $kind];
        }
        if ($kind === null) {
            return null;
        }
        $folderKey = $reader->string($data, 'folderKey', $prefix, PolicyRules::isFolderKey(...));
        $directory = $reader->string($data, 'directory', $prefix, PolicyRules::isRelativePath(...));
        if ($folderKey === null || $directory === null) {
            return null;
        }

        return ['kind' => $kind, 'folderKey' => $folderKey, 'directory' => $directory];
    }

    /** @param array<mixed> $raw */
    private function containerCommand(FieldReader $reader, array $raw): ?ContainerCommand
    {
        $data = $reader->object($raw, 'containerCommand', '', self::COMMAND_KEYS, false);
        if ($data === null) {
            return null;
        }
        $prefix = 'containerCommand';
        $argv = $reader->list($data, 'argv', $prefix);
        if ($argv !== null && PolicyRules::argvError($argv) !== null) {
            $reader->fail($prefix . '.argv');
            $argv = null;
        }
        $timeout = $reader->int($data, 'timeoutSeconds', $prefix, 1, PolicyRules::MAX_TIMEOUT_SECONDS);
        $folderKey = $reader->string($data, 'outputFolderKey', $prefix, PolicyRules::isFolderKey(...));
        $directory = $reader->string($data, 'outputDirectory', $prefix, PolicyRules::isRelativePath(...));
        $suffix = $reader->string($data, 'outputSuffix', $prefix, PolicyRules::isFileSuffix(...));
        if ($argv === null || $timeout === null || $folderKey === null || $directory === null || $suffix === null) {
            return null;
        }

        /** @var list<string> $argv checked by argvError() */
        return new ContainerCommand($argv, $timeout, $folderKey, $directory, $suffix);
    }

    /**
     * @param array<mixed> $raw
     * @return list<Folder>|null
     */
    private function folders(FieldReader $reader, array $raw): ?array
    {
        $items = $reader->list($raw, 'folders', '');
        if ($items === null) {
            return null;
        }
        $folders = [];
        $keys = [];
        foreach (array_keys($items) as $index) {
            $folder = $this->folder($reader, $items, $index);
            if ($folder === null) {
                continue;
            }
            if (in_array($folder->key, $keys, true)) {
                $reader->fail('folders.' . $index . '.key');
            }
            $keys[] = $folder->key;
            $folders[] = $folder;
        }

        return count($folders) === count($items) ? $folders : null;
    }

    /** @param list<mixed> $items */
    private function folder(FieldReader $reader, array $items, int $index): ?Folder
    {
        $data = $reader->object($items, $index, 'folders', self::FOLDER_KEYS);
        if ($data === null) {
            return null;
        }
        $prefix = 'folders.' . $index;
        $key = $reader->string($data, 'key', $prefix, PolicyRules::isFolderKey(...));
        $label = $reader->string($data, 'label', $prefix, self::isText(self::LABEL_MAX_LENGTH));
        $recursive = $reader->bool($data, 'recursive', $prefix);
        $grantRead = $reader->bool($data, 'grantRead', $prefix);
        $paths = $this->relativePaths($reader, $data, $prefix);
        $largeTree = $reader->bool($data, 'largeTree', $prefix);
        if ($recursive === false && $paths === []) {
            $reader->fail($prefix . '.recursive');

            return null;
        }
        if ($key === null || $label === null || $recursive === null || $grantRead === null || $paths === null || $largeTree === null) {
            return null;
        }

        return new Folder($key, $label, $recursive, $grantRead, $paths, $largeTree);
    }

    /**
     * @param array<mixed> $folder
     * @return list<string>|null
     */
    private function relativePaths(FieldReader $reader, array $folder, string $prefix): ?array
    {
        $paths = $reader->list($folder, 'requiredRelativePaths', $prefix);
        if ($paths === null) {
            return null;
        }
        foreach ($paths as $path) {
            if (count($paths) > self::MAX_RELATIVE_PATHS || !is_string($path) || !PolicyRules::isRelativePath($path)) {
                $reader->fail($prefix . '.requiredRelativePaths');

                return null;
            }
        }

        /** @var list<string> $paths */
        return $paths;
    }

    /** @param array<mixed> $raw */
    private function healthCheck(FieldReader $reader, array $raw): ?HealthCheck
    {
        $data = $reader->object($raw, 'healthCheck', '', self::HEALTH_KEYS, false);
        if ($data === null) {
            return null;
        }
        $prefix = 'healthCheck';
        $phase = $reader->string($data, 'phase', $prefix, static fn (string $value): bool => in_array($value, HealthCheck::PHASES, true));
        $path = $reader->string($data, 'defaultPath', $prefix, self::isHttpPath(...));
        $statuses = $this->expectedStatuses($reader, $data);
        $locations = $this->locations($reader, $data, $statuses ?? []);
        $jsonFields = $this->jsonFields($reader, $data);
        if ($phase === null || $path === null || $statuses === null || $locations === null || $jsonFields === null) {
            return null;
        }

        return new HealthCheck($phase, $path, $statuses, $locations, $jsonFields);
    }

    /**
     * Unique, ascending HTTP statuses, 1 to 16 of them.
     *
     * @param array<mixed> $healthCheck
     * @return list<int>|null
     */
    private function expectedStatuses(FieldReader $reader, array $healthCheck): ?array
    {
        $statuses = $reader->list($healthCheck, 'expectedStatuses', 'healthCheck');
        if ($statuses === null) {
            return null;
        }
        $valid = $statuses !== [] && count($statuses) <= self::MAX_EXPECTED_STATUSES;
        $previous = 99;
        foreach ($statuses as $status) {
            $valid = $valid && is_int($status) && $status > $previous && $status <= 599;
            $previous = is_int($status) ? $status : 600;
        }
        if (!$valid) {
            $reader->fail('healthCheck.expectedStatuses');

            return null;
        }

        /** @var list<int> $statuses */
        return $statuses;
    }

    /**
     * Redirect targets per expected status: same-origin absolute paths.
     *
     * @param array<mixed> $healthCheck
     * @param list<int> $statuses
     * @return array<int, string>|null
     */
    private function locations(FieldReader $reader, array $healthCheck, array $statuses): ?array
    {
        $locations = $reader->map($healthCheck, 'locations', 'healthCheck');
        if ($locations === null) {
            return null;
        }
        foreach ($locations as $status => $location) {
            if (!in_array($status, $statuses, true) || !is_string($location) || !self::isHttpPath($location)) {
                $reader->fail('healthCheck.locations');

                return null;
            }
        }

        /** @var array<int, string> $locations */
        return $locations;
    }

    /**
     * @param array<mixed> $healthCheck
     * @return array<string, string|int|bool>|null
     */
    private function jsonFields(FieldReader $reader, array $healthCheck): ?array
    {
        $fields = $reader->map($healthCheck, 'jsonFields', 'healthCheck');
        if ($fields === null) {
            return null;
        }
        foreach ($fields as $name => $value) {
            if (!is_string($name) || $name === '' || strlen($name) > 256 || !(is_string($value) || is_int($value) || is_bool($value))) {
                $reader->fail('healthCheck.jsonFields');

                return null;
            }
        }

        /** @var array<string, string|int|bool> $fields */
        return $fields;
    }

    private function checkCrossRules(Blueprint $blueprint): void
    {
        $fields = [];
        if ($blueprint->healthCheck?->phase === HealthCheck::PHASE_FINALLY && !$blueprint->runtime->stopDuringBackup) {
            $fields[] = 'healthCheck.phase';
        }
        $dumpFolderKey = $blueprint->database->dumpLocation['folderKey'] ?? null;
        if ($dumpFolderKey !== null && $blueprint->folder($dumpFolderKey) === null) {
            $fields[] = 'database.dumpLocation.folderKey';
        }
        $command = $blueprint->containerCommand;
        if ($command !== null && $blueprint->folder($command->outputFolderKey) === null) {
            $fields[] = 'containerCommand.outputFolderKey';
        }
        array_push($fields, ...$this->noRuntimeFields($blueprint));
        $doesSomething = $blueprint->database->hasDump() || $command !== null
            || $blueprint->folders !== [] || $blueprint->runtime->stopDuringBackup;
        if (!$doesSomething) {
            $fields[] = 'blueprint';
        }
        if ($fields !== []) {
            throw SetupException::invalidBlueprint($fields);
        }
    }

    /**
     * Without service control there is no container for a command or a
     * dump: such a blueprint only backs up folders.
     *
     * @return list<string>
     */
    private function noRuntimeFields(Blueprint $blueprint): array
    {
        if (!$blueprint->runtime->isNone()) {
            return [];
        }
        $fields = [];
        if ($blueprint->database->engine !== Database::ENGINE_NONE) {
            $fields[] = 'database.engine';
        }
        if ($blueprint->containerCommand !== null) {
            $fields[] = 'containerCommand';
        }

        return $fields;
    }

    /** Same-origin absolute HTTP path (no `//`, backslash, fragment, whitespace or control character). */
    private static function isHttpPath(string $value): bool
    {
        return str_starts_with($value, '/') && !str_starts_with($value, '//') && strlen($value) <= self::HTTP_PATH_MAX_LENGTH
            && mb_check_encoding($value, 'UTF-8') && preg_match('/[\x00-\x20\x7f\\\\#]/', $value) !== 1;
    }

    /** @return \Closure(string): bool */
    private static function isText(int $maximumLength): \Closure
    {
        return static fn (string $value): bool => trim($value) !== '' && mb_check_encoding($value, 'UTF-8')
            && mb_strlen($value) <= $maximumLength;
    }
}
