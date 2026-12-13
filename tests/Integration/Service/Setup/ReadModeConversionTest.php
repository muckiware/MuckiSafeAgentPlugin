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

use MuckiSafeAgentPlugin\Service\Setup\ReadModeConversion;
use MuckiSafeAgentPlugin\Service\Setup\ReadModeResolver;
use MuckiSafeAgentPlugin\Service\Setup\SetupException;
use MuckiSafeAgentPlugin\Service\Setup\SetupSourceWriter;
use MuckiSafeAgentPlugin\tests\Support\HostEnvironmentFiles;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Task 11 (spec 5.9): "Auf Capability umstellen" previews the conversion of
 * an `acl` setup (conditions, repository paths with override paths
 * preselected, /host sources) and converts it: selected entries removed,
 * setup re-saved in mode `capability` with its /host sources.
 */
final class ReadModeConversionTest extends TestCase
{
    use KernelTestBehaviour;
    use SetupFixtures;

    private const NEXTCLOUD_SOURCES = ['/host/srv/nextcloud/data', '/host/srv/nextcloud/db-dumps', '/host/srv/nextcloud/html/config'];

    protected function setUp(): void
    {
        $this->setUpSetupFixtures();
    }

    protected function tearDown(): void
    {
        $this->tearDownSetupFixtures();
    }

    public function testPreviewPreselectsOverridePaths(): void
    {
        $id = $this->aclSetup(true);
        $override = $this->appendForeignSource('/srv/nextcloud/data');
        $other = $this->appendForeignSource('/var/www/other');

        $preview = $this->conversion(HostEnvironmentFiles::capable())->preview($id);

        self::assertTrue($preview['possible']);
        self::assertSame([], $preview['reasons']);
        self::assertSame([
            ['id' => $override, 'path' => '/srv/nextcloud/data', 'preselected' => true],
            ['id' => $other, 'path' => '/var/www/other', 'preselected' => false],
        ], $preview['repositoryPaths']);
        self::assertSame(self::NEXTCLOUD_SOURCES, $preview['sources']);
        self::assertSame('acl', $this->setupRow($id)['read_mode']);
    }

    public function testPreviewNamesTheFailedConditions(): void
    {
        $id = $this->aclSetup(false);

        $preview = $this->conversion(HostEnvironmentFiles::create(true, false, true))->preview($id);

        self::assertFalse($preview['possible']);
        self::assertSame(['sameHost', 'capability', 'noNewPrivileges'], $preview['reasons']);
    }

    public function testPreviewWithoutTargetListsNoRepositoryPaths(): void
    {
        $setup = $this->configuratorIn(HostEnvironmentFiles::create(false, false, false))
            ->save($this->draft('nextcloud', [], ['sameHost' => true]), Context::createDefaultContext());

        $preview = $this->conversion(HostEnvironmentFiles::capable())->preview($setup['id']);

        self::assertTrue($preview['possible']);
        self::assertSame([], $preview['repositoryPaths']);
        self::assertSame([], $preview['sources']);
    }

    public function testConvertReplacesSelectedPathsAndWritesSources(): void
    {
        $id = $this->aclSetup(true);
        $override = $this->appendForeignSource('/srv/nextcloud/data');
        $this->appendForeignSource('/var/www/other');
        $preBefore = $this->preActionId($id);

        $result = $this->conversion(HostEnvironmentFiles::capable())->convert($id, [$override], Context::createDefaultContext());

        self::assertSame($id, $result['id']);
        self::assertSame('capability', $result['readMode']);
        self::assertStringContainsString('nextcloud-reader', $result['preview']['yaml']);
        self::assertSame(['/var/www/other', ...self::NEXTCLOUD_SOURCES], array_column($this->sourceEntries(), 'backupPath'));
        $row = $this->setupRow($id);
        self::assertSame('capability', $row['read_mode']);
        self::assertCount(3, json_decode((string) $row['backup_path_ids'], true));
        self::assertSame($preBefore, $this->preActionId($id));
        self::assertStringNotContainsString('filesystem.acl.read', $this->actionDefinition($preBefore));
        self::assertNotSame([], json_decode((string) $row['hook_ids'], true));
    }

    public function testConvertDropsTheWidenModeOfTheProtection(): void
    {
        $id = $this->aclSetup(true);
        $this->connection->executeStatement(
            'UPDATE `muwa_agent_setup` SET `options` = JSON_SET(`options`, \'$.widenMode\', JSON_OBJECT(\'data\', true, \'config\', true)) WHERE `id` = UNHEX(:id)',
            ['id' => $id]
        );

        $this->conversion(HostEnvironmentFiles::capable())->convert($id, [], Context::createDefaultContext());

        self::assertSame(['data' => false, 'config' => false], json_decode((string) $this->setupRow($id)['options'], true)['widenMode']);
    }

