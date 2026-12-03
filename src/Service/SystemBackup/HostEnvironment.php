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
 * Facts about the container/host environment. Not final so tests can stub it.
 */
class HostEnvironment
{
    private const CAP_DAC_READ_SEARCH_BIT = 2;

    public function __construct(
        private readonly string $hostRoot = '/host',
        private readonly string $procRoot = '/proc',
    ) {
    }

    public function isHostMounted(): bool
    {
        return is_readable($this->hostRoot . '/etc/os-release');
    }

    public function hostname(): string
    {
        $content = $this->read($this->hostRoot . '/etc/hostname');
        if ($content === null) {
            return '';
        }

        return trim(strtok($content, "\n") ?: '');
    }

    public function hasReadCapabilityInBoundingSet(): bool
    {
        $value = $this->statusField('CapBnd');
        if ($value === null || preg_match('/^[0-9a-fA-F]+$/', $value) !== 1) {
            return false;
        }

        return (hexdec(substr($value, -8)) >> self::CAP_DAC_READ_SEARCH_BIT & 1) === 1;
    }

    public function hasNoNewPrivileges(): bool
    {
        return $this->statusField('NoNewPrivs') === '1';
    }

    /** Root field of the mountinfo line for the mount point (last match wins), null if none. */
    public function mountSourceUnder(string $containerPath): ?string
    {
        $content = $this->read($this->procRoot . '/self/mountinfo');
        if ($content === null) {
            return null;
        }

        $source = null;
        foreach (explode("\n", $content) as $line) {
            $fields = explode(' ', $line, 6);
            if (count($fields) < 6 || self::decode($fields[4]) !== $containerPath) {
                continue;
            }
            $source = self::decode($fields[3]);
        }

        return $source;
    }

    public function isMountPoint(string $containerPath): bool
    {
        return $this->mountSourceUnder($containerPath) !== null;
    }

    private function statusField(string $name): ?string
    {
        $content = $this->read($this->procRoot . '/self/status');
        if ($content === null) {
            return null;
        }
        if (preg_match('/^' . $name . ':\s*(\S+)\s*$/m', $content, $m) !== 1) {
            return null;
        }

        return $m[1];
    }

    private function read(string $file): ?string
    {
        if (!is_file($file) || !is_readable($file)) {
            return null;
        }
        $content = file_get_contents($file);

        return $content === false ? null : $content;
    }

    private static function decode(string $field): string
    {
        return (string) preg_replace_callback(
            '/\\\\([0-7]{3})/',
            static function (array $m): string {
                $code = (int) octdec($m[1]);

                // mountinfo escapes single bytes; anything above 0377 is not an escape, keep it verbatim
                return $code > 0xFF ? $m[0] : chr($code & 0xFF);
            },
            $field
        );
    }
}
