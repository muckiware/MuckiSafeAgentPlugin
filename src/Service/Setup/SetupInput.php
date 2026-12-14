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

/**
 * Validated and normalized input of a setup. `blueprint` is the effective
 * copy (extended by user-added folders); `values` and `options` contain only
 * the keys the blueprint needs, with option defaults applied.
 *
 * values: appContainer?, dbContainer?, database?, dbUser?, unit?, dumpPath?,
 *   healthUrl?, allowedIpRanges? (list<string>), folders (map key => {path}),
 *   principalUid, principalGid, sameHost.
 * options: keep, maximumKeep, maximumBytes, maxEntries (map folderKey => int),
 *   failOnError, defaultTimeoutSeconds, maxTimeoutSeconds,
 *   widenMode (map folderKey => bool, only effective in ReadMode::Acl).
 * readMode: how the agent gets read access (decided by SetupConfigurator;
 *   no default, every caller states it).
 */
final class SetupInput
{
    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $options
     */
    public function __construct(
        public readonly Blueprint $blueprint,
        public readonly array $values,
        public readonly array $options,
        public readonly ReadMode $readMode
    ) {
    }
}
