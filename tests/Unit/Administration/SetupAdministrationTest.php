<?php declare(strict_types=1);

namespace MuckiSafeAgentPlugin\Tests\Unit\Administration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * File-based checks of the "Einrichtungen" admin tab and its API service (no JS runtime in the unit suite).
 */
final class SetupAdministrationTest extends TestCase
{
    private const MODULE = __DIR__ . '/../../../src/Resources/app/administration/src/module/muwa-agent/';
    private const PAGE = 'page/muwa-agent-setup-list/';
    private const WIZARD = 'page/muwa-agent-setup-wizard/';
    private const VALUES = 'component/muwa-agent-setup-values/';
    private const BUILDER = 'page/muwa-agent-setup-builder/';
    private const BUILDER_FOLDERS = 'component/muwa-agent-setup-builder-folders/';
    private const PREPARE_MODAL = 'component/muwa-agent-setup-prepare-modal/';
    private const HOST_TITLES = ['dumpDirectory', 'credentials', 'countEntries', 'containerControl', 'install', 'sources'];

    private const STEP_PRIMITIVES = [
        'docker.container.exec', 'docker.container.control', 'filesystem.acl.read', 'filesystem.assert-readable',
        'file.write-pipeline', 'file.retention', 'service.control', 'service.wait-http',
    ];

    private const ERROR_CODES = [
        'invalid_blueprint',
        'invalid_values',
        'short_name_taken',
        'hook_conflict',
        'job_running',
        'setup_not_found',
        'template_not_found',
        'template_read_only',
        'invalid_request',
        'facility_repository_not_found',
        'hook_not_found',
        'legacy_hook_conflict',
        'facility_unavailable',
        'invalid_definition',
        'technical_name_taken',
        'action_not_found',
        'operation_failed',
    ];

    private function read(string $path): string
    {
        $content = file_get_contents($path);
        self::assertIsString($content, $path);

        return $content;
    }

    /** @return list<string> */
    private function newFiles(): array
    {
        return [
            self::MODULE . 'service/muwa-agent-setup-api.service.js',
            self::MODULE . 'helper/setup-error.js',
            self::MODULE . self::PAGE . 'index.js',
            self::MODULE . self::PAGE . 'muwa-agent-setup-list.html.twig',
            self::MODULE . 'helper/setup-prepare.js',
            self::MODULE . self::PREPARE_MODAL . 'index.js',
            self::MODULE . self::PREPARE_MODAL . 'muwa-agent-setup-prepare-modal.html.twig',
        ];
    }

    public function testRouteComponentsAndServiceAreRegistered(): void
    {
        $index = $this->read(self::MODULE . 'index.js');

        self::assertStringContainsString("path: 'setups'", $index);
        self::assertMatchesRegularExpression('/setups:\s*\{\s*component: \'muwa-agent-setup-list\'/', $index);
        self::assertStringContainsString("Component.register('muwa-agent-setup-list'", $index);
        self::assertStringContainsString('muwaAgentSetupApiService', $index);
        self::assertStringContainsString("'setups'", $this->read(self::MODULE . 'helper/main-menu.js'));
        self::assertStringContainsString('muwa.agent.index.setups', $this->read(self::MODULE . 'page/muwa-agent-index/muwa-agent-index.html.twig'));
    }

    public function testApiServiceRoutes(): void
    {
        $service = $this->read(self::MODULE . 'service/muwa-agent-setup-api.service.js');

        self::assertStringContainsString("'_action/muwa/agent/setup'", $service);
        foreach (['preview', 'save', 'remove', 'downloadPolicy', 'saveTemplate', 'duplicateTemplate', 'removeTemplate', 'exportTemplate', 'importTemplate', 'validateBlueprint'] as $method) {
            self::assertMatchesRegularExpression('/^\s+' . $method . '\(/m', $service, $method);
        }
        foreach (['/preview', '/policy', '/blueprint/validate', '/template', '/duplicate', '/export', '/template/import'] as $route) {
            self::assertStringContainsString($route, $service);
        }
        self::assertStringContainsString("responseType: 'blob'", $service);
    }

