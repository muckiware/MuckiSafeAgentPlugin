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
namespace MuckiSafeAgentPlugin\Controller\Admin;

use Psr\Log\LoggerInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use MuckiSafeAgentPlugin\Service\Setup\ActionBuilder;
use MuckiSafeAgentPlugin\Service\Setup\Blueprint\Blueprint;
use MuckiSafeAgentPlugin\Service\Setup\BlueprintValidator;
use MuckiSafeAgentPlugin\Service\Setup\PhaseAction;
use MuckiSafeAgentPlugin\Service\Setup\SetupConfigurator;
use MuckiSafeAgentPlugin\Service\Setup\SetupDraft;
use MuckiSafeAgentPlugin\Service\Setup\SetupException;
use MuckiSafeAgentPlugin\Service\Setup\SetupInput;
use MuckiSafeAgentPlugin\Service\Setup\SetupPolicyExporter;

/**
 * Thin admin API over the setup services: preview, save, delete, policy
 * download and the blueprint check behind the builder's live preview.
 * Reading setups stays on the generic DAL API; writes go exclusively through
 * these routes. Templates live in SetupTemplateController.
 */
#[Route(defaults: ['_routeScope' => ['administration']])]
final class SetupController
{
    use SetupApiResponses;

    private const BASE = '/api/_action/muwa/agent/setup';
    private const STEP_LABEL_PREFIX = 'muwa-agent.setup.step.';

    public function __construct(
        protected LoggerInterface $logger,
        private readonly SetupConfigurator $configurator,
        private readonly SetupPolicyExporter $policyExporter,
        private readonly BlueprintValidator $blueprintValidator,
        private readonly ActionBuilder $actionBuilder
    )
    {}

    #[Route(path: self::BASE . '/preview', name: 'api.action.muwa.agent.setup.preview', defaults: [PlatformRequest::ATTRIBUTE_ACL => ['muwa_agent.editor']], methods: ['POST'])]
    public function preview(Request $request): Response
    {
        return $this->handle(function () use ($request): array {
            $result = $this->configurator->preview(SetupDraft::fromPayload($this->payload($request)));

            return self::previewBody($result['preview']) + ['pathsChanged' => $result['pathsChanged']];
        });
    }

    #[Route(path: self::BASE, name: 'api.action.muwa.agent.setup.save', defaults: [PlatformRequest::ATTRIBUTE_ACL => ['muwa_agent.editor']], methods: ['POST'])]
    public function save(Request $request, Context $context): Response
    {
        return $this->handle(function () use ($request, $context): array {
            $result = $this->configurator->save(SetupDraft::fromPayload($this->payload($request)), $context);

            return [
                'id' => $result['id'],
                'actionIds' => (object) $result['actionIds'],
                'hookIds' => (object) $result['hookIds'],
                'preview' => self::previewBody($result['preview']),
                'pathsChanged' => $result['pathsChanged'],
            ];
        });
    }

    #[Route(path: self::BASE . '/{id}', name: 'api.action.muwa.agent.setup.delete', defaults: [PlatformRequest::ATTRIBUTE_ACL => ['muwa_agent.editor']], methods: ['DELETE'])]
    public function delete(string $id, Context $context): Response
    {
        return $this->handle(function () use ($id, $context): array {
            $this->configurator->delete($id, $context);

            return ['deleted' => true];
        });
    }

    #[Route(path: self::BASE . '/{id}/policy', name: 'api.action.muwa.agent.setup.policy', defaults: [PlatformRequest::ATTRIBUTE_ACL => ['muwa_agent.viewer']], methods: ['GET'])]
    public function policy(string $id): Response
    {
        return $this->handle(function () use ($id): Response {
            $policy = $this->policyExporter->export($id);

            return $this->download($policy['yaml'], 'text/yaml; charset=UTF-8', $policy['shortName'] . '.yaml');
        });
    }

    #[Route(path: self::BASE . '/blueprint/validate', name: 'api.action.muwa.agent.setup.blueprint_validate', defaults: [PlatformRequest::ATTRIBUTE_ACL => ['muwa_agent.editor']], methods: ['POST'])]
    public function validateBlueprint(Request $request): Response
    {
        return $this->handle(function () use ($request): array {
            $payload = $this->payload($request);
            if (array_keys($payload) !== ['blueprint'] || !is_array($payload['blueprint'])) {
                throw SetupException::invalidValues(['blueprint']);
            }

            return ['valid' => true, 'steps' => $this->steps($this->blueprintValidator->validate($payload['blueprint']))];
        });
    }

    /**
     * The step list only depends on the blueprint; ActionBuilder reads no host
     * values, so a synthetic input with a placeholder `keep` (never stored)
     * is enough to describe the steps.
     *
     * @return list<array{phase: string, primitive: string, label: string}>
     */
    private function steps(Blueprint $blueprint): array
    {
        $actions = $this->actionBuilder->build('preview', new SetupInput($blueprint, [], ['keep' => 1]));
        $steps = [];
        foreach ($actions as $phase => $action) {
            $definition = json_decode($action->definition, true, 512, JSON_THROW_ON_ERROR);
            foreach (is_array($definition) ? ($definition['steps'] ?? []) : [] as $step) {
                $primitive = (string) $step['primitive'];
                $steps[] = ['phase' => $phase, 'primitive' => $primitive, 'label' => self::STEP_LABEL_PREFIX . $primitive];
            }
        }

        return $steps;
    }

    /**
     * @param array{yaml: string, actions: array<string, PhaseAction>, instructions: list<array{title: string, commands: list<string>}>, policyHash: string} $preview
     * @return array<string, mixed>
     */
    private static function previewBody(array $preview): array
    {
        $actions = [];
        foreach ($preview['actions'] as $phase => $action) {
            $actions[$phase] = ['definition' => $action->definition, 'idempotencyClass' => $action->idempotencyClass->value];
        }

        return [
            'yaml' => $preview['yaml'],
            'actions' => (object) $actions,
            'instructions' => $preview['instructions'],
            'policyHash' => $preview['policyHash'],
        ];
    }
}
