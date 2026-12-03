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

use MuckiSafeAgentPlugin\Service\SystemBackup\HostPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HostPathTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function hostVariants(): iterable
    {
        yield 'host' => ['/host'];
        yield 'host slash' => ['/host/'];
        yield 'double slash' => ['/host//etc'];
        yield 'dotdot inside' => ['/host/../host/etc'];
        yield 'dotdot into host' => ['/x/../host/etc'];
        yield 'relative dotdot' => ['../../host/etc'];
        yield 'relative host' => ['host/etc'];
        yield 'empty' => [''];
        yield 'root' => ['/'];
        yield 'control char' => ["/host/etc\n"];
        yield 'too long under host' => ['/host/' . str_repeat('a', 300)];
    }

    #[DataProvider('hostVariants')]
    public function testRejectsHostPathVariants(string $path): void
    {
        self::assertTrue(HostPath::isUnderHost($path));
    }

    /** @return iterable<string, array{string}> */
    public static function similar(): iterable
    {
        yield 'hostfoo' => ['/hostfoo'];
        yield 'var host' => ['/var/host'];
        yield 'web files' => ['/var/www/html/files'];
    }

    #[DataProvider('similar')]
    public function testAllowsSimilarPrefix(string $path): void
    {
        self::assertFalse(HostPath::isUnderHost($path));
    }

    /** @return iterable<string, array{string}> */
    public static function invalid(): iterable
    {
        yield 'root' => ['/'];
        yield 'root dots' => ['/a/..'];
        yield 'relative' => ['etc/foo'];
        yield 'empty' => [''];
        yield 'control char' => ["/etc/fo\no"];
        yield 'nul' => ["/etc/\0"];
        yield 'too long' => ['/' . str_repeat('a', 255)];
    }

    #[DataProvider('invalid')]
    public function testNormalizeRejectsRootAndRelative(string $path): void
    {
        $this->expectException(\InvalidArgumentException::class);
        HostPath::normalize($path);
    }

    public function testNormalizeResolvesPaths(): void
    {
        self::assertSame('/etc/foo', HostPath::normalize('//etc/./bar/../foo/'));
        self::assertSame(255, strlen(HostPath::normalize('/' . str_repeat('a', 254))));
    }

    public function testToSource(): void
    {
        self::assertSame('/host/opt/foo', HostPath::toSource('/opt/foo'));
        self::assertSame('/host/etc', HostPath::toSource('/etc/'));
    }
}
