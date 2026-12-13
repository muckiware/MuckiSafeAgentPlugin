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

use Doctrine\DBAL\Connection;
use MuckiSafeAgentPlugin\Controller\Admin\SetupController;
use MuckiSafeAgentPlugin\Service\Setup\ReadModeConversion;
use MuckiSafeAgentPlugin\Service\Setup\ReadModeResolver;
use MuckiSafeAgentPlugin\Service\Setup\SetupConfigurator;
use MuckiSafeAgentPlugin\tests\Integration\Migration\SetupTables;
use MuckiSafeAgentPlugin\tests\Support\HostEnvironmentFiles;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Test\TestCaseBase\AdminApiTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseBase\KernelLifecycleManager;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Test\TestCaseHelper\TestBrowser;
use Shopware\Core\Framework\Util\Hasher;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;

/**
 * Task 9: the setup admin API (preview, save, delete, policy download,
 * templates, blueprint validation) is gated by the muwa_agent privileges,
 * never persists on preview and reports conflicts with their fields.
 */
final class SetupControllerHttpTest extends TestCase
{
    use KernelTestBehaviour;
    use AdminApiTestBehaviour;

    private const BASE = '/api/_action/muwa/agent/setup';
    private const PLUGIN_ROOT = __DIR__ . '/../../../..';
    private const FORBIDDEN = [Response::HTTP_UNAUTHORIZED, Response::HTTP_FORBIDDEN];

