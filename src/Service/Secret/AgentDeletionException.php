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
namespace MuckiSafeAgentPlugin\Service\Secret;

/**
 * Rejected agent deletion. The error code is a stable, client-facing identifier.
 */
final class AgentDeletionException extends \RuntimeException
{
    public const AGENT_NOT_FOUND = 'agent_not_found';
    public const AGENT_NOT_REVOKED = 'agent_not_revoked';
    public const AGENT_HAS_HOOKS = 'agent_has_hooks';
    public const AGENT_HAS_ACTIVE_JOBS = 'agent_has_active_jobs';

    private function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    public static function notFound(): self
    {
        return new self(self::AGENT_NOT_FOUND, 'Agent not found.');
    }

    public static function notRevoked(): self
    {
        return new self(self::AGENT_NOT_REVOKED, 'Only a revoked agent can be deleted.');
    }

    public static function hasHooks(): self
    {
        return new self(self::AGENT_HAS_HOOKS, 'Repository hooks still target the agent.');
    }

    public static function hasActiveJobs(): self
    {
        return new self(self::AGENT_HAS_ACTIVE_JOBS, 'The agent still has queued or running jobs.');
    }
}
