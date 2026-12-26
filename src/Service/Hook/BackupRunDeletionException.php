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
namespace MuckiSafeAgentPlugin\Service\Hook;

/**
 * Rejected backup run deletion. The error code is a stable, client-facing identifier.
 */
final class BackupRunDeletionException extends \RuntimeException
{
    public const RUN_NOT_FOUND = 'run_not_found';
    public const RUN_RUNNING = 'run_running';
    public const RUN_HAS_ACTIVE_JOBS = 'run_has_active_jobs';

    private function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    public static function notFound(): self
    {
        return new self(self::RUN_NOT_FOUND, 'Backup run not found.');
    }

    public static function running(): self
    {
        return new self(self::RUN_RUNNING, 'A running backup run cannot be deleted.');
    }

    public static function hasActiveJobs(): self
    {
        return new self(self::RUN_HAS_ACTIVE_JOBS, 'The backup run still has queued or running jobs.');
    }
}