    public function testConvertRejectedWithoutCapability(): void
    {
        $id = $this->aclSetup(true);
        $override = $this->appendForeignSource('/srv/nextcloud/data');
        $entriesBefore = $this->sourceEntries();

        try {
            $this->conversion(HostEnvironmentFiles::create(true, false, false))->convert($id, [$override], Context::createDefaultContext());
            self::fail('The conversion must be rejected without the capability.');
        } catch (SetupException $exception) {
            self::assertSame(SetupException::CONVERSION_NOT_POSSIBLE, $exception->errorCode);
            self::assertSame(['capability'], $exception->fields);
        }

        self::assertSame($entriesBefore, $this->sourceEntries());
        self::assertSame('acl', $this->setupRow($id)['read_mode']);
    }

    public function testFailingResaveRestoresTheRemovedEntries(): void
    {
        $id = $this->aclSetup(true);
        $override = $this->appendForeignSource('/srv/nextcloud/data');
        $entriesBefore = $this->sourceEntries();
        $this->repointHookToForeignAction($id, 'pre');

        try {
            $this->conversion(HostEnvironmentFiles::capable())->convert($id, [$override], Context::createDefaultContext());
            self::fail('The re-pointed hook must abort the conversion.');
        } catch (SetupException $exception) {
            self::assertSame(SetupException::HOOK_CONFLICT, $exception->errorCode);
        }

        self::assertSame($entriesBefore, $this->sourceEntries());
        self::assertSame('acl', $this->setupRow($id)['read_mode']);
        self::assertNull($this->setupRow($id)['backup_path_ids']);
    }

    public function testConvertRejectsUnknownEntryIds(): void
    {
        $id = $this->aclSetup(true);
        $entriesBefore = $this->sourceEntries();

        try {
            $this->conversion(HostEnvironmentFiles::capable())->convert($id, [Uuid::randomHex()], Context::createDefaultContext());
            self::fail('Unknown entry ids must be rejected.');
        } catch (SetupException $exception) {
            self::assertSame(SetupException::INVALID_VALUES, $exception->errorCode);
            self::assertSame(['replaceEntryIds'], $exception->fields);
        }

        self::assertSame($entriesBefore, $this->sourceEntries());
        self::assertSame('acl', $this->setupRow($id)['read_mode']);
    }

    /** An `acl` setup bound to the repository, saved while the container lacked the capability. */
    private function aclSetup(bool $sameHost): string
    {
        $result = $this->configuratorIn(HostEnvironmentFiles::create(false, false, false))
            ->save($this->draft('nextcloud', ['hooks' => $this->hooks()], ['sameHost' => $sameHost]), Context::createDefaultContext());
        self::assertSame('acl', $result['readMode']);

        return $result['id'];
    }

    /** The setup's hook of the phase now points to a foreign action (hook modal): a conflict on the next save. */
    private function repointHookToForeignAction(string $setupId, string $phase): void
    {
        $actionId = Uuid::randomHex();
        $this->connection->insert('muwa_agent_action', [
            'id' => Uuid::fromHexToBytes($actionId),
            'technical_name' => 'foreign-action',
            'label' => 'Foreign action',
            'enabled' => 1,
            'definition' => '{"version":1,"steps":[]}',
            'definition_hash' => hash('sha256', '{"version":1,"steps":[]}', true),
            'required_capabilities' => '[]',
            'default_timeout_seconds' => 600,
            'max_timeout_seconds' => 1800,
            'retry_policy' => 'none',
            'idempotency_class' => 'safe',
            'created_at' => $this->now(),
        ]);
        $hookId = (string) json_decode((string) $this->setupRow($setupId)['hook_ids'], true)[$phase];
        $this->connection->executeStatement(
            'UPDATE `muwa_agent_repository_hook` SET `agent_action_id` = UNHEX(:action) WHERE `id` = UNHEX(:id)',
            ['action' => $actionId, 'id' => $hookId]
        );
    }

    private function preActionId(string $setupId): string
    {
        return (string) json_decode((string) $this->setupRow($setupId)['action_ids'], true)['pre'];
    }

    private function conversion(HostEnvironmentFiles $environment): ReadModeConversion
    {
        $sources = self::getContainer()->get(SetupSourceWriter::class);
        self::assertInstanceOf(SetupSourceWriter::class, $sources);

        return new ReadModeConversion(
            $this->connection,
            $this->configuratorIn($environment),
            new ReadModeResolver($environment->environment()),
            $sources
        );
    }
}