    public function testPrepareModalRegistered(): void
    {
        $index = $this->read(self::MODULE . 'index.js');

        self::assertStringContainsString("Component.register('muwa-agent-setup-prepare-modal', () => import('./component/muwa-agent-setup-prepare-modal'))", $index);
        self::assertFileExists(self::MODULE . self::PREPARE_MODAL . 'index.js');
        self::assertFileExists(self::MODULE . self::PREPARE_MODAL . 'muwa-agent-setup-prepare-modal.html.twig');
    }

    public function testPrepareApiServiceRoutes(): void
    {
        $service = $this->read(self::MODULE . 'service/muwa-agent-setup-api.service.js');

        self::assertMatchesRegularExpression('/^\s+prepare\(setupId, agentHostId\)/m', $service);
        self::assertMatchesRegularExpression('/^\s+prepareStatus\(jobId\)/m', $service);
        self::assertStringContainsString('/${setupId}/prepare`', $service);
        self::assertStringContainsString('/prepare-job/${jobId}`', $service);
    }

    public function testPrepareEntriesAreExecutorGated(): void
    {
        $list = $this->read(self::MODULE . self::PAGE . 'index.js');
        $hooks = $this->read(self::MODULE . 'component/muwa-agent-setup-hooks/index.js');

        foreach ([$list, $hooks] as $script) {
            self::assertStringContainsString("acl.can('muwa_agent.executor')", $script);
            self::assertStringContainsString('hasGrantReadFolder', $script);
        }
        self::assertStringContainsString('v-if="canPrepare(item)"', $this->read(self::MODULE . self::PAGE . 'muwa-agent-setup-list.html.twig'));
        self::assertStringContainsString('v-if="canPrepare"', $this->read(self::MODULE . 'component/muwa-agent-setup-hooks/muwa-agent-setup-hooks.html.twig'));
        self::assertStringContainsString('this.prepareSetup?.id', $hooks);
        self::assertStringContainsString('if (!this.isExisting)', $this->read(self::MODULE . self::WIZARD . 'index.js'));
        self::assertMatchesRegularExpression("/prepare job[^\\n]*\\n\\s+executor: \\{/", $this->read(self::MODULE . 'acl/index.js'));
    }

    public function testPrepareModalMapsHints(): void
    {
        $script = $this->read(self::MODULE . self::PREPARE_MODAL . 'index.js');
        $helper = $this->read(self::MODULE . 'helper/setup-prepare.js');
        $template = $this->read(self::MODULE . self::PREPARE_MODAL . 'muwa-agent-setup-prepare-modal.html.twig');

        foreach (['action_rejected', 'policy_rejected', 'policy_unavailable'] as $code) {
            self::assertStringContainsString("'" . $code . "'", $helper);
        }
        foreach (['succeeded', 'failed', 'timed_out', 'expired', 'unknown'] as $status) {
            self::assertStringContainsString("'" . $status . "'", $helper);
        }
        self::assertStringContainsString('claimed === false', $script);
        self::assertStringContainsString('resultSummary', $template);
        self::assertStringContainsString('jobOutput', $script);
        self::assertStringContainsString('POLL_INTERVAL_MS = 2000', $script);
        self::assertMatchesRegularExpression('/beforeUnmount\(\) \{.*?stopPolling\(\)/s', $script);
        self::assertStringContainsString('<sw-modal', $template);
        self::assertStringContainsString('v-model:value="agentHostId"', $template);
    }

    public function testPrepareModalSurvivesTransientPollErrors(): void
    {
        $script = $this->read(self::MODULE . self::PREPARE_MODAL . 'index.js');
        $template = $this->read(self::MODULE . self::PREPARE_MODAL . 'muwa-agent-setup-prepare-modal.html.twig');

        self::assertStringContainsString('POLL_FAILURE_WARNING_THRESHOLD = 3', $script);
        self::assertStringContainsString('pollFailures', $script);
        self::assertStringContainsString("'prepare_job_not_found'", $script);
        self::assertStringContainsString('[401, 403]', $script);
        self::assertStringContainsString("'muwa-agent.setup.prepare.pollRetrying'", $template);
        self::assertStringContainsString('pollWarning', $template);
        self::assertStringContainsString('pollFatal', $script);
        // A transient error must not end polling: it counts the failure and reschedules.
        self::assertMatchesRegularExpression('/onPollError\(exception\) \{.*?this\.pollFailures \+= 1;\s+this\.schedulePoll\(\)/s', $script);
        self::assertStringNotContainsString('pollError', $script . $template);
    }

