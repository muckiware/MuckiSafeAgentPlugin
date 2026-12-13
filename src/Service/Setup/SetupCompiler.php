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
namespace MuckiSafeAgentPlugin\Service\Setup;

use MuckiSafeAgentPlugin\Service\Setup\Blueprint\Blueprint;

/**
 * Validates a setup draft (blueprint copy against its reference, then
 * values/options) and generates
 * its preview. `pathsChanged` (install.sh vs. reload) is true for a new setup
 * and otherwise compares the policy paths/destinations with the stored state.
 */
final class SetupCompiler
{
    private const PATH_SECTIONS = ['paths' => true, 'destinations' => true];

    public function __construct(
        private readonly BlueprintValidator $blueprintValidator,
        private readonly SetupValuesValidator $valuesValidator,
        private readonly PolicyBuilder $policyBuilder,
        private readonly SetupPreview $preview
    ) {
    }

    /**
     * @param array<mixed> $reference template blueprint (new setup) or stored copy (update)
     * @param array<mixed>|null $template current template blueprint of an update (health check may be restored from it)
     * @param array{blueprint: array<mixed>, values: array<mixed>, options: array<mixed>}|null $stored previous state of an update
     * @param ReadMode $readMode decided by SetupConfigurator (ReadModeResolver plus the stored mode)
     * @return array{input: SetupInput, preview: array{policy: array<string, mixed>, yaml: string, actions: array<string, PhaseAction>, instructions: list<array{title: string, commands: list<string>}>, policyHash: string}, pathsChanged: bool}
     */
    public function compile(SetupDraft $draft, array $reference, ?array $template, ?array $stored, ReadMode $readMode): array
    {
        $blueprint = $this->blueprintValidator->validate($draft->blueprint);
        $this->assertMatchesReference($blueprint, $reference, $template);
        $input = $this->valuesValidator->validate($blueprint, $draft->values, $draft->options, $readMode);
        $pathsChanged = $this->pathsChanged($draft->shortName, $input, $stored);

        return [
            'input' => $input,
            'preview' => $this->preview->generate($draft->shortName, $draft->name, $input, new \DateTimeImmutable(), $pathsChanged),
            'pathsChanged' => $pathsChanged,
        ];
    }

    /**
     * Spec 5.4/5.8 (R12, R14): a setup may only change its folders (when the
     * reference marks them extendable) and drop its health check or restore
     * the template's one. Compared in normalized form (Blueprint::toArray()).
     *
     * @param array<mixed> $reference
     * @param array<mixed>|null $template current template blueprint, if the template still exists
     */
    private function assertMatchesReference(Blueprint $blueprint, array $reference, ?array $template): void
    {
        try {
            $expected = $this->blueprintValidator->validate($reference)->toArray();
        } catch (SetupException $exception) {
            throw new SetupException(SetupException::INVALID_BLUEPRINT, 'The reference blueprint is invalid.', ['blueprint'], $exception);
        }
        $actual = $blueprint->toArray();
        $allowedHealthChecks = [null, $expected['healthCheck'] ?? null, $this->templateHealthCheck($template)];
        $healthCheckAllowed = in_array($actual['healthCheck'] ?? null, $allowedHealthChecks, true);
        unset($expected['healthCheck'], $actual['healthCheck']);
        if ($expected['foldersExtendable'] === true) {
            unset($expected['folders'], $actual['folders']);
        }
        if (!$healthCheckAllowed || $expected !== $actual) {
            throw new SetupException(
                SetupException::INVALID_BLUEPRINT,
                'The blueprint differs from its template; only extendable folders and removing/restoring the health check may change.',
                ['blueprint']
            );
        }
    }

    /**
     * @param array<mixed>|null $template
     * @return array<string, mixed>|null
     */
    private function templateHealthCheck(?array $template): ?array
    {
        if ($template === null) {
            return null;
        }
        try {
            return $this->blueprintValidator->validate($template)->toArray()['healthCheck'] ?? null;
        } catch (SetupException) {
            return null; // an invalid template offers nothing to restore
        }
    }

    /**
     * Input of a stored setup (blueprint/values/options/read mode as persisted).
     *
     * @param array<mixed> $blueprint
     * @param array<mixed> $values
     * @param array<mixed> $options
     */
    public function storedInput(array $blueprint, array $values, array $options, ReadMode $readMode): SetupInput
    {
        return $this->valuesValidator->validate($this->blueprintValidator->validate($blueprint), $values, $options, $readMode);
    }

    /**
     * @param array<mixed> $blueprint
     * @param array<mixed> $values
     * @param array<mixed> $options
     */
    private function input(array $blueprint, array $values, array $options): SetupInput
    {
        return $this->valuesValidator->validate($this->blueprintValidator->validate($blueprint), $values, $options);
    }

    /**
     * The read mode changes only checks, never paths/destinations, so the
     * previous input is rebuilt in the default mode.
     *
     * @param array{blueprint: array<mixed>, values: array<mixed>, options: array<mixed>}|null $stored
     */
    private function pathsChanged(string $shortName, SetupInput $input, ?array $stored): bool
    {
        if ($stored === null) {
            return true;
        }
        try {
            $previous = $this->input($stored['blueprint'], $stored['values'], $stored['options']);
        } catch (SetupException) {
            return true; // stored state no longer valid: recommend the full install
        }

        return array_intersect_key($this->policyBuilder->build($shortName, $previous), self::PATH_SECTIONS)
            !== array_intersect_key($this->policyBuilder->build($shortName, $input), self::PATH_SECTIONS);
    }
}
