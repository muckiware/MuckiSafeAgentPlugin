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
namespace MuckiSafeAgentPlugin\tests\Support;

use MuckiSafeAgentPlugin\Service\SystemBackup\HostEnvironment;

/**
 * Fake /host and /proc trees for HostEnvironment's constructor seam: the
 * container facts (host mounted, CAP_DAC_READ_SEARCH in CapBnd, NoNewPrivs)
 * without mocking. Call remove() in tearDown.
 */
final class HostEnvironmentFiles
{
    private const CAP_BND_WITH_READ_SEARCH = '000001ffffffffff';
    private const CAP_BND_WITHOUT_READ_SEARCH = '000001fffffffffb';

    private function __construct(private readonly string $root)
    {
    }

    public static function create(bool $hostMounted, bool $readCapability, bool $noNewPrivileges): self
    {
        $root = sys_get_temp_dir() . '/muwa-hostenv-' . bin2hex(random_bytes(6));
        mkdir($root . '/host/etc', 0777, true);
        mkdir($root . '/proc/self', 0777, true);
        if ($hostMounted) {
            file_put_contents($root . '/host/etc/os-release', "ID=debian\n");
        }
        file_put_contents($root . '/proc/self/status', sprintf(
            "Name:\tphp\nCapBnd:\t%s\nNoNewPrivs:\t%d\n",
            $readCapability ? self::CAP_BND_WITH_READ_SEARCH : self::CAP_BND_WITHOUT_READ_SEARCH,
            $noNewPrivileges ? 1 : 0
        ));

        return new self($root);
    }

    /** All conditions of the capability read mode met. */
    public static function capable(): self
    {
        return self::create(true, true, false);
    }

    public function environment(): HostEnvironment
    {
        return new HostEnvironment($this->root . '/host', $this->root . '/proc');
    }

    public function remove(): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }
}
