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

use MuckiSafeAgentPlugin\Service\Setup\Blueprint\Folder;

/**
 * PHP mirror of the agent's policy rules. The Go agent is the authority:
 * agent/internal/primitives/sections.go (aliases, units, containers, argv,
 * paths, endpoints, principals, check readCapability) and
 * agent/internal/executor/process_unix.go (forbidden programs). Keep both in
 * sync.
 */
final class PolicyRules
{
    public const ALIAS_MAX_LENGTH = 64;
    public const SHORT_NAME_MAX_LENGTH = 40;
    public const MAX_TIMEOUT_SECONDS = 1800;
    public const MAX_ID = 2147483646;
    public const ARGV_MAX_ITEMS = 64;
    public const ARGV_ITEM_MAX_BYTES = 4096;
    public const RELATIVE_PATH_MAX_BYTES = 4096;
    /**
     * Folder keys that would make `<shortName>-<key>` or `<shortName>-<key>-readable`
     * equal a fixed role alias of AliasNames (e.g. `dumps` = dumpPath(),
     * `db-dump` = dumpCheck()).
     */
    public const RESERVED_FOLDER_KEYS = ['reader', 'db', 'app', 'db-dump', 'db-dumps', 'dumps', 'backup', 'health'];
    /**
     * Only allowed value of a check's `readCapability` (sections.go
     * readCapabilityDacReadSearch): assert-readable checks as the principal
     * holding CAP_DAC_READ_SEARCH (ReadMode::Capability).
     */
    public const READ_CAPABILITY_DAC_READ_SEARCH = 'dacReadSearch';

