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

/**
 * A save would switch a `capability` setup back to `acl` (its conditions no
 * longer hold) and thereby remove its own `/host` sources from the bound
 * Facility repository. Without the save's explicit `confirmDowngrade` the
 * save stops before any write; the admin shows `sources` and asks first
 * (HTTP 409 `read_mode_downgrade`).
 */
final class ReadModeDowngradeException extends \RuntimeException
{
    public const CODE = 'read_mode_downgrade';

    /** @param list<string> $sources the setup's own backup paths that would be removed (`/host<path>`) */
    public function __construct(
        public readonly string $repositoryId,
        public readonly array $sources
    ) {
        parent::__construct('Saving would switch the setup to read mode acl and remove its /host sources; confirmation required.');
    }
}
