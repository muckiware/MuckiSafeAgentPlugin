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
namespace MuckiSafeAgentPlugin\Service\SystemBackup;

/**
 * Environment status for the system backup tab.
 */
final class SystemBackupStatus
{
    public function __construct(private readonly HostEnvironment $environment)
    {
    }

    /**
     * @return array{hostMounted: bool, capability: bool, noNewPrivileges: bool, repositoryMount: bool}
     */
    public function collect(): array
    {
        return [
            'hostMounted' => $this->environment->isHostMounted(),
            'capability' => $this->environment->hasReadCapabilityInBoundingSet(),
            'noNewPrivileges' => $this->environment->hasNoNewPrivileges(),
            'repositoryMount' => $this->environment->isMountPoint(SystemBackupDefaults::BACKUPS_MOUNT),
        ];
    }
}
