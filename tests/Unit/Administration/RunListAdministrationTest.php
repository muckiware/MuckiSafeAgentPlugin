<?php declare(strict_types=1);

namespace MuckiSafeAgentPlugin\Tests\Unit\Administration;

use PHPUnit\Framework\TestCase;

/**
 * File-based checks of deleting runs from the "Runs & jobs" list (no JS runtime in the unit suite).
 * The generic DAL API stays read-only for runs, so the list must delete through the run route.
 */
final class RunListAdministrationTest extends TestCase
{
    private const MODULE = __DIR__ . '/../../../src/Resources/app/administration/src/module/muwa-agent/';
    private const PAGE = self::MODULE . 'page/muwa-agent-run-list/';

    private function read(string $path): string
    {
        $content = file_get_contents($path);
        self::assertIsString($content, $path);

        return $content;
    }

    public function testListDeletesThroughTheRunRouteForDeletersOnly(): void
    {
        $template = $this->read(self::PAGE . 'muwa-agent-run-list.html.twig');
        $script = $this->read(self::PAGE . 'index.js');

        self::assertStringContainsString('@click="onRequestDelete(item)"', $template);
        self::assertStringContainsString(':disabled="!isDeletable(item)"', $template);
        self::assertStringContainsString('@click="onConfirmDelete"', $template);
        self::assertStringContainsString("this.acl.can('muwa_agent.deleter')", $script);
        self::assertStringContainsString("run.status !== 'running'", $script);
        self::assertStringContainsString('muwaAgentApiService.deleteRun(run.id)', $script);
        self::assertStringNotContainsString('Repository.delete(', $script);
    }

    public function testDeleterRoleGrantsTheRunDeletePrivilege(): void
    {
        $acl = $this->read(self::MODULE . 'acl/index.js');

        self::assertMatchesRegularExpression("/deleter:\s*\{\s*privileges:\s*\[\s*'muwa_agent\.run_delete',\s*\]/", $acl);
    }

    public function testApiServiceCallsTheDeleteRoute(): void
    {
        $service = $this->read(self::MODULE . 'service/muwa-agent-api.service.js');

        self::assertMatchesRegularExpression('/deleteRun\(runId\)\s*\{\s*return this\.httpClient\s*\.delete\(`\$\{this\.getApiBasePath\(\)\}\/run\/\$\{runId\}`/', $service);
    }

    public function testSnippetsExistInBothLocales(): void
    {
        foreach (['de-DE', 'en-GB'] as $locale) {
            $snippets = json_decode($this->read(self::MODULE . 'snippet/' . $locale . '.json'), true, 64, JSON_THROW_ON_ERROR);
            $run = $snippets['muwa-agent']['run'];
            foreach (['deleteAction', 'deleteConfirmTitle', 'deleteConfirmText', 'deleteRunningHint', 'deleteSuccess'] as $key) {
                self::assertIsString($run[$key] ?? null, $locale . ': ' . $key);
                self::assertStringNotContainsString('|', $run[$key], $locale . ': ' . $key);
                self::assertStringNotContainsString('@', $run[$key], $locale . ': ' . $key);
            }
            foreach (['run_not_found', 'run_running', 'run_has_active_jobs'] as $code) {
                self::assertIsString($snippets['muwa-agent']['errors'][$code] ?? null, $locale . ': ' . $code);
            }
        }
    }
}
