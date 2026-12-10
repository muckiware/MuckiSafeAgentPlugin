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
namespace MuckiSafeAgentPlugin\Service\Job;

use MuckiSafeAgentPlugin\Core\Job\IdempotencyClass;

/** Verified, canonical snapshot of an action as it is frozen into a job. */
final readonly class ActionSnapshot
{
    public function __construct(
        public string $canonicalDefinition,
        public string $hash,
        public IdempotencyClass $idempotencyClass
    ) {
    }
}
