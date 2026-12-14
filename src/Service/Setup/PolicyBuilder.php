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

use MuckiSafeAgentPlugin\Service\Setup\Blueprint\ContainerCommand;
use MuckiSafeAgentPlugin\Service\Setup\Blueprint\Database;
use MuckiSafeAgentPlugin\Service\Setup\Blueprint\Folder;

/**
 * Builds the agent policy of one setup (one file per setup in
 * /etc/mucki-agent/policies/<shortName>.yaml) from validated input. The
 * format authority is agent/internal/primitives/sections.go. Only non-empty
 * sections are emitted, in a fixed order, so the YAML (and its hash) is
 * deterministic.
 */
final class PolicyBuilder
{
    public const POLICY_VERSION = 1;
    public const DEFAULT_MAX_ENTRIES = 100000;
    public const ENDPOINT_TIMEOUT_SECONDS = 120;
    public const ENDPOINT_INTERVAL_SECONDS = 2;
    public const SERVICE_STOP_TIMEOUT_SECONDS = 30;
    public const SERVICE_START_TIMEOUT_SECONDS = 120;
    public const CONTAINER_STOP_TIMEOUT_SECONDS = 60;
    public const CONTAINER_START_TIMEOUT_SECONDS = 120;
    public const DUMP_SUFFIX = '.sql.gz';
    public const DUMP_MODE = '0640';
    public const DUMP_MINIMUM_SIZE = 1;
    public const MARIADB_OPTIONS_FILE = '/etc/mysql/backup.cnf';

