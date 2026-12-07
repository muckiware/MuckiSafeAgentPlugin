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
namespace MuckiSafeAgentPlugin;

use Doctrine\DBAL\Connection;
use Shopware\Core\Framework\Plugin;
use Shopware\Core\Framework\Plugin\Context\ActivateContext;
use Shopware\Core\Framework\Plugin\Context\UninstallContext;

use MuckiSafeAgentPlugin\Migration\Migration1795132800CreateAgentSchema;
use MuckiSafeAgentPlugin\Migration\Migration1795305600CreateSecretState;
use MuckiSafeAgentPlugin\Migration\Migration1795478400CreateRollbackState;
use MuckiSafeAgentPlugin\Migration\Migration1796298149CreateSystemBackup;
use MuckiSafeAgentPlugin\Migration\Migration1796400000CreateSetup;
use MuckiSafeAgentPlugin\Service\Plugin\FacilityDependencyGuard;

/**
 * Agent control plane for MuckiSafe — provisioning, actions, Facility hooks,
 * backup runs, job queue and agent API. Hard-depends on the MuckiFacilityPlugin
 * (version constraint from composer.json), see the FacilityDependencyGuard.
 */
class MuckiSafeAgentPlugin extends Plugin
{
    public function uninstall(UninstallContext $uninstallContext): void
    {
        parent::uninstall($uninstallContext);

        if ($uninstallContext->keepUserData()) {
            return;
        }

        $connection = $this->service(Connection::class);

        // Setup tables first: muwa_agent_setup references muwa_agent_host and the template table.
        $tables = array_merge(
            [
                Migration1796400000CreateSetup::SETUP_TABLE,
                Migration1796400000CreateSetup::TEMPLATE_TABLE,
            ],
            Migration1795132800CreateAgentSchema::TABLES,
            [
                Migration1795305600CreateSecretState::TABLE_NAME,
                Migration1795478400CreateRollbackState::TABLE_NAME,
                Migration1796298149CreateSystemBackup::TABLE_NAME,
            ]
        );
        foreach ($tables as $table) {
            $connection->executeStatement('DROP TABLE IF EXISTS `' . $table . '`');
        }
    }

    /**
     * Activation is only allowed with an installed and active
     * MuckiFacilityPlugin (composer.json constraint). Shopware's own requirement validation
     * (composer requirement muckiware/facility-plugin ^0.11) rejects
     * activation first; this guard is the second line of defence.
     */
    public function activate(ActivateContext $activateContext): void
    {
        $this->service(FacilityDependencyGuard::class)->assertFacilityActive();
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    private function service(string $id): object
    {
        $service = $this->container?->get($id);
        if (!$service instanceof $id) {
            throw new \RuntimeException(sprintf('Service %s is unavailable.', $id));
        }

        return $service;
    }
}
