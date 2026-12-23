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
namespace MuckiSafeAgentPlugin\Service\Setup\Blueprint;

/**
 * How the service runs: a systemd unit or a docker app container can be
 * stopped during the backup. `none` has no service control at all; such a
 * setup only backs up folders (no stop, no container command, no dump).
 */
final class Runtime
{
    public const KIND_DOCKER = 'docker';
    public const KIND_SYSTEMD = 'systemd';
    public const KIND_NONE = 'none';
    public const KINDS = [self::KIND_DOCKER, self::KIND_SYSTEMD, self::KIND_NONE];

    public function __construct(
        public readonly string $kind,
        public readonly bool $stopDuringBackup,
        public readonly ?string $defaultUnit = null
    ) {
    }

    public function isSystemd(): bool
    {
        return $this->kind === self::KIND_SYSTEMD;
    }

    /** No service control: folders only. */
    public function isNone(): bool
    {
        return $this->kind === self::KIND_NONE;
    }

    /** The systemd unit is stopped in pre and started in finally. */
    public function stopsService(): bool
    {
        return $this->stopDuringBackup && $this->isSystemd();
    }

    /** The app container is stopped in pre and started in finally. */
    public function stopsContainer(): bool
    {
        return $this->stopDuringBackup && $this->kind === self::KIND_DOCKER;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = ['kind' => $this->kind, 'stopDuringBackup' => $this->stopDuringBackup];
        if ($this->defaultUnit !== null) {
            $data['defaultUnit'] = $this->defaultUnit;
        }

        return $data;
    }
}
