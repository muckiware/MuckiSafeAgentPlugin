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
use MuckiSafeAgentPlugin\Service\SystemBackup\SystemBackupStatus;
use PHPUnit\Framework\TestCase;

final class SystemBackupStatusTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/muwa-status-' . bin2hex(random_bytes(6));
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

    public function testCollectReadsEnvironment(): void
    {
        file_put_contents($this->root . '/host/etc/os-release', "ID=test\n");
        file_put_contents($this->root . '/proc/self/status', "CapBnd:\t0000000000000004\nNoNewPrivs:\t0\n");
        file_put_contents(
            $this->root . '/proc/self/mountinfo',
            "36 35 8:1 /srv/backups /var/backups/muckisafe rw - ext4 /dev/sda1 rw\n"
        );

        $status = (new SystemBackupStatus(new HostEnvironment($this->root . '/host', $this->root . '/proc')))->collect();

        self::assertSame(
            ['hostMounted' => true, 'capability' => true, 'noNewPrivileges' => false, 'repositoryMount' => true],
            $status
        );
    }

    public function testCollectReportsMissingEnvironment(): void
    {
        $status = (new SystemBackupStatus(new HostEnvironment($this->root . '/nohost', $this->root . '/noproc')))->collect();

        self::assertSame(
            ['hostMounted' => false, 'capability' => false, 'noNewPrivileges' => false, 'repositoryMount' => false],
            $status
        );
    }
}
