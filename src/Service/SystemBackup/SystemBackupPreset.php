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

final readonly class SystemBackupPreset
{
    /** @param list<string> $excludePatterns */
    public function __construct(
        public string $name,
        public string $source,
        public array $excludePatterns,
        public string $cronExpression,
        public string $timezone,
        public int $forgetDaily,
        public int $forgetWeekly,
        public int $forgetMonthly,
        public int $forgetYearly,
        public string $hostname,
        public string $backupType,
    ) {
    }
}
