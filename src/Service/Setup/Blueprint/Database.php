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
namespace MuckiSafeAgentPlugin\Service\Setup\Blueprint;

/**
 * The database dumped through the container (`engine` none: no dump).
 * `dumpLocation` is `['kind' => 'own']` (an own dump folder) or
 * `['kind' => 'folder', 'folderKey' => ..., 'directory' => ...]` (a
 * directory below one of the blueprint folders); empty for engine none.
 */
final class Database
{
    public const ENGINE_NONE = 'none';
    public const ENGINE_MARIADB = 'mariadb';
    public const ENGINE_MYSQL = 'mysql';
    public const ENGINE_POSTGRESQL = 'postgresql';
    public const ENGINES = [self::ENGINE_NONE, self::ENGINE_MARIADB, self::ENGINE_MYSQL, self::ENGINE_POSTGRESQL];

    public const DUMP_OWN = 'own';
    public const DUMP_FOLDER = 'folder';

    /** @param array{kind?: string, folderKey?: string, directory?: string} $dumpLocation */
    public function __construct(
        public readonly string $engine,
        public readonly ?string $defaultDatabase = null,
        public readonly ?string $defaultUser = null,
        public readonly array $dumpLocation = []
    ) {
    }

    public function hasDump(): bool
    {
        return $this->engine !== self::ENGINE_NONE;
    }

    public function dumpsIntoFolder(): bool
    {
        return ($this->dumpLocation['kind'] ?? null) === self::DUMP_FOLDER;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = ['engine' => $this->engine];
        if ($this->defaultDatabase !== null) {
            $data['defaultDatabase'] = $this->defaultDatabase;
        }
        if ($this->defaultUser !== null) {
            $data['defaultUser'] = $this->defaultUser;
        }
        if ($this->dumpLocation !== []) {
            $data['dumpLocation'] = $this->dumpLocation;
        }

        return $data;
    }
}
