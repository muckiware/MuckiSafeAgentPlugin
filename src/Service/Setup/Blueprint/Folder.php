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
 * A host folder of the service. `key` is alias-conform and at most 12 chars,
 * so `<shortName>-<key>-readable` stays within the 64-char alias limit.
 * `grantRead` false only checks readability (no ACL), `largeTree` hints that
 * maxEntries should be counted on the host.
 */
final class Folder
{
    public const KEY_MAX_LENGTH = 12;

    /** @param list<string> $requiredRelativePaths */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly bool $recursive,
        public readonly bool $grantRead,
        public readonly array $requiredRelativePaths,
        public readonly bool $largeTree
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'recursive' => $this->recursive,
            'grantRead' => $this->grantRead,
            'requiredRelativePaths' => $this->requiredRelativePaths,
            'largeTree' => $this->largeTree,
        ];
    }
}
