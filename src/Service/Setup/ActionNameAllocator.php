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

use Doctrine\DBAL\Connection;

/**
 * Technical names of setup actions: `setup-<shortName>-<phase>`, or with the
 * next free counter (`-2`, `-3`, ...) when an existing action, e.g. a
 * deactivated one of a deleted setup, already holds the name. Actions are
 * never deleted, so names are never reused.
 */
final class ActionNameAllocator
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function allocate(string $shortName, string $phase): string
    {
        $base = sprintf('setup-%s-%s', $shortName, $phase);
        $taken = array_flip(array_map('strval', $this->connection->fetchFirstColumn(
            'SELECT `technical_name` FROM `muwa_agent_action` WHERE `technical_name` = :base OR `technical_name` LIKE :pattern',
            ['base' => $base, 'pattern' => addcslashes($base, '%_\\') . '-%']
        )));
        if (!isset($taken[$base])) {
            return $base;
        }
        $counter = 2;
        while (isset($taken[$base . '-' . $counter])) {
            ++$counter;
        }

        return $base . '-' . $counter;
    }
}
