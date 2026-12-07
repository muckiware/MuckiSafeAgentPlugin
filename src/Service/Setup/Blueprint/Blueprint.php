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
 * Validated structure of a setup template (no host values). Built only by
 * BlueprintValidator; toArray() returns the canonical JSON form (optional
 * values omitted when null/empty), which round-trips through the validator.
 */
final class Blueprint
{
    public const VERSION = 1;

    /** @param list<Folder> $folders */
    public function __construct(
        public readonly int $version,
        public readonly Runtime $runtime,
        public readonly Database $database,
        public readonly ?ContainerCommand $containerCommand,
        public readonly array $folders,
        public readonly bool $foldersExtendable,
        public readonly ?HealthCheck $healthCheck = null,
        public readonly ?string $notice = null
    ) {
    }

    public function folder(string $key): ?Folder
    {
        foreach ($this->folders as $folder) {
            if ($folder->key === $key) {
                return $folder;
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = ['version' => $this->version, 'runtime' => $this->runtime->toArray(), 'database' => $this->database->toArray()];
        if ($this->containerCommand !== null) {
            $data['containerCommand'] = $this->containerCommand->toArray();
        }
        $data['folders'] = array_map(static fn (Folder $folder): array => $folder->toArray(), $this->folders);
        $data['foldersExtendable'] = $this->foldersExtendable;
        if ($this->healthCheck !== null) {
            $data['healthCheck'] = $this->healthCheck->toArray();
        }
        if ($this->notice !== null) {
            $data['notice'] = $this->notice;
        }

        return $data;
    }
}
