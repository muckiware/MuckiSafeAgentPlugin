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

use MuckiSafeAgentPlugin\Core\Job\IdempotencyClass;
use MuckiSafeAgentPlugin\Core\Job\JobPhase;

/**
 * One generated action definition for a single job phase.
 */
final class PhaseAction
{
    /**
     * @param string $definition DSL-v1 JSON document
     */
    public function __construct(
        public readonly JobPhase $phase,
        public readonly string $definition,
        public readonly IdempotencyClass $idempotencyClass
    ) {
    }
}
