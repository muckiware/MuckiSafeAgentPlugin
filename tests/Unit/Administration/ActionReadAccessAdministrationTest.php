<?php declare(strict_types=1);

namespace MuckiSafeAgentPlugin\Tests\Unit\Administration;

use MuckiSafeAgentPlugin\Service\Action\ActionReadAccessExecutor;
use PHPUnit\Framework\TestCase;

/**
 * File-based checks of "Leserechte jetzt setzen" in the action list (no JS runtime in the unit suite).
 */
final class ActionReadAccessAdministrationTest extends TestCase
{
    private const MODULE = __DIR__ . '/../../../src/Resources/app/administration/src/module/muwa-agent/';
    private const LIST = self::MODULE . 'page/muwa-agent-action-list/';
    private const MODAL = self::MODULE . 'component/muwa-agent-action-read-access-modal/';

    private const SNIPPET_KEYS = [
        'menu', 'title', 'intro', 'noStepsHint', 'grantsTitle', 'pathAliasLabel', 'principalAliasLabel',
        'relativePathLabel', 'relativePathPlaceholder', 'widenModeLabel', 'addGrant', 'removeGrant',
        'policyHint', 'success', 'again',
    ];

    private function read(string $path): string
    {
        $content = file_get_contents($path);
        self::assertIsString($content, $path);

        return $content;
    }

    public function testListOffersReadAccessInTheContextMenuForExecutors(): void
    {
        $template = $this->read(self::LIST . 'muwa-agent-action-list.html.twig');
        $script = $this->read(self::LIST . 'index.js');

        self::assertStringContainsString('#more-actions="{ item }"', $template);
        self::assertStringContainsString(':disabled="!canExecute"', $template);
        self::assertStringContainsString('v-if="canOfferReadAccess(item)"', $template);
        self::assertStringContainsString('<muwa-agent-action-read-access-modal', $template);
        self::assertStringContainsString("this.acl.can('muwa_agent.executor')", $script);
    }

    /** Actions of a setup have their own maintenance jobs; in mode capability an ACL grant would even be wrong. */
    public function testListHidesReadAccessForDerivedAndSetupActions(): void
    {
        $script = $this->read(self::LIST . 'index.js');

        self::assertStringContainsString("import { managesAction } from '../../helper/managed-action';", $script);
        self::assertMatchesRegularExpression(
            '/canOfferReadAccess\(action\) \{\s*return !isReadAccessAction\(action\) && !this\.setups\.some\(\(setup\) => managesAction\(setup, action\.id\)\);/',
            $script
        );
        self::assertStringContainsString("create('muwa_agent_setup')", $script);
    }

    public function testListAndDetailShareTheRuleForSetupActions(): void
    {
        $helper = $this->read(self::MODULE . 'helper/managed-action.js');
        $detail = $this->read(self::MODULE . 'page/muwa-agent-action-detail/index.js');

        foreach (['actionIds', 'prepareActionId', 'maintenanceActionIds'] as $field) {
            self::assertStringContainsString('setup?.' . $field, $helper, $field);
        }
        self::assertStringContainsString('managesAction(setup, this.actionId)', $detail);
    }

    public function testModalIsRegisteredAndPollsThePrepareJobRoute(): void
    {
        $index = $this->read(self::MODULE . 'index.js');
        $modal = $this->read(self::MODAL . 'index.js');

        self::assertStringContainsString("Shopware.Component.register('muwa-agent-action-read-access-modal'", $index);
        self::assertStringContainsString('grantsFromDefinition(this.action.definition)', $modal);
        self::assertStringContainsString('muwaAgentApiService.startActionReadAccess(', $modal);
        self::assertStringContainsString('muwaAgentSetupApiService.prepareStatus(this.jobId)', $modal);
        self::assertStringContainsString('clearTimeout(this.timer)', $modal);
    }

    public function testApiServiceCallsTheReadAccessRoute(): void
    {
        $service = $this->read(self::MODULE . 'service/muwa-agent-api.service.js');

        self::assertStringContainsString('`${this.getApiBasePath()}/action/${actionId}/read-access`', $service);
        self::assertStringContainsString('{ agentHostId, grants }', $service);
    }

    public function testHelperMatchesTheServerPrefix(): void
    {
        $helper = $this->read(self::MODULE . 'helper/action-read-access.js');

        self::assertStringContainsString("READ_ACCESS_PREFIX = '" . ActionReadAccessExecutor::TECHNICAL_NAME_PREFIX . "'", $helper);
        self::assertStringContainsString("READ_PRIMITIVE = 'filesystem.acl.read'", $helper);
    }

    public function testSnippetsExistInBothLocales(): void
    {
        foreach (['de-DE', 'en-GB'] as $locale) {
            $snippets = json_decode($this->read(self::MODULE . 'snippet/' . $locale . '.json'), true, 64, JSON_THROW_ON_ERROR);
            $readAccess = $snippets['muwa-agent']['action']['readAccess'] ?? [];
            foreach (self::SNIPPET_KEYS as $key) {
                self::assertIsString($readAccess[$key] ?? null, $locale . ': ' . $key);
                self::assertStringNotContainsString('|', $readAccess[$key], $locale . ': ' . $key);
                self::assertStringNotContainsString('@', $readAccess[$key], $locale . ': ' . $key);
            }
        }
    }
}
