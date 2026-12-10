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

/** Time window of a prepare job: when it becomes claimable and its phase deadline. */
final readonly class PrepareWindow
{
    public function __construct(
        public \DateTimeImmutable $availableAt,
        public \DateTimeImmutable $phaseDeadline
    ) {
    }
}