    public function testListShowsSetupsAndTemplates(): void
    {
        $template = $this->read(self::MODULE . self::PAGE . 'muwa-agent-setup-list.html.twig');
        $script = $this->read(self::MODULE . self::PAGE . 'index.js');

        self::assertStringContainsString("'muwa_agent_setup'", $script);
        self::assertStringContainsString("'muwa_agent_setup_template'", $script);
        self::assertStringContainsString('muwa.agent.setup.wizard', $script);
        self::assertStringContainsString('muwa.agent.setup.builder', $script);
        self::assertStringContainsString('<sw-file-input', $template);
        self::assertStringContainsString('.json', $template);
        self::assertStringContainsString('<sw-modal', $template);
        self::assertStringContainsString('sudo rm /etc/mucki-agent/policies/', $script . $template);
        self::assertStringContainsString('downloadPolicy', $script);
        self::assertStringContainsString('builtIn', $template);
    }

    public function testWriteButtonsAreAclGated(): void
    {
        $template = $this->read(self::MODULE . self::PAGE . 'muwa-agent-setup-list.html.twig');
        $script = $this->read(self::MODULE . self::PAGE . 'index.js');
        $actionList = $this->read(self::MODULE . 'page/muwa-agent-action-list/muwa-agent-action-list.html.twig');

        self::assertStringContainsString("acl.can('muwa_agent.editor')", $script);
        self::assertStringContainsString('canEdit', $template);
        self::assertGreaterThanOrEqual(6, substr_count($template, ':disabled="!canEdit'));
        self::assertStringContainsString('muwa.agent.setup.wizard', $actionList);
        self::assertStringContainsString(':disabled="!canEdit"', $actionList);
        self::assertStringContainsString("\$t('muwa-agent.setup.wizardButton')", $actionList);
    }

    /** Viewers must not reach the wizard from the list: "Open" is gated like "Start" (the wizard saves only). */
    public function testOpenSetupIsAclGated(): void
    {
        $template = $this->read(self::MODULE . self::PAGE . 'muwa-agent-setup-list.html.twig');

        self::assertMatchesRegularExpression(
            '/<sw-context-menu-item\s+:disabled="!canEdit"\s+@click="onOpenSetup\(item\)"/',
            $template
        );
        self::assertMatchesRegularExpression(
            '/<sw-context-menu-item\s+:disabled="!canEdit"\s+@click="onStartTemplate\(item\)"/',
            $template
        );
    }

    public function testActionDetailShowsManagingSetupHint(): void
    {
        $script = $this->read(self::MODULE . 'page/muwa-agent-action-detail/index.js');
        $template = $this->read(self::MODULE . 'page/muwa-agent-action-detail/muwa-agent-action-detail.html.twig');

        self::assertStringContainsString("create('muwa_agent_setup')", $script);
        self::assertStringContainsString('actionIds', $script);
        self::assertStringContainsString('setup.prepareActionId === this.actionId', $script);
        self::assertStringContainsString('managingSetup', $template);
        self::assertStringContainsString('muwa.agent.setup.wizard', $template);
        self::assertStringContainsString("\$t('muwa-agent.setup.managedBy'", $template);
        self::assertStringContainsString("\$t('muwa-agent.setup.managedWarning')", $template);
        self::assertStringNotContainsString(':help-text="$t(\'muwa-agent.setup.managed', $template);
    }

    public function testNewFilesFollowAdminRules(): void
    {
        foreach ($this->newFiles() as $file) {
            $content = $this->read($file);
            self::assertDoesNotMatchRegularExpression('/\$tc\(/', $content, $file);
            self::assertStringNotContainsString('help-text', $content, $file);
        }
        self::assertStringContainsString('compatConfig: Shopware.compatConfig', $this->read(self::MODULE . self::PAGE . 'index.js'));
    }

