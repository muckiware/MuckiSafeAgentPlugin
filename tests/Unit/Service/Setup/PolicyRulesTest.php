<?php declare(strict_types=1);
/**
 * MuckiSafeAgentPlugin
 * @category SW6 Plugin
 * @package MuckiSafeAgent
 * @copyright Copyright (c) 2026 by Muckiware
 * @license MIT
 * @author Muckiware
 */

namespace MuckiSafeAgentPlugin\tests\Unit\Service\Setup;

use MuckiSafeAgentPlugin\Service\Setup\PolicyRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The PHP mirror of the Go policy rules (agent/internal/primitives/sections.go,
 * agent/internal/executor/process_unix.go).
 */
final class PolicyRulesTest extends TestCase
{
    #[DataProvider('folderKeyCases')]
    public function testIsFolderKey(string $value, bool $expected): void
    {
        self::assertSame($expected, PolicyRules::isFolderKey($value));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function folderKeyCases(): iterable
    {
        yield 'simple' => ['data', true];
        yield 'twelve chars' => ['abcdefghijkl', true];
        yield 'thirteen chars' => ['abcdefghijklm', false];
        yield 'uppercase' => ['Data', false];
        yield 'empty' => ['', false];
        foreach (PolicyRules::RESERVED_FOLDER_KEYS as $reserved) {
            yield 'reserved ' . $reserved => [$reserved, false];
        }
        yield 'not reserved dumpster' => ['dumpster', true];
    }

    #[DataProvider('aliasCases')]
    public function testIsAlias(string $value, bool $expected): void
    {
        self::assertSame($expected, PolicyRules::isAlias($value));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function aliasCases(): iterable
    {
        yield 'simple' => ['nextcloud', true];
        yield 'with dashes' => ['nextcloud-db-dumps', true];
        yield 'digits after letter' => ['cloud2', true];
        yield '64 chars' => ['a' . str_repeat('b', 63), true];
        yield '65 chars' => ['a' . str_repeat('b', 64), false];
        yield 'empty' => ['', false];
        yield 'leading digit' => ['2cloud', false];
        yield 'uppercase' => ['Nextcloud', false];
        yield 'double dash' => ['next--cloud', false];
        yield 'trailing dash' => ['nextcloud-', false];
        yield 'underscore' => ['next_cloud', false];
    }

    #[DataProvider('shortNameCases')]
    public function testIsShortName(string $value, bool $expected): void
    {
        self::assertSame($expected, PolicyRules::isShortName($value));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function shortNameCases(): iterable
    {
        yield 'simple' => ['nextcloud', true];
        yield '40 chars' => ['a' . str_repeat('b', 39), true];
        yield '41 chars' => ['a' . str_repeat('b', 40), false];
        yield 'not an alias' => ['Cloud', false];
        yield 'empty' => ['', false];
    }

    #[DataProvider('absolutePathCases')]
    public function testIsCleanAbsolutePath(string $value, bool $expected): void
    {
        self::assertSame($expected, PolicyRules::isCleanAbsolutePath($value));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function absolutePathCases(): iterable
    {
        yield 'clean' => ['/srv/x', true];
        yield 'deep' => ['/srv/nextcloud/html/config', true];
        yield 'dot in name' => ['/srv/.hidden/x.y', true];
        yield 'newline' => ["/srv/x\ny", false];
        yield 'carriage return' => ["/srv/x\ry", false];
        yield 'tab' => ["/srv/x\ty", false];
        yield 'nul' => ["/srv/x\0y", false];
        yield 'del' => ["/srv/x\x7fy", false];
        yield 'c1 control' => ["/srv/x\u{0085}y", false];
        yield 'line separator' => ["/srv/x\u{2028}y", false];
        yield 'paragraph separator' => ["/srv/x\u{2029}y", false];
        yield 'umlaut' => ['/srv/ü', true];
        yield 'trailing slash' => ['/srv/x/', false];
        yield 'double slash' => ['/srv//x', false];
        yield 'dotdot segment' => ['/srv/../x', false];
        yield 'dot segment' => ['/srv/./x', false];
        yield 'root' => ['/', false];
        yield 'relative' => ['srv/x', false];
        yield 'empty' => ['', false];
        yield 'invalid utf8' => ["/srv/\xff", false];
    }

    #[DataProvider('relativePathCases')]
    public function testIsRelativePath(string $value, bool $expected): void
    {
        self::assertSame($expected, PolicyRules::isRelativePath($value));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function relativePathCases(): iterable
    {
        yield 'dot alone' => ['.', true];
        yield 'file' => ['config.php', true];
        yield 'nested' => ['bwdata/mssql/backups', true];
        yield 'empty' => ['', false];
        yield 'absolute' => ['/x', false];
        yield 'dotdot' => ['a/../b', false];
        yield 'dot segment' => ['./a', false];
        yield 'trailing slash' => ['a/', false];
        yield 'double slash' => ['a//b', false];
        yield 'backslash' => ['a\\b', false];
        yield 'control char' => ["a\nb", false];
        yield 'delete char' => ["a\x7fb", false];
        yield 'too long' => [str_repeat('a', 4097), false];
    }

    #[DataProvider('containerNameCases')]
    public function testIsContainerName(string $value, bool $expected): void
    {
        self::assertSame($expected, PolicyRules::isContainerName($value));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function containerNameCases(): iterable
    {
        yield 'compose name' => ['nextcloud-db-1', true];
        yield 'underscore' => ['immich_postgres', true];
        yield 'dot' => ['web.1', true];
        yield 'hex only' => ['a1b2c3', false];
        yield 'digits only (hex)' => ['123', false];
        yield 'uppercase hex is no id' => ['A1B2C3', true];
        yield 'leading dash' => ['-db', false];
        yield 'slash' => ['/db', false];
        yield 'empty' => ['', false];
        yield '128 chars' => ['x' . str_repeat('y', 127), true];
        yield '129 chars' => ['x' . str_repeat('y', 128), false];
    }

    /** @param list<string> $argv */
    #[DataProvider('argvCases')]
    public function testArgvError(array $argv, bool $valid): void
    {
        $error = PolicyRules::argvError($argv);
        if ($valid) {
            self::assertNull($error);

            return;
        }
        self::assertIsString($error);
        self::assertNotSame('', $error);
    }

    /** @return iterable<string, array{list<string>, bool}> */
    public static function argvCases(): iterable
    {
        yield 'script' => [['/backup-db.sh'], true];
        yield 'pg_dump' => [['pg_dump', '--clean', '--if-exists', '--dbname=immich'], true];
        yield 'empty' => [[], false];
        yield 'empty program' => [[''], false];
        yield 'option first' => [['--help'], false];
        yield 'bash' => [['bash', '-c', 'x'], false];
        yield 'bash by path' => [['/bin/bash', '-c', 'x'], false];
        yield 'python3' => [['python3', 'x.py'], false];
        yield 'env' => [['/usr/bin/env', 'pg_dump'], false];
        yield 'sudo' => [['sudo', 'pg_dump'], false];
        yield '64 items' => [array_merge(['pg_dump'], array_fill(0, 63, '-v')), true];
        yield '65 items' => [array_merge(['pg_dump'], array_fill(0, 64, '-v')), false];
        yield 'nul byte' => [['pg_dump', "a\0b"], false];
        yield 'invalid utf8' => [['pg_dump', "\xff"], false];
        yield 'too long item' => [['pg_dump', str_repeat('a', 4097)], false];
    }

    #[DataProvider('unitCases')]
    public function testIsUnit(string $value, bool $expected): void
    {
        self::assertSame($expected, PolicyRules::isUnit($value));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function unitCases(): iterable
    {
        yield 'service' => ['jellyfin.service', true];
        yield 'template instance' => ['container@immich.service', true];
        yield 'timer' => ['jellyfin.timer', false];
        yield 'no suffix' => ['jellyfin', false];
        yield 'only suffix' => ['.service', false];
        yield 'slash' => ['a/b.service', false];
    }

    #[DataProvider('cidrCases')]
    public function testIsCanonicalCidr(string $value, bool $expected): void
    {
        self::assertSame($expected, PolicyRules::isCanonicalCidr($value));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function cidrCases(): iterable
    {
        yield 'v4 network' => ['10.0.0.0/8', true];
        yield 'v4 host bits set' => ['10.0.0.1/8', false];
        yield 'v4 host' => ['203.0.113.10/32', true];
        yield 'v4 any' => ['0.0.0.0/0', true];
        yield 'loopback' => ['127.0.0.0/8', true];
        yield 'v4 too many bits' => ['10.0.0.0/33', false];
        yield 'v4 leading zero octet' => ['010.0.0.0/8', false];
        yield 'v4 leading zero bits' => ['10.0.0.0/08', false];
        yield 'no bits' => ['10.0.0.0', false];
        yield 'v6 network' => ['2001:db8::/64', true];
        yield 'v6 host bits set' => ['2001:db8::1/64', false];
        yield 'v6 host' => ['::1/128', true];
        yield 'v6 too many bits' => ['::/129', false];
        yield 'v6 zone' => ['fe80::%eth0/64', false];
        yield 'garbage' => ['example.org/24', false];
        yield 'empty' => ['', false];
    }

    #[DataProvider('probeUrlCases')]
    public function testIsProbeUrl(string $value, bool $expected): void
    {
        self::assertSame($expected, PolicyRules::isProbeUrl($value));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function probeUrlCases(): iterable
    {
        yield 'https' => ['https://cloud.example.org/status.php', true];
        yield 'http with port' => ['http://127.0.0.1:8096/System/Info/Public', true];
        yield 'query' => ['http://h/?a=b', true];
        yield 'v6 host' => ['http://[::1]:8080/', true];
        yield 'userinfo' => ['https://u:p@h/', false];
        yield 'user only' => ['https://u@h/', false];
        yield 'fragment' => ['https://h/#f', false];
        yield 'empty fragment' => ['https://h/#', false];
        yield 'ftp' => ['ftp://h/', false];
        yield 'no host' => ['http:///x', false];
        yield 'opaque' => ['http:h', false];
        yield 'relative' => ['/status.php', false];
        yield 'whitespace' => ['http://h/a b', false];
        yield 'empty' => ['', false];
    }

    #[DataProvider('idCases')]
    public function testIsUnprivilegedId(int $value, bool $expected): void
    {
        self::assertSame($expected, PolicyRules::isUnprivilegedId($value));
    }

    /** @return iterable<string, array{int, bool}> */
    public static function idCases(): iterable
    {
        yield 'root' => [0, false];
        yield 'negative' => [-1, false];
        yield 'www-data' => [33, true];
        yield 'max' => [2147483646, true];
        yield 'over max' => [2147483647, false];
    }

    #[DataProvider('suffixCases')]
    public function testIsFileSuffix(string $value, bool $expected): void
    {
        self::assertSame($expected, PolicyRules::isFileSuffix($value));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function suffixCases(): iterable
    {
        yield 'bak' => ['.BAK', true];
        yield 'sql gz' => ['.sql.gz', true];
        yield 'empty' => ['', false];
        yield 'slash' => ['a/b', false];
        yield '65 chars' => [str_repeat('a', 65), false];
    }
}
