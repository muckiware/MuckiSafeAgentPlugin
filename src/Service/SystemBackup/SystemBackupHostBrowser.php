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

use MuckiSafeAgentPlugin\Exception\SystemBackupException;

/**
 * Read-only folder browser over the host mount. Paths go in and come out in
 * the host view (/etc instead of /host/etc); nothing outside the host mount is
 * listed, symlinks that resolve out of it are shown but not browsable.
 */
final readonly class SystemBackupHostBrowser
{
    public const MAX_ENTRIES = 1000;
    private const MAX_PATH_LENGTH = 4096;

    public function __construct(private string $hostRoot = HostPath::HOST_ROOT)
    {
    }

    /**
     * @return array{
     *     path: string,
     *     parent: ?string,
     *     directories: list<array{name: string, path: string, readable: bool, hidden: bool, link: bool}>,
     *     truncated: bool
     * }
     *
     * @throws SystemBackupException
     */
    public function listDirectories(?string $hostPath): array
    {
        $root = realpath($this->hostRoot);
        if ($root === false || !is_dir($root)) {
            throw new SystemBackupException(SystemBackupException::HOST_NOT_MOUNTED, 'The host is not mounted at ' . $this->hostRoot . '.');
        }

        $path = $this->nearestExistingDirectory($this->normalize($hostPath));
        if (!$this->isConfined($this->toContainer($path), $root) || !is_readable($this->toContainer($path))) {
            throw new SystemBackupException(SystemBackupException::INVALID_INPUT, 'Directory is not readable.');
        }

        $names = $this->directoryNames($this->toContainer($path));

        return [
            'path' => $path,
            'parent' => $path === '/' ? null : $this->parentOf($path),
            'directories' => $this->entries($path, \array_slice($names, 0, self::MAX_ENTRIES), $root),
            'truncated' => \count($names) > self::MAX_ENTRIES,
        ];
    }

    /** @throws SystemBackupException */
    private function normalize(?string $path): string
    {
        $path = $path === null || trim($path) === '' ? '/' : $path;
        if (\strlen($path) > self::MAX_PATH_LENGTH || $path[0] !== '/' || preg_match('/[\x00-\x1f\x7f]/', $path) === 1) {
            throw new SystemBackupException(SystemBackupException::INVALID_INPUT, 'Host path must be absolute and must not contain control characters.');
        }
        if (array_intersect(explode('/', $path), ['.', '..']) !== []) {
            throw new SystemBackupException(SystemBackupException::INVALID_INPUT, 'Host path must not contain relative segments.');
        }

        $path = rtrim((string) preg_replace('#/+#', '/', $path), '/');

        return $path === '' ? '/' : $path;
    }

    private function nearestExistingDirectory(string $path): string
    {
        while ($path !== '/' && !is_dir($this->toContainer($path))) {
            $path = $this->parentOf($path);
        }

        return $path;
    }

    /** @return list<string> */
    private function directoryNames(string $containerPath): array
    {
        $names = [];
        foreach (scandir($containerPath) ?: [] as $name) {
            $name = (string) $name;
            // JsonResponse cannot encode malformed UTF-8.
            if ($name === '.' || $name === '..' || !mb_check_encoding($name, 'UTF-8')) {
                continue;
            }
            if (is_dir($containerPath . '/' . $name)) {
                $names[] = $name;
            }
        }
        usort($names, 'strnatcasecmp');

        return $names;
    }

    /**
     * @param list<string> $names
     *
     * @return list<array{name: string, path: string, readable: bool, hidden: bool, link: bool}>
     */
    private function entries(string $path, array $names, string $root): array
    {
        $entries = [];
        foreach ($names as $name) {
            $entryPath = ($path === '/' ? '' : $path) . '/' . $name;
            $containerPath = $this->toContainer($entryPath);
            $entries[] = [
                'name' => $name,
                'path' => $entryPath,
                'readable' => is_readable($containerPath) && $this->isConfined($containerPath, $root),
                'hidden' => str_starts_with($name, '.'),
                'link' => is_link($containerPath),
            ];
        }

        return $entries;
    }

    /** An absolute symlink on the host resolves inside the container, possibly outside the host mount. */
    private function isConfined(string $containerPath, string $root): bool
    {
        $resolved = realpath($containerPath);

        return $resolved !== false && HostPath::isAtOrBelow($resolved, $root);
    }

    private function toContainer(string $hostPath): string
    {
        return $hostPath === '/' ? $this->hostRoot : $this->hostRoot . $hostPath;
    }

    private function parentOf(string $path): string
    {
        $parent = \dirname($path);

        return $parent === '.' || $parent === '\\' ? '/' : $parent;
    }
}