    public function testWizardRouteAndComponentsAreRegistered(): void
    {
        $index = $this->read(self::MODULE . 'index.js');

        self::assertMatchesRegularExpression(
            "/'setup\\.wizard': \\{\\s*component: 'muwa-agent-setup-wizard',\\s*path: 'setup\\/wizard\\/:id\\?'/",
            $index
        );
        self::assertStringContainsString('route.query.templateId', $index);
        foreach (['page/muwa-agent-setup-wizard', 'component/muwa-agent-setup-values', 'component/muwa-agent-setup-result', 'component/muwa-agent-setup-hooks'] as $path) {
            $name = basename($path);
            self::assertStringContainsString("Component.register('" . $name . "', () => import('./" . $path . "'))", $index);
            self::assertFileExists(self::MODULE . $path . '/index.js');
            self::assertFileExists(self::MODULE . $path . '/' . $name . '.html.twig');
        }
    }

    public function testBuilderRouteAndComponentsAreRegistered(): void
    {
        $index = $this->read(self::MODULE . 'index.js');

        self::assertMatchesRegularExpression(
            "/'setup\\.builder': \\{\\s*component: 'muwa-agent-setup-builder',\\s*path: 'setup\\/builder\\/:id\\?'/",
            $index,
        );
        self::assertMatchesRegularExpression("/'setup\\.builder':.*?privilege: 'muwa_agent\\.editor'/s", $index);
        self::assertStringContainsString("Component.register('muwa-agent-setup-builder'", $index);
        self::assertStringContainsString("Component.register('muwa-agent-setup-builder-folders'", $index);
    }

    public function testBuilderHasAllFiveQuestionSections(): void
    {
        $template = $this->read(self::MODULE . self::BUILDER . 'muwa-agent-setup-builder.html.twig');

        foreach (['runtime', 'database', 'command', 'folders', 'health'] as $section) {
            self::assertStringContainsString('muwa_agent_setup_builder_' . $section, $template, $section);
        }
        self::assertStringContainsString('muwa-agent-setup-builder-folders', $template);
        self::assertStringContainsString('phaseGroups', $template);
    }

    public function testBuilderUsesApiReturnsToWizardAndNeverSendsSqlite(): void
    {
        $script = $this->read(self::MODULE . self::BUILDER . 'index.js');
        $helper = $this->read(self::MODULE . 'helper/setup-builder.js');

        self::assertStringContainsString('validateBlueprint', $script);
        self::assertStringContainsString('saveTemplate', $script);
        self::assertStringContainsString('400', $script);
        self::assertStringContainsString("name: 'muwa.agent.setup.wizard'", $script);
        self::assertStringContainsString('templateId', $script);
        self::assertStringContainsString("name: 'muwa.agent.index.setups'", $script);
        self::assertStringContainsString("engine: 'none'", $helper);
        self::assertStringNotContainsString("engine: 'sqlite'", $helper);
        self::assertDoesNotMatchRegularExpression('/password/i', $script . $helper);
    }

    public function testHostPathBrowserOnlyWithSameHostAndSystemBackupAcl(): void
    {
        $template = $this->read(self::MODULE . self::VALUES . 'muwa-agent-setup-values.html.twig');
        $script = $this->read(self::MODULE . self::VALUES . 'index.js');

        self::assertStringContainsString('v-model:value="values.sameHost"', $template);
        $occurrences = preg_match_all('/<muwa-agent-host-path-field\b/', $template);
        self::assertGreaterThan(0, $occurrences);
        self::assertSame(
            $occurrences,
            preg_match_all('/<muwa-agent-host-path-field\s+v-if="useHostBrowser"/', $template),
            'every host path browser must sit in the sameHost/ACL branch'
        );
        self::assertMatchesRegularExpression('/<sw-text-field\s+v-else\b/', $template);
        self::assertMatchesRegularExpression(
            "/useHostBrowser\\(\\) \\{\\s*return this\\.values\\.sameHost === true && this\\.acl\\.can\\('muwa_agent\\.system_backup'\\);/",
            $script
        );
        self::assertStringContainsString('127.0.0.0/8', $this->read(self::MODULE . 'helper/setup-draft.js'));
    }

