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
namespace MuckiSafeAgentPlugin\tests\Integration\Service\Setup;

use MuckiSafeAgentPlugin\Command\ProtectSetupsCommand;
use MuckiSafeAgentPlugin\MuckiSafeAgentPlugin;
use MuckiSafeAgentPlugin\Service\Setup\ReadAccessUpgrade;
use MuckiSafeAgentPlugin\tests\Integration\Migration\SetupTables;
use MuckiSafeAgentPlugin\tests\Support\HostEnvironmentFiles;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Plugin\Context\ActivateContext;
use Shopware\Core\Framework\Plugin\Context\UpdateContext;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Task 11 (spec 5.6 Bestandsschutz): every setup without a stored widenMode
 * (saved before 0.9.0) gets widenMode for all folders, mode `acl` and
 * rewritten actions, so it keeps widening ACL masks on the new agent instead
 * of silently skipping private files. Idempotent; runs on postUpdate,
 * activate and via muwa:agent:setup:protect; failures are retried.
 */
final class ReadAccessUpgradeTest extends TestCase
{
    use KernelTestBehaviour;
    use SetupFixtures;

    protected function setUp(): void
    {
        $this->setUpSetupFixtures();
    }

    protected function tearDown(): void
    {
        $this->tearDownSetupFixtures();
    }

    public function testUpgradeRewritesActionsWithWidenMode(): void
    {
        $setup = $this->legacySetup('nextcloud', ['hooks' => $this->hooks()]);
        $prepareId = (string) $this->connection->fetchOne('SELECT LOWER(HEX(`prepare_action_id`)) FROM `muwa_agent_setup`');
        self::assertStringNotContainsString('widenMode', $this->actionDefinition($setup['actionIds']['pre']));

        $this->plugin()->postUpdate($this->createMock(UpdateContext::class));

        $pre = json_decode($this->actionDefinition($setup['actionIds']['pre']), true, 64, JSON_THROW_ON_ERROR);
        $aclSteps = array_values(array_filter($pre['steps'], static fn (array $step): bool => $step['primitive'] === 'filesystem.acl.read'));
        self::assertCount(2, $aclSteps);
        foreach ($aclSteps as $step) {
            self::assertTrue($step['widenMode'] ?? null, (string) $step['pathAlias']);
        }
        self::assertSame(2, substr_count($this->actionDefinition($prepareId), '"widenMode":true'));
        $row = $this->setupRow($setup['id']);
        self::assertSame(['data' => true, 'config' => true], json_decode((string) $row['options'], true)['widenMode']);
        self::assertSame('acl', $row['read_mode']);
        self::assertSame($setup['hookIds'], json_decode((string) $row['hook_ids'], true));
        self::assertSame(0, $this->upgrade()->unprotectedCount());
    }

    public function testSetupWithWidenModeKeyIsUntouched(): void
    {
        $setup = $this->configuratorIn(HostEnvironmentFiles::create(false, false, false))
            ->save($this->draft('nextcloud'), Context::createDefaultContext());
        $before = $this->actionDefinition($setup['actionIds']['pre']);
        $row = $this->setupRow($setup['id']);

        $this->plugin()->postUpdate($this->createMock(UpdateContext::class));

        self::assertSame(0, $this->upgrade()->unprotectedCount());
        self::assertSame($before, $this->actionDefinition($setup['actionIds']['pre']));
        self::assertSame($row['options'], $this->setupRow($setup['id'])['options']);
        self::assertSame($row['updated_at'], $this->setupRow($setup['id'])['updated_at']);
    }

    public function testUnprotectedCount(): void
    {
        $this->legacySetup('nextcloud');
        $this->configuratorIn(HostEnvironmentFiles::create(false, false, false))->save($this->draft('immich'), Context::createDefaultContext());

        self::assertSame(1, $this->upgrade()->unprotectedCount());
    }

    public function testCapableSetupIsAlsoProtected(): void
    {
        $setup = $this->configuratorIn(HostEnvironmentFiles::capable())
            ->save($this->draft('nextcloud', ['hooks' => $this->hooks()], ['sameHost' => true]), Context::createDefaultContext());
        self::assertSame('capability', $setup['readMode']);
        self::assertNotSame([], $this->sourceEntries());
        $this->unprotect($setup['id']);

        self::assertSame(1, $this->upgrade()->protectExistingSetups(Context::createDefaultContext()));

        self::assertSame('acl', $this->setupRow($setup['id'])['read_mode']);
        self::assertStringContainsString('"widenMode":true', $this->actionDefinition($setup['actionIds']['pre']));
        self::assertSame([], $this->sourceEntries());
    }