    /** @return array<string, mixed> */
    public function build(string $shortName, SetupInput $input): array
    {
        $names = new AliasNames($shortName);
        $sections = [
            'principals' => $this->principals($names, $input->values),
            'services' => $this->services($names, $input->values),
            'containers' => $this->containers($names, $input),
            'commands' => $this->commands($names, $input),
            'paths' => $this->paths($names, $input),
            'destinations' => $this->destinations($names, $input),
            'checks' => $this->checks($names, $input),
            'endpoints' => $this->endpoints($names, $input),
        ];

        return ['version' => self::POLICY_VERSION] + array_filter($sections, static fn (array $entries): bool => $entries !== []);
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, array<string, int>>
     */
    private function principals(AliasNames $names, array $values): array
    {
        return [$names->principal() => ['uid' => self::int($values['principalUid']), 'gid' => self::int($values['principalGid'])]];
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, array<string, mixed>>
     */
    private function services(AliasNames $names, array $values): array
    {
        if (!isset($values['unit'])) {
            return [];
        }

        return [$names->service() => [
            'unit' => self::string($values['unit']),
            'stopTimeoutSeconds' => self::SERVICE_STOP_TIMEOUT_SECONDS,
            'startTimeoutSeconds' => self::SERVICE_START_TIMEOUT_SECONDS,
            'requireEmptyCgroupAfterStop' => true,
        ]];
    }

    /**
     * The app container gets a control block only when the setup stops it;
     * without one the agent refuses docker.container.control.
     *
     * @return array<string, array<string, mixed>>
     */
    private function containers(AliasNames $names, SetupInput $input): array
    {
        $blueprint = $input->blueprint;
        $containers = [];
        if ($blueprint->database->hasDump()) {
            $containers[$names->dbContainer()] = ['name' => self::string($input->values['dbContainer'])];
        }
        if ($blueprint->containerCommand !== null || $blueprint->runtime->stopsContainer()) {
            $containers[$names->appContainer()] = ['name' => self::string($input->values['appContainer'])];
        }
        if ($blueprint->runtime->stopsContainer()) {
            $containers[$names->appContainer()]['control'] = [
                'stopTimeoutSeconds' => self::CONTAINER_STOP_TIMEOUT_SECONDS,
                'startTimeoutSeconds' => self::CONTAINER_START_TIMEOUT_SECONDS,
            ];
        }

        return $containers;
    }

    /** @return array<string, array<string, mixed>> */
    private function commands(AliasNames $names, SetupInput $input): array
    {
        $commands = [];
        $database = $input->blueprint->database;
        if ($database->hasDump()) {
            $commands[$names->dumpCommand()] = [
                'containerAlias' => $names->dbContainer(),
                'argv' => $this->dumpArgv($database, $input->values),
                'timeoutSeconds' => self::int($input->options['defaultTimeoutSeconds']),
            ];
        }
        $command = $input->blueprint->containerCommand;
        if ($command !== null) {
            $commands[$names->containerCommand()] = [
                'containerAlias' => $names->appContainer(),
                'argv' => $command->argv,
                'timeoutSeconds' => $command->timeoutSeconds,
            ];
        }

        return $commands;
    }

    /**
     * Standard dump argv per engine; credentials come from the container
     * (MariaDB/MySQL: read-only mounted options file), never from argv.
     *
     * @param array<string, mixed> $values
     * @return list<string>
     */
    private function dumpArgv(Database $database, array $values): array
    {
        $name = self::string($values['database']);
        if ($database->engine === Database::ENGINE_POSTGRESQL) {
            return ['pg_dump', '--clean', '--if-exists', '--dbname=' . $name, '--username=' . self::string($values['dbUser'])];
        }
        $program = $database->engine === Database::ENGINE_MYSQL ? 'mysqldump' : 'mariadb-dump';

        return [
            $program, '--defaults-extra-file=' . self::MARIADB_OPTIONS_FILE, '--single-transaction', '--quick',
            '--routines', '--triggers', '--events', '--default-character-set=utf8mb4', '--databases', $name,
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private function paths(AliasNames $names, SetupInput $input): array
    {
        $paths = [];
        if ($input->blueprint->database->hasDump() && !$input->blueprint->database->dumpsIntoFolder()) {
            $paths[$names->dumpPath()] = ['root' => self::string($input->values['dumpPath']), 'recursive' => false];
        }
        foreach ($input->blueprint->folders as $folder) {
            $path = ['root' => $this->folderRoot($input, $folder), 'recursive' => $folder->recursive];
            $maxEntries = $this->maxEntries($input, $folder);
            if ($maxEntries !== self::DEFAULT_MAX_ENTRIES) {
                $path['maxEntries'] = $maxEntries;
            }
            self::add($paths, $names->folderPath($folder->key), $path);
        }

        return $paths;
    }

    /** @return array<string, array<string, mixed>> */
    private function destinations(AliasNames $names, SetupInput $input): array
    {
        $database = $input->blueprint->database;
        if (!$database->hasDump()) {
            return [];
        }
        $inFolder = $database->dumpsIntoFolder();

        return [$names->dumpDestination() => [
            'pathAlias' => $inFolder ? $names->folderPath(self::string($database->dumpLocation['folderKey'] ?? null)) : $names->dumpPath(),
            'directory' => $inFolder ? self::string($database->dumpLocation['directory'] ?? null) : '.',
            'prefix' => $names->dumpFilePrefix(),
            'suffix' => self::DUMP_SUFFIX,
            'owner' => self::int($input->values['principalUid']),
            'group' => self::int($input->values['principalGid']),
            'mode' => self::DUMP_MODE,
            'maximumBytes' => self::int($input->options['maximumBytes']),
            'maximumKeep' => self::int($input->options['maximumKeep']),
        ]];
    }

    /**
     * ReadMode::Capability (spec 5.2): every check proves readability with
     * CAP_DAC_READ_SEARCH; the key lives in the root-owned policy, not in the
     * action, because the policy is the security boundary.
     *
     * @return array<string, array<string, mixed>>
     */
    private function checks(AliasNames $names, SetupInput $input): array
    {
        $checks = [];
        foreach ($input->blueprint->folders as $folder) {
            self::add($checks, $names->folderCheck($folder->key), $this->folderCheck($names, $folder));
        }
        $command = $input->blueprint->containerCommand;
        if ($command !== null) {
            self::add($checks, $names->commandOutputCheck(), $this->commandOutputCheck($names, $command));
        }
        if ($input->blueprint->database->hasDump()) {
            self::add($checks, $names->dumpCheck(), [
                'destinationAlias' => $names->dumpDestination(),
                'readableBy' => $names->principal(),
                'minimumSize' => self::DUMP_MINIMUM_SIZE,
            ]);
        }
        if ($input->readMode === ReadMode::Capability) {
            foreach ($checks as $alias => $check) {
                $checks[$alias] = $check + ['readCapability' => PolicyRules::READ_CAPABILITY_DAC_READ_SEARCH];
            }
        }

        return $checks;
    }

    /**
     * A non-empty file created by the current run of the container command.
     *
     * @return array<string, mixed>
     */
    private function commandOutputCheck(AliasNames $names, ContainerCommand $command): array
    {
        return [
            'pathAlias' => $names->folderPath($command->outputFolderKey),
            'readableBy' => $names->principal(),
            'match' => [
                'directory' => $command->outputDirectory,
                'suffix' => $command->outputSuffix,
                'createdByCurrentRun' => true,
                'minimumSize' => self::DUMP_MINIMUM_SIZE,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function folderCheck(AliasNames $names, Folder $folder): array
    {
        $check = ['pathAlias' => $names->folderPath($folder->key), 'readableBy' => $names->principal()];
        if ($folder->recursive && $folder->requiredRelativePaths === []) {
            return $check + ['recursive' => true];
        }

        return $check + ['relativePaths' => $folder->requiredRelativePaths];
    }

    /** @return array<string, array<string, mixed>> */
    private function endpoints(AliasNames $names, SetupInput $input): array
    {
        $healthCheck = $input->blueprint->healthCheck;
        if ($healthCheck === null) {
            return [];
        }
        $endpoint = [
            'url' => self::string($input->values['healthUrl']),
            'expectedStatuses' => $healthCheck->expectedStatuses,
            'allowedIpRanges' => $input->values['allowedIpRanges'],
            'timeoutSeconds' => self::ENDPOINT_TIMEOUT_SECONDS,
            'intervalSeconds' => self::ENDPOINT_INTERVAL_SECONDS,
        ];
        if ($healthCheck->locations !== []) {
            $endpoint['locations'] = $healthCheck->locations;
        }
        if ($healthCheck->jsonFields !== []) {
            $endpoint['jsonFields'] = $healthCheck->jsonFields;
        }

        return [$names->endpoint() => $endpoint];
    }

    private function folderRoot(SetupInput $input, Folder $folder): string
    {
        $folders = $input->values['folders'];

        return self::string(is_array($folders) && is_array($folders[$folder->key] ?? null) ? $folders[$folder->key]['path'] ?? null : null);
    }

    private function maxEntries(SetupInput $input, Folder $folder): int
    {
        $maxEntries = $input->options['maxEntries'] ?? [];

        return is_array($maxEntries) && isset($maxEntries[$folder->key]) ? self::int($maxEntries[$folder->key]) : self::DEFAULT_MAX_ENTRIES;
    }

    /**
     * Adds an entry and refuses to overwrite one: two roles resolving to the
     * same alias (a folder key equal to a reserved role) would otherwise
     * silently drop a path or check from the policy.
     *
     * @param array<string, array<string, mixed>> $section
     * @param array<string, mixed> $entry
     */
    private static function add(array &$section, string $alias, array $entry): void
    {
        if (array_key_exists($alias, $section)) {
            throw new SetupException(SetupException::INVALID_VALUES, sprintf('Policy alias "%s" is defined twice.', $alias), ['policy']);
        }
        $section[$alias] = $entry;
    }

    /** Guards against input that bypassed SetupValuesValidator. */
    private static function string(mixed $value): string
    {
        if (!is_string($value) || $value === '') {
            throw new \LogicException('PolicyBuilder needs validated SetupInput (missing string value).');
        }

        return $value;
    }

    private static function int(mixed $value): int
    {
        if (!is_int($value)) {
            throw new \LogicException('PolicyBuilder needs validated SetupInput (missing integer value).');
        }

        return $value;
    }
}
