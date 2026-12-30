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
namespace MuckiSafeAgentPlugin\Exception;

/**
 * Error of the system backup setup. Carries a stable error code for the admin
 * API; messages never contain passwords. Facility takeover errors keep their
 * MUWA_TAKEOVER_* code.
 */
final class SystemBackupException extends \RuntimeException
{
    public const INVALID_INPUT = 'MUWA_AGENT_SYSTEM_BACKUP_INVALID_INPUT';
    public const DUPLICATE_HOST_PATH = 'MUWA_AGENT_SYSTEM_BACKUP_DUPLICATE_HOST_PATH';
    public const REPOSITORY_UNDER_HOST = 'MUWA_AGENT_SYSTEM_BACKUP_REPOSITORY_UNDER_HOST';
    public const PASSWORD_MISMATCH = 'MUWA_AGENT_SYSTEM_BACKUP_PASSWORD_MISMATCH';
    public const LINK_NOT_FOUND = 'MUWA_AGENT_SYSTEM_BACKUP_LINK_NOT_FOUND';
    /** restic init or the Facility record could not be created; nothing was stored. */
    public const REPOSITORY_CREATE_FAILED = 'MUWA_AGENT_SYSTEM_BACKUP_REPOSITORY_CREATE_FAILED';
    /** Facility repository exists and is linked, but presets/schedule are not (fully) applied. */
    public const INCOMPLETE = 'MUWA_AGENT_SYSTEM_BACKUP_INCOMPLETE';
    public const NOT_FOUND = 'MUWA_AGENT_SYSTEM_BACKUP_NOT_FOUND';
    public const NOT_PROVISIONED = 'MUWA_AGENT_SYSTEM_BACKUP_NOT_PROVISIONED';
    public const REPOSITORY_MISSING = 'MUWA_AGENT_SYSTEM_BACKUP_REPOSITORY_MISSING';
    /** A system backup reads /host; it needs a repository in a local folder, not SFTP or S3. */
    public const LINK_REMOTE_REPOSITORY = 'MUWA_AGENT_SYSTEM_BACKUP_LINK_REMOTE_REPOSITORY';
    public const HOST_NOT_MOUNTED = 'MUWA_AGENT_SYSTEM_BACKUP_HOST_NOT_MOUNTED';

    public function __construct(
        private readonly string $errorCode,
        string $message = '',
        ?\Throwable $previous = null
    ) {
        parent::__construct($message !== '' ? $message : $errorCode, 0, $previous);
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }
}
