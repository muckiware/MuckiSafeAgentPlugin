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
namespace MuckiSafeAgentPlugin\tests\Unit\Service\Plugin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use MuckiSafeAgentPlugin\Service\Plugin\FacilityVersionRequirement;

/**
 * The Facility version requirement is read from the plugin's composer.json,
 * so raising the minimum Facility version never needs a code change.
 */
final class FacilityVersionRequirementTest extends TestCase
{
    private ?string $tempFile = null;

    protected function tearDown(): void
    {
        if ($this->tempFile !== null && is_file($this->tempFile)) {
            unlink($this->tempFile);
        }
    }

    public function testDefaultReadsConstraintFromPluginComposerJson(): void
    {
        $composer = json_decode(
            (string) file_get_contents(dirname(__DIR__, 4) . '/composer.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        self::assertSame(
            $composer['require'][FacilityVersionRequirement::FACILITY_COMPOSER_NAME],
            (new FacilityVersionRequirement())->constraint()
        );
        self::assertSame('>=0.12.0 <1.0', (new FacilityVersionRequirement())->constraint());
    }

    public function testReadsConstraintFromGivenComposerJson(): void
    {
        $requirement = new FacilityVersionRequirement($this->composerJson([
            'require' => [FacilityVersionRequirement::FACILITY_COMPOSER_NAME => ' ^0.12 '],
        ]));

        self::assertSame('^0.12', $requirement->constraint());
        self::assertTrue($requirement->isSatisfiedBy('v0.12.4'));
        self::assertFalse($requirement->isSatisfiedBy('v0.11.9'));
    }

    public function testThrowsWhenComposerJsonLacksFacilityRequirement(): void
    {
        $requirement = new FacilityVersionRequirement($this->composerJson(['require' => ['php' => '^8.3']]));

        $this->expectException(\RuntimeException::class);
        $requirement->constraint();
    }

    public function testThrowsWhenComposerJsonIsMissing(): void
    {
        $requirement = new FacilityVersionRequirement(sys_get_temp_dir() . '/does-not-exist-' . uniqid() . '.json');

        $this->expectException(\RuntimeException::class);
        $requirement->constraint();
    }

    #[DataProvider('provideIsSatisfiedByCases')]
    public function testIsSatisfiedBy(string $installedVersion, bool $expected): void
    {
        $requirement = FacilityVersionRequirement::fromConstraint('>=0.12.0 <1.0');

        self::assertSame($expected, $requirement->isSatisfiedBy($installedVersion));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideIsSatisfiedByCases(): iterable
    {
        yield 'minimum version with v prefix' => ['v0.12.0', true];
        yield 'minimum version plain' => ['0.12.0', true];
        yield 'patch above minimum' => ['v0.12.5', true];
        yield 'minor above minimum' => ['0.13.0', true];
        yield 'patch below minimum' => ['v0.11.9', false];
        yield 'previous minimum' => ['0.11.3', false];
        yield 'minor below minimum' => ['0.10.99', false];
        yield 'legacy version' => ['v0.7.0', false];
        yield 'upper bound excluded' => ['v1.0.0', false];
        yield 'unparsable version' => ['not-a-version', false];
        yield 'empty version' => ['', false];
    }

    /**
     * @param array<string, mixed> $content
     */
    private function composerJson(array $content): string
    {
        $this->tempFile = (string) tempnam(sys_get_temp_dir(), 'facility-req-');
        file_put_contents($this->tempFile, json_encode($content, JSON_THROW_ON_ERROR));

        return $this->tempFile;
    }
}
