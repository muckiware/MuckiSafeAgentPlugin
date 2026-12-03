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
namespace MuckiSafeAgentPlugin\Service\Plugin;

use Composer\Semver\Semver;

/**
 * Version requirement of this plugin on the MuckiFacilityPlugin.
 *
 * The plugin's own composer.json is the single source of truth: the
 * constraint is read from `require."muckiware/facility-plugin"`, so raising
 * the minimum Facility version only means editing composer.json — the
 * runtime guard follows automatically.
 */
final class FacilityVersionRequirement
{
    public const FACILITY_COMPOSER_NAME = 'muckiware/facility-plugin';

    private const DEFAULT_COMPOSER_JSON = __DIR__ . '/../../../composer.json';

    private ?string $constraint = null;

    public function __construct(
        private readonly string $composerJsonPath = self::DEFAULT_COMPOSER_JSON
    ) {
    }

    /**
     * Requirement with a fixed constraint, bypassing composer.json (tests).
     */
    public static function fromConstraint(string $constraint): self
    {
        $requirement = new self();
        $requirement->constraint = $constraint;

        return $requirement;
    }

    /**
     * The composer constraint, e.g. ">=0.12.0 <1.0".
     *
     * @throws \RuntimeException when composer.json is unreadable or lacks the requirement
     */
    public function constraint(): string
    {
        return $this->constraint ??= $this->readConstraint();
    }

    /**
     * Accepts the raw plugin version as stored by Shopware, with or without
     * a leading "v" (e.g. "v0.12.0"). Unparsable versions never satisfy.
     */
    public function isSatisfiedBy(string $installedVersion): bool
    {
        try {
            return Semver::satisfies(trim($installedVersion), $this->constraint());
        } catch (\UnexpectedValueException) {
            return false;
        }
    }

    private function readConstraint(): string
    {
        $content = is_file($this->composerJsonPath) ? file_get_contents($this->composerJsonPath) : false;
        if ($content === false) {
            throw new \RuntimeException(sprintf('Cannot read composer.json at "%s".', $this->composerJsonPath));
        }

        $composer = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        $constraint = $composer['require'][self::FACILITY_COMPOSER_NAME] ?? null;

        if (!is_string($constraint) || trim($constraint) === '') {
            throw new \RuntimeException(sprintf(
                'composer.json at "%s" does not require %s.',
                $this->composerJsonPath,
                self::FACILITY_COMPOSER_NAME
            ));
        }

        return trim($constraint);
    }
}
