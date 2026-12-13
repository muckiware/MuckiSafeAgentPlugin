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

require_once dirname(__DIR__, 4) . '/src/Migration/Migration1795478400CreateRollbackState.php';

use Doctrine\DBAL\Connection;
use MuckiSafeAgentPlugin\Migration\Migration1795478400CreateRollbackState;
use MuckiSafeAgentPlugin\Service\Hook\HookConfigurationException;
use MuckiSafeAgentPlugin\Service\Job\JobCreator;
use MuckiSafeAgentPlugin\Service\Job\PrepareWindow;
use MuckiSafeAgentPlugin\Service\Hook\RepositoryHookConfigurator;
use MuckiSafeAgentPlugin\Service\Hook\RepositoryHookDraft;
use MuckiSafeAgentPlugin\Service\Setup\MaintenancePurpose;
use MuckiSafeAgentPlugin\Service\Setup\ReadModeDowngradeException;
use MuckiSafeAgentPlugin\Service\Setup\ReadModeResolver;
use MuckiSafeAgentPlugin\Service\Setup\SetupConfigurator;
use MuckiSafeAgentPlugin\Service\Setup\SetupDraft;
use MuckiSafeAgentPlugin\Service\Setup\SetupException;
use MuckiSafeAgentPlugin\tests\Integration\Migration\SetupTables;
use MuckiSafeAgentPlugin\tests\Support\HostEnvironmentFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Api\Context\AdminApiSource;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Task 7: SetupConfigurator persists a setup, creates/updates/deactivates its
 * phase actions and binds hooks to a Facility repository in one transaction.
 * Actions are never deleted and foreign hooks are never touched.
 */
final class SetupConfiguratorTest extends TestCase
{
    use KernelTestBehaviour;

    private const PLUGIN_ROOT = __DIR__ . '/../../../..';
    private const NEXTCLOUD_SOURCES = ['/host/srv/nextcloud/data', '/host/srv/nextcloud/db-dumps', '/host/srv/nextcloud/html/config'];

