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

/**
 * Maintenance actions of a setup (spec 5.2/5.7/5.8), run as `prepare` jobs
 * outside the backup phases. The value is the key in
 * `muwa_agent_setup.maintenance_action_ids` (Prepare lives in
 * `prepare_action_id`) and the `phase.<value>` field of job_running errors.
 */
enum MaintenancePurpose: string
{
    case Prepare = 'prepare';
    case GapCheck = 'gapCheck';
    case RevokePreview = 'revokePreview';
    case Revoke = 'revoke';

    /**
     * Part of the technical name and label: technical names are lower-case
     * kebab-case (ActionDraft), so `setup-<shortName>-gap-check`.
     */
    public function technicalPart(): string
    {
        return match ($this) {
            self::Prepare => 'prepare',
            self::GapCheck => 'gap-check',
            self::RevokePreview => 'revoke-preview',
            self::Revoke => 'revoke',
        };
    }

    /** @return list<self> the purposes stored in `maintenance_action_ids` */
    public static function stored(): array
    {
        return [self::GapCheck, self::RevokePreview, self::Revoke];
    }
}
