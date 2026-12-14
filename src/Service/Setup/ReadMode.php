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

/** How the agent gets read access to the backup paths: via a capability or via ACLs. */
enum ReadMode: string
{
    case Capability = 'capability';
    case Acl = 'acl';
}
