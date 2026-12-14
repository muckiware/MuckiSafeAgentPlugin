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
namespace MuckiSafeAgentPlugin\tests\Integration\Controller\Admin;

require_once dirname(__DIR__, 4) . '/src/Migration/Migration1795478400CreateRollbackState.php';

use Doctrine\DBAL\Connection;
use MuckiSafeAgentPlugin\Migration\Migration1795478400CreateRollbackState;
use MuckiSafeAgentPlugin\Service\Action\ActionDefinitionDecoder;
use MuckiSafeAgentPlugin\Service\Action\ActionValidator;
use MuckiSafeAgentPlugin\Service\Job\JobCreator;
use MuckiSafeAgentPlugin\Service\Job\PrepareWindow;
use MuckiSafeAgentPlugin\tests\Integration\Migration\SetupTables;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseHelper\TestBrowser;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

/** Starting and polling a prepare job (read access) of a setup on a chosen agent. */
final class SetupPrepareControllerHttpTest extends TestCase
{
    use KernelTestBehaviour;
    use AdminApiTestBehaviour;

    private const BASE = '/api/_action/muwa/agent/setup';
    private const PLUGIN_ROOT = __DIR__ . '/../../../..';
    private const FORBIDDEN = [Response::HTTP_UNAUTHORIZED, Response::HTTP_FORBIDDEN];

