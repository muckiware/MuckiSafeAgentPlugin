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
 * HTTP readiness probe in the post phase, or in finally after the stopped
 * service was started again. `defaultPath` is appended to the host URL.
 */
final class HealthCheck
{
    public const PHASE_POST = 'post';
    public const PHASE_FINALLY = 'finally';
    public const PHASES = [self::PHASE_POST, self::PHASE_FINALLY];

    /**
     * @param list<int> $expectedStatuses
     * @param array<int, string> $locations
     * @param array<string, string|int|bool> $jsonFields
     */
    public function __construct(
        public readonly string $phase,
        public readonly string $defaultPath,
        public readonly array $expectedStatuses,
        public readonly array $locations = [],
        public readonly array $jsonFields = []
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = ['phase' => $this->phase, 'defaultPath' => $this->defaultPath, 'expectedStatuses' => $this->expectedStatuses];
        if ($this->locations !== []) {
            $data['locations'] = $this->locations;
        }
        if ($this->jsonFields !== []) {
            $data['jsonFields'] = $this->jsonFields;
        }

        return $data;
    }
}