    public function testWizardPayloadContract(): void
    {
        $script = $this->read(self::MODULE . self::WIZARD . 'index.js');
        $template = $this->read(self::MODULE . self::WIZARD . 'muwa-agent-setup-wizard.html.twig');
        $hooks = $this->read(self::MODULE . 'component/muwa-agent-setup-hooks/index.js');

        self::assertStringContainsString('<sw-step-display', $template);
        self::assertSame(6, substr_count($template, '<sw-step-item'));
        self::assertStringContainsString("name: 'muwa.agent.setup.builder'", $script);
        self::assertStringContainsString("returnTo: 'wizard'", $script);
        self::assertStringContainsString('muwaAgentSetupApiService.preview(', $script);
        self::assertStringContainsString('muwaAgentSetupApiService.save(', $script);
        self::assertStringContainsString('delete blueprint.healthCheck', $script);
        self::assertStringContainsString('hooks: null', $script);
        self::assertStringContainsString("'muwa_backup_repository'", $hooks);
        self::assertStringNotContainsString('password', strtolower($script . $template . $hooks));
    }

    /**
     * The walk limit applies to every recursive path (acl.read, assert-readable), not only to folders
     * a template marks as large; a setup copies its blueprint, so the mark cannot be added later.
     */
    public function testMaxEntriesEditableForEveryRecursiveFolder(): void
    {
        $script = $this->read(self::MODULE . self::WIZARD . 'index.js');
        $template = $this->read(self::MODULE . self::WIZARD . 'muwa-agent-setup-wizard.html.twig');

        self::assertMatchesRegularExpression('/recursiveFolders\(\) \{\s*return this\.folders\.filter\(\(folder\) => folder\.recursive\);/', $script);
        self::assertStringNotContainsString('largeFolders', $script . $template);
        self::assertStringContainsString('v-for="folder in recursiveFolders"', $template);
    }

    public function testErrorHelperMapsFieldsAndBlobBodies(): void
    {
        $helper = $this->read(self::MODULE . 'helper/setup-error.js');
        $list = $this->read(self::MODULE . self::PAGE . 'index.js');

        self::assertMatchesRegularExpression('/export function setupFieldErrors\(/', $helper);
        self::assertMatchesRegularExpression('/export async function resolveBlobError\(/', $helper);
        self::assertStringContainsString('instanceof Blob', $helper);
        self::assertStringContainsString('values.folders.', $helper);
        self::assertStringContainsString('resolveBlobError(', $list);
    }

    public function testLineDiffHelperExists(): void
    {
        $helper = $this->read(self::MODULE . 'helper/line-diff.js');

        self::assertMatchesRegularExpression('/export function lineDiff\(/', $helper);
        self::assertStringContainsString("lineDiff", $this->read(self::MODULE . 'component/muwa-agent-setup-result/index.js'));
    }

    public function testWizardFilesFollowAdminRules(): void
    {
        foreach ($this->wizardFiles() as $file) {
            $content = $this->read($file);
            self::assertDoesNotMatchRegularExpression('/\$tc\(/', $content, $file);
            self::assertStringNotContainsString('help-text', $content, $file);
            self::assertStringNotContainsString(':helpText', $content, $file);
            if (str_ends_with($file, '/index.js') && !str_contains($file, '/helper/')) {
                self::assertStringContainsString('compatConfig: Shopware.compatConfig', $content, $file);
            }
        }
    }

    /** @return list<string> */
    private function wizardFiles(): array
    {
        $files = [self::MODULE . 'helper/line-diff.js', self::MODULE . 'helper/setup-draft.js', self::MODULE . 'helper/setup-error.js'];
        $files[] = self::MODULE . 'helper/setup-builder.js';
        $files[] = self::MODULE . 'helper/setup-prepare.js';
        foreach ([self::WIZARD, self::VALUES, 'component/muwa-agent-setup-result/', 'component/muwa-agent-setup-hooks/', self::BUILDER, self::BUILDER_FOLDERS, self::PREPARE_MODAL] as $directory) {
            $name = basename($directory);
            $files[] = self::MODULE . $directory . 'index.js';
            $files[] = self::MODULE . $directory . $name . '.html.twig';
        }

        return $files;
    }