    private Connection $connection;
    private ?HostEnvironmentFiles $environment = null;
    private ?SetupController $originalController = null;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        SetupTables::drop($connection);
        $this->dropAgentSchema();
        SetupTables::restore($connection);
    }

    protected function tearDown(): void
    {
        if ($this->originalController !== null) {
            self::replaceService(SetupController::class, $this->originalController);
        }
        $this->environment?->remove();
        SetupTables::drop($this->connection);
        $this->dropAgentSchema();
    }

    public function testViewerCannotWrite(): void
    {
        $viewer = $this->browserWithPermissions(['muwa_agent.viewer']);
        $writes = [
            ['POST', self::BASE . '/preview'],
            ['POST', self::BASE],
            ['DELETE', self::BASE . '/' . Uuid::randomHex()],
            ['POST', self::BASE . '/template'],
            ['POST', self::BASE . '/template/' . Uuid::randomHex() . '/duplicate'],
            ['DELETE', self::BASE . '/template/' . Uuid::randomHex()],
            ['POST', self::BASE . '/template/import'],
            ['POST', self::BASE . '/blueprint/validate'],
        ];
        foreach ($writes as [$method, $url]) {
            $viewer->jsonRequest($method, $url, $this->draftPayload());
            self::assertContains($viewer->getResponse()->getStatusCode(), self::FORBIDDEN, $method . ' ' . $url);
        }
        self::assertSame(0, $this->setupCount());
    }

    public function testUserWithoutPrivilegeCannotRead(): void
    {
        $nobody = $this->browserWithPermissions(['product:read']);
        $nobody->jsonRequest('GET', self::BASE . '/' . Uuid::randomHex() . '/policy');
        self::assertContains($nobody->getResponse()->getStatusCode(), self::FORBIDDEN);
        $nobody->jsonRequest('GET', self::BASE . '/template/' . Uuid::randomHex() . '/export');
        self::assertContains($nobody->getResponse()->getStatusCode(), self::FORBIDDEN);
    }

    public function testPreviewDoesNotPersist(): void
    {
        $editor = $this->browserWithPermissions(['muwa_agent.editor']);

        $editor->jsonRequest('POST', self::BASE . '/preview', $this->draftPayload());
        $body = $this->json($editor, Response::HTTP_OK);

        self::assertSame(['actions', 'instructions', 'pathsChanged', 'policyHash', 'yaml'], $this->sortedKeys($body));
        self::assertTrue($body['pathsChanged']);
        self::assertStringContainsString('nextcloud-reader', $body['yaml']);
        self::assertSame(['post', 'pre'], $this->sortedKeys($body['actions']));
        self::assertSame('non_retryable', $body['actions']['pre']['idempotencyClass']);
        self::assertSame(1, json_decode($body['actions']['pre']['definition'], true, 64, JSON_THROW_ON_ERROR)['version']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $body['policyHash']);
        self::assertSame(0, $this->setupCount());
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `muwa_agent_action`'));
        self::assertStringContainsString('no-store', (string) $editor->getResponse()->headers->get('Cache-Control'));
    }

    public function testPreviewIgnoresHooksAndComparesPathsWithStoredSetup(): void
    {
        $editor = $this->browserWithPermissions(['muwa_agent.editor']);
        $editor->jsonRequest('POST', self::BASE, $this->draftPayload());
        $id = (string) $this->json($editor, Response::HTTP_OK)['id'];

        $editor->jsonRequest('POST', self::BASE . '/preview', ['id' => $id, 'hooks' => ['facilityRepositoryId' => Uuid::randomHex(), 'agentHostId' => Uuid::randomHex()]] + $this->draftPayload());
        self::assertFalse($this->json($editor, Response::HTTP_OK)['pathsChanged']);

        $payload = $this->draftPayload();
        $payload['values']['dumpPath'] = '/srv/nextcloud/other-dumps';
        $editor->jsonRequest('POST', self::BASE . '/preview', ['id' => $id] + $payload);
        self::assertTrue($this->json($editor, Response::HTTP_OK)['pathsChanged']);
    }

    public function testEditorSavesAndDeletesASetup(): void
    {
        $editor = $this->browserWithPermissions(['muwa_agent.editor']);

        $editor->jsonRequest('POST', self::BASE, $this->draftPayload());
        $body = $this->json($editor, Response::HTTP_OK);

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $body['id']);
        self::assertSame(['pre', 'post'], array_keys($body['actionIds']));
        self::assertSame([], $body['hookIds']);
        self::assertSame(['actions', 'instructions', 'policyHash', 'yaml'], $this->sortedKeys($body['preview']));
        self::assertTrue($body['pathsChanged']);
        self::assertSame(1, $this->setupCount());
        self::assertStringContainsString('no-store', (string) $editor->getResponse()->headers->get('Cache-Control'));

        $editor->jsonRequest('DELETE', self::BASE . '/' . $body['id']);
        self::assertSame(['deleted' => true], $this->json($editor, Response::HTTP_OK));
        self::assertSame(0, $this->setupCount());

        $editor->jsonRequest('DELETE', self::BASE . '/' . $body['id']);
        self::assertSame(['error' => 'setup_not_found'], $this->json($editor, Response::HTTP_NOT_FOUND));
    }

    public function testPolicyDownloadHeaders(): void
    {
        $editor = $this->browserWithPermissions(['muwa_agent.editor']);
        $editor->jsonRequest('POST', self::BASE, $this->draftPayload());
        $id = (string) $this->json($editor, Response::HTTP_OK)['id'];

        $viewer = $this->browserWithPermissions(['muwa_agent.viewer']);
        $viewer->request('GET', self::BASE . '/' . $id . '/policy');
        $response = $viewer->getResponse();

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        self::assertStringStartsWith('text/yaml', (string) $response->headers->get('Content-Type'));
        self::assertSame('attachment; filename="nextcloud.yaml"', $response->headers->get('Content-Disposition'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertStringContainsString('nextcloud-reader', (string) $response->getContent());
        self::assertStringContainsString('./install.sh', (string) $response->getContent());

        $viewer->request('GET', self::BASE . '/' . Uuid::randomHex() . '/policy');
        self::assertSame('setup_not_found', $this->json($viewer, Response::HTTP_NOT_FOUND)['error']);
    }

    public function testConflictReturns409WithFields(): void
    {
        $editor = $this->browserWithPermissions(['muwa_agent.editor']);
        $editor->jsonRequest('POST', self::BASE, $this->draftPayload());
        $this->json($editor, Response::HTTP_OK);

        $editor->jsonRequest('POST', self::BASE, $this->draftPayload());
        self::assertSame(['error' => 'short_name_taken', 'fields' => ['shortName']], $this->json($editor, Response::HTTP_CONFLICT));
    }

    public function testInvalidValuesReturn422WithFields(): void
    {
        $editor = $this->browserWithPermissions(['muwa_agent.editor']);
        $payload = $this->draftPayload();
        $payload['values']['dumpPath'] = '/srv/nextcloud/db-dumps/';

        $editor->jsonRequest('POST', self::BASE, $payload);
        $body = $this->json($editor, Response::HTTP_UNPROCESSABLE_ENTITY);

        self::assertSame('invalid_values', $body['error']);
        self::assertSame(['values.dumpPath'], $body['fields']);
        self::assertSame(0, $this->setupCount());
    }

    public function testMalformedBodyReturns400(): void
    {
        $editor = $this->browserWithPermissions(['muwa_agent.editor']);
        $editor->request('POST', self::BASE, [], [], ['CONTENT_TYPE' => 'application/json'], '{not json');
        // Rejected by the framework's JSON listener before the controller runs.
        self::assertSame(Response::HTTP_BAD_REQUEST, $editor->getResponse()->getStatusCode());
        self::assertSame(0, $this->setupCount());
    }

    public function testHookErrorsUseTheHookControllerStatus(): void
    {
        $editor = $this->browserWithPermissions(['muwa_agent.editor']);
        $payload = $this->draftPayload() + ['hooks' => ['facilityRepositoryId' => Uuid::randomHex(), 'agentHostId' => Uuid::randomHex()]];

        $editor->jsonRequest('POST', self::BASE, $payload);

        $status = $editor->getResponse()->getStatusCode();
        self::assertContains($status, [Response::HTTP_NOT_FOUND, Response::HTTP_SERVICE_UNAVAILABLE], (string) $editor->getResponse()->getContent());
        self::assertContains($this->json($editor, $status)['error'], ['facility_repository_not_found', 'facility_unavailable']);
        self::assertSame(0, $this->setupCount());
    }

    public function testBlueprintValidateDescribesTheSteps(): void
    {
        $editor = $this->browserWithPermissions(['muwa_agent.editor']);

        $editor->jsonRequest('POST', self::BASE . '/blueprint/validate', ['blueprint' => $this->blueprint('nextcloud')]);
        $body = $this->json($editor, Response::HTTP_OK);

        self::assertTrue($body['valid']);
        $phases = array_column($body['steps'], 'phase');
        self::assertSame('pre', $phases[0]);
        self::assertSame('post', $phases[count($phases) - 1]);
        self::assertSame(['pre', 'post'], array_values(array_unique($phases)));
        $first = $body['steps'][0];
        self::assertSame(['label', 'phase', 'primitive'], $this->sortedKeys($first));
        self::assertSame('muwa-agent.setup.step.' . $first['primitive'], $first['label']);
        self::assertContains('service.wait-http', array_column($body['steps'], 'primitive'));
        self::assertSame(0, $this->setupCount());
    }

    public function testBlueprintValidateRejectsAnInvalidBlueprint(): void
    {
        $editor = $this->browserWithPermissions(['muwa_agent.editor']);
        $blueprint = $this->blueprint('nextcloud');
        $blueprint['containerCommand']['argv'] = ['bash', '-c', 'x'];

        $editor->jsonRequest('POST', self::BASE . '/blueprint/validate', ['blueprint' => $blueprint]);
        $body = $this->json($editor, Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertSame('invalid_blueprint', $body['error']);

        $editor->jsonRequest('POST', self::BASE . '/blueprint/validate', ['other' => 1]);
        self::assertSame('invalid_values', $this->json($editor, Response::HTTP_UNPROCESSABLE_ENTITY)['error']);
    }

    public function testTemplateLifecycle(): void
    {
        $editor = $this->browserWithPermissions(['muwa_agent.editor']);
        $nextcloud = $this->templateId('nextcloud');

        $editor->jsonRequest('POST', self::BASE . '/template/' . $nextcloud . '/duplicate', ['technicalName' => 'my-cloud', 'label' => 'My cloud']);
        $copy = (string) $this->json($editor, Response::HTTP_OK)['id'];
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $copy);

        $editor->jsonRequest('POST', self::BASE . '/template', [
            'id' => $copy, 'technicalName' => 'my-cloud', 'label' => 'Renamed', 'description' => 'd', 'blueprint' => $this->blueprint('nextcloud'),
        ]);
        self::assertSame($copy, $this->json($editor, Response::HTTP_OK)['id']);
        self::assertSame('Renamed', $this->connection->fetchOne('SELECT `label` FROM `muwa_agent_setup_template` WHERE `technical_name` = \'my-cloud\''));

        $editor->jsonRequest('POST', self::BASE . '/template', [
            'technicalName' => 'fresh', 'label' => 'Fresh', 'blueprint' => $this->blueprint('immich'),
        ]);
        $this->json($editor, Response::HTTP_OK);

        $editor->jsonRequest('DELETE', self::BASE . '/template/' . $copy);
        self::assertSame(['deleted' => true], $this->json($editor, Response::HTTP_OK));
        $editor->jsonRequest('DELETE', self::BASE . '/template/' . $copy);
        self::assertSame(['error' => 'template_not_found'], $this->json($editor, Response::HTTP_NOT_FOUND));
    }

    public function testBuiltInTemplateIsReadOnly(): void
    {
        $editor = $this->browserWithPermissions(['muwa_agent.editor']);
        $nextcloud = $this->templateId('nextcloud');

        $editor->jsonRequest('DELETE', self::BASE . '/template/' . $nextcloud);
        self::assertSame(['error' => 'template_read_only'], $this->json($editor, Response::HTTP_FORBIDDEN));

        $editor->jsonRequest('POST', self::BASE . '/template', [
            'id' => $nextcloud, 'technicalName' => 'nextcloud', 'label' => 'x', 'blueprint' => $this->blueprint('nextcloud'),
        ]);
        self::assertSame('template_read_only', $this->json($editor, Response::HTTP_FORBIDDEN)['error']);
    }

    public function testExportAndImportRoundTrip(): void
    {
        $viewer = $this->browserWithPermissions(['muwa_agent.viewer']);
        $viewer->request('GET', self::BASE . '/template/' . $this->templateId('nextcloud') . '/export');
        $response = $viewer->getResponse();

        self::assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        self::assertStringStartsWith('application/json', (string) $response->headers->get('Content-Type'));
        self::assertSame('attachment; filename="nextcloud.json"', $response->headers->get('Content-Disposition'));
        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $document = json_decode((string) $response->getContent(), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('muckisafe-setup-template', $document['format']);

        $editor = $this->browserWithPermissions(['muwa_agent.editor']);
        $editor->jsonRequest('POST', self::BASE . '/template/import', $document);
        $id = (string) $this->json($editor, Response::HTTP_OK)['id'];
        self::assertSame('nextcloud-2', $this->connection->fetchOne('SELECT `technical_name` FROM `muwa_agent_setup_template` WHERE `id` = UNHEX(:id)', ['id' => $id]));

        $editor->jsonRequest('POST', self::BASE . '/template/import', $document + ['surprise' => true]);
        self::assertSame('invalid_values', $this->json($editor, Response::HTTP_UNPROCESSABLE_ENTITY)['error']);

        $viewer->request('GET', self::BASE . '/template/' . Uuid::randomHex() . '/export');
        self::assertSame('template_not_found', $this->json($viewer, Response::HTTP_NOT_FOUND)['error']);
    }

    public function testCapabilityHooksRequireSystemBackupPrivilege(): void
    {
        $this->serveCapableEnvironment();
        $payload = ['hooks' => ['facilityRepositoryId' => Uuid::randomHex(), 'agentHostId' => Uuid::randomHex()]] + $this->draftPayload();
        $payload['values']['sameHost'] = true;

        $editor = $this->browserWithPermissions(['muwa_agent.editor']);
        $editor->jsonRequest('POST', self::BASE, $payload);
        self::assertSame(['error' => 'missing_privilege', 'fields' => ['hooks']], $this->json($editor, Response::HTTP_FORBIDDEN));
        self::assertSame(0, $this->setupCount());
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `muwa_agent_action`'));

        $editor->jsonRequest('POST', self::BASE, ['hooks' => null] + $payload);
        self::assertSame('capability', $this->connection->fetchOne('SELECT `read_mode` FROM `muwa_agent_setup`'));
        $this->connection->executeStatement('DELETE FROM `muwa_agent_setup`');

        $privileged = $this->browserWithPermissions(['muwa_agent.editor', 'muwa_agent.system_backup']);
        $privileged->jsonRequest('POST', self::BASE, $payload);
        $status = $privileged->getResponse()->getStatusCode();
        self::assertNotSame(Response::HTTP_FORBIDDEN, $status, (string) $privileged->getResponse()->getContent());
        self::assertNotSame('missing_privilege', json_decode((string) $privileged->getResponse()->getContent(), true)['error'] ?? null);
    }

    public function testConversionRequiresEditorAndSystemBackupPrivilege(): void
    {
        $id = Uuid::randomHex();
        foreach ([['muwa_agent.editor'], ['muwa_agent.system_backup'], ['muwa_agent.viewer']] as $permissions) {
            $browser = $this->browserWithPermissions($permissions);
            $browser->jsonRequest('GET', self::BASE . '/' . $id . '/conversion');
            self::assertContains($browser->getResponse()->getStatusCode(), self::FORBIDDEN, implode(',', $permissions));
            $browser->jsonRequest('POST', self::BASE . '/' . $id . '/conversion', ['replaceEntryIds' => []]);
            self::assertContains($browser->getResponse()->getStatusCode(), self::FORBIDDEN, implode(',', $permissions));
        }

        $privileged = $this->browserWithPermissions(['muwa_agent.editor', 'muwa_agent.system_backup']);
        $privileged->jsonRequest('GET', self::BASE . '/' . $id . '/conversion');
        self::assertSame(['error' => 'setup_not_found'], $this->json($privileged, Response::HTTP_NOT_FOUND));
    }

    public function testConversionPreviewAndConvert(): void
    {
        $this->serveEnvironment(HostEnvironmentFiles::capable());
        $id = $this->savedSetup(true);
        $privileged = $this->browserWithPermissions(['muwa_agent.editor', 'muwa_agent.system_backup']);

        $privileged->jsonRequest('GET', self::BASE . '/' . $id . '/conversion');
        $preview = $this->json($privileged, Response::HTTP_OK);
        // No hook target: nothing would be written into a repository.
        self::assertSame(['possible' => true, 'reasons' => [], 'repositoryPaths' => [], 'sources' => []], $preview);

        $privileged->jsonRequest('POST', self::BASE . '/' . $id . '/conversion', ['replaceEntryIds' => ['nope']]);
        self::assertSame(['error' => 'invalid_values', 'fields' => ['replaceEntryIds']], $this->json($privileged, Response::HTTP_UNPROCESSABLE_ENTITY));

        $privileged->jsonRequest('POST', self::BASE . '/' . $id . '/conversion', ['replaceEntryIds' => []]);
        $body = $this->json($privileged, Response::HTTP_OK);
        self::assertSame($id, $body['id']);
        self::assertSame('capability', $body['readMode']);
        self::assertStringContainsString('nextcloud-reader', $body['preview']['yaml']);
        self::assertSame('capability', $this->connection->fetchOne('SELECT `read_mode` FROM `muwa_agent_setup`'));
        self::assertStringContainsString('no-store', (string) $privileged->getResponse()->headers->get('Cache-Control'));
    }

    public function testConvertWithoutCapabilityReturns422WithReasons(): void
    {
        $this->serveEnvironment(HostEnvironmentFiles::create(true, false, false));
        $id = $this->savedSetup(false);
        $privileged = $this->browserWithPermissions(['muwa_agent.editor', 'muwa_agent.system_backup']);

        $privileged->jsonRequest('POST', self::BASE . '/' . $id . '/conversion', ['replaceEntryIds' => []]);

        self::assertSame(
            ['error' => 'conversion_not_possible', 'reasons' => ['sameHost', 'capability']],
            $this->json($privileged, Response::HTTP_UNPROCESSABLE_ENTITY)
        );
        self::assertSame('acl', $this->connection->fetchOne('SELECT `read_mode` FROM `muwa_agent_setup`'));
    }

    /** A setup without hooks, saved and then marked `acl` (like one saved before the container had the capability). */
    private function savedSetup(bool $sameHost): string
    {
        $payload = $this->draftPayload();
        $payload['values']['sameHost'] = $sameHost;
        $editor = $this->browserWithPermissions(['muwa_agent.editor']);
        $editor->jsonRequest('POST', self::BASE, $payload);
        $id = (string) $this->json($editor, Response::HTTP_OK)['id'];
        $this->connection->executeStatement('UPDATE `muwa_agent_setup` SET `read_mode` = \'acl\'');

        return $id;
    }

    private function serveCapableEnvironment(): void
    {
        $this->serveEnvironment(HostEnvironmentFiles::capable());
    }

    /**
     * Serves the setup routes with a configurator and conversion in the given
     * container environment (HostEnvironment constructor seam); the real
     * controller instance is restored in tearDown.
     */
    private function serveEnvironment(HostEnvironmentFiles $environment): void
    {
        $this->environment = $environment;
        $controller = self::getKernel()->getContainer()->get(SetupController::class);
        self::assertInstanceOf(SetupController::class, $controller);
        $read = static fn (object $object, string $name): mixed => (new \ReflectionProperty($object, $name))->getValue($object);
        $base = $read($controller, 'configurator');
        $configurator = new SetupConfigurator(
            $this->connection,
            $read($base, 'compiler'),
            $read($base, 'actions'),
            $read($base, 'hooks'),
            $read($base, 'builder'),
            new ReadModeResolver($this->environment->environment()),
            $read($base, 'sources')
        );
        $resolver = new ReadModeResolver($this->environment->environment());
        $conversion = new ReadModeConversion($this->connection, $configurator, $resolver, $read($base, 'sources'));
        $this->originalController = $controller;
        self::replaceService(SetupController::class, new SetupController(
            $read($controller, 'logger'),
            $configurator,
            $read($controller, 'policyExporter'),
            $read($controller, 'blueprintValidator'),
            $read($controller, 'actionBuilder'),
            $conversion
        ));
    }

    /** An initialized service cannot be replaced through Container::set(); the test swaps the instance directly. */
    private static function replaceService(string $id, object $service): void
    {
        $container = self::getKernel()->getContainer();
        (function () use ($id, $service): void {
            $this->services[$id] = $service;
        })->call($container);
    }

    /** @return array<mixed> */
    private function draftPayload(): array
    {
        $input = json_decode((string) file_get_contents(self::PLUGIN_ROOT . '/tests/Fixtures/setup/nextcloud/input.json'), true, 64, JSON_THROW_ON_ERROR);

        return [
            'name' => $input['name'],
            'shortName' => $input['shortName'],
            'templateId' => $this->templateId('nextcloud'),
            'blueprint' => $this->blueprint('nextcloud'),
            'values' => $input['values'],
            'options' => $input['options'],
        ];
    }

    /** @return array<mixed> */
    private function blueprint(string $template): array
    {
        $file = (string) file_get_contents(self::PLUGIN_ROOT . '/src/Resources/setup-templates/' . $template . '.json');

        return json_decode($file, true, 64, JSON_THROW_ON_ERROR)['blueprint'];
    }

    private function templateId(string $technicalName): string
    {
        return (string) $this->connection->fetchOne(
            'SELECT LOWER(HEX(`id`)) FROM `muwa_agent_setup_template` WHERE `technical_name` = :name',
            ['name' => $technicalName]
        );
    }

    private function setupCount(): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `muwa_agent_setup`');
    }

    /**
     * @param array<mixed> $array
     * @return list<string>
     */
    private function sortedKeys(array $array): array
    {
        $keys = array_map('strval', array_keys($array));
        sort($keys);

        return $keys;
    }

    /** @return array<mixed> */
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
            'DROP TABLE IF EXISTS `muwa_agent_nonce`, `muwa_agent_job`, `muwa_agent_backup_run`, '
            . '`muwa_agent_repository_hook`, `muwa_agent_action`, `muwa_agent_host`'
        );
    }
}
