<?php declare(strict_types=1);

namespace MuckiSafeAgentPlugin\Tests\Unit\Administration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * File-based checks of the "Systemsicherung" admin tab (no JS runtime in the unit suite).
 */
final class SystemBackupAdministrationTest extends TestCase
{
    private const MODULE = __DIR__ . '/../../../src/Resources/app/administration/src/module/muwa-agent/';
    private const PAGE = 'page/muwa-agent-system-backup/';
    private const SET = 'component/muwa-agent-system-backup-set/';

    private const ERROR_KEYS = [
        'MUWA_AGENT_SYSTEM_BACKUP_INVALID_INPUT',
        'MUWA_AGENT_SYSTEM_BACKUP_DUPLICATE_HOST_PATH',
        'MUWA_AGENT_SYSTEM_BACKUP_REPOSITORY_UNDER_HOST',
        'MUWA_AGENT_SYSTEM_BACKUP_PASSWORD_MISMATCH',
        'MUWA_AGENT_SYSTEM_BACKUP_LINK_NOT_FOUND',
        'MUWA_AGENT_SYSTEM_BACKUP_LINK_REMOTE_REPOSITORY',
        'MUWA_AGENT_SYSTEM_BACKUP_HOST_NOT_MOUNTED',
        'MUWA_AGENT_SYSTEM_BACKUP_REPOSITORY_CREATE_FAILED',
        'MUWA_AGENT_SYSTEM_BACKUP_INCOMPLETE',
        'MUWA_AGENT_SYSTEM_BACKUP_NOT_FOUND',
        'MUWA_AGENT_SYSTEM_BACKUP_NOT_PROVISIONED',
        'MUWA_AGENT_SYSTEM_BACKUP_REPOSITORY_MISSING',
        'MUWA_AGENT_SYSTEM_BACKUP_OPERATION_FAILED',
        'facility_unavailable',
        'MUWA_MISSING_PRIVILEGE',
        'takeover',
        'generic',
    ];

    private function read(string $path): string
    {
        $content = file_get_contents($path);
        self::assertIsString($content, $path);

        return $content;
    }

    public function testRouteAndComponentsAreRegistered(): void
    {
        $index = $this->read(self::MODULE . 'index.js');

        self::assertStringContainsString("path: 'system-backup'", $index);
        self::assertMatchesRegularExpression('/systemBackup:\s*\{\s*component: \'muwa-agent-system-backup\'/', $index);
        self::assertStringContainsString("Component.register('muwa-agent-system-backup'", $index);
        self::assertStringContainsString("Component.register('muwa-agent-system-backup-set'", $index);
        self::assertStringContainsString('muwaAgentSystemBackupApiService', $index);
        self::assertStringContainsString("'systemBackup'", $this->read(self::MODULE . 'helper/main-menu.js'));
        self::assertStringContainsString('muwa.agent.index.systemBackup', $this->read(self::MODULE . self::PAGE . '../muwa-agent-index/muwa-agent-index.html.twig'));
    }

    public function testAclRoleBundlesFacilityWritePrivileges(): void
    {
        $acl = $this->read(self::MODULE . 'acl/index.js');

        self::assertStringContainsString("'muwa_agent.system_backup'", $acl);
        self::assertStringContainsString("'muwa_backup_repository:create'", $acl);
        self::assertStringContainsString("'muwa_backup_repository:update'", $acl);
        self::assertMatchesRegularExpression("/system_backup:\s*\{.*?dependencies:\s*\[\s*'muwa_agent\.viewer'/s", $acl);
    }

    public function testPageHasSwitchAndProbe(): void
    {
        $template = $this->read(self::MODULE . self::PAGE . 'muwa-agent-system-backup.html.twig');
        $script = $this->read(self::MODULE . self::PAGE . 'index.js');

        self::assertStringContainsString('<sw-switch-field', $template);
        self::assertStringContainsString('onProbe', $template);
        self::assertStringContainsString("\$t('muwa-agent.systemBackup.probeButton')", $template);
        self::assertStringContainsString('repositoryMount', $template);
        self::assertStringContainsString('lastBackupLabel', $this->read(self::MODULE . self::SET . 'muwa-agent-system-backup-set.html.twig'));
        self::assertStringContainsString('probe()', $script);
        self::assertStringContainsString('toggle(', $script);
        self::assertStringContainsString('docs/host-system-backup/README.md', $template);
    }