    /** @return iterable<string, array{string}> */
    public static function locales(): iterable
    {
        yield 'de-DE' => ['de-DE'];
        yield 'en-GB' => ['en-GB'];
    }

    #[DataProvider('locales')]
    public function testSnippets(string $locale): void
    {
        $data = json_decode($this->read(self::MODULE . 'snippet/' . $locale . '.json'), true, 512, JSON_THROW_ON_ERROR);
        $root = $data['muwa-agent'];

        self::assertNotEmpty($root['tabs']['setups'] ?? null);
        foreach (self::ERROR_CODES as $code) {
            self::assertNotEmpty($root['errors'][$code] ?? null, $locale . ' errors.' . $code);
        }
        foreach ($this->usedSetupKeys() as $key) {
            self::assertNotEmpty($root['setup'][$key] ?? null, $locale . ' setup.' . $key);
        }
        foreach (['agent_busy', 'prepare_running', 'rollback_active', 'prepare_not_available', 'prepare_job_not_found', 'agent_unavailable'] as $code) {
            self::assertNotEmpty($root['errors'][$code] ?? null, $locale . ' errors.' . $code);
        }
        foreach (['action', 'title', 'intro', 'foldersTitle', 'start', 'running', 'success', 'policyHint', 'unreachable', 'showOutput', 'pollFailed', 'blockHint'] as $key) {
            self::assertNotEmpty($root['setup']['prepare'][$key] ?? null, $locale . ' setup.prepare.' . $key);
        }
        foreach (['sqliteDockerHint', 'sqliteSystemdHint'] as $hint) {
            self::assertNotEmpty($root['setup']['builder'][$hint] ?? null, $locale . ' setup.builder.' . $hint);
        }
        foreach (self::STEP_PRIMITIVES as $primitive) {
            $node = $root['setup']['step'];
            foreach (explode('.', $primitive) as $segment) {
                $node = is_array($node) ? ($node[$segment] ?? null) : null;
            }
            self::assertNotEmpty($node, $locale . ' setup.step.' . $primitive);
        }
        foreach (self::HOST_TITLES as $title) {
            self::assertNotEmpty($root['setup']['host'][$title] ?? null, $locale . ' setup.host.' . $title);
        }
        foreach ($this->usedNestedKeys() as $path) {
            $node = $data;
            foreach (explode('.', $path) as $segment) {
                $node = is_array($node) ? ($node[$segment] ?? null) : null;
            }
            self::assertIsString($node, $locale . ' ' . $path);
            self::assertNotSame('', $node, $locale . ' ' . $path);
            self::assertDoesNotMatchRegularExpression('/[|@]/', $node, $locale . ' ' . $path . ' (vue-i18n special characters)');
        }
    }

    /** @return list<string> All complete `muwa-agent.*` snippet keys referenced by the wizard files. */
    private function usedNestedKeys(): array
    {
        $source = '';
        foreach ($this->wizardFiles() as $file) {
            $source .= $this->read($file);
        }
        preg_match_all('/[\'"`](muwa-agent\.[A-Za-z0-9]+(?:\.[A-Za-z0-9_]+)+)[\'"`]/', $source, $matches);

        return array_values(array_unique($matches[1]));
    }

    /** @return list<string> */
    private function usedSetupKeys(): array
    {
        $source = '';
        foreach ($this->newFiles() as $file) {
            $source .= $this->read($file);
        }
        $source .= $this->read(self::MODULE . 'page/muwa-agent-action-list/muwa-agent-action-list.html.twig');
        preg_match_all('/muwa-agent\.setup\.([A-Za-z0-9]+)[\'"`]/', $source, $matches);

        return array_values(array_unique($matches[1]));
    }
}
