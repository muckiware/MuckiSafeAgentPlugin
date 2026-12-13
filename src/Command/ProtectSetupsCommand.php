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
namespace MuckiSafeAgentPlugin\Command;

use Shopware\Core\Framework\Context;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use MuckiSafeAgentPlugin\Service\Setup\ReadAccessUpgrade;

/**
 * Runs the update protection of the setups (spec 5.6) by hand, e.g. after it
 * failed during plugin:update/activate. Idempotent: only setups without a
 * stored widenMode are re-saved. Exit codes: 0 = no setup left unprotected,
 * 1 = at least one setup is still unprotected (see the log for the reason).
 */
#[AsCommand(name: 'muwa:agent:setup:protect', description: 'Protect setups saved before 0.9.0 (widenMode on, mode acl) and rewrite their actions')]
final class ProtectSetupsCommand extends Command
{
    public function __construct(private readonly ReadAccessUpgrade $upgrade)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $before = $this->upgrade->unprotectedCount();
        $protected = $this->upgrade->protectExistingSetups(Context::createDefaultContext());
        $remaining = $this->upgrade->unprotectedCount();

        $output->writeln('Protected: ' . $protected);
        $output->writeln('Failed: ' . max(0, $before - $protected));
        $output->writeln('Remaining unprotected: ' . $remaining);

        return $remaining === 0 ? Command::SUCCESS : Command::FAILURE;
    }
}