    public function testDocsHintLinksTheMuckiSafeGuide(): void
    {
        $template = $this->read(self::MODULE . self::PAGE . 'muwa-agent-system-backup.html.twig');

        self::assertMatchesRegularExpression(
            '#<a\s+href="https://github\.com/muckiware/MuckiSafe/blob/main/docs/host-system-backup/README\.md"\s+target="_blank"\s+rel="noopener"#',
            $template
        );
        self::assertStringNotContainsString('<code>docs/host-system-backup/README.md</code>', $template);
    }

    public function testErrorHelperUsesVariantWithoutDetailWhenDetailIsEmpty(): void
    {
        $helper = $this->read(self::MODULE . 'helper/system-backup-error.js');

        self::assertStringContainsString('_NO_DETAIL', $helper);
        self::assertMatchesRegularExpression('/\$t\(key, \{ detail \}\)/', $helper);
    }

    public function testSetHasThreeModesAndRepeatOnlyForNew(): void
    {
        $template = $this->read(self::MODULE . self::SET . 'muwa-agent-system-backup-set.html.twig');
        $script = $this->read(self::MODULE . self::SET . 'index.js');

        self::assertStringContainsString('<sw-radio-field', $template);
        foreach (['new', 'takeover', 'link'] as $mode) {
            self::assertStringContainsString("'" . $mode . "'", $script);
        }
        foreach (['modeNew', 'modeTakeover', 'modeLink'] as $key) {
            self::assertStringContainsString($key, $script);
        }
        self::assertMatchesRegularExpression('/<sw-password-field\s+v-if="isNewMode"\s+v-model:value="form\.passwordRepeat"/', $template);
        self::assertStringContainsString("this.form.mode === 'new'", $script);
        self::assertStringContainsString('reapply(', $script);
        self::assertStringContainsString('release(', $script);
        self::assertStringContainsString('muwa.backup.repository.detail', $script);
        self::assertStringContainsString('v-if="set?.incomplete"', $template);
    }

    public function testNoHelpTextInsideModalAndNoDirectEmptyBindings(): void
    {
        $template = $this->read(self::MODULE . self::SET . 'muwa-agent-system-backup-set.html.twig');

        self::assertStringContainsString('<sw-modal', $template);
        self::assertStringContainsString('v-if="showReleaseModal"', $template);
        preg_match('#<sw-modal.*?</sw-modal>#s', $template, $modal);
        self::assertNotEmpty($modal);
        self::assertStringNotContainsString('help-text', $modal[0]);
        self::assertStringNotContainsString('help-text', $template);
        self::assertStringNotContainsString('help-text', $this->read(self::MODULE . self::PAGE . 'muwa-agent-system-backup.html.twig'));
    }

    public function testCustomPathSlug(): void
    {
        $script = $this->read(self::MODULE . self::SET . 'index.js');

        self::assertStringContainsString('{name}', $script);
        self::assertStringContainsString('slugify', $script);
    }

    public function testApiServiceRoutes(): void
    {
        $service = $this->read(self::MODULE . 'service/muwa-agent-system-backup.api.service.js');

        self::assertStringContainsString("'_action/muwa/agent/system-backup'", $service);
        foreach (['/setup', '/toggle', '/probe', '/reapply'] as $route) {
            self::assertStringContainsString($route, $service);
        }
    }

