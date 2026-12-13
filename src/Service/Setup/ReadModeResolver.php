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

use MuckiSafeAgentPlugin\Service\SystemBackup\HostEnvironment;

/**
 * Spec 5.1: a setup reads with CAP_DAC_READ_SEARCH (`capability`) only when
 * the user confirmed that the agent runs on this host (`values.sameHost`),
 * /host is mounted, the capability is in the bounding set and NoNewPrivs is
 * off; otherwise it uses ACLs (`acl`). The user cannot force a mode.
 */
final class ReadModeResolver
{
    public function __construct(private readonly HostEnvironment $environment)
    {
    }

    /** @param array<mixed> $values raw or normalized setup values */
    public function resolve(array $values): ReadMode
    {
        $capable = ($values['sameHost'] ?? false) === true
            && $this->environment->isHostMounted()
            && $this->environment->hasReadCapabilityInBoundingSet()
            && !$this->environment->hasNoNewPrivileges();

        return $capable ? ReadMode::Capability : ReadMode::Acl;
    }
}
