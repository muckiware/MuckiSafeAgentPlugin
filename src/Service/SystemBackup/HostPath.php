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
 * Normalization of host paths as entered by the user (container view of the
 * host is mounted at /host).
 */
final class HostPath
{
    public const HOST_ROOT = '/host';
    private const MAX_LENGTH = 255;

    /**
     * @throws \InvalidArgumentException relative path, root, control characters or longer than 255 bytes
     */
    public static function normalize(string $path): string
    {
        if ($path === '' || $path[0] !== '/') {
            throw new \InvalidArgumentException('Host path must be absolute.');
        }
        if (preg_match('/[\x00-\x1f\x7f]/', $path) === 1) {
            throw new \InvalidArgumentException('Host path must not contain control characters.');
        }

        $parts = self::resolve($path);
        if ($parts === []) {
            throw new \InvalidArgumentException('Host path must not be the root directory.');
        }

        $normalized = '/' . implode('/', $parts);
        if (strlen($normalized) > self::MAX_LENGTH) {
            throw new \InvalidArgumentException('Host path is longer than 255 bytes.');
        }

        return $normalized;
    }

    /**
     * Fail-closed: true if the path reaches the host mount. That is any path at or
     * below /host after lexical resolution of //, . and .. (no length limit), the
     * root "/" (ancestor of /host), and every input that is not a valid absolute
     * path (relative, empty, control characters). False only for valid absolute
     * paths outside /host, e.g. /hostfoo or /var/host.
     */
    public static function isUnderHost(string $path): bool
    {
        if ($path === '' || $path[0] !== '/' || preg_match('/[\x00-\x1f\x7f]/', $path) === 1) {
            return true;
        }

        $parts = self::resolve($path);
        if ($parts === []) {
            return true;
        }

        return $parts[0] === 'host';
    }

    /** True if the normalized absolute $path equals $root or lies below it (/runx is not below /run). */
    public static function isAtOrBelow(string $path, string $root): bool
    {
        return $path === $root || str_starts_with($path, rtrim($root, '/') . '/');
    }

    public static function toSource(string $hostPath): string
    {
        return self::HOST_ROOT . self::normalize($hostPath);
    }

    /** @return list<string> */
    private static function resolve(string $path): array
    {
        $parts = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $segment;
        }

        return $parts;
    }
}
