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
 * How the service runs. Only a systemd service can be stopped during the
 * backup (DSL v1 cannot stop a docker container).
 */
final class Runtime
{
    public const KIND_DOCKER = 'docker';
    public const KIND_SYSTEMD = 'systemd';
    public const KINDS = [self::KIND_DOCKER, self::KIND_SYSTEMD];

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