    private Connection $connection;
    private Context $context;
    /** @var list<string> */
    private array $facilityRepositoryIds = [];
    private string $repositoryId;
    private string $hostId;
    /** @var list<HostEnvironmentFiles> */
    private array $environments = [];

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $this->context = Context::createDefaultContext();
        SetupTables::drop($connection);
        $this->dropAgentSchema();
        SetupTables::restore($connection);
        (new Migration1795478400CreateRollbackState())->update($connection);
        $this->repositoryId = $this->insertFacilityRepository();
        $this->hostId = $this->insertHost();
    }

    protected function tearDown(): void
    {
        foreach ($this->environments as $environment) {
            $environment->remove();
        }
        SetupTables::drop($this->connection);
        $this->dropAgentSchema();
        foreach ($this->facilityRepositoryIds as $id) {
            $this->connection->executeStatement('DELETE FROM `muwa_backup_repository` WHERE `id` = UNHEX(:id)', ['id' => $id]);
        }
    }

    public function testCreatesActionsPerPhase(): void
    {
        $result = $this->configurator()->save($this->draft('nextcloud'), $this->context);

        self::assertSame(['pre', 'post'], array_keys($result['actionIds']));
        self::assertSame([], $result['hookIds']);
        $pre = $this->actionRow($result['actionIds']['pre']);
        $post = $this->actionRow($result['actionIds']['post']);
        self::assertSame('setup-nextcloud-pre', $pre['technical_name']);
        self::assertSame('setup-nextcloud-post', $post['technical_name']);
        self::assertSame('non_retryable', $pre['idempotency_class']);
        self::assertSame('safe', $post['idempotency_class']);
        self::assertSame('Nextcloud (pre)', $pre['label']);
        self::assertSame([1, 1], [(int) $pre['enabled'], (int) $post['enabled']]);
        self::assertSame([1200, 1800], [(int) $pre['default_timeout_seconds'], (int) $pre['max_timeout_seconds']]);
        self::assertJsonStringEqualsJsonString($this->fixture('nextcloud/post.json'), (string) $post['definition']);

        $row = $this->setupRow($result['id']);
        self::assertSame('nextcloud', $row['short_name']);
        self::assertSame($result['preview']['policyHash'], $row['policy_hash']);
        self::assertSame($result['actionIds'], json_decode((string) $row['action_ids'], true));
        self::assertSame($this->templateId('nextcloud'), Uuid::fromBytesToHex((string) $row['template_id']));
        self::assertNull($row['facility_repository_id']);
        self::assertArrayHasKey('pre', $result['preview']['actions']);
    }

    public function testReopenUpdatesActionsInPlace(): void
    {
        $first = $this->configurator()->save($this->draft('nextcloud'), $this->context);
        $before = $this->actionRow($first['actionIds']['pre']);

        $second = $this->configurator()->save(
            $this->draft('nextcloud', ['id' => $first['id'], 'name' => 'Cloud'], ['keep' => 7]),
            $this->context
        );

        self::assertSame($first['id'], $second['id']);
        self::assertSame($first['actionIds'], $second['actionIds']);
        $after = $this->actionRow($first['actionIds']['pre']);
        self::assertNotSame($before['definition'], $after['definition']);
        self::assertStringContainsString('"keep":7', (string) $after['definition']);
        self::assertSame('setup-nextcloud-pre', $after['technical_name']);
        self::assertSame('Cloud (pre)', $after['label']);
        // pre, post + maintenance (prepare, gap-check, revoke-preview, revoke)
        self::assertSame(6, $this->actionCount('setup-nextcloud%'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `muwa_agent_setup`'));
        self::assertSame('Cloud', $this->setupRow($first['id'])['name']);
    }

    public function testRemovedPhaseDeactivatesAndDetachesAction(): void
    {
        $first = $this->configurator()->save($this->draft('nextcloud', ['hooks' => $this->hooks()]), $this->context);
        self::assertSame(['pre', 'post'], array_keys($first['hookIds']));

        $second = $this->configurator()->save($this->withoutHealthCheck($first['id']), $this->context);

        self::assertSame(['pre' => $first['actionIds']['pre']], $second['actionIds']);
        self::assertSame(['pre' => $first['hookIds']['pre']], $second['hookIds']);
        self::assertSame(0, (int) $this->actionRow($first['actionIds']['post'])['enabled']);
        self::assertSame(1, (int) $this->actionRow($first['actionIds']['pre'])['enabled']);
        self::assertFalse($this->hookExists($first['hookIds']['post']));
        self::assertTrue($this->hookExists($first['hookIds']['pre']));
        $row = $this->setupRow($first['id']);
        self::assertSame($second['actionIds'], json_decode((string) $row['action_ids'], true));
        self::assertSame($second['hookIds'], json_decode((string) $row['hook_ids'], true));
    }

    public function testReaddedPhaseGetsNewActionWithCounter(): void
    {
        $first = $this->configurator()->save($this->draft('nextcloud', ['hooks' => $this->hooks()]), $this->context);
        $this->configurator()->save($this->withoutHealthCheck($first['id']), $this->context);

        $third = $this->configurator()->save(
            $this->draft('nextcloud', ['id' => $first['id'], 'hooks' => $this->hooks()]),
            $this->context
        );

        self::assertSame($first['actionIds']['pre'], $third['actionIds']['pre']);
        self::assertNotSame($first['actionIds']['post'], $third['actionIds']['post']);
        self::assertSame('setup-nextcloud-post-2', $this->actionRow($third['actionIds']['post'])['technical_name']);
        self::assertSame(0, (int) $this->actionRow($first['actionIds']['post'])['enabled']);
        self::assertSame($third['actionIds']['post'], $this->hookActionId($third['hookIds']['post']));
    }

    public function testReusedShortNameGetsCounterSuffix(): void
    {
        $first = $this->configurator()->save($this->draft('nextcloud'), $this->context);
        $this->configurator()->delete($first['id'], $this->context);

        $second = $this->configurator()->save($this->draft('nextcloud'), $this->context);

        self::assertNotSame($first['id'], $second['id']);
        self::assertSame('setup-nextcloud-pre-2', $this->actionRow($second['actionIds']['pre'])['technical_name']);
        self::assertSame('setup-nextcloud-post-2', $this->actionRow($second['actionIds']['post'])['technical_name']);
        self::assertSame(0, (int) $this->actionRow($first['actionIds']['pre'])['enabled']);
    }

    public function testForeignHookAbortsWithoutWriting(): void
    {
        $foreignAction = $this->insertForeignAction();
        $foreignHook = $this->hookConfigurator()->save(RepositoryHookDraft::fromPayload([
            'facilityRepositoryId' => $this->repositoryId,
            'phase' => 'post',
            'agentHostId' => $this->hostId,
            'agentActionId' => $foreignAction,
        ]), $this->context);
        $before = $this->hookRow($foreignHook);

        try {
            $this->configurator()->save($this->draft('nextcloud', ['hooks' => $this->hooks()]), $this->context);
            self::fail('A foreign hook must abort the save.');
        } catch (SetupException $exception) {
            self::assertSame(SetupException::HOOK_CONFLICT, $exception->errorCode);
            self::assertSame(['hooks.post'], $exception->fields);
            self::assertStringContainsString('foreign-action', $exception->getMessage());
        }

        self::assertSame(0, $this->actionCount('setup-%'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `muwa_agent_setup`'));
        self::assertSame($before, $this->hookRow($foreignHook));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `muwa_agent_repository_hook`'));
    }

    /** @return iterable<string, array{string}> */
    public static function runningStatuses(): iterable
    {
        foreach (['queued', 'claimed', 'running', 'cancel_requested'] as $status) {
            yield $status => [$status];
        }
    }

    #[DataProvider('runningStatuses')]
    public function testRunningJobBlocksPhaseRemoval(string $status): void
    {
        $first = $this->configurator()->save($this->draft('nextcloud', ['hooks' => $this->hooks()]), $this->context);
        $this->insertJob($first['actionIds']['post'], $status);

        try {
            $this->configurator()->save($this->withoutHealthCheck($first['id']), $this->context);
            self::fail('A running job must block the phase removal.');
        } catch (SetupException $exception) {
            self::assertSame(SetupException::JOB_RUNNING, $exception->errorCode);
            self::assertSame(['phase.post'], $exception->fields);
        }

        self::assertSame(1, (int) $this->actionRow($first['actionIds']['post'])['enabled']);
        self::assertTrue($this->hookExists($first['hookIds']['post']));
        self::assertSame($first['actionIds'], json_decode((string) $this->setupRow($first['id'])['action_ids'], true));
    }

    public function testFinishedJobDoesNotBlockPhaseRemoval(): void
    {
        $first = $this->configurator()->save($this->draft('nextcloud'), $this->context);
        $this->insertJob($first['actionIds']['post'], 'succeeded');

        $second = $this->configurator()->save($this->withoutHealthCheck($first['id'], false), $this->context);

        self::assertSame(['pre'], array_keys($second['actionIds']));
    }

    public function testRepositoryChangeMovesHooks(): void
    {
        $first = $this->configurator()->save($this->draft('nextcloud', ['hooks' => $this->hooks()]), $this->context);
        $otherRepository = $this->insertFacilityRepository();

        $second = $this->configurator()->save(
            $this->draft('nextcloud', ['id' => $first['id'], 'hooks' => $this->hooks($otherRepository)]),
            $this->context
        );

        self::assertSame(0, $this->hookCount($this->repositoryId));
        self::assertSame(2, $this->hookCount($otherRepository));
        self::assertSame(['pre', 'post'], array_keys($second['hookIds']));
        foreach ($second['hookIds'] as $phase => $hookId) {
            $hook = $this->hookRow($hookId);
            self::assertSame($otherRepository, Uuid::fromBytesToHex((string) $hook['facility_repository_id']));
            self::assertSame($second['actionIds'][$phase], Uuid::fromBytesToHex((string) $hook['agent_action_id']));
            self::assertSame(1200, (int) $hook['timeout_seconds']);
            self::assertSame(1, (int) $hook['fail_on_error']);
        }
        self::assertSame($otherRepository, Uuid::fromBytesToHex((string) $this->setupRow($first['id'])['facility_repository_id']));
    }

    public function testRepositoryChangeIsBlockedByRunningJob(): void
    {
        $first = $this->configurator()->save($this->draft('nextcloud', ['hooks' => $this->hooks()]), $this->context);
        $this->insertJob($first['actionIds']['pre'], 'running');

        try {
            $this->configurator()->save(
                $this->draft('nextcloud', ['id' => $first['id'], 'hooks' => $this->hooks($this->insertFacilityRepository())]),
                $this->context
            );
            self::fail('A running job must block moving its hook.');
        } catch (SetupException $exception) {
            self::assertSame(SetupException::JOB_RUNNING, $exception->errorCode);
            self::assertSame(['phase.pre'], $exception->fields);
        }
        self::assertSame(2, $this->hookCount($this->repositoryId));
    }

    public function testFinallyHookBudgetIsCappedAt600(): void
    {
        $result = $this->configurator()->save(
            $this->draft('jellyfin', ['hooks' => $this->hooks()], ['defaultTimeoutSeconds' => 900, 'failOnError' => false]),
            $this->context
        );

        self::assertSame(['pre', 'finally'], array_keys($result['hookIds']));
        self::assertSame(900, (int) $this->hookRow($result['hookIds']['pre'])['timeout_seconds']);
        self::assertSame(600, (int) $this->hookRow($result['hookIds']['finally'])['timeout_seconds']);
        self::assertSame(0, (int) $this->hookRow($result['hookIds']['finally'])['fail_on_error']);
    }

    public function testDeleteRemovesHooksAndDeactivatesActions(): void
    {
        $first = $this->configurator()->save($this->draft('nextcloud', ['hooks' => $this->hooks()]), $this->context);

        $this->configurator()->delete($first['id'], $this->context);

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `muwa_agent_setup`'));
        self::assertSame(0, $this->hookCount($this->repositoryId));
        foreach ($first['actionIds'] as $actionId) {
            self::assertSame(0, (int) $this->actionRow($actionId)['enabled']);
        }
        $this->assertSetupException(SetupException::SETUP_NOT_FOUND, [], fn () => $this->configurator()->delete($first['id'], $this->context));
    }

    public function testRepointedHookIsNotDeletedOnSetupDelete(): void
    {
        $first = $this->configurator()->save($this->draft('nextcloud', ['hooks' => $this->hooks()]), $this->context);
        $foreignAction = $this->insertForeignAction();
        $hookId = $this->repointHook('pre', $foreignAction);
        self::assertSame($first['hookIds']['pre'], $hookId);

        $this->configurator()->delete($first['id'], $this->context);

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `muwa_agent_setup`'));
        self::assertTrue($this->hookExists($hookId));
        self::assertSame($foreignAction, $this->hookActionId($hookId));
        self::assertFalse($this->hookExists($first['hookIds']['post']));
        self::assertSame(1, $this->hookCount($this->repositoryId));
        foreach ($first['actionIds'] as $actionId) {
            self::assertSame(0, (int) $this->actionRow($actionId)['enabled']);
        }
    }

    public function testRepointedHookIsNotOverwrittenOnResave(): void
    {
        $first = $this->configurator()->save($this->draft('nextcloud', ['hooks' => $this->hooks()]), $this->context);
        $foreignAction = $this->insertForeignAction();
        $hookId = $this->repointHook('pre', $foreignAction);
        $before = $this->hookRow($hookId);
        $setupBefore = $this->setupRow($first['id']);

        $this->assertSetupException(
            SetupException::HOOK_CONFLICT,
            ['hooks.pre'],
            fn () => $this->configurator()->save($this->draft('nextcloud', ['id' => $first['id'], 'name' => 'Cloud']), $this->context)
        );

        self::assertSame($before, $this->hookRow($hookId));
        self::assertSame($foreignAction, $this->hookActionId($hookId));
        self::assertSame($setupBefore, $this->setupRow($first['id']));
    }

    public function testRepointedHookIsKeptWhenPhaseRemoved(): void
    {
        $first = $this->configurator()->save($this->draft('nextcloud', ['hooks' => $this->hooks()]), $this->context);
        $foreignAction = $this->insertForeignAction();
        $hookId = $this->repointHook('post', $foreignAction);

        $second = $this->configurator()->save($this->withoutHealthCheck($first['id']), $this->context);

        self::assertSame(['pre' => $first['hookIds']['pre']], $second['hookIds']);
        self::assertTrue($this->hookExists($hookId));
        self::assertSame($foreignAction, $this->hookActionId($hookId));
        self::assertSame(0, (int) $this->actionRow($first['actionIds']['post'])['enabled']);
        self::assertSame($second['hookIds'], json_decode((string) $this->setupRow($first['id'])['hook_ids'], true));
    }

    public function testDeleteIsBlockedByRunningJob(): void
    {
        $first = $this->configurator()->save($this->draft('nextcloud', ['hooks' => $this->hooks()]), $this->context);
        $this->insertJob($first['actionIds']['pre'], 'claimed');

        $this->assertSetupException(
            SetupException::JOB_RUNNING,
            ['phase.pre'],
            fn () => $this->configurator()->delete($first['id'], $this->context)
        );

        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `muwa_agent_setup`'));
        self::assertSame(2, $this->hookCount($this->repositoryId));
        self::assertSame(1, (int) $this->actionRow($first['actionIds']['pre'])['enabled']);
    }

    public function testMissingActionIsRecreated(): void
    {
        $first = $this->configurator()->save($this->draft('nextcloud'), $this->context);
        $this->connection->executeStatement(
            'DELETE FROM `muwa_agent_action` WHERE `id` = UNHEX(:id)',
            ['id' => $first['actionIds']['pre']]
        );

        $second = $this->configurator()->save($this->draft('nextcloud', ['id' => $first['id']]), $this->context);

        self::assertNotSame($first['actionIds']['pre'], $second['actionIds']['pre']);
        self::assertSame($first['actionIds']['post'], $second['actionIds']['post']);
        self::assertSame('setup-nextcloud-pre', $this->actionRow($second['actionIds']['pre'])['technical_name']);
    }

    public function testShortNameImmutable(): void
    {
        $first = $this->configurator()->save($this->draft('nextcloud'), $this->context);

        $this->assertSetupException(
            SetupException::INVALID_VALUES,
            ['shortName'],
            fn () => $this->configurator()->save($this->draft('nextcloud', ['id' => $first['id'], 'shortName' => 'cloud']), $this->context)
        );
        self::assertSame('nextcloud', $this->setupRow($first['id'])['short_name']);
    }

    public function testShortNamePrefixCollision(): void
    {
        $this->configurator()->save($this->draft('nextcloud', ['shortName' => 'next']), $this->context);
        foreach (['next', 'next-cloud'] as $taken) {
            $this->assertSetupException(
                SetupException::SHORT_NAME_TAKEN,
                ['shortName'],
                fn () => $this->configurator()->save($this->draft('nextcloud', ['shortName' => $taken]), $this->context)
            );
        }
        $this->configurator()->save($this->draft('jellyfin', ['shortName' => 'media-box']), $this->context);
        $this->assertSetupException(
            SetupException::SHORT_NAME_TAKEN,
            ['shortName'],
            fn () => $this->configurator()->save($this->draft('jellyfin', ['shortName' => 'media']), $this->context)
        );

        $allowed = $this->configurator()->save($this->draft('nextcloud', ['shortName' => 'nextcloud']), $this->context);
        self::assertSame('setup-nextcloud-pre', $this->actionRow($allowed['actionIds']['pre'])['technical_name']);
        self::assertSame(3, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `muwa_agent_setup`'));
    }

    public function testUnknownSetupIsReported(): void
    {
        $this->assertSetupException(
            SetupException::SETUP_NOT_FOUND,
            [],
            fn () => $this->configurator()->save($this->draft('nextcloud', ['id' => Uuid::randomHex()]), $this->context)
        );
        self::assertSame(0, $this->actionCount('setup-%'));
    }

    public function testInvalidValuesAbortWithoutWriting(): void
    {
        $this->assertSetupException(
            SetupException::INVALID_VALUES,
            ['values.database'],
            fn () => $this->configurator()->save($this->draft('nextcloud', [], [], ['database' => 'bad name!']), $this->context)
        );
        self::assertSame(0, $this->actionCount('setup-%'));
    }

    public function testHealthCheckMayOnlyBeRemovedOrRestored(): void
    {
        $modified = $this->draft('nextcloud')->blueprint;
        $modified['healthCheck']['defaultPath'] = '/other.php';
        $this->assertSetupException(
            SetupException::INVALID_BLUEPRINT,
            ['blueprint'],
            fn () => $this->configurator()->save($this->draft('nextcloud', ['blueprint' => $modified]), $this->context)
        );

        $first = $this->configurator()->save($this->draft('nextcloud'), $this->context);
        $this->configurator()->save($this->withoutHealthCheck($first['id'], false), $this->context);
        $stored = json_decode((string) $this->setupRow($first['id'])['blueprint'], true, 64, JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('healthCheck', $stored);
        $this->assertSetupException(
            SetupException::INVALID_BLUEPRINT,
            ['blueprint'],
            fn () => $this->configurator()->save($this->draft('nextcloud', ['id' => $first['id'], 'blueprint' => $modified]), $this->context)
        );

        // Without its template there is nothing to restore from.
        $this->connection->executeStatement('DELETE FROM `muwa_agent_setup_template` WHERE `id` = UNHEX(:id)', ['id' => $this->templateId('nextcloud')]);
        $this->assertSetupException(
            SetupException::INVALID_BLUEPRINT,
            ['blueprint'],
            fn () => $this->configurator()->save($this->draft('nextcloud', ['id' => $first['id'], 'templateId' => null]), $this->context)
        );
        self::assertSame(['pre'], array_keys(json_decode((string) $this->setupRow($first['id'])['action_ids'], true)));
    }

    public function testNewSetupRequiresTemplate(): void
    {
        $this->assertSetupException(
            SetupException::INVALID_VALUES,
            ['templateId'],
            fn () => $this->configurator()->save($this->draft('nextcloud', ['templateId' => null]), $this->context)
        );
        $this->assertSetupException(
            SetupException::TEMPLATE_NOT_FOUND,
            ['templateId'],
            fn () => $this->configurator()->save($this->draft('nextcloud', ['templateId' => Uuid::randomHex()]), $this->context)
        );
        self::assertSame(0, $this->actionCount('setup-%'));
    }

    public function testBlueprintMustMatchTemplate(): void
    {
        $bitwarden = $this->draft('bitwarden');
        $blueprint = $bitwarden->blueprint;
        $blueprint['containerCommand']['argv'] = ['/backup-db.sh', '--full'];
        $this->assertSetupException(
            SetupException::INVALID_BLUEPRINT,
            ['blueprint'],
            fn () => $this->configurator()->save($this->draft('bitwarden', ['blueprint' => $blueprint]), $this->context)
        );

        $blueprint = $this->draft('nextcloud')->blueprint;
        $blueprint['database']['engine'] = 'mysql';
        $this->assertSetupException(
            SetupException::INVALID_BLUEPRINT,
            ['blueprint'],
            fn () => $this->configurator()->save($this->draft('nextcloud', ['blueprint' => $blueprint]), $this->context)
        );

        $first = $this->configurator()->save($this->draft('nextcloud'), $this->context);
        $blueprint = $this->draft('nextcloud')->blueprint;
        $blueprint['healthCheck']['defaultPath'] = '/other.php';
        $this->assertSetupException(
            SetupException::INVALID_BLUEPRINT,
            ['blueprint'],
            fn () => $this->configurator()->save($this->draft('nextcloud', ['id' => $first['id'], 'blueprint' => $blueprint]), $this->context)
        );
        self::assertSame(6, $this->actionCount('setup-%'));
    }

    public function testBlueprintKeyOrderDoesNotMatter(): void
    {
        $blueprint = array_reverse($this->draft('nextcloud')->blueprint, true);

        $result = $this->configurator()->save($this->draft('nextcloud', ['blueprint' => $blueprint]), $this->context);

        self::assertSame(['pre', 'post'], array_keys($result['actionIds']));
    }

    public function testExtendableFoldersMayChange(): void
    {
        $first = $this->configurator()->save($this->draft('database-folders'), $this->context);
        $stored = json_decode((string) $this->setupRow($first['id'])['blueprint'], true, 64, JSON_THROW_ON_ERROR);
        self::assertSame(['data', 'uploads'], array_column($stored['folders'], 'key'));

        $values = $this->draft('database-folders')->values;
        unset($values['folders']['uploads']);
        $this->configurator()->save(
            $this->draft('database-folders', ['id' => $first['id'], 'values' => $values]),
            $this->context
        );
        $stored = json_decode((string) $this->setupRow($first['id'])['blueprint'], true, 64, JSON_THROW_ON_ERROR);
        self::assertSame(['data'], array_column($stored['folders'], 'key'));

        $values['folders']['logs'] = ['label' => 'Logs', 'path' => '/srv/dbfolders/logs'];
        $this->configurator()->save(
            $this->draft('database-folders', ['id' => $first['id'], 'values' => $values]),
            $this->context
        );
        $stored = json_decode((string) $this->setupRow($first['id'])['blueprint'], true, 64, JSON_THROW_ON_ERROR);
        self::assertSame(['data', 'logs'], array_column($stored['folders'], 'key'));
    }

    public function testNonExtendableFoldersMustMatch(): void
    {
        $draft = $this->draft('nextcloud');
        $blueprint = $draft->blueprint;
        $blueprint['folders'] = array_values(array_filter($blueprint['folders'], static fn (array $folder): bool => $folder['key'] !== 'config'));
        $values = $draft->values;
        unset($values['folders']['config']);
        $this->assertSetupException(
            SetupException::INVALID_BLUEPRINT,
            ['blueprint'],
            fn () => $this->configurator()->save($this->draft('nextcloud', ['blueprint' => $blueprint, 'values' => $values]), $this->context)
        );

        $blueprint = $draft->blueprint;
        $blueprint['folders'][0]['label'] = 'Andere Daten';
        $this->assertSetupException(
            SetupException::INVALID_BLUEPRINT,
            ['blueprint'],
            fn () => $this->configurator()->save($this->draft('nextcloud', ['blueprint' => $blueprint]), $this->context)
        );
        self::assertSame(0, $this->actionCount('setup-%'));
    }

    public function testReopenWithoutHooksKeyKeepsHooks(): void
    {
        $first = $this->configurator()->save($this->draft('nextcloud', ['hooks' => $this->hooks()]), $this->context);
        $this->insertJob($first['actionIds']['pre'], 'running');

        $second = $this->configurator()->save($this->draft('nextcloud', ['id' => $first['id'], 'name' => 'Cloud']), $this->context);

        self::assertSame($first['hookIds'], $second['hookIds']);
        self::assertSame(2, $this->hookCount($this->repositoryId));
        self::assertSame('Cloud (pre)', $this->actionRow($first['actionIds']['pre'])['label']);
        $row = $this->setupRow($first['id']);
        self::assertSame($this->repositoryId, Uuid::fromBytesToHex((string) $row['facility_repository_id']));
        self::assertSame($this->hostId, Uuid::fromBytesToHex((string) $row['agent_host_id']));
    }

    public function testExplicitNullRemovesHooks(): void
    {
        $first = $this->configurator()->save($this->draft('nextcloud', ['hooks' => $this->hooks()]), $this->context);

        $second = $this->configurator()->save($this->draft('nextcloud', ['id' => $first['id'], 'hooks' => null]), $this->context);

        self::assertSame([], $second['hookIds']);
        self::assertSame(0, $this->hookCount($this->repositoryId));
        self::assertSame(['pre', 'post'], array_keys($second['actionIds']));
        $row = $this->setupRow($first['id']);
        self::assertNull($row['facility_repository_id']);
        self::assertNull($row['agent_host_id']);
        self::assertSame('{}', (string) $row['hook_ids']);
    }

    public function testLegacyHookConflictAbortsWithoutWriting(): void
    {
        $legacyRepository = $this->insertFacilityRepository('batch');

        try {
            $this->configurator()->save($this->draft('nextcloud', ['hooks' => $this->hooks($legacyRepository)]), $this->context);
            self::fail('An active legacy hook must abort the save.');
        } catch (HookConfigurationException $exception) {
            self::assertSame(HookConfigurationException::LEGACY_HOOK_CONFLICT, $exception->errorCode);
        }

        self::assertSame(0, $this->actionCount('setup-%'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `muwa_agent_setup`'));
        self::assertSame(0, $this->hookCount($legacyRepository));
    }

    public function testSaveCreatesPrepareAction(): void
    {
        $result = $this->configurator()->save($this->draft('nextcloud'), $this->context);

        $prepareId = $this->prepareActionId($result['id']);
        self::assertNotNull($prepareId);
        $action = $this->actionRow($prepareId);
        self::assertSame('setup-nextcloud-prepare', $action['technical_name']);
        self::assertSame('Nextcloud (prepare)', $action['label']);
        self::assertSame(1, (int) $action['enabled']);
        self::assertSame('safe', $action['idempotency_class']);
        self::assertNotContains($prepareId, $result['actionIds']);
        self::assertNotContains($prepareId, json_decode((string) $this->setupRow($result['id'])['action_ids'], true));
    }

    public function testSaveWithHooksDoesNotAttachPrepare(): void
    {
        $result = $this->configurator()->save($this->draft('nextcloud', ['hooks' => $this->hooks()]), $this->context);

        self::assertSame(['pre', 'post'], array_keys($result['hookIds']));
        self::assertSame(2, $this->hookCount($this->repositoryId));
        self::assertNotNull($this->prepareActionId($result['id']));
    }

    public function testReopenKeepsPrepareActionInPlace(): void
    {
        $first = $this->configurator()->save($this->draft('nextcloud'), $this->context);
        $second = $this->configurator()->save($this->draft('nextcloud', ['id' => $first['id'], 'name' => 'Cloud']), $this->context);

        $prepareId = $this->prepareActionId($first['id']);
        self::assertSame($prepareId, $this->prepareActionId($second['id']));
        self::assertSame('Cloud (prepare)', $this->actionRow((string) $prepareId)['label']);
        self::assertSame(1, $this->actionCount('setup-nextcloud-prepare%'));
    }

    public function testRemovingGrantReadDeactivatesPrepareAction(): void
    {
        $first = $this->configurator()->save($this->draft('database-folders'), $this->context);
        $prepareId = (string) $this->prepareActionId($first['id']);
        $this->insertPrepareJob($prepareId, 'succeeded');

        $this->configurator()->save($this->withoutGrantRead($first['id']), $this->context);

        self::assertSame(0, (int) $this->actionRow($prepareId)['enabled']);
        self::assertNull($this->prepareActionId($first['id']));
    }

    public function testRemovingGrantReadBlockedByRunningPrepareJob(): void
    {
        $first = $this->configurator()->save($this->draft('database-folders'), $this->context);
        $prepareId = (string) $this->prepareActionId($first['id']);
        $this->insertPrepareJob($prepareId, 'running');

        $this->assertSetupException(SetupException::JOB_RUNNING, ['phase.prepare'], fn () => $this->configurator()->save(
            $this->withoutGrantRead($first['id']),
            $this->context
        ));
        self::assertSame(1, (int) $this->actionRow($prepareId)['enabled']);
        self::assertSame($prepareId, $this->prepareActionId($first['id']));
    }

    public function testChangedDefinitionBlockedByRunningPrepareJob(): void
    {
        $first = $this->configurator()->save($this->draft('database-folders'), $this->context);
        $prepareId = (string) $this->prepareActionId($first['id']);
        $definition = $this->actionRow($prepareId)['definition'];
        $this->insertPrepareJob($prepareId, 'queued');
        $values = $this->draft('database-folders')->values;
        $values['folders']['logs'] = ['label' => 'Logs', 'path' => '/srv/dbfolders/logs'];

        $this->assertSetupException(SetupException::JOB_RUNNING, ['phase.prepare'], fn () => $this->configurator()->save(
            $this->draft('database-folders', ['id' => $first['id'], 'values' => $values]),
            $this->context
        ));
        self::assertSame($definition, $this->actionRow($prepareId)['definition']);
        self::assertSame($prepareId, $this->prepareActionId($first['id']));
    }

    public function testDeleteBlockedByRunningPrepareJob(): void
    {
        $result = $this->configurator()->save($this->draft('nextcloud'), $this->context);
        $this->insertPrepareJob((string) $this->prepareActionId($result['id']), 'running');

        $this->assertSetupException(SetupException::JOB_RUNNING, ['phase.prepare'], fn () => $this->configurator()->delete($result['id'], $this->context));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `muwa_agent_setup`'));
    }

    public function testDeleteDeactivatesPrepareAction(): void
    {
        $result = $this->configurator()->save($this->draft('nextcloud'), $this->context);
        $prepareId = (string) $this->prepareActionId($result['id']);

        $this->configurator()->delete($result['id'], $this->context);

        self::assertSame(0, (int) $this->actionRow($prepareId)['enabled']);
    }

    public function testEnsureMaintenanceActionForLegacySetup(): void
    {
        $result = $this->configurator()->save($this->draft('nextcloud'), $this->context);
        $this->connection->executeStatement('UPDATE `muwa_agent_action` SET `enabled` = 0 WHERE `id` = UNHEX(:id)', ['id' => $this->prepareActionId($result['id'])]);
        $this->connection->executeStatement('UPDATE `muwa_agent_setup` SET `prepare_action_id` = NULL WHERE `id` = UNHEX(:id)', ['id' => $result['id']]);

        $id = $this->configurator()->ensureMaintenanceAction($result['id']);

        self::assertNotNull($id);
        self::assertSame(1, (int) $this->actionRow($id)['enabled']);
        self::assertSame($id, $this->prepareActionId($result['id']));
        self::assertSame($id, $this->configurator()->ensureMaintenanceAction($result['id']));
    }

    public function testNewSetupGetsResolvedMode(): void
    {
        $capable = $this->configuratorIn(HostEnvironmentFiles::capable());
        $acl = $this->configuratorIn(HostEnvironmentFiles::create(true, false, false));

        $first = $capable->save($this->draft('nextcloud', [], [], ['sameHost' => true]), $this->context);
        $second = $acl->save($this->draft('database-folders', [], [], ['sameHost' => true]), $this->context);

        self::assertSame('capability', $first['readMode']);
        self::assertFalse($first['readModeDowngraded']);
        self::assertSame('capability', $this->setupRow($first['id'])['read_mode']);
        $pre = (string) $this->actionRow($first['actionIds']['pre'])['definition'];
        self::assertStringNotContainsString('filesystem.acl.read', $pre);
        self::assertStringContainsString('readCapability: dacReadSearch', $first['preview']['yaml']);
        self::assertSame('acl', $second['readMode']);
        self::assertFalse($second['readModeDowngraded']);
        self::assertSame('acl', $this->setupRow($second['id'])['read_mode']);
        self::assertStringNotContainsString('readCapability', $second['preview']['yaml']);
    }

    public function testNewSetupWithoutConfirmedSameHostGetsAcl(): void
    {
        $result = $this->configuratorIn(HostEnvironmentFiles::capable())->save($this->draft('nextcloud'), $this->context);

        self::assertSame('acl', $result['readMode']);
        self::assertStringContainsString('filesystem.acl.read', (string) $this->actionRow($result['actionIds']['pre'])['definition']);
    }

    public function testExistingAclSetupStaysAclWhenCapable(): void
    {
        $first = $this->configuratorIn(HostEnvironmentFiles::create(false, true, false))
            ->save($this->draft('nextcloud', [], [], ['sameHost' => true]), $this->context);
        self::assertSame('acl', $first['readMode']);

        $second = $this->configuratorIn(HostEnvironmentFiles::capable())
            ->save($this->draft('nextcloud', ['id' => $first['id']], ['widenMode' => ['data' => true]], ['sameHost' => true]), $this->context);

        self::assertSame('acl', $second['readMode']);
        self::assertFalse($second['readModeDowngraded']);
        self::assertSame('acl', $this->setupRow($first['id'])['read_mode']);
        self::assertMatchesRegularExpression('/"widenMode":\s*true/', (string) $this->actionRow($second['actionIds']['pre'])['definition']);
        self::assertSame($first['preview']['policyHash'], $second['preview']['policyHash']);
    }

    public function testCapabilitySetupDowngradesWhenCapabilityMissing(): void
    {
        $first = $this->configuratorIn(HostEnvironmentFiles::capable())
            ->save($this->draft('nextcloud', [], [], ['sameHost' => true]), $this->context);
        self::assertSame('capability', $first['readMode']);

        $second = $this->configuratorIn(HostEnvironmentFiles::create(true, true, true))
            ->save($this->draft('nextcloud', ['id' => $first['id']], [], ['sameHost' => true]), $this->context);

        self::assertSame('acl', $second['readMode']);
        self::assertTrue($second['readModeDowngraded']);
        self::assertSame('acl', $this->setupRow($first['id'])['read_mode']);
        self::assertStringContainsString('filesystem.acl.read', (string) $this->actionRow($second['actionIds']['pre'])['definition']);
        self::assertNotSame($first['preview']['policyHash'], $second['preview']['policyHash']);
        self::assertSame($second['preview']['policyHash'], $this->setupRow($first['id'])['policy_hash']);
    }

    public function testCapabilitySetupStaysCapabilityWhenConditionsHold(): void
    {
        $configurator = $this->configuratorIn(HostEnvironmentFiles::capable());
        $first = $configurator->save($this->draft('nextcloud', [], [], ['sameHost' => true]), $this->context);

        $second = $configurator->save($this->draft('nextcloud', ['id' => $first['id']], ['keep' => 7], ['sameHost' => true]), $this->context);

        self::assertSame('capability', $second['readMode']);
        self::assertFalse($second['readModeDowngraded']);
    }

    public function testPreviewUsesTheSameModeRule(): void
    {
        $first = $this->configuratorIn(HostEnvironmentFiles::capable())
            ->save($this->draft('nextcloud', [], [], ['sameHost' => true]), $this->context);

        $kept = $this->configuratorIn(HostEnvironmentFiles::capable())
            ->preview($this->draft('nextcloud', ['id' => $first['id']], [], ['sameHost' => true]));
        $downgraded = $this->configuratorIn(HostEnvironmentFiles::create(false, false, false))
            ->preview($this->draft('nextcloud', ['id' => $first['id']], [], ['sameHost' => true]));

        self::assertSame($first['preview']['policyHash'], $kept['preview']['policyHash']);
        self::assertStringNotContainsString('readCapability', $downgraded['preview']['yaml']);
        self::assertSame('capability', $this->setupRow($first['id'])['read_mode']);
    }

    public function testEnsureMaintenanceActionKeepsStoredCapabilityMode(): void
    {
        $result = $this->configuratorIn(HostEnvironmentFiles::capable())
            ->save($this->draft('nextcloud', [], ['widenMode' => ['data' => true]], ['sameHost' => true]), $this->context);

        $id = $this->configuratorIn(HostEnvironmentFiles::create(false, false, false))->ensureMaintenanceAction($result['id']);

        self::assertNotNull($id);
        self::assertStringNotContainsString('widenMode', (string) $this->actionRow($id)['definition']);
    }

    public function testEnsureMaintenanceActionUnknownSetup(): void
    {
        $this->assertSetupException(SetupException::SETUP_NOT_FOUND, [], fn () => $this->configurator()->ensureMaintenanceAction(Uuid::randomHex()));
    }

    public function testSaveCreatesMaintenanceActions(): void
    {
        $result = $this->configurator()->save($this->draft('nextcloud'), $this->context);

        $ids = $this->maintenanceActionIds($result['id']);
        self::assertEqualsCanonicalizing(['gapCheck', 'revokePreview', 'revoke'], array_keys($ids));
        $expected = ['gapCheck' => 'gap-check', 'revokePreview' => 'revoke-preview', 'revoke' => 'revoke'];
        foreach ($expected as $key => $part) {
            self::assertIsString($ids[$key]);
            $action = $this->actionRow($ids[$key]);
            self::assertSame('setup-nextcloud-' . $part, $action['technical_name']);
            self::assertSame('Nextcloud (' . $part . ')', $action['label']);
            self::assertSame(1, (int) $action['enabled']);
            self::assertSame('safe', $action['idempotency_class']);
            self::assertNotContains($ids[$key], $result['actionIds']);
        }
        self::assertStringContainsString('"dryRun":true', (string) $this->actionRow((string) $ids['gapCheck'])['definition']);
        self::assertStringContainsString('filesystem.acl.revoke', (string) $this->actionRow((string) $ids['revoke'])['definition']);
        self::assertStringNotContainsString('dryRun', (string) $this->actionRow((string) $ids['revoke'])['definition']);

        $second = $this->configurator()->save($this->draft('nextcloud', ['id' => $result['id'], 'name' => 'Cloud']), $this->context);

        self::assertSame($ids, $this->maintenanceActionIds($second['id']));
        self::assertSame('Cloud (revoke)', $this->actionRow((string) $ids['revoke'])['label']);
    }

    public function testDeleteDeactivatesMaintenanceActions(): void
    {
        $result = $this->configurator()->save($this->draft('nextcloud'), $this->context);
        $ids = $this->maintenanceActionIds($result['id']);

        $this->configurator()->delete($result['id'], $this->context);

        self::assertCount(3, array_filter($ids));
        foreach ($ids as $id) {
            self::assertSame(0, (int) $this->actionRow((string) $id)['enabled']);
        }
    }

    public function testDeleteBlockedByRunningMaintenanceJob(): void
    {
        $result = $this->configurator()->save($this->draft('nextcloud'), $this->context);
        $this->insertPrepareJob((string) $this->maintenanceActionIds($result['id'])['revoke'], 'running');

        $this->assertSetupException(SetupException::JOB_RUNNING, ['phase.revoke'], fn () => $this->configurator()->delete($result['id'], $this->context));
    }

    public function testModeSwitchReplacesGapCheckByNull(): void
    {
        $first = $this->configurator()->save($this->draft('nextcloud', [], [], ['sameHost' => true]), $this->context);
        $before = $this->maintenanceActionIds($first['id']);
        self::assertSame('acl', $first['readMode']);
        $this->connection->executeStatement("UPDATE `muwa_agent_setup` SET `read_mode` = 'capability' WHERE `id` = UNHEX(:id)", ['id' => $first['id']]);

        $second = $this->configuratorIn(HostEnvironmentFiles::capable())
            ->save($this->draft('nextcloud', ['id' => $first['id']], [], ['sameHost' => true]), $this->context);

        self::assertSame('capability', $second['readMode']);
        $after = $this->maintenanceActionIds($first['id']);
        self::assertNull($after['gapCheck']);
        self::assertSame(0, (int) $this->actionRow((string) $before['gapCheck'])['enabled']);
        self::assertSame($before['revoke'], $after['revoke']);
        self::assertSame($before['revokePreview'], $after['revokePreview']);
        self::assertSame(1, (int) $this->actionRow((string) $after['revoke'])['enabled']);
        $prepare = (string) $this->actionRow((string) $this->prepareActionId($first['id']))['definition'];
        self::assertStringNotContainsString('filesystem.acl.read', $prepare);
    }

    public function testRemovingGapCheckBlockedByRunningJob(): void
    {
        $first = $this->configurator()->save($this->draft('nextcloud', [], [], ['sameHost' => true]), $this->context);
        $gapCheck = (string) $this->maintenanceActionIds($first['id'])['gapCheck'];
        $this->insertPrepareJob($gapCheck, 'running');
        $this->connection->executeStatement("UPDATE `muwa_agent_setup` SET `read_mode` = 'capability' WHERE `id` = UNHEX(:id)", ['id' => $first['id']]);

        $this->assertSetupException(SetupException::JOB_RUNNING, ['phase.gapCheck'], fn () => $this->configuratorIn(HostEnvironmentFiles::capable())
            ->save($this->draft('nextcloud', ['id' => $first['id']], [], ['sameHost' => true]), $this->context));
        self::assertSame(1, (int) $this->actionRow($gapCheck)['enabled']);
    }

    public function testEnsureMaintenanceActionCreatesMissingRevokeForLegacySetup(): void
    {
        $result = $this->configurator()->save($this->draft('paperless-ngx'), $this->context);
        $this->connection->executeStatement('UPDATE `muwa_agent_setup` SET `maintenance_action_ids` = NULL WHERE `id` = UNHEX(:id)', ['id' => $result['id']]);

        $id = $this->configurator()->ensureMaintenanceAction($result['id'], MaintenancePurpose::Revoke);

        self::assertNotNull($id);
        self::assertStringContainsString('filesystem.acl.revoke', (string) $this->actionRow($id)['definition']);
        self::assertSame(['revoke' => $id], $this->maintenanceActionIds($result['id']));
        self::assertSame($id, $this->configurator()->ensureMaintenanceAction($result['id'], MaintenancePurpose::Revoke));
        self::assertNull($this->configurator()->ensureMaintenanceAction($result['id'], MaintenancePurpose::GapCheck));
        self::assertSame(['gapCheck' => null, 'revoke' => $id], $this->maintenanceActionIds($result['id']));
    }

    public function testCapabilitySaveWritesSources(): void
    {
        $result = $this->configuratorIn(HostEnvironmentFiles::capable())
            ->save($this->draft('nextcloud', ['hooks' => $this->hooks()], [], ['sameHost' => true]), $this->context);

        self::assertSame(self::NEXTCLOUD_SOURCES, $this->sources($this->repositoryId));
        self::assertSame(array_column($this->sourceEntries($this->repositoryId), 'id'), $this->backupPathIds($result['id']));
    }

    public function testResaveReplacesOnlyOwnSources(): void
    {
        $configurator = $this->configuratorIn(HostEnvironmentFiles::capable());
        $first = $configurator->save($this->draft('nextcloud', ['hooks' => $this->hooks()], [], ['sameHost' => true]), $this->context);
        $this->appendForeignSource($this->repositoryId, '/var/www/html/files');
        $values = ['sameHost' => true, 'folders' => ['data' => ['path' => '/srv/other/data'], 'config' => ['path' => '/srv/nextcloud/html/config']]];

        $configurator->save($this->draft('nextcloud', ['id' => $first['id']], [], $values), $this->context);

        self::assertSame(
            ['/var/www/html/files', '/host/srv/nextcloud/db-dumps', '/host/srv/nextcloud/html/config', '/host/srv/other/data'],
            $this->sources($this->repositoryId)
        );
        self::assertCount(3, $this->backupPathIds($first['id']));
    }

    public function testRetargetMovesSources(): void
    {
        $configurator = $this->configuratorIn(HostEnvironmentFiles::capable());
        $first = $configurator->save($this->draft('nextcloud', ['hooks' => $this->hooks()], [], ['sameHost' => true]), $this->context);
        $this->appendForeignSource($this->repositoryId, '/var/www/html/files');
        $otherRepository = $this->insertFacilityRepository();

        $configurator->save($this->draft('nextcloud', ['id' => $first['id'], 'hooks' => $this->hooks($otherRepository)], [], ['sameHost' => true]), $this->context);

        self::assertSame(['/var/www/html/files'], $this->sources($this->repositoryId));
        self::assertSame(self::NEXTCLOUD_SOURCES, $this->sources($otherRepository));
        self::assertSame(array_column($this->sourceEntries($otherRepository), 'id'), $this->backupPathIds($first['id']));
    }

    public function testRemovingHooksRemovesSources(): void
    {
        $configurator = $this->configuratorIn(HostEnvironmentFiles::capable());
        $first = $configurator->save($this->draft('nextcloud', ['hooks' => $this->hooks()], [], ['sameHost' => true]), $this->context);

        $configurator->save($this->draft('nextcloud', ['id' => $first['id'], 'hooks' => null], [], ['sameHost' => true]), $this->context);

        self::assertSame([], $this->sources($this->repositoryId));
        self::assertSame([], $this->backupPathIds($first['id']));
    }

    public function testDeleteRemovesSources(): void
    {
        $configurator = $this->configuratorIn(HostEnvironmentFiles::capable());
        $first = $configurator->save($this->draft('nextcloud', ['hooks' => $this->hooks()], [], ['sameHost' => true]), $this->context);
        $this->appendForeignSource($this->repositoryId, '/var/www/html/files');

        $configurator->delete($first['id'], $this->context);

        self::assertSame(['/var/www/html/files'], $this->sources($this->repositoryId));
    }

    public function testAclModeWritesNoSources(): void
    {
        $result = $this->configuratorIn(HostEnvironmentFiles::create(true, false, false))
            ->save($this->draft('nextcloud', ['hooks' => $this->hooks()], [], ['sameHost' => true]), $this->context);

        self::assertSame('acl', $result['readMode']);
        self::assertSame([], $this->sources($this->repositoryId));
        self::assertNull($this->setupRow($result['id'])['backup_path_ids']);
    }

    public function testDowngradeWithOwnSourcesNeedsConfirmationBeforeAnyWrite(): void
    {
        $first = $this->configuratorIn(HostEnvironmentFiles::capable())
            ->save($this->draft('nextcloud', ['hooks' => $this->hooks()], [], ['sameHost' => true]), $this->context);
        $before = $this->setupRow($first['id']);

        try {
            $this->configuratorIn(HostEnvironmentFiles::create(true, true, true))
                ->save($this->draft('nextcloud', ['id' => $first['id'], 'name' => 'Renamed'], [], ['sameHost' => true]), $this->context);
            self::fail('Expected ReadModeDowngradeException.');
        } catch (ReadModeDowngradeException $exception) {
            self::assertSame($this->repositoryId, $exception->repositoryId);
            self::assertSame(self::NEXTCLOUD_SOURCES, $exception->sources);
        }

        self::assertEquals($before, $this->setupRow($first['id']));
        self::assertSame(self::NEXTCLOUD_SOURCES, $this->sources($this->repositoryId));
    }

    public function testDowngradeToAclRemovesSources(): void
    {
        $first = $this->configuratorIn(HostEnvironmentFiles::capable())
            ->save($this->draft('nextcloud', ['hooks' => $this->hooks()], [], ['sameHost' => true]), $this->context);

        $second = $this->configuratorIn(HostEnvironmentFiles::create(true, true, true))
            ->save($this->draft('nextcloud', ['id' => $first['id'], 'confirmDowngrade' => true], [], ['sameHost' => true]), $this->context);

        self::assertTrue($second['readModeDowngraded']);
        self::assertSame('acl', $second['readMode']);
        self::assertSame([], $this->sources($this->repositoryId));
        self::assertSame([], $this->backupPathIds($first['id']));
    }

    public function testEditorWithoutSystemBackupMayDowngradeWithConfirmation(): void
    {
        $first = $this->configuratorIn(HostEnvironmentFiles::capable())
            ->save($this->draft('nextcloud', ['hooks' => $this->hooks()], [], ['sameHost' => true]), $this->context);

        $second = $this->configuratorIn(HostEnvironmentFiles::create(true, true, true))
            ->save($this->draft('nextcloud', ['id' => $first['id'], 'confirmDowngrade' => true], [], ['sameHost' => true]), $this->editorContext());

        self::assertSame('acl', $second['readMode']);
        self::assertSame([], $this->sources($this->repositoryId));
    }

    public function testEditorWithoutSystemBackupMayRenameACapabilitySetup(): void
    {
        $configurator = $this->configuratorIn(HostEnvironmentFiles::capable());
        $first = $configurator->save($this->draft('nextcloud', ['hooks' => $this->hooks()], [], ['sameHost' => true]), $this->context);

        $second = $configurator->save($this->draft('nextcloud', ['id' => $first['id'], 'name' => 'Renamed'], ['keep' => 7], ['sameHost' => true]), $this->editorContext());

        self::assertSame('capability', $second['readMode']);
        self::assertSame('Renamed', $this->setupRow($first['id'])['name']);
        self::assertSame(self::NEXTCLOUD_SOURCES, $this->sources($this->repositoryId));
    }

    public function testEditorWithoutSystemBackupCannotChangeSourcePaths(): void
    {
        $configurator = $this->configuratorIn(HostEnvironmentFiles::capable());
        $first = $configurator->save($this->draft('nextcloud', ['hooks' => $this->hooks()], [], ['sameHost' => true]), $this->context);
        $before = $this->setupRow($first['id']);
        $values = ['sameHost' => true, 'folders' => ['data' => ['path' => '/srv/other/data'], 'config' => ['path' => '/srv/nextcloud/html/config']]];

        $this->assertSetupException(SetupException::MISSING_PRIVILEGE, ['hooks'], fn () => $configurator
            ->save($this->draft('nextcloud', ['id' => $first['id']], [], $values), $this->editorContext()));

        self::assertEquals($before, $this->setupRow($first['id']));
        self::assertSame(self::NEXTCLOUD_SOURCES, $this->sources($this->repositoryId));
    }

    public function testEditorWithoutSystemBackupCannotBindOrRetargetACapabilitySetup(): void
    {
        $configurator = $this->configuratorIn(HostEnvironmentFiles::capable());
        $first = $configurator->save($this->draft('nextcloud', [], [], ['sameHost' => true]), $this->context);

        $this->assertSetupException(SetupException::MISSING_PRIVILEGE, ['hooks'], fn () => $configurator
            ->save($this->draft('nextcloud', ['id' => $first['id'], 'hooks' => $this->hooks()], [], ['sameHost' => true]), $this->editorContext()));
        self::assertSame([], $this->sources($this->repositoryId));

        $configurator->save($this->draft('nextcloud', ['id' => $first['id'], 'hooks' => $this->hooks()], [], ['sameHost' => true]), $this->context);
        $otherRepository = $this->insertFacilityRepository();
        $this->assertSetupException(SetupException::MISSING_PRIVILEGE, ['hooks'], fn () => $configurator
            ->save($this->draft('nextcloud', ['id' => $first['id'], 'hooks' => $this->hooks($otherRepository)], [], ['sameHost' => true]), $this->editorContext()));
        self::assertSame(self::NEXTCLOUD_SOURCES, $this->sources($this->repositoryId));
        self::assertSame([], $this->sources($otherRepository));
    }

    private function editorContext(): Context
    {
        $context = new Context(new AdminApiSource(null, null));
        $context->getSource()->setPermissions(['muwa_agent.editor']);

        return $context;
    }

    public function testCapabilityHooksWithoutSystemBackupPrivilegeWriteNothing(): void
    {
        $context = new Context(new AdminApiSource(null, null));
        $context->getSource()->setPermissions(['muwa_agent.editor']);

        $this->assertSetupException(SetupException::MISSING_PRIVILEGE, ['hooks'], fn () => $this->configuratorIn(HostEnvironmentFiles::capable())
            ->save($this->draft('nextcloud', ['hooks' => $this->hooks()], [], ['sameHost' => true]), $context));

        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `muwa_agent_setup`'));
        self::assertSame(0, $this->actionCount('nextcloud%'));
        self::assertSame(0, $this->hookCount($this->repositoryId));
        self::assertSame([], $this->sources($this->repositoryId));
    }

    public function testCapabilityWithoutHooksNeedsNoSystemBackupPrivilege(): void
    {
        $context = new Context(new AdminApiSource(null, null));
        $context->getSource()->setPermissions(['muwa_agent.editor']);

        $result = $this->configuratorIn(HostEnvironmentFiles::capable())
            ->save($this->draft('nextcloud', [], [], ['sameHost' => true]), $context);

        self::assertSame('capability', $result['readMode']);
        self::assertNull($this->setupRow($result['id'])['backup_path_ids']);
    }

    /** @return list<string> backupPath of every entry, in stored order */
    private function sources(string $repositoryId): array
    {
        return array_column($this->sourceEntries($repositoryId), 'backupPath');
    }

    /** @return list<array<string, mixed>> */
    private function sourceEntries(string $repositoryId): array
    {
        $json = $this->connection->fetchOne('SELECT `backup_paths` FROM `muwa_backup_repository` WHERE `id` = UNHEX(:id)', ['id' => $repositoryId]);

        return $json === null || $json === false ? [] : json_decode((string) $json, true, 8, JSON_THROW_ON_ERROR);
    }

    private function appendForeignSource(string $repositoryId, string $path): void
    {
        $entries = $this->sourceEntries($repositoryId);
        $entries[] = ['id' => Uuid::randomHex(), 'isDefault' => false, 'backupPath' => $path, 'compress' => false, 'position' => count($entries)];
        $this->connection->executeStatement(
            'UPDATE `muwa_backup_repository` SET `backup_paths` = :paths WHERE `id` = UNHEX(:id)',
            ['paths' => json_encode($entries, JSON_THROW_ON_ERROR), 'id' => $repositoryId]
        );
    }

    /** @return list<string> */
    private function backupPathIds(string $setupId): array
    {
        $json = $this->setupRow($setupId)['backup_path_ids'];

        return $json === null ? [] : json_decode((string) $json, true, 8, JSON_THROW_ON_ERROR);
    }

    /** Reopen of a database-folders setup whose only folder has no read grant (extra folders dropped). */
    private function withoutGrantRead(string $id): SetupDraft
    {
        $blueprint = $this->draft('database-folders')->blueprint;
        $blueprint['folders'][0]['grantRead'] = false;
        $values = $this->draft('database-folders')->values;
        unset($values['folders']['uploads']);

        return $this->draft('database-folders', ['id' => $id, 'blueprint' => $blueprint, 'values' => $values]);
    }

    private function prepareActionId(string $setupId): ?string
    {
        $id = $this->connection->fetchOne('SELECT LOWER(HEX(`prepare_action_id`)) FROM `muwa_agent_setup` WHERE `id` = UNHEX(:id)', ['id' => $setupId]);

        return is_string($id) ? $id : null;
    }

    /** @return array<string, string|null> */
    private function maintenanceActionIds(string $setupId): array
    {
        $json = $this->connection->fetchOne('SELECT `maintenance_action_ids` FROM `muwa_agent_setup` WHERE `id` = UNHEX(:id)', ['id' => $setupId]);

        $ids = is_string($json) ? json_decode($json, true, 8, JSON_THROW_ON_ERROR) : [];
        ksort($ids);

        return $ids;
    }

    private function insertPrepareJob(string $actionId, string $status): void
    {
        $utc = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $creator = self::getContainer()->get(JobCreator::class);
        self::assertInstanceOf(JobCreator::class, $creator);
        $jobId = $creator->createPrepare($actionId, $this->hostId, new PrepareWindow($utc->modify('-1 second'), $utc->modify('+10 minutes')), Uuid::randomHex());
        $this->connection->update('muwa_agent_job', ['status' => $status], ['id' => Uuid::fromHexToBytes($jobId)]);
    }

    /**
     * @param list<string> $fields
     * @param callable(): mixed $call
     */
    private function assertSetupException(string $code, array $fields, callable $call): void
    {
        try {
            $call();
            self::fail('Expected SetupException ' . $code . '.');
        } catch (SetupException $exception) {
            self::assertSame($code, $exception->errorCode);
            self::assertSame($fields, $exception->fields);
        }
    }

    /**
     * @param array<string, mixed> $overrides
     * @param array<string, mixed> $options
     * @param array<string, mixed> $values
     */
    private function draft(string $template, array $overrides = [], array $options = [], array $values = []): SetupDraft
    {
        $input = json_decode($this->fixture($template . '/input.json'), true, 64, JSON_THROW_ON_ERROR);
        $file = (string) file_get_contents(self::PLUGIN_ROOT . '/src/Resources/setup-templates/' . $template . '.json');
        $blueprint = json_decode($file, true, 64, JSON_THROW_ON_ERROR)['blueprint'];

        return SetupDraft::fromPayload(array_merge([
            'name' => $input['name'],
            'shortName' => $input['shortName'],
            'templateId' => $this->templateId($template),
            'blueprint' => $blueprint,
            'values' => array_merge($input['values'], $values),
            'options' => array_merge($input['options'], $options),
        ], $overrides));
    }

    /** Reopen with the health check deselected (spec 5.8): the post phase disappears. */
    private function withoutHealthCheck(string $id, bool $withHooks = true): SetupDraft
    {
        $draft = $this->draft('nextcloud');
        $blueprint = $draft->blueprint;
        unset($blueprint['healthCheck']);
        $values = $draft->values;
        unset($values['healthUrl'], $values['allowedIpRanges']);

        return SetupDraft::fromPayload([
            'id' => $id,
            'name' => $draft->name,
            'shortName' => $draft->shortName,
            'blueprint' => $blueprint,
            'values' => $values,
            'options' => $draft->options,
        ] + ($withHooks ? ['hooks' => $this->hooks()] : []));
    }

    /** @return array{facilityRepositoryId: string, agentHostId: string} */
    private function hooks(?string $repositoryId = null): array
    {
        return ['facilityRepositoryId' => $repositoryId ?? $this->repositoryId, 'agentHostId' => $this->hostId];
    }

    private function fixture(string $path): string
    {
        return (string) file_get_contents(self::PLUGIN_ROOT . '/tests/Fixtures/setup/' . $path);
    }

    private function templateId(string $technicalName): string
    {
        return (string) $this->connection->fetchOne(
            'SELECT LOWER(HEX(`id`)) FROM `muwa_agent_setup_template` WHERE `technical_name` = :name',
            ['name' => $technicalName]
        );
    }

    private function configurator(): SetupConfigurator
    {
        $configurator = self::getContainer()->get(SetupConfigurator::class);
        self::assertInstanceOf(SetupConfigurator::class, $configurator);

        return $configurator;
    }

    /** The container's configurator with a fake container environment (HostEnvironment constructor seam). */
    private function configuratorIn(HostEnvironmentFiles $environment): SetupConfigurator
    {
        $this->environments[] = $environment;
        $base = $this->configurator();
        $property = static fn (string $name): mixed => (new \ReflectionProperty(SetupConfigurator::class, $name))->getValue($base);

        return new SetupConfigurator(
            $this->connection,
            $property('compiler'),
            $property('actions'),
            $property('hooks'),
            $property('builder'),
            new ReadModeResolver($environment->environment()),
            $property('sources')
        );
    }

    private function hookConfigurator(): RepositoryHookConfigurator
    {
        $configurator = self::getContainer()->get(RepositoryHookConfigurator::class);
        self::assertInstanceOf(RepositoryHookConfigurator::class, $configurator);

        return $configurator;
    }

    /** @return array<string, mixed> */
    private function actionRow(string $id): array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM `muwa_agent_action` WHERE `id` = UNHEX(:id)', ['id' => $id]);
        self::assertIsArray($row);

        return $row;
    }

    /** @return array<string, mixed> */
    private function setupRow(string $id): array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM `muwa_agent_setup` WHERE `id` = UNHEX(:id)', ['id' => $id]);
        self::assertIsArray($row);

        return $row;
    }

    /** @return array<string, mixed> */
    private function hookRow(string $id): array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM `muwa_agent_repository_hook` WHERE `id` = UNHEX(:id)', ['id' => $id]);
        self::assertIsArray($row);

        return $row;
    }

    /** Re-points the repository phase hook to another action, like the hook modal does (update in place, same id). */
    private function repointHook(string $phase, string $actionId): string
    {
        return $this->hookConfigurator()->save(RepositoryHookDraft::fromPayload([
            'facilityRepositoryId' => $this->repositoryId,
            'phase' => $phase,
            'agentHostId' => $this->hostId,
            'agentActionId' => $actionId,
        ]), $this->context);
    }

    private function hookExists(string $id): bool
    {
        return $this->connection->fetchOne('SELECT 1 FROM `muwa_agent_repository_hook` WHERE `id` = UNHEX(:id)', ['id' => $id]) !== false;
    }

    private function hookActionId(string $hookId): string
    {
        return Uuid::fromBytesToHex((string) $this->hookRow($hookId)['agent_action_id']);
    }

    private function hookCount(string $repositoryId): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM `muwa_agent_repository_hook` WHERE `facility_repository_id` = UNHEX(:id)',
            ['id' => $repositoryId]
        );
    }

    private function actionCount(string $pattern): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM `muwa_agent_action` WHERE `technical_name` LIKE :pattern',
            ['pattern' => $pattern]
        );
    }

    private function insertFacilityRepository(string $preType = 'none'): string
    {
        $id = Uuid::randomHex();
        $this->connection->insert('muwa_backup_repository', [
            'id' => Uuid::fromHexToBytes($id),
            'name' => 'setup-test-' . $id,
            'type' => 'local',
            'repository_path' => '/tmp/setup-test-' . $id,
            'repository_password' => 'unused',
            'pre_backup_command_type' => $preType,
            'pre_backup_command_arguments' => '',
            'post_backup_command_type' => 'none',
            'post_backup_command_arguments' => '',
            'created_at' => $this->now(),
        ]);
        $this->facilityRepositoryIds[] = $id;

        return $id;
    }

    /** The host offers every primitive the generated setup actions use. */
    private function insertHost(): string
    {
        $capabilities = ['filesystem.acl.revoke'];
        foreach (glob(self::PLUGIN_ROOT . '/tests/Fixtures/setup/*/{pre,post,finally}.json', GLOB_BRACE) ?: [] as $file) {
            preg_match_all('/"primitive":\s*"([^"]+)"/', (string) file_get_contents($file), $matches);
            $capabilities = array_merge($capabilities, $matches[1]);
        }
        $id = Uuid::randomHex();
        $this->connection->insert('muwa_agent_host', [
            'id' => Uuid::fromHexToBytes($id),
            'name' => 'setup-host',
            'enabled' => 1,
            'key_id' => 'setup-' . $id,
            'secret_ciphertext' => random_bytes(32),
            'secret_nonce' => random_bytes(24),
            'secret_key_version' => 1,
            'capabilities' => json_encode(array_values(array_unique($capabilities)), JSON_THROW_ON_ERROR),
            'created_at' => $this->now(),
        ]);

        return $id;
    }

    private function insertForeignAction(): string
    {
        $id = Uuid::randomHex();
        $this->connection->insert('muwa_agent_action', [
            'id' => Uuid::fromHexToBytes($id),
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

        return $id;
    }

    private function insertJob(string $actionId, string $status): void
    {
        $runId = Uuid::randomBytes();
        $this->connection->insert('muwa_agent_backup_run', [
            'id' => $runId,
            'facility_repository_id' => Uuid::fromHexToBytes($this->repositoryId),
            'source' => 'facility',
            'idempotency_key' => Uuid::randomHex(),
            'status' => 'running',
            'started_at' => $this->now(),
            'created_at' => $this->now(),
        ]);
        // Trigger formula: execution = phase - 15 s, stop = phase - 10 s (whole seconds).
        $phaseDeadline = new \DateTimeImmutable('@' . (time() + 600));
        $format = static fn (\DateTimeImmutable $at): string => $at->format(Defaults::STORAGE_DATE_TIME_FORMAT);
        $this->connection->insert('muwa_agent_job', [
            'id' => Uuid::randomBytes(),
            'backup_run_id' => $runId,
            'agent_action_id' => Uuid::fromHexToBytes($actionId),
            'facility_repository_id' => Uuid::fromHexToBytes($this->repositoryId),
            'phase' => 'pre',
            'action_definition' => '{"version":1,"steps":[]}',
            'action_hash' => hash('sha256', '{"version":1,"steps":[]}', true),
            'payload' => '{}',
            'idempotency_class' => 'safe',
            'idempotency_key' => Uuid::randomHex(),
            'status' => $status,
            'target_agent_id' => Uuid::fromHexToBytes($this->hostId),
            'max_attempts' => 3,
            'available_at' => $this->now(),
            'phase_deadline' => $format($phaseDeadline),
            'execution_deadline' => $format($phaseDeadline->modify('-15 seconds')),
            'stop_deadline' => $format($phaseDeadline->modify('-10 seconds')),
            'created_at' => $this->now(),
        ]);
    }

    private function now(): string
    {
        return (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT);
    }

    private function dropAgentSchema(): void
    {
        $this->connection->executeStatement(
            'DROP TABLE IF EXISTS `muwa_agent_rollback`, `muwa_agent_nonce`, `muwa_agent_job`, `muwa_agent_backup_run`, '
            . '`muwa_agent_repository_hook`, `muwa_agent_action`, `muwa_agent_host`'
        );
    }
}