    private const ALIAS_PATTERN = '/^[a-z][a-z0-9]*(-[a-z0-9]+)*$/D';
    private const UNIT_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9:_.@-]{0,246}\.service$/D';
    private const CONTAINER_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/D';
    private const HEX_PATTERN = '/^[0-9a-f]+$/D';
    private const SUFFIX_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/D';
    private const IPV4_PATTERN = '/^(0|[1-9][0-9]{0,2})(\.(0|[1-9][0-9]{0,2})){3}$/D';
    private const BITS_PATTERN = '/^(0|[1-9][0-9]{0,2})$/D';

    /** Shells, interpreters and indirection tools that may never start a command. */
    private const FORBIDDEN_PROGRAMS = [
        'sh', 'bash', 'dash', 'zsh', 'ash', 'ksh', 'csh', 'tcsh', 'fish',
        'busybox', 'env', 'sudo', 'su', 'doas', 'xargs',
        'python', 'python3', 'perl', 'ruby', 'node', 'php',
    ];

    private function __construct()
    {
    }

    public static function isAlias(string $value): bool
    {
        return strlen($value) <= self::ALIAS_MAX_LENGTH && preg_match(self::ALIAS_PATTERN, $value) === 1;
    }

    public static function isShortName(string $value): bool
    {
        return strlen($value) <= self::SHORT_NAME_MAX_LENGTH && self::isAlias($value);
    }

    /** Folder key: alias-conform, at most Folder::KEY_MAX_LENGTH characters and not reserved. */
    public static function isFolderKey(string $value): bool
    {
        return strlen($value) <= Folder::KEY_MAX_LENGTH && self::isAlias($value)
            && !in_array($value, self::RESERVED_FOLDER_KEYS, true);
    }

    /** Absolute, clean (Go filepath.Clean is the identity) and not "/". */
    public static function isCleanAbsolutePath(string $value): bool
    {
        if ($value === '/' || !str_starts_with($value, '/') || str_ends_with($value, '/') || !mb_check_encoding($value, 'UTF-8')
            || preg_match('/[\x00-\x1f\x7f\x{0080}-\x{009f}\x{2028}\x{2029}]/u', $value) === 1) {
            return false;
        }
        foreach (explode('/', substr($value, 1)) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    /** Safe path below a root; "." alone is the root itself. */
    public static function isRelativePath(string $value): bool
    {
        if ($value === '.') {
            return true;
        }
        if ($value === '' || strlen($value) > self::RELATIVE_PATH_MAX_BYTES || !mb_check_encoding($value, 'UTF-8')
            || str_starts_with($value, '/') || str_contains($value, '\\') || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
            return false;
        }
        foreach (explode('/', $value) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    /** Exact container name that docker cannot mistake for an id prefix. */
    public static function isContainerName(string $value): bool
    {
        return preg_match(self::CONTAINER_PATTERN, $value) === 1 && preg_match(self::HEX_PATTERN, $value) !== 1;
    }

    /**
     * @param list<mixed> $argv
     * @return string|null the rule violated, null when the argv is acceptable
     */
    public static function argvError(array $argv): ?string
    {
        $count = count($argv);
        if ($count < 1 || $count > self::ARGV_MAX_ITEMS || !array_is_list($argv)) {
            return 'argv must contain 1 to 64 items.';
        }
        $program = $argv[0];
        if (!is_string($program) || $program === '' || str_starts_with($program, '-')) {
            return 'argv must start with a program.';
        }
        if (in_array(basename($program), self::FORBIDDEN_PROGRAMS, true)) {
            return sprintf('argv must not start a shell or interpreter (%s).', $program);
        }
        foreach ($argv as $argument) {
            if (!is_string($argument) || strlen($argument) > self::ARGV_ITEM_MAX_BYTES
                || !mb_check_encoding($argument, 'UTF-8') || str_contains($argument, "\0")) {
                return 'argv items must be valid UTF-8 strings without NUL and at most 4096 bytes.';
            }
        }

        return null;
    }

    public static function isUnit(string $value): bool
    {
        return preg_match(self::UNIT_PATTERN, $value) === 1;
    }

    /** Go netip.ParsePrefix plus prefix == prefix.Masked(). */
    public static function isCanonicalCidr(string $value): bool
    {
        $parts = explode('/', $value);
        if (count($parts) !== 2 || preg_match(self::BITS_PATTERN, $parts[1]) !== 1) {
            return false;
        }
        $address = self::parseAddress($parts[0]);
        if ($address === null) {
            return false;
        }
        $bits = (int) $parts[1];
        $length = strlen($address) * 8;
        if ($bits > $length) {
            return false;
        }
        $binary = '';
        foreach (str_split($address) as $byte) {
            $binary .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        return !str_contains(substr($binary, $bits), '1');
    }

    /** http(s) URL with a host, without userinfo or fragment. */
    public static function isProbeUrl(string $value): bool
    {
        if (str_contains($value, '#') || preg_match('/[\x00-\x20\x7f]/', $value) === 1) {
            return false;
        }
        $parts = parse_url($value);
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return false;
        }
        if (!in_array(strtolower($parts['scheme']), ['http', 'https'], true) || !str_starts_with(substr($value, strlen($parts['scheme'])), '://')) {
            return false;
        }

        return !isset($parts['user']) && !isset($parts['pass']) && $parts['host'] !== '' && $parts['host'] !== '[]';
    }

    public static function isUnprivilegedId(int $value): bool
    {
        return $value >= 1 && $value <= self::MAX_ID;
    }

    /** A fixed file name suffix (match.suffix, destination suffix). */
    public static function isFileSuffix(string $value): bool
    {
        return preg_match(self::SUFFIX_PATTERN, $value) === 1;
    }

    private static function parseAddress(string $text): ?string
    {
        if (str_contains($text, ':')) {
            if (str_contains($text, '%')) {
                return null;
            }
            $packed = inet_pton($text);

            return $packed === false || strlen($packed) !== 16 ? null : $packed;
        }
        if (preg_match(self::IPV4_PATTERN, $text) !== 1) {
            return null;
        }
        $packed = '';
        foreach (explode('.', $text) as $octet) {
            $value = (int) $octet;
            if ($value < 0 || $value > 255) {
                return null;
            }
            $packed .= chr($value);
        }

        return $packed;
    }
}