    public function testPathFieldsOfferTheFolderBrowser(): void
    {
        $index = $this->read(self::MODULE . 'index.js');
        $template = $this->read(self::MODULE . self::SET . 'muwa-agent-system-backup-set.html.twig');

        self::assertStringContainsString("Component.extend('muwa-agent-path-field', 'muwa-backup-repository-path-field'", $index);
        self::assertStringContainsString("Component.extend('muwa-agent-host-path-field', 'muwa-backup-repository-path-field'", $index);
        self::assertMatchesRegularExpression('/<muwa-agent-host-path-field\s+v-if="isCustom"\s+v-model:value="form\.hostPath"/', $template);
        self::assertMatchesRegularExpression('/<muwa-agent-path-field\s+:value="form\.repositoryPath"/', $template);
        self::assertMatchesRegularExpression('/<muwa-agent-path-field\s+:value="form\.restorePath"/', $template);
        self::assertStringNotContainsString('<sw-text-field', $template);
        self::assertStringContainsString(
            "'/_action/muwa/agent/system-backup/host-directories'",
            $this->read(self::MODULE . 'component/muwa-agent-host-path-field/index.js')
        );
        self::assertStringContainsString("acl.can('muwa_agent.system_backup')", $this->read(self::MODULE . 'component/muwa-agent-path-field/index.js'));
    }

    public function testPathFieldsBlockPathsTheServerRejects(): void
    {
        $helper = $this->read(self::MODULE . 'helper/system-backup-path.js');
        $hostField = $this->read(self::MODULE . 'component/muwa-agent-host-path-field/index.js');
        $pathField = $this->read(self::MODULE . 'component/muwa-agent-path-field/index.js');
        $set = $this->read(self::MODULE . self::SET . 'index.js');

        self::assertStringContainsString('export function isHostRoot', $helper);
        self::assertStringContainsString('export function isRootOrUnderHost', $helper);
        foreach ([[$hostField, 'isHostRoot'], [$pathField, 'isRootOrUnderHost']] as [$script, $rule]) {
            self::assertStringContainsString('dumpPathWarning()', $script);
            self::assertStringContainsString('chooseFolder()', $script);
            self::assertStringContainsString($rule . '(this.listing.path)', $script);
            self::assertStringContainsString("this.\$super('chooseFolder')", $script);
        }
        self::assertStringContainsString('isHostRoot(this.form.hostPath)', $set);
        self::assertStringContainsString('!isRootOrUnderHost(this.form.repositoryPath)', $set);
        self::assertStringContainsString('!isRootOrUnderHost(this.form.restorePath)', $set);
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
        $block = $data['muwa-agent']['systemBackup'] ?? null;
        self::assertIsArray($block);

        foreach (['title', 'toggleLabel', 'modeNew', 'modeTakeover', 'modeLink', 'restoreHint', 'lastBackupLabel', 'switchHint', 'probeButton'] as $key) {
            self::assertNotEmpty($block[$key] ?? null, $locale . ' ' . $key);
        }
        foreach (['hostRoot', 'rootOrUnderHost'] as $key) {
            self::assertNotEmpty($block['pathField'][$key] ?? null, $locale . ' pathField.' . $key);
        }
        foreach (self::ERROR_KEYS as $key) {
            self::assertNotEmpty($block['errors'][$key] ?? null, $locale . ' errors.' . $key);
        }
        self::assertStringContainsString('{detail}', $block['errors']['takeover']);
        foreach (['MUWA_AGENT_SYSTEM_BACKUP_REPOSITORY_CREATE_FAILED', 'MUWA_AGENT_SYSTEM_BACKUP_INVALID_INPUT'] as $code) {
            self::assertStringContainsString('{detail}', $block['errors'][$code], $locale . ' ' . $code);
            $plain = $block['errors'][$code . '_NO_DETAIL'] ?? '';
            self::assertNotSame('', $plain, $locale . ' ' . $code . '_NO_DETAIL');
            self::assertStringNotContainsString('{detail}', $plain);
            self::assertStringEndsNotWith(':', rtrim($plain));
        }
        self::assertNotEmpty($data['muwa-agent']['tabs']['systemBackup'] ?? null);
        self::assertNotEmpty($data['sw-privileges']['additional_permissions']['muwa_agent']['system_backup'] ?? null);
    }
}
