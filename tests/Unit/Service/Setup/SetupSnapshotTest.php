<?php declare(strict_types=1);
/**
 * MuckiSafeAgentPlugin
 * @category SW6 Plugin
 * @package MuckiSafeAgent
 * @copyright Copyright (c) 2026 by Muckiware
 * @license MIT
 * @author Muckiware
 */

namespace MuckiSafeAgentPlugin\tests\Unit\Service\Setup;

use MuckiSafeAgentPlugin\Service\Setup\ActionBuilder;
use MuckiSafeAgentPlugin\Service\Setup\BlueprintValidator;
use MuckiSafeAgentPlugin\Service\Setup\HostInstructionsBuilder;
use MuckiSafeAgentPlugin\Service\Setup\PolicyBuilder;
use MuckiSafeAgentPlugin\Service\Setup\PolicyYamlRenderer;
use MuckiSafeAgentPlugin\Service\Setup\ReadMode;
use MuckiSafeAgentPlugin\Service\Setup\SetupPreview;
use MuckiSafeAgentPlugin\Service\Setup\SetupValuesValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Freezes the generator output byte for byte. The copies below
 * agent/internal/primitives/testdata/setup/ feed the Go cross test, so they
 * must stay identical to the fixtures. MUWA_UPDATE_SNAPSHOTS=1 rewrites both
 * places; it is the only way to change a snapshot.
 *
 * Besides one fixture per template there are variants: their input.json names
 * the "template" and "blueprintOverrides" merged into its blueprint, so a
 * wizard choice no built-in template makes (e.g. stopping a Docker app) is
 * frozen and cross-checked by the agent as well. An optional "readMode"
 * (default acl) freezes the capability read mode, so the Go cross test proves
 * the agent accepts `readCapability` in generated checks.
 */
