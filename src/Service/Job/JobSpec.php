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

use MuckiSafeAgentPlugin\Core\Job\JobKind;

/** Validated-by-JobCreator input of one job to create (ids are lowercase hex UUIDs). */
final readonly class JobSpec
{
    public function __construct(
        public JobKind $kind,
        public ?string $backupRunId,
        public ?string $facilityRepositoryId,
        public string $actionId,
        public string $targetHostId,
        public string $phase,
        public \DateTimeImmutable $availableAt,
        public \DateTimeImmutable $phaseDeadline,
        public int $maxAttempts,
        public string $idempotencyKey
    ) {
    }
}
