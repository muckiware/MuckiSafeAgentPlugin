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
 * Policy aliases of one setup: every alias is `<shortName>-<role>`. With a
 * short name of at most 40 and a folder key of at most 12 characters the
 * longest alias (`folderCheck`) has 62 characters, within the agent's 64.
 */
final class AliasNames
{
    public function __construct(public readonly string $shortName)
    {
        if (!PolicyRules::isShortName($shortName)) {
            throw SetupException::invalidValues(['shortName']);
        }
    }

    public function principal(): string
    {
        return $this->shortName . '-reader';
    }

    public function dbContainer(): string
    {
        return $this->shortName . '-db';
    }

    public function appContainer(): string
    {
        return $this->shortName . '-app';
    }

    public function dumpCommand(): string
    {
        return $this->shortName . '-db-dump';
    }

    public function containerCommand(): string
    {
        return $this->shortName . '-backup';
    }

    public function dumpPath(): string
    {
        return $this->shortName . '-dumps';
    }

    public function dumpDestination(): string
    {
        return $this->shortName . '-db-dumps';
    }

    public function dumpCheck(): string
    {
        return $this->shortName . '-db-dump-readable';
    }

    public function folderPath(string $key): string
    {
        return $this->shortName . '-' . $key;
    }

    public function folderCheck(string $key): string
    {
        return $this->shortName . '-' . $key . '-readable';
    }

    public function commandOutputCheck(): string
    {
        return $this->shortName . '-backup-output';
    }

    public function service(): string
    {
        return $this->shortName;
    }

    public function endpoint(): string
    {
        return $this->shortName . '-health';
    }

    /** Prefix of the dump files in the dump destination. */
    public function dumpFilePrefix(): string
    {
        return $this->shortName . '-db-dump-';
    }
}
