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
 * A fixed command run inside the service container (Bitwarden: /backup-db.sh)
 * and the output file it must leave in `outputDirectory` of a folder.
 */
final class ContainerCommand
{
    /** @param list<string> $argv */
    public function __construct(
        public readonly array $argv,
        public readonly int $timeoutSeconds,
        public readonly string $outputFolderKey,
        public readonly string $outputDirectory,
        public readonly string $outputSuffix
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'argv' => $this->argv,
            'timeoutSeconds' => $this->timeoutSeconds,
            'outputFolderKey' => $this->outputFolderKey,
            'outputDirectory' => $this->outputDirectory,
            'outputSuffix' => $this->outputSuffix,
        ];
    }
}
