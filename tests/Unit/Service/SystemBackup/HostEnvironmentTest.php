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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HostEnvironmentTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/muwa-hostenv-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/host/etc', 0777, true);
        mkdir($this->root . '/proc/self', 0777, true);
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->root);
    }

    private function env(): HostEnvironment
    {
        return new HostEnvironment($this->root . '/host', $this->root . '/proc');
    }

    /** @return iterable<string, array{?string, string}> */
    public static function hostnames(): iterable
    {
        yield 'trailing newline' => ["srv01\n", 'srv01'];
        yield 'spaces' => ["  srv01 \n", 'srv01'];
        yield 'missing' => [null, ''];
        yield 'inner newline' => ["srv01\nother\n", 'srv01'];
    }

    #[DataProvider('hostnames')]
    public function testHostnameIsTrimmedOrEmpty(?string $content, string $expected): void
    {
        if ($content !== null) {
            file_put_contents($this->root . '/host/etc/hostname', $content);
        }
        self::assertSame($expected, $this->env()->hostname());
    }

    public function testIsHostMounted(): void
    {
        self::assertFalse($this->env()->isHostMounted());
        file_put_contents($this->root . '/host/etc/os-release', "ID=debian\n");
        self::assertTrue($this->env()->isHostMounted());
    }

    /** @return iterable<string, array{string, bool}> */
    public static function capBnd(): iterable
    {
        yield 'bit 2 clear' => ['00000000a80425fb', false];
        yield 'bit 2 set' => ['00000000a80425ff', true];
    }

    #[DataProvider('capBnd')]
    public function testCapabilityBit(string $hex, bool $expected): void
    {
        file_put_contents($this->root . '/proc/self/status', "Name:\tphp\nCapBnd:\t$hex\nNoNewPrivs:\t0\n");
        self::assertSame($expected, $this->env()->hasReadCapabilityInBoundingSet());
        self::assertFalse($this->env()->hasNoNewPrivileges());
    }

    public function testNoNewPrivsAndMissingStatus(): void
    {
        self::assertFalse($this->env()->hasReadCapabilityInBoundingSet());
        self::assertFalse($this->env()->hasNoNewPrivileges());
        file_put_contents($this->root . '/proc/self/status', "CapBnd:\t0000000000000000\nNoNewPrivs:\t1\n");
        self::assertTrue($this->env()->hasNoNewPrivileges());
        self::assertFalse($this->env()->hasReadCapabilityInBoundingSet());
    }

    public function testMountSourceUnder(): void
    {
        $lines = [
            '10 1 8:1 / / rw - ext4 /dev/sda1 rw',
            '20 10 8:1 /var/old /var/backups/muckisafe rw - ext4 /dev/sda1 rw',
            '21 10 8:1 /var/opt/backup\040repos /var/backups/muckisafe rw,noatime shared:1 - ext4 /dev/sda1 rw',
            '22 10 8:1 /srv/r /var/restores/muckisafe rw - ext4 /dev/sda1 rw',
        ];
        file_put_contents($this->root . '/proc/self/mountinfo', implode("\n", $lines) . "\n");
        $env = $this->env();
        self::assertSame('/var/opt/backup repos', $env->mountSourceUnder('/var/backups/muckisafe'));
        self::assertSame('/srv/r', $env->mountSourceUnder('/var/restores/muckisafe'));
        self::assertNull($env->mountSourceUnder('/var/other'));
        self::assertTrue($env->isMountPoint('/var/restores/muckisafe'));
        self::assertFalse($env->isMountPoint('/var/other'));
    }

    public function testMountSourceWithoutMountinfo(): void
    {
        self::assertNull($this->env()->mountSourceUnder('/x'));
        self::assertFalse($this->env()->isMountPoint('/x'));
    }
}