final class SetupSnapshotTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../../..';
    private const FIXTURES = self::ROOT . '/tests/Fixtures/setup';
    private const GO_TESTDATA = self::ROOT . '/agent/internal/primitives/testdata/setup';
    private const TEMPLATES = self::ROOT . '/src/Resources/setup-templates';
    private const PHASES = ['pre', 'post', 'finally'];

    /** @return array<string, array{string}> */
    public static function templates(): array
    {
        $names = [];
        foreach (glob(self::TEMPLATES . '/*.json') ?: [] as $file) {
            $names[basename($file, '.json')] = [basename($file, '.json')];
        }
        ksort($names);

        return $names;
    }

    /** @return array<string, array{string}> */
    public static function snapshots(): array
    {
        $names = self::templates();
        foreach (self::variants() as $variant) {
            $names[$variant] = [$variant];
        }
        ksort($names);

        return $names;
    }

    /** @return list<string> fixture directories whose input.json names a template */
    private static function variants(): array
    {
        $variants = [];
        foreach (glob(self::FIXTURES . '/*/input.json') ?: [] as $file) {
            $input = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            if (isset($input['template'])) {
                $variants[] = basename(dirname($file));
            }
        }

        return $variants;
    }

    public function testEveryTemplateHasAFixture(): void
    {
        $fixtures = array_map('basename', glob(self::FIXTURES . '/*', GLOB_ONLYDIR) ?: []);
        sort($fixtures);

        self::assertSame(array_keys(self::snapshots()), $fixtures);
        self::assertCount(6, self::templates());
        self::assertSame(['nextcloud-capability', 'nextcloud-docker-stop', 'nextcloud-widen-mode'], self::variants());
    }

    #[DataProvider('snapshots')]
    public function testGeneratedOutputMatchesSnapshot(string $template): void
    {
        $expected = $this->generate($template);
        $update = getenv('MUWA_UPDATE_SNAPSHOTS') === '1';

        if ($update) {
            $this->writeSnapshots($template, $expected);
        }
        $directory = self::FIXTURES . '/' . $template;
        foreach ($expected as $file => $content) {
            self::assertFileExists($directory . '/' . $file);
            self::assertSame($content, file_get_contents($directory . '/' . $file), $template . '/' . $file);
            $copy = self::GO_TESTDATA . '/' . $this->goName($template, $file);
            self::assertFileExists($copy);
            self::assertSame($content, file_get_contents($copy), 'Go testdata ' . $this->goName($template, $file));
        }
        $this->assertNoStrayFiles($template, array_keys($expected));
    }

    public function testHashIgnoresHeader(): void
    {
        $first = $this->preview('nextcloud', new \DateTimeImmutable('2026-12-06 12:00:00 UTC'), true);
        $second = $this->preview('nextcloud', new \DateTimeImmutable('2027-01-01 08:30:00 UTC'), false);

        self::assertNotSame($first['yaml'], $second['yaml']);
        self::assertSame($first['policyHash'], $second['policyHash']);
        self::assertSame(hash('sha256', (new PolicyYamlRenderer())->renderBody($first['policy'])), $first['policyHash']);
        self::assertSame(1, preg_match('/^[0-9a-f]{64}$/', $first['policyHash']));
    }

    /**
     * @return array{policy: array<string, mixed>, yaml: string, actions: array<string, mixed>, instructions: list<array<string, mixed>>, policyHash: string}
     */
    private function preview(string $template, \DateTimeImmutable $at, bool $pathsChanged): array
    {
        $fixture = $this->fixture($template);
        $source = $fixture['template'] ?? $template;
        $data = json_decode((string) file_get_contents(self::TEMPLATES . '/' . $source . '.json'), true, 512, JSON_THROW_ON_ERROR);
        $blueprint = (new BlueprintValidator())->validate(array_replace_recursive($data['blueprint'], $fixture['blueprintOverrides'] ?? []));
        $readMode = ReadMode::from($fixture['readMode'] ?? ReadMode::Acl->value);
        $input = (new SetupValuesValidator())->validate($blueprint, $fixture['values'], $fixture['options'], $readMode);
        $preview = new SetupPreview(new PolicyBuilder(), new PolicyYamlRenderer(), new ActionBuilder(), new HostInstructionsBuilder());

        return $preview->generate($fixture['shortName'], $fixture['name'], $input, $at, $pathsChanged);
    }

    /** @return array<string, string> file name => content */
    private function generate(string $template): array
    {
        $result = $this->preview($template, new \DateTimeImmutable('2026-12-06 12:00:00 UTC'), true);
        $files = ['policy.yaml' => $result['yaml']];
        foreach ($result['actions'] as $phase => $action) {
            $files[$phase . '.json'] = $action->definition;
        }

        return $files;
    }

    /** @param array<string, string> $files */
    private function writeSnapshots(string $template, array $files): void
    {
        foreach ([self::FIXTURES . '/' . $template, self::GO_TESTDATA] as $directory) {
            if (!is_dir($directory)) {
                mkdir($directory, 0o755, true);
            }
        }
        foreach (['policy.yaml', ...array_map(static fn (string $p): string => $p . '.json', self::PHASES)] as $file) {
            foreach ([self::FIXTURES . '/' . $template . '/' . $file, self::GO_TESTDATA . '/' . $this->goName($template, $file)] as $stale) {
                if (is_file($stale)) {
                    unlink($stale);
                }
            }
        }
        foreach ($files as $file => $content) {
            file_put_contents(self::FIXTURES . '/' . $template . '/' . $file, $content);
            file_put_contents(self::GO_TESTDATA . '/' . $this->goName($template, $file), $content);
        }
    }

    /** @param list<string> $expected */
    private function assertNoStrayFiles(string $template, array $expected): void
    {
        $present = [];
        foreach (['policy.yaml', ...array_map(static fn (string $p): string => $p . '.json', self::PHASES)] as $file) {
            if (is_file(self::FIXTURES . '/' . $template . '/' . $file)) {
                $present[] = $file;
            }
            if (is_file(self::GO_TESTDATA . '/' . $this->goName($template, $file))) {
                $present[] = 'go:' . $file;
            }
        }
        $wanted = [];
        foreach ($expected as $file) {
            $wanted[] = $file;
            $wanted[] = 'go:' . $file;
        }
        sort($present);
        sort($wanted);
        self::assertSame($wanted, $present, 'Snapshot files without a generated counterpart for ' . $template);
    }

    private function goName(string $template, string $file): string
    {
        return $file === 'policy.yaml' ? $template . '.yaml' : $template . '-' . $file;
    }

    /** @return array{shortName: string, name: string, values: array<string, mixed>, options: array<string, mixed>, template?: string, blueprintOverrides?: array<string, mixed>, readMode?: string} */
    private function fixture(string $template): array
    {
        $raw = (string) file_get_contents(self::FIXTURES . '/' . $template . '/input.json');

        return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }
}
