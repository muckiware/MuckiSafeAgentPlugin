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

/** "Leserechte jetzt setzen" of a manually created action: derived action + prepare job. */
final class ActionReadAccessControllerHttpTest extends TestCase
{
    use KernelTestBehaviour;
    use AdminApiTestBehaviour;

    private const FORBIDDEN = [Response::HTTP_UNAUTHORIZED, Response::HTTP_FORBIDDEN];
    private const GRANTS = [['pathAlias' => 'app-data', 'principalAlias' => 'backup', 'widenMode' => true]];

    private Connection $connection;
    private string $hostId;
    private string $actionId;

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
        $this->actionId = $this->insertAction();
    }

    protected function tearDown(): void
    {
        SetupTables::drop($this->connection);
        $this->dropAgentSchema();
    }

    public function testStartCreatesDerivedActionAndPrepareJob(): void
    {
        $executor = $this->browserWithPermissions(['muwa_agent.executor']);

        $executor->jsonRequest('POST', $this->url(), ['agentHostId' => $this->hostId, 'grants' => self::GRANTS]);
        $body = $this->json($executor, Response::HTTP_OK);

        $job = $this->connection->fetchAssociative('SELECT * FROM `muwa_agent_job` WHERE `id` = UNHEX(:id)', ['id' => $body['jobId']]);
        self::assertIsArray($job);
        self::assertSame('prepare', $job['kind']);
        self::assertSame('queued', $job['status']);
        $derived = $this->derivedAction();
        self::assertSame($derived['id'], bin2hex((string) $job['agent_action_id']));
        self::assertSame('Manual backup (read access)', $derived['label']);
        // Stored canonically (sorted keys): compare without key order.
        self::assertEquals(
            ['version' => 1, 'steps' => [['pathAlias' => 'app-data', 'primitive' => 'filesystem.acl.read', 'principalAlias' => 'backup', 'widenMode' => true]]],
            json_decode($derived['definition'], true, 16, JSON_THROW_ON_ERROR)
        );
    }

    public function testSecondStartReusesTheDerivedAction(): void
    {
        $executor = $this->browserWithPermissions(['muwa_agent.executor']);
        $executor->jsonRequest('POST', $this->url(), ['agentHostId' => $this->hostId, 'grants' => self::GRANTS]);
        $first = $this->json($executor, Response::HTTP_OK)['jobId'];
        $this->connection->update('muwa_agent_job', ['status' => 'succeeded'], ['id' => Uuid::fromHexToBytes($first)]);

        $executor->jsonRequest('POST', $this->url(), ['agentHostId' => $this->hostId, 'grants' => [['pathAlias' => 'app-media', 'principalAlias' => 'backup']]]);
        $this->json($executor, Response::HTTP_OK);

        self::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM `muwa_agent_action` WHERE `technical_name` LIKE 'read-access-%'"));
        self::assertStringContainsString('app-media', $this->derivedAction()['definition']);
    }

    public function testStartRejectsRunningJob(): void
    {
        $executor = $this->browserWithPermissions(['muwa_agent.executor']);
        $executor->jsonRequest('POST', $this->url(), ['agentHostId' => $this->hostId, 'grants' => self::GRANTS]);
        $this->json($executor, Response::HTTP_OK);

        $executor->jsonRequest('POST', $this->url(), ['agentHostId' => $this->hostId, 'grants' => self::GRANTS]);

        self::assertSame(['error' => 'prepare_running'], $this->json($executor, Response::HTTP_CONFLICT));
    }

    public function testStartRejectsInvalidGrantsWithoutWrites(): void
    {
        $executor = $this->browserWithPermissions(['muwa_agent.executor']);

        $executor->jsonRequest('POST', $this->url(), ['agentHostId' => $this->hostId, 'grants' => [['pathAlias' => 'Bad Alias', 'principalAlias' => 'backup']]]);

        self::assertSame(['error' => 'invalid_values', 'fields' => ['grants.0.pathAlias']], $this->json($executor, Response::HTTP_UNPROCESSABLE_ENTITY));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `muwa_agent_job`'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `muwa_agent_action`'));
    }

    public function testStartRejectsUnknownAction(): void
    {
        $executor = $this->browserWithPermissions(['muwa_agent.executor']);

        $executor->jsonRequest('POST', '/api/_action/muwa/agent/action/' . Uuid::randomHex() . '/read-access', ['agentHostId' => $this->hostId, 'grants' => self::GRANTS]);

        self::assertSame('action_not_found', $this->json($executor, Response::HTTP_NOT_FOUND)['error']);
    }

    public function testStartRequiresExecutor(): void
    {
        $editor = $this->browserWithPermissions(['muwa_agent.editor']);

        $editor->jsonRequest('POST', $this->url(), ['agentHostId' => $this->hostId, 'grants' => self::GRANTS]);

        self::assertContains($editor->getResponse()->getStatusCode(), self::FORBIDDEN);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `muwa_agent_job`'));
    }

    private function url(): string
    {
        return '/api/_action/muwa/agent/action/' . $this->actionId . '/read-access';
    }

    /** @return array{id: string, label: string, definition: string} */
    private function derivedAction(): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT LOWER(HEX(`id`)) AS `id`, `label`, `definition` FROM `muwa_agent_action` WHERE `technical_name` = :name',
            ['name' => 'read-access-' . $this->actionId]
        );
        self::assertIsArray($row);

        return ['id' => (string) $row['id'], 'label' => (string) $row['label'], 'definition' => (string) $row['definition']];
    }

    private function insertAction(): string
    {
        $id = Uuid::randomHex();
        $raw = '{"version":1,"steps":[{"primitive":"filesystem.acl.read","pathAlias":"app-data","principalAlias":"backup"}]}';
        $canonical = (new ActionValidator())->canonicalize((new ActionDefinitionDecoder())->decode($raw));
        $this->connection->insert('muwa_agent_action', [
            'id' => Uuid::fromHexToBytes($id),
            'technical_name' => 'manual-backup',
            'label' => 'Manual backup',
            'enabled' => 1,
            'definition' => $canonical,
            'definition_hash' => hash('sha256', $canonical, true),
            'required_capabilities' => '["filesystem.acl.read"]',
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
            'name' => 'read-access-host',
            'enabled' => 1,
            'key_id' => 'read-access-' . $id,
            'secret_ciphertext' => random_bytes(32),
            'secret_nonce' => random_bytes(24),
            'secret_key_version' => 1,
            'capabilities' => '["filesystem.acl.read","filesystem.assert-readable"]',
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);

        return $id;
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