    private Connection $connection;
    private string $hostId;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        SetupTables::drop($connection);
        $this->dropAgentSchema();
        SetupTables::restore($connection);
        (new Migration1795478400CreateRollbackState())->update($connection);
        $this->hostId = $this->insertHost();
    }

    protected function tearDown(): void
    {
        SetupTables::drop($this->connection);
        $this->dropAgentSchema();
    }

    public function testStartCreatesPrepareJob(): void
    {
        $setupId = $this->saveSetup();
        $executor = $this->browserWithPermissions(['muwa_agent.executor']);

        $executor->jsonRequest('POST', self::BASE . '/' . $setupId . '/prepare', ['agentHostId' => $this->hostId]);
        $body = $this->json($executor, Response::HTTP_OK);

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $body['jobId']);
        $row = $this->jobRow($body['jobId']);
        self::assertSame('prepare', $row['kind']);
        self::assertSame('queued', $row['status']);
        self::assertSame($this->hostId, bin2hex((string) $row['target_agent_id']));
        self::assertSame($this->prepareActionId($setupId), bin2hex((string) $row['agent_action_id']));
        self::assertStringContainsString('no-store', (string) $executor->getResponse()->headers->get('Cache-Control'));
    }

    public function testStartCreatesPrepareActionForLegacySetup(): void
    {
        $setupId = $this->saveSetup();
        $this->connection->executeStatement(
            'UPDATE `muwa_agent_action` SET `enabled` = 0 WHERE `id` = UNHEX(:id)',
            ['id' => $this->prepareActionId($setupId)]
        );
        $this->connection->executeStatement('UPDATE `muwa_agent_setup` SET `prepare_action_id` = NULL WHERE `id` = UNHEX(:id)', ['id' => $setupId]);
        $executor = $this->browserWithPermissions(['muwa_agent.executor']);

        $executor->jsonRequest('POST', self::BASE . '/' . $setupId . '/prepare', ['agentHostId' => $this->hostId]);
        $body = $this->json($executor, Response::HTTP_OK);

        $actionId = $this->prepareActionId($setupId);
        self::assertNotNull($actionId);
        self::assertSame($actionId, bin2hex((string) $this->jobRow($body['jobId'])['agent_action_id']));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT `enabled` FROM `muwa_agent_action` WHERE `id` = UNHEX(:id)', ['id' => $actionId]));
    }

    /** @return iterable<string, array{string}> */
    public static function busyAgentProvider(): iterable
    {
        yield 'waiting hook job' => ['hook'];
        yield 'prepare job of another setup' => ['prepare'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('busyAgentProvider')]
    public function testStartRejectsBusyAgent(string $kind): void
    {
        $setupId = $this->saveSetup();
        $kind === 'hook' ? $this->insertHookJob('queued') : $this->insertForeignPrepareJob('running');
        $executor = $this->browserWithPermissions(['muwa_agent.executor']);

        $executor->jsonRequest('POST', self::BASE . '/' . $setupId . '/prepare', ['agentHostId' => $this->hostId]);

        self::assertSame(['error' => 'agent_busy'], $this->json($executor, Response::HTTP_CONFLICT));
        self::assertSame(1, $this->jobCount());
    }

    public function testStartRejectsSecondPrepare(): void
    {
        $setupId = $this->saveSetup();
        $executor = $this->browserWithPermissions(['muwa_agent.executor']);
        $executor->jsonRequest('POST', self::BASE . '/' . $setupId . '/prepare', ['agentHostId' => $this->hostId]);
        $this->json($executor, Response::HTTP_OK);

        $executor->jsonRequest('POST', self::BASE . '/' . $setupId . '/prepare', ['agentHostId' => $this->hostId]);

        self::assertSame(['error' => 'prepare_running'], $this->json($executor, Response::HTTP_CONFLICT));
        self::assertSame(1, $this->jobCount());
    }

    public function testStartWithoutGrantRead(): void
    {
        $setupId = $this->saveSetup();
        $blueprint = (string) $this->connection->fetchOne('SELECT `blueprint` FROM `muwa_agent_setup` WHERE `id` = UNHEX(:id)', ['id' => $setupId]);
        $this->connection->executeStatement(
            'UPDATE `muwa_agent_setup` SET `blueprint` = :blueprint WHERE `id` = UNHEX(:id)',
            ['id' => $setupId, 'blueprint' => (string) preg_replace('/"grantRead":\s*true/', '"grantRead":false', $blueprint)]
        );
        $executor = $this->browserWithPermissions(['muwa_agent.executor']);

        $executor->jsonRequest('POST', self::BASE . '/' . $setupId . '/prepare', ['agentHostId' => $this->hostId]);

        // Task 8: the code was renamed from prepare_not_available (generic for every purpose).
        self::assertSame(['error' => 'maintenance_not_available'], $this->json($executor, Response::HTTP_UNPROCESSABLE_ENTITY));
        self::assertSame(0, $this->jobCount());
    }

    public function testStartRejectsRevokedAgent(): void
    {
        $setupId = $this->saveSetup();
        $this->connection->executeStatement('UPDATE `muwa_agent_host` SET `revoked_at` = UTC_TIMESTAMP(3)');
        $executor = $this->browserWithPermissions(['muwa_agent.executor']);

        $executor->jsonRequest('POST', self::BASE . '/' . $setupId . '/prepare', ['agentHostId' => $this->hostId]);

        self::assertSame(['error' => 'agent_unavailable'], $this->json($executor, Response::HTTP_UNPROCESSABLE_ENTITY));
        self::assertSame(0, $this->jobCount());
    }

    public function testStartDuringRollback(): void
    {
        $setupId = $this->saveSetup();
        $this->connection->executeStatement('UPDATE `muwa_agent_rollback` SET `active` = 1');
        $executor = $this->browserWithPermissions(['muwa_agent.executor']);

        $executor->jsonRequest('POST', self::BASE . '/' . $setupId . '/prepare', ['agentHostId' => $this->hostId]);

        self::assertSame(['error' => 'rollback_active'], $this->json($executor, Response::HTTP_CONFLICT));
        self::assertSame(0, $this->jobCount());
    }

    public function testStartValidatesIdentifiers(): void
    {
        $setupId = $this->saveSetup();
        $executor = $this->browserWithPermissions(['muwa_agent.executor']);

        $executor->jsonRequest('POST', self::BASE . '/' . $setupId . '/prepare', ['agentHostId' => 'nope']);
        self::assertSame(['error' => 'invalid_request'], $this->json($executor, Response::HTTP_BAD_REQUEST));
        $executor->jsonRequest('POST', self::BASE . '/' . $setupId . '/prepare', []);
        self::assertSame(['error' => 'invalid_request'], $this->json($executor, Response::HTTP_BAD_REQUEST));
        $executor->jsonRequest('POST', self::BASE . '/not-a-uuid/prepare', ['agentHostId' => $this->hostId]);
        self::assertSame(['error' => 'invalid_request'], $this->json($executor, Response::HTTP_BAD_REQUEST));
        $executor->jsonRequest('POST', self::BASE . '/' . Uuid::randomHex() . '/prepare', ['agentHostId' => $this->hostId]);
        self::assertSame(['error' => 'setup_not_found'], $this->json($executor, Response::HTTP_NOT_FOUND));
        $executor->jsonRequest('GET', self::BASE . '/prepare-job/not-a-uuid');
        self::assertSame(['error' => 'invalid_request'], $this->json($executor, Response::HTTP_BAD_REQUEST));
    }

    public function testRoutesRequireExecutor(): void
    {
        $editor = $this->browserWithPermissions(['muwa_agent.editor']);

        $editor->jsonRequest('POST', self::BASE . '/' . Uuid::randomHex() . '/prepare', ['agentHostId' => $this->hostId]);
        self::assertContains($editor->getResponse()->getStatusCode(), self::FORBIDDEN);
        $editor->jsonRequest('GET', self::BASE . '/prepare-job/' . Uuid::randomHex());
        self::assertContains($editor->getResponse()->getStatusCode(), self::FORBIDDEN);
    }

    public function testStatusReportsUnclaimedExpiredJob(): void
    {
        $jobId = $this->insertForeignPrepareJob('expired');
        $executor = $this->browserWithPermissions(['muwa_agent.executor']);

        $executor->jsonRequest('GET', self::BASE . '/prepare-job/' . $jobId);
        $body = $this->json($executor, Response::HTTP_OK);

        self::assertSame('expired', $body['status']);
        self::assertFalse($body['claimed']);
        self::assertNull($body['resultCode']);
        self::assertNull($body['resultSummary']);
        self::assertNull($body['finishedAt']);
        self::assertStringContainsString('no-store', (string) $executor->getResponse()->headers->get('Cache-Control'));
    }

    public function testStatusReapsOverdueUnclaimedJob(): void
    {
        // The deadlines are immutable (trigger): create the job with a 2 s execution window and let it pass.
        $jobId = $this->insertForeignPrepareJob('queued', '+17 seconds');
        sleep(3);
        $executor = $this->browserWithPermissions(['muwa_agent.executor']);

        $executor->jsonRequest('GET', self::BASE . '/prepare-job/' . $jobId);
        $body = $this->json($executor, Response::HTTP_OK);

        self::assertSame('timed_out', $body['status']);
        self::assertFalse($body['claimed']);
    }

    public function testStatusReportsFinishedClaimedJob(): void
    {
        $jobId = $this->insertForeignPrepareJob('failed');
        $this->connection->executeStatement(
            "UPDATE `muwa_agent_job` SET `claimed_at` = UTC_TIMESTAMP(3), `finished_at` = '2026-12-10 10:00:00.000', "
            . "`result_code` = 'step_failed', `result_summary` = 'step 2 failed'"
        );
        $executor = $this->browserWithPermissions(['muwa_agent.executor']);

        $executor->jsonRequest('GET', self::BASE . '/prepare-job/' . $jobId);
        $body = $this->json($executor, Response::HTTP_OK);

        self::assertSame(['status', 'claimed', 'resultCode', 'resultSummary', 'finishedAt', 'stepReports'], array_keys($body));
        self::assertTrue($body['claimed']);
        self::assertSame('step_failed', $body['resultCode']);
        self::assertSame('step 2 failed', $body['resultSummary']);
        self::assertStringStartsWith('2026-12-10T10:00:00', (string) $body['finishedAt']);
    }

    public function testStatusRejectsHookJob(): void
    {
        $jobId = $this->insertHookJob('queued');
        $executor = $this->browserWithPermissions(['muwa_agent.executor']);

        $executor->jsonRequest('GET', self::BASE . '/prepare-job/' . $jobId);
        self::assertSame(['error' => 'prepare_job_not_found'], $this->json($executor, Response::HTTP_NOT_FOUND));
        $executor->jsonRequest('GET', self::BASE . '/prepare-job/' . Uuid::randomHex());
        self::assertSame(['error' => 'prepare_job_not_found'], $this->json($executor, Response::HTTP_NOT_FOUND));
    }

    public function testRevokePreviewStartsJob(): void
    {
        $setupId = $this->saveSetup();
        $executor = $this->browserWithPermissions(['muwa_agent.executor']);

        $executor->jsonRequest('POST', self::BASE . '/' . $setupId . '/maintenance/revokePreview', ['agentHostId' => $this->hostId]);
        $body = $this->json($executor, Response::HTTP_OK);

        $row = $this->jobRow($body['jobId']);
        self::assertSame('prepare', $row['kind']);
        self::assertSame('queued', $row['status']);
        $actionId = bin2hex((string) $row['agent_action_id']);
        $stored = json_decode((string) $this->connection->fetchOne('SELECT `maintenance_action_ids` FROM `muwa_agent_setup` WHERE `id` = UNHEX(:id)', ['id' => $setupId]), true);
        self::assertSame($stored['revokePreview'], $actionId);
    }

    public function testUnknownPurposeIs400(): void
    {
        $setupId = $this->saveSetup();
        $executor = $this->browserWithPermissions(['muwa_agent.executor']);

        $executor->jsonRequest('POST', self::BASE . '/' . $setupId . '/maintenance/nope', ['agentHostId' => $this->hostId]);

        self::assertSame(['error' => 'invalid_request'], $this->json($executor, Response::HTTP_BAD_REQUEST));
        self::assertSame(0, $this->jobCount());
    }

    /** @return iterable<string, array{string}> */
    public static function gatedPurposeProvider(): iterable
    {
        yield 'revoke' => ['revoke'];
        yield 'revokePreview' => ['revokePreview'];
        yield 'gapCheck' => ['gapCheck'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('gatedPurposeProvider')]
    public function testRevokeRejectsOutdatedAgent(string $purpose): void
    {
        $setupId = $this->saveSetup();
        $this->connection->executeStatement('UPDATE `muwa_agent_host` SET `capabilities` = \'["filesystem.acl.read"]\'');
        $before = $this->writeState($setupId);
        $executor = $this->browserWithPermissions(['muwa_agent.executor']);

        $executor->jsonRequest('POST', self::BASE . '/' . $setupId . '/maintenance/' . $purpose, ['agentHostId' => $this->hostId]);

        self::assertSame(['error' => 'agent_outdated'], $this->json($executor, Response::HTTP_UNPROCESSABLE_ENTITY));
        self::assertSame(0, $this->jobCount());
        self::assertSame($before, $this->writeState($setupId));
    }

    public function testOutdatedAgentWinsOverBusyAgent(): void
    {
        $setupId = $this->saveSetup();
        $this->connection->executeStatement('UPDATE `muwa_agent_host` SET `capabilities` = \'["filesystem.acl.read"]\'');
        $this->insertHookJob('running');
        $executor = $this->browserWithPermissions(['muwa_agent.executor']);

        $executor->jsonRequest('POST', self::BASE . '/' . $setupId . '/maintenance/revoke', ['agentHostId' => $this->hostId]);

        self::assertSame(['error' => 'agent_outdated'], $this->json($executor, Response::HTTP_UNPROCESSABLE_ENTITY));
        self::assertSame(1, $this->jobCount());
    }

    public function testMaintenanceUnknownAgentIsUnavailable(): void
    {
        $setupId = $this->saveSetup();
        $executor = $this->browserWithPermissions(['muwa_agent.executor']);

        $executor->jsonRequest('POST', self::BASE . '/' . $setupId . '/maintenance/revoke', ['agentHostId' => Uuid::randomHex()]);

        self::assertSame(['error' => 'agent_unavailable'], $this->json($executor, Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /** @return array{string|false, int} */
    private function writeState(string $setupId): array
    {
        return [
            $this->connection->fetchOne('SELECT `maintenance_action_ids` FROM `muwa_agent_setup` WHERE `id` = UNHEX(:id)', ['id' => $setupId]),
            (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `muwa_agent_action`'),
        ];
    }

    public function testPrepareIsNeverGatedByCapabilities(): void
    {
        $setupId = $this->saveSetup();
        $this->connection->executeStatement('UPDATE `muwa_agent_host` SET `capabilities` = \'["filesystem.acl.read","filesystem.assert-readable","service.control"]\'');
        $executor = $this->browserWithPermissions(['muwa_agent.executor']);

        $executor->jsonRequest('POST', self::BASE . '/' . $setupId . '/maintenance/prepare', ['agentHostId' => $this->hostId]);

        $this->json($executor, Response::HTTP_OK);
    }

    public function testGapCheckNotAvailableInCapabilityMode(): void
    {
        $setupId = $this->saveSetup();
        $this->connection->executeStatement("UPDATE `muwa_agent_setup` SET `read_mode` = 'capability' WHERE `id` = UNHEX(:id)", ['id' => $setupId]);
        $executor = $this->browserWithPermissions(['muwa_agent.executor']);

        $executor->jsonRequest('POST', self::BASE . '/' . $setupId . '/maintenance/gapCheck', ['agentHostId' => $this->hostId]);

        self::assertSame(['error' => 'maintenance_not_available'], $this->json($executor, Response::HTTP_UNPROCESSABLE_ENTITY));
        self::assertSame(0, $this->jobCount());
    }

    public function testStatusReturnsStepReports(): void
    {
        $jobId = $this->insertForeignPrepareJob('succeeded');
        $executor = $this->browserWithPermissions(['muwa_agent.executor']);
        $executor->jsonRequest('GET', self::BASE . '/prepare-job/' . $jobId);
        self::assertSame([], $this->json($executor, Response::HTTP_OK)['stepReports']);

        $reports = [['step' => 0, 'primitive' => 'filesystem.acl.revoke', 'status' => 'ok']];
        $this->connection->executeStatement('UPDATE `muwa_agent_job` SET `step_reports` = :r', ['r' => json_encode($reports, JSON_THROW_ON_ERROR)]);
        $executor->jsonRequest('GET', self::BASE . '/prepare-job/' . $jobId);

        // MySQL JSON normalizes the key order.
        self::assertEquals($reports, $this->json($executor, Response::HTTP_OK)['stepReports']);
    }

    private function saveSetup(): string
    {
        $editor = $this->browserWithPermissions(['muwa_agent.editor']);
        $editor->jsonRequest('POST', self::BASE, $this->draftPayload());

        return (string) $this->json($editor, Response::HTTP_OK)['id'];
    }

    private function prepareActionId(string $setupId): ?string
    {
        $id = $this->connection->fetchOne('SELECT LOWER(HEX(`prepare_action_id`)) FROM `muwa_agent_setup` WHERE `id` = UNHEX(:id)', ['id' => $setupId]);

        return is_string($id) ? $id : null;
    }

    /** A prepare job of a different setup's action on the same agent. */
    private function insertForeignPrepareJob(string $status, string $phaseDeadline = '+10 minutes'): string
    {
        $actionId = $this->insertAction();
        $utc = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $jobId = $this->creator()->createPrepare(
            $actionId,
            $this->hostId,
            new PrepareWindow($utc->modify('-1 second'), $utc->modify($phaseDeadline)),
            Uuid::randomHex()
        );
        $this->connection->update('muwa_agent_job', ['status' => $status], ['id' => Uuid::fromHexToBytes($jobId)]);

        return $jobId;
    }

    private function insertHookJob(string $status): string
    {
        $runId = Uuid::randomHex();
        $now = (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT);
        $this->connection->insert('muwa_agent_backup_run', [
            'id' => Uuid::fromHexToBytes($runId),
            'facility_repository_id' => Uuid::randomBytes(),
            'source' => 'facility',
            'idempotency_key' => Uuid::randomHex(),
            'status' => 'running',
            'started_at' => $now,
            'created_at' => $now,
        ]);
        $utc = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $jobId = $this->creator()->create(
            $runId,
            $this->insertAction(),
            Uuid::randomHex(),
            $this->hostId,
            'pre',
            $utc->modify('-1 second'),
            $utc->modify('+10 minutes'),
            3,
            Uuid::randomHex()
        );
        $this->connection->update('muwa_agent_job', ['status' => $status], ['id' => Uuid::fromHexToBytes($jobId)]);

        return $jobId;
    }

    private function insertAction(): string
    {
        $id = Uuid::randomHex();
        $raw = '{"version":1,"steps":[{"primitive":"service.control","serviceAlias":"backup","operation":"stop"}]}';
        $canonical = (new ActionValidator())->canonicalize((new ActionDefinitionDecoder())->decode($raw));
        $this->connection->insert('muwa_agent_action', [
            'id' => Uuid::fromHexToBytes($id),
            'technical_name' => Uuid::randomHex(),
            'label' => 'Other action',
            'enabled' => 1,
            'definition' => $canonical,
            'definition_hash' => hash('sha256', $canonical, true),
            'required_capabilities' => '[]',
            'default_timeout_seconds' => 60,
            'max_timeout_seconds' => 600,
            'retry_policy' => 'none',
            'idempotency_class' => 'safe',
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);

        return $id;
    }

    private function insertHost(): string
    {
        $id = Uuid::randomHex();
        $this->connection->insert('muwa_agent_host', [
            'id' => Uuid::fromHexToBytes($id),
            'name' => 'prepare-host',
            'enabled' => 1,
            'key_id' => 'prepare-' . $id,
            'secret_ciphertext' => random_bytes(32),
            'secret_nonce' => random_bytes(24),
            'secret_key_version' => 1,
            'capabilities' => '["filesystem.acl.read","filesystem.acl.revoke","filesystem.assert-readable","service.control"]',
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);

        return $id;
    }

    private function creator(): JobCreator
    {
        $creator = self::getContainer()->get(JobCreator::class);
        self::assertInstanceOf(JobCreator::class, $creator);

        return $creator;
    }

    /** @return array<string, mixed> */
    private function jobRow(string $jobId): array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM `muwa_agent_job` WHERE `id` = UNHEX(:id)', ['id' => $jobId]);
        self::assertIsArray($row);

        return $row;
    }

    private function jobCount(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `muwa_agent_job`');
    }

    /** @return array<mixed> */
    private function draftPayload(): array
    {
        $input = json_decode((string) file_get_contents(self::PLUGIN_ROOT . '/tests/Fixtures/setup/nextcloud/input.json'), true, 64, JSON_THROW_ON_ERROR);
        $file = (string) file_get_contents(self::PLUGIN_ROOT . '/src/Resources/setup-templates/nextcloud.json');
        $templateId = (string) $this->connection->fetchOne(
            'SELECT LOWER(HEX(`id`)) FROM `muwa_agent_setup_template` WHERE `technical_name` = :name',
            ['name' => 'nextcloud']
        );

        return [
            'name' => $input['name'],
            'shortName' => $input['shortName'],
            'templateId' => $templateId,
            'blueprint' => json_decode($file, true, 64, JSON_THROW_ON_ERROR)['blueprint'],
            'values' => $input['values'],
            'options' => $input['options'],
        ];
    }

    /** @return array<string, mixed> */
    private function json(TestBrowser $browser, int $status): array
    {
        $content = (string) $browser->getResponse()->getContent();
        self::assertSame($status, $browser->getResponse()->getStatusCode(), $content);
        $payload = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        return $payload;
    }

    /** @param list<string> $permissions */
    private function browserWithPermissions(array $permissions): TestBrowser
    {
        $browser = KernelLifecycleManager::createBrowser(self::getKernel(), false);
        $browser->followRedirects();
        $browser->setServerParameters(['HTTP_ACCEPT' => ['application/vnd.api+json,application/json']]);
        $this->connection->executeStatement(
            'DELETE FROM `user` WHERE `email` = :email',
            ['email' => Hasher::hash($permissions) . '@example.com']
        );
        $this->authorizeBrowser($browser, [], $permissions);

        return $browser;
    }

    private function dropAgentSchema(): void
    {
        $this->connection->executeStatement(
            'DROP TABLE IF EXISTS `muwa_agent_rollback`, `muwa_agent_nonce`, `muwa_agent_job`, `muwa_agent_backup_run`, '
            . '`muwa_agent_repository_hook`, `muwa_agent_action`, `muwa_agent_host`'
        );
    }
}
