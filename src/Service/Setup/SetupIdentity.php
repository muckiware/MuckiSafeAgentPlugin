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

/** Short name and display name of a setup (the naming basis of its actions). */
final readonly class SetupIdentity
{
    public function __construct(
        public string $shortName,
        public string $name
    ) {
    }
}
