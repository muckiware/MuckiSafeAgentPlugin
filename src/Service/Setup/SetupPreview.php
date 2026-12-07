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

/**
 * Ties the generators together: policy, YAML (with header), phase actions and
 * host instructions for one validated SetupInput.
 */
final class SetupPreview
{
    public function __construct(
        private readonly PolicyBuilder $policyBuilder,
        private readonly PolicyYamlRenderer $renderer,
        private readonly ActionBuilder $actionBuilder,
        private readonly HostInstructionsBuilder $hostInstructions
    ) {
    }

    /**
     * policyHash is the SHA-256 of the YAML body without header comment, so the
     * generation date and host commands never change the comparison.
     *
     * @return array{policy: array<string, mixed>, yaml: string, actions: array<string, PhaseAction>, instructions: list<array{title: string, commands: list<string>}>, policyHash: string}
     */
    public function generate(
        string $shortName,
        string $name,
        SetupInput $input,
        \DateTimeImmutable $at,
        bool $pathsChanged
    ): array {
        $policy = $this->policyBuilder->build($shortName, $input);
        $instructions = $this->hostInstructions->build($shortName, $input, $pathsChanged);
        $commands = [];
        foreach ($instructions as $step) {
            if ($step['title'] === HostInstructionsBuilder::TITLE_PREFIX . 'sources') {
                continue; // shown separately in the administration, not a command
            }
            array_push($commands, ...$step['commands']);
        }

        return [
            'policy' => $policy,
            'yaml' => $this->renderer->render($policy, $name, $at, $commands),
            'actions' => $this->actionBuilder->build($shortName, $input),
            'instructions' => $instructions,
            'policyHash' => hash('sha256', $this->renderer->renderBody($policy)),
        ];
    }
}
