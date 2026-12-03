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
 * Preset values for the backup sets (applied on create/takeover only).
 */
final readonly class SystemBackupDefaults
{
    private const BACKUP_TYPE = 'noneDatabase';
    private const FIXED_VAR_EXCLUDES = [
        '/host/var/lib/docker',
        '/host/var/lib/containerd',
        '/host/var/lib/lxcfs',
        '/host/var/lib/snapd/snaps',
        '/host/var/snap',
        '/host/var/cache',
        '/host/var/tmp',
        '/host/var/crash',
        '/host/var/lib/apt/lists',
        '/host/var/lib/mucki-agent/wakeup',
        '/host/var/lib/mysql',
        '/host/var/lib/postgresql',
    ];
    public const BACKUPS_MOUNT = '/var/backups/muckisafe';
    private const RESTORES_MOUNT = '/var/restores/muckisafe';

    public function __construct(private HostEnvironment $environment)
    {
    }

    public function forSet(string $setKey, string $hostPath): SystemBackupPreset
    {
        $path = HostPath::normalize($hostPath);

        return match ($setKey) {
            'etc' => $this->preset('Host /etc', $path, [], '30 2 * * *'),
            'var' => $this->preset('Host /var', $path, array_values(array_unique([...self::FIXED_VAR_EXCLUDES, ...$this->mountExcludes($path)])), '0 3 * * *'),
            default => $this->preset('Host ' . $path, $path, $this->mountExcludes($path), '30 3 * * *'),
        };
    }

    /** @param list<string> $excludes */
    private function preset(string $name, string $path, array $excludes, string $cron): SystemBackupPreset
    {
        return new SystemBackupPreset(
            $name,
            HostPath::toSource($path),
            $excludes,
            $cron,
            'UTC',
            7,
            4,
            6,
            0,
            $this->environment->hostname(),
            self::BACKUP_TYPE,
        );
    }

    /**
     * Excludes for the host sources of the repository and restore mounts that
     * lie at or below $hostPath. Without a separate repository mount the
     * repositories live under /var/backups/muckisafe on the host (fallback).
     *
     * @return list<string>
     */
    private function mountExcludes(string $hostPath): array
    {
        $backups = $this->environment->mountSourceUnder(self::BACKUPS_MOUNT);
        $restores = $this->environment->mountSourceUnder(self::RESTORES_MOUNT);

        $excludes = [];
        foreach ([$backups ?? self::BACKUPS_MOUNT, $restores] as $root) {
            if ($root !== null && HostPath::isAtOrBelow($root, $hostPath)) {
                $excludes[] = HostPath::HOST_ROOT . $root;
            }
        }

        return array_values(array_unique($excludes));
    }
}
