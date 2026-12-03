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
namespace MuckiSafeAgentPlugin\tests\Unit\Service\SystemBackup;

use MuckiSafeAgentPlugin\Service\SystemBackup\HostEnvironment;
use MuckiSafeAgentPlugin\Service\SystemBackup\SystemBackupDefaults;
use PHPUnit\Framework\TestCase;

final class SystemBackupDefaultsTest extends TestCase
{
    private const FIXED = [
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

    public function testEtcPreset(): void
    {
        $p = $this->defaults(null, null)->forSet('etc', '/etc');
        self::assertSame('Host /etc', $p->name);
        self::assertSame('/host/etc', $p->source);
        self::assertSame([], $p->excludePatterns);
        self::assertSame('30 2 * * *', $p->cronExpression);
        self::assertSame('UTC', $p->timezone);
        self::assertSame([7, 4, 6, 0], [$p->forgetDaily, $p->forgetWeekly, $p->forgetMonthly, $p->forgetYearly]);
        self::assertSame('noneDatabase', $p->backupType);
    }

    public function testVarPresetExcludes(): void
    {
        $p = $this->defaults(null, null)->forSet('var', '/var');
        self::assertSame('Host /var', $p->name);
        self::assertSame('/host/var', $p->source);
        self::assertSame('0 3 * * *', $p->cronExpression);
        self::assertSame([...self::FIXED, '/host/var/backups/muckisafe'], $p->excludePatterns);
    }

    public function testVarPresetDerivesRepositoryMountExclude(): void
    {
        $p = $this->defaults('/var/opt/muckisafe/backup-repos', '/var/opt/muckisafe/restores')
            ->forSet('var', '/var');
        self::assertSame(
            [...self::FIXED, '/host/var/opt/muckisafe/backup-repos', '/host/var/opt/muckisafe/restores'],
            $p->excludePatterns
        );
    }

    public function testVarPresetIgnoresMountOutsideVar(): void
    {
        $p = $this->defaults('/srv/repos', null)->forSet('var', '/var');
        self::assertSame(self::FIXED, $p->excludePatterns);
    }

    public function testVarPresetDeduplicates(): void
    {
        $p = $this->defaults('/var/x', '/var/x')->forSet('var', '/var');
        self::assertSame([...self::FIXED, '/host/var/x'], $p->excludePatterns);
    }

    public function testCustomPreset(): void
    {
        $p = $this->defaults(null, null)->forSet('custom', '/opt/foo');
        self::assertSame('Host /opt/foo', $p->name);
        self::assertSame('/host/opt/foo', $p->source);
        self::assertSame('30 3 * * *', $p->cronExpression);
        self::assertSame([], $p->excludePatterns);
    }

    public function testCustomPresetAllowsSimilarPseudoFsPrefix(): void
    {
        $p = $this->defaults(null, null)->forSet('custom', '/process');
        self::assertSame('/host/process', $p->source);
    }

    public function testCustomPresetDerivesMountExcludesBelowHostPath(): void
    {
        $p = $this->defaults('/srv/muckisafe/backup-repos', '/srv/muckisafe/restores')->forSet('custom', '/srv');
        self::assertSame(['/host/srv/muckisafe/backup-repos', '/host/srv/muckisafe/restores'], $p->excludePatterns);
    }

    public function testCustomPresetExcludesMountAtHostPath(): void
    {
        $p = $this->defaults('/srv/repos', null)->forSet('custom', '/srv/repos');
        self::assertSame(['/host/srv/repos'], $p->excludePatterns);
    }

    public function testCustomPresetIgnoresMountsOutsideHostPath(): void
    {
        $p = $this->defaults('/srv/repos', '/srvx/restores')->forSet('custom', '/srv/data');
        self::assertSame([], $p->excludePatterns);
    }

    public function testCustomPresetFallbackForBackupsMountBelowHostPath(): void
    {
        $p = $this->defaults(null, null)->forSet('custom', '/var/backups');
        self::assertSame(['/host/var/backups/muckisafe'], $p->excludePatterns);
    }

    private function defaults(?string $backups, ?string $restores): SystemBackupDefaults
    {
        $env = $this->createStub(HostEnvironment::class);
        $env->method('mountSourceUnder')->willReturnCallback(
            static fn (string $p): ?string => match ($p) {
                '/var/backups/muckisafe' => $backups,
                '/var/restores/muckisafe' => $restores,
                default => null,
            }
        );
        $env->method('hostname')->willReturn('srv01');

        return new SystemBackupDefaults($env);
    }
}
