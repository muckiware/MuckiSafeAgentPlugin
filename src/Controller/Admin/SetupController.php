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
use MuckiSafeAgentPlugin\Service\Setup\ReadMode;
use MuckiSafeAgentPlugin\Service\Setup\ReadModeConversion;
use MuckiSafeAgentPlugin\Service\Setup\SetupConfigurator;
use MuckiSafeAgentPlugin\Service\Setup\SetupDraft;
use MuckiSafeAgentPlugin\Service\Setup\SetupException;
use MuckiSafeAgentPlugin\Service\Setup\SetupInput;
use MuckiSafeAgentPlugin\Service\Setup\SetupPolicyExporter;
use MuckiSafeAgentPlugin\Service\Setup\SetupReadAccessOverview;

/**
 * Thin admin API over the setup services: preview, save, delete, policy
 * download, the read mode conversion (spec 5.9, needs the system backup
 * privilege because it writes /host sources) and the blueprint check behind
 * the builder's live preview.
 * Reading setups stays on the generic DAL API (plus the derived read state); writes go exclusively through
 * these routes. Templates live in SetupTemplateController.
 */
#[Route(defaults: ['_routeScope' => ['administration']])]
final class SetupController
{
    use SetupApiResponses;

    private const BASE = '/api/_action/muwa/agent/setup';
    private const STEP_LABEL_PREFIX = 'muwa-agent.setup.step.';
    private const CONVERSION_ACL = ['muwa_agent.editor', 'muwa_agent.system_backup'];

    public function __construct(
        protected LoggerInterface $logger,
        private readonly SetupConfigurator $configurator,
        private readonly SetupPolicyExporter $policyExporter,
        private readonly BlueprintValidator $blueprintValidator,
        private readonly ActionBuilder $actionBuilder,
        private readonly ReadModeConversion $conversion,
        private readonly SetupReadAccessOverview $readAccess
    )
    {}

    #[Route(path: self::BASE . '/preview', name: 'api.action.muwa.agent.setup.preview', defaults: [PlatformRequest::ATTRIBUTE_ACL => ['muwa_agent.editor']], methods: ['POST'])]
    public function preview(Request $request): Response
    {
        return $this->handle(function () use ($request): array {
            $result = $this->configurator->preview(SetupDraft::fromPayload($this->payload($request)));

            return self::previewBody($result['preview'])
                + ['pathsChanged' => $result['pathsChanged'], 'readMode' => $result['readMode'], 'readModeDowngraded' => $result['readModeDowngraded']];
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
                'readMode' => $result['readMode'],
                'readModeDowngraded' => $result['readModeDowngraded'],
            ];
        });
    }

    /**
     * Read state per setup for the setup list (mode, `convertible`, newest
     * read gap); the list itself is loaded through the DAL.
     */
    #[Route(path: self::BASE . '/read-access', name: 'api.action.muwa.agent.setup.read_access', defaults: [PlatformRequest::ATTRIBUTE_ACL => ['muwa_agent.viewer']], methods: ['GET'])]
    public function readAccess(): Response
    {
        return $this->handle(fn (): array => ['setups' => $this->readAccess->setups()]);
    }

    #[Route(path: self::BASE . '/{id}', name: 'api.action.muwa.agent.setup.delete', defaults: [PlatformRequest::ATTRIBUTE_ACL => ['muwa_agent.editor']], methods: ['DELETE'])]
    public function delete(string $id, Context $context): Response
    {
        return $this->handle(function () use ($id, $context): array {
            $this->configurator->delete($id, $context);

            return ['deleted' => true];
        });
    }

    #[Route(path: self::BASE . '/{id}/conversion', name: 'api.action.muwa.agent.setup.conversion_preview', defaults: [PlatformRequest::ATTRIBUTE_ACL => self::CONVERSION_ACL], methods: ['GET'])]
    public function conversionPreview(string $id): Response
    {
        return $this->handle(fn (): array => $this->conversion->preview($id));
    }

    #[Route(path: self::BASE . '/{id}/conversion', name: 'api.action.muwa.agent.setup.conversion', defaults: [PlatformRequest::ATTRIBUTE_ACL => self::CONVERSION_ACL], methods: ['POST'])]
    public function convert(string $id, Request $request, Context $context): Response
    {
        return $this->handle(function () use ($id, $request, $context): array {
            $result = $this->conversion->convert($id, $this->replaceEntryIds($this->payload($request)), $context);

            return [
                'id' => $result['id'],
                'actionIds' => (object) $result['actionIds'],
                'hookIds' => (object) $result['hookIds'],
                'preview' => self::previewBody($result['preview']),
                'pathsChanged' => $result['pathsChanged'],
                'readMode' => $result['readMode'],
            ];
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
     * Body `{"replaceEntryIds": [...]}` (key optional): a list of entry ids.
     *
     * @param array<mixed> $payload
     * @return list<string>
     */
    private function replaceEntryIds(array $payload): array
    {
        $ids = $payload['replaceEntryIds'] ?? [];
        $valid = array_diff(array_keys($payload), ['replaceEntryIds']) === []
            && is_array($ids) && array_is_list($ids)
            && array_filter($ids, static fn (mixed $id): bool => !is_string($id) || preg_match('/^[0-9a-f]{32}$/D', $id) !== 1) === [];
        if (!$valid) {
            throw SetupException::invalidValues(['replaceEntryIds']);
        }

        return $ids;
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
        $actions = $this->actionBuilder->build('preview', new SetupInput($blueprint, [], ['keep' => 1], ReadMode::Acl));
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
