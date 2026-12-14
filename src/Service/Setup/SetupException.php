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
 * Rejected setup or template operation. The error code is a stable,
 * client-facing identifier; `fields` names the rejected field paths
 * (e.g. `folders.0.key`, `values.folders.data.path`), never secret material.
 */
final class SetupException extends \RuntimeException
{
    public const INVALID_BLUEPRINT = 'invalid_blueprint';
    public const INVALID_VALUES = 'invalid_values';
    public const SHORT_NAME_TAKEN = 'short_name_taken';
    public const SETUP_NOT_FOUND = 'setup_not_found';
    public const TEMPLATE_NOT_FOUND = 'template_not_found';
    public const TEMPLATE_READ_ONLY = 'template_read_only';
    public const HOOK_CONFLICT = 'hook_conflict';
    public const JOB_RUNNING = 'job_running';
    public const MAINTENANCE_NOT_AVAILABLE = 'maintenance_not_available';
    public const AGENT_OUTDATED = 'agent_outdated';
    public const PREPARE_RUNNING = 'prepare_running';
    public const AGENT_BUSY = 'agent_busy';
    public const AGENT_UNAVAILABLE = 'agent_unavailable';
    public const ROLLBACK_ACTIVE = 'rollback_active';
    public const PREPARE_JOB_NOT_FOUND = 'prepare_job_not_found';
    public const MISSING_PRIVILEGE = 'missing_privilege';
    /** `fields` carries the failed read mode conditions (ReadModeResolver::failedConditions). */
    public const CONVERSION_NOT_POSSIBLE = 'conversion_not_possible';

    /** @param list<string> $fields */
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly array $fields = [],
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, 0, $previous);
    }

    /** @param list<string> $fields */
    public static function invalidBlueprint(array $fields): self
    {
        return new self(self::INVALID_BLUEPRINT, 'Invalid blueprint fields: ' . implode(', ', $fields) . '.', $fields);
    }

    /** @param list<string> $fields */
    public static function invalidValues(array $fields): self
    {
        return new self(self::INVALID_VALUES, 'Invalid setup values: ' . implode(', ', $fields) . '.', $fields);
    }
}