    public function testFailingSetupStaysUnprotectedAndIsRetried(): void
    {
        $broken = $this->legacySetup('nextcloud');
        $intact = $this->legacySetup('immich');
        $values = $this->setupRow($broken['id'])['values'];
        $this->setValues($broken['id'], '{}');

        self::assertSame(1, $this->upgrade()->protectExistingSetups(Context::createDefaultContext()));

        self::assertStringNotContainsString('widenMode', $this->actionDefinition($broken['actionIds']['pre']));
        self::assertStringContainsString('"widenMode":true', $this->actionDefinition($intact['actionIds']['pre']));
        self::assertSame(1, $this->upgrade()->unprotectedCount());

        $this->setValues($broken['id'], (string) $values);
        self::assertSame(1, $this->upgrade()->protectExistingSetups(Context::createDefaultContext()));
        self::assertStringContainsString('"widenMode":true', $this->actionDefinition($broken['actionIds']['pre']));
        self::assertSame(0, $this->upgrade()->unprotectedCount());
    }

    public function testResaveKeepsDisabledActionsAndHooks(): void
    {
        $setup = $this->legacySetup('nextcloud', ['hooks' => $this->hooks()]);
        $this->connection->executeStatement('UPDATE `muwa_agent_action` SET `enabled` = 0 WHERE `id` = UNHEX(:id)', ['id' => $setup['actionIds']['pre']]);
        $this->connection->executeStatement('UPDATE `muwa_agent_repository_hook` SET `enabled` = 0 WHERE `id` = UNHEX(:id)', ['id' => $setup['hookIds']['post']]);

        self::assertSame(1, $this->upgrade()->protectExistingSetups(Context::createDefaultContext()));

        self::assertStringContainsString('"widenMode":true', $this->actionDefinition($setup['actionIds']['pre']));
        self::assertSame(0, $this->enabled('muwa_agent_action', $setup['actionIds']['pre']));
        self::assertSame(1, $this->enabled('muwa_agent_action', $setup['actionIds']['post']));
        self::assertSame(0, $this->enabled('muwa_agent_repository_hook', $setup['hookIds']['post']));
        self::assertSame(1, $this->enabled('muwa_agent_repository_hook', $setup['hookIds']['pre']));
    }

    public function testActivateProtectsAndNeverThrows(): void
    {
        $setup = $this->legacySetup('nextcloud');

        $this->plugin()->activate($this->createMock(ActivateContext::class));

        self::assertStringContainsString('"widenMode":true', $this->actionDefinition($setup['actionIds']['pre']));

        SetupTables::drop($this->connection);
        $this->plugin()->activate($this->createMock(ActivateContext::class));
        $this->plugin()->postUpdate($this->createMock(UpdateContext::class));
        $this->addToAssertionCount(1);
    }

    public function testCommandReportsAndFailsWhileSetupsRemain(): void
    {
        $broken = $this->legacySetup('nextcloud');
        $this->legacySetup('immich');
        $values = $this->setupRow($broken['id'])['values'];
        $this->setValues($broken['id'], '{}');
        $tester = new CommandTester(new ProtectSetupsCommand($this->upgrade()));

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertSame("Protected: 1\nFailed: 1\nRemaining unprotected: 1\n", $tester->getDisplay(true));

        $this->setValues($broken['id'], (string) $values);
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertSame("Protected: 1\nFailed: 0\nRemaining unprotected: 0\n", $tester->getDisplay(true));
    }

    public function testNoSetupsGivesZero(): void
    {
        self::assertSame(0, $this->upgrade()->protectExistingSetups(Context::createDefaultContext()));
        self::assertSame(0, $this->upgrade()->unprotectedCount());
    }

    /**
     * A setup as saved before 0.9.0: no widenMode key in the stored options.
     *
     * @param array<string, mixed> $overrides
     * @return array{id: string, actionIds: array<string, string>, hookIds: array<string, string>}
     */
    private function legacySetup(string $template, array $overrides = []): array
    {
        $setup = $this->configuratorIn(HostEnvironmentFiles::create(false, false, false))
            ->save($this->draft($template, $overrides), Context::createDefaultContext());
        $this->unprotect($setup['id']);

        return $setup;
    }

    private function unprotect(string $id): void
    {
        $this->connection->executeStatement(
            'UPDATE `muwa_agent_setup` SET `options` = JSON_REMOVE(`options`, \'$.widenMode\') WHERE `id` = UNHEX(:id)',
            ['id' => $id]
        );
    }

    private function setValues(string $id, string $json): void
    {
        $this->connection->executeStatement('UPDATE `muwa_agent_setup` SET `values` = :values WHERE `id` = UNHEX(:id)', ['values' => $json, 'id' => $id]);
    }

    private function enabled(string $table, string $id): int
    {
        return (int) $this->connection->fetchOne('SELECT `enabled` FROM `' . $table . '` WHERE `id` = UNHEX(:id)', ['id' => $id]);
    }

    private function plugin(): MuckiSafeAgentPlugin
    {
        $plugin = new MuckiSafeAgentPlugin(true, dirname(__DIR__, 4));
        $plugin->setContainer(self::getContainer());

        return $plugin;
    }

    private function upgrade(): ReadAccessUpgrade
    {
        $upgrade = self::getContainer()->get(ReadAccessUpgrade::class);
        self::assertInstanceOf(ReadAccessUpgrade::class, $upgrade);

        return $upgrade;
    }
}
