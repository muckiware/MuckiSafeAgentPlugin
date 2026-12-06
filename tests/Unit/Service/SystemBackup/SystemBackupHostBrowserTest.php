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

use MuckiSafeAgentPlugin\Exception\SystemBackupException;
use MuckiSafeAgentPlugin\Service\SystemBackup\SystemBackupHostBrowser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SystemBackupHostBrowserTest extends TestCase
{
    private string $base;
    private string $hostRoot;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/muwa-host-browser-' . bin2hex(random_bytes(4));
        $this->hostRoot = $this->base . '/host';
        foreach (['/host/etc/nginx', '/host/opt/app', '/host/.hidden', '/outside/secret'] as $dir) {
            mkdir($this->base . $dir, 0777, true);
        }
        touch($this->hostRoot . '/etc/hostname');
        symlink('opt', $this->hostRoot . '/inside-link');
        symlink($this->base . '/outside', $this->hostRoot . '/escape-link');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->base));
    }

    public function testListsRootInHostView(): void
    {
        $listing = (new SystemBackupHostBrowser($this->hostRoot))->listDirectories(null);

        self::assertSame('/', $listing['path']);
        self::assertNull($listing['parent']);
        self::assertSame(['.hidden', 'escape-link', 'etc', 'inside-link', 'opt'], array_column($listing['directories'], 'name'));
        self::assertSame('/etc', $listing['directories'][2]['path']);
        self::assertTrue($listing['directories'][0]['hidden']);
        self::assertFalse($listing['truncated']);
    }

    public function testListsSubdirectoryWithParentAndOnlyDirectories(): void
    {
        $listing = (new SystemBackupHostBrowser($this->hostRoot))->listDirectories('/etc/');

        self::assertSame('/etc', $listing['path']);
        self::assertSame('/', $listing['parent']);
        self::assertSame([['name' => 'nginx', 'path' => '/etc/nginx', 'readable' => true, 'hidden' => false, 'link' => false]], $listing['directories']);
    }

    public function testFallsBackToNearestExistingDirectory(): void
    {
        $listing = (new SystemBackupHostBrowser($this->hostRoot))->listDirectories('/opt/app/not/there');

        self::assertSame('/opt/app', $listing['path']);
    }

    public function testSymlinkLeavingTheHostMountIsNotBrowsable(): void
    {
        $browser = new SystemBackupHostBrowser($this->hostRoot);
        $byName = array_column($browser->listDirectories('/')['directories'], null, 'name');

        self::assertTrue($byName['inside-link']['link']);
        self::assertTrue($byName['inside-link']['readable']);
        self::assertTrue($byName['escape-link']['link']);
        self::assertFalse($byName['escape-link']['readable']);

        $this->expectException(SystemBackupException::class);
        $browser->listDirectories('/escape-link/secret');
    }

    /** @return iterable<string, array{string}> */
    public static function invalidPaths(): iterable
    {
        yield 'relative' => ['etc'];
        yield 'dotdot' => ['/etc/../..'];
        yield 'dot' => ['/./etc'];
        yield 'control char' => ["/etc\n"];
        yield 'too long' => ['/' . str_repeat('a', 5000)];
    }

    #[DataProvider('invalidPaths')]
    public function testRejectsInvalidPaths(string $path): void
    {
        try {
            (new SystemBackupHostBrowser($this->hostRoot))->listDirectories($path);
            self::fail('Expected exception for ' . $path);
        } catch (SystemBackupException $exception) {
            self::assertSame(SystemBackupException::INVALID_INPUT, $exception->getErrorCode());
        }
    }

    public function testMissingHostMountIsReported(): void
    {
        try {
            (new SystemBackupHostBrowser($this->base . '/missing'))->listDirectories('/');
            self::fail('Expected exception');
        } catch (SystemBackupException $exception) {
            self::assertSame(SystemBackupException::HOST_NOT_MOUNTED, $exception->getErrorCode());
        }
    }
}
