<?php declare(strict_types=1);

namespace MuckiSafeAgentPlugin\Tests\Unit\Administration;

use PHPUnit\Framework\TestCase;

/**
 * File-based checks of deleting actions from the action list (no JS runtime in the unit suite).
 * The generic DAL API stays read-only for actions, so the list must delete through the action route.
 */
final class ActionListAdministrationTest extends TestCase
{
    private const MODULE = __DIR__ . '/../../../src/Resources/app/administration/src/module/muwa-agent/';
    private const PAGE = self::MODULE . 'page/muwa-agent-action-list/';

    private const SNIPPET_KEYS = [
        'deleteConfirmTitle', 'deleteConfirmText', 'deleteHint', 'deleteSuccess',
        'deleteInUse', 'deleteNotFound', 'deleteFailed',
    ];

    private function read(string $path): string
    {
        $content = file_get_contents($path);
        self::assertIsString($content, $path);

        return $content;
    }

    public function testListDeletesThroughTheActionRouteForEditorsOnly(): void
    {
        $template = $this->read(self::PAGE . 'muwa-agent-action-list.html.twig');
        $script = $this->read(self::PAGE . 'index.js');

        self::assertStringContainsString(':allow-delete="canEdit"', $template);
        self::assertStringContainsString('#delete-action="{ item }"', $template);
        self::assertStringContainsString('@click="onConfirmDelete"', $template);
        self::assertStringContainsString('muwaAgentApiService.deleteAction(action.id)', $script);
        self::assertStringNotContainsString('repository.delete(', $script);
        self::assertStringContainsString("'action_in_use'", $script);
    }

    /** The empty state is the alternative to the list card, not to the delete dialog. */
    public function testEmptyStateIsTheAlternativeToTheList(): void
    {
        $template = $this->read(self::PAGE . 'muwa-agent-action-list.html.twig');

        self::assertMatchesRegularExpression('/<\/sw-card>\s*<sw-empty-state\s+v-else-if="actions && !isLoading"/', $template);
    }

    public function testApiServiceCallsTheDeleteRoute(): void
    {
        $service = $this->read(self::MODULE . 'service/muwa-agent-api.service.js');

        self::assertMatchesRegularExpression('/deleteAction\(actionId\)\s*\{\s*return this\.httpClient\s*\.delete\(`\$\{this\.getApiBasePath\(\)\}\/action\/\$\{actionId\}`/', $service);
    }

    public function testSnippetsExistInBothLocales(): void
    {
        foreach (['de-DE', 'en-GB'] as $locale) {
            $snippets = json_decode($this->read(self::MODULE . 'snippet/' . $locale . '.json'), true, 64, JSON_THROW_ON_ERROR);
            $action = $snippets['muwa-agent']['action'];
            foreach (self::SNIPPET_KEYS as $key) {
                self::assertIsString($action[$key] ?? null, $locale . ': ' . $key);
                self::assertStringNotContainsString('|', $action[$key], $locale . ': ' . $key);
                self::assertStringNotContainsString('@', $action[$key], $locale . ': ' . $key);
            }
            self::assertSame(['repositoryHooks', 'jobs', 'setups'], array_keys($action['usages']), $locale);
        }
    }
}
