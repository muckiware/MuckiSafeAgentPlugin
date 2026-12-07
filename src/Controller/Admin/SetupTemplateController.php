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
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use MuckiSafeAgentPlugin\Service\Setup\SetupException;
use MuckiSafeAgentPlugin\Service\Setup\TemplateConfigurator;

/**
 * Thin admin API over TemplateConfigurator: custom setup templates (save,
 * duplicate, delete) and their JSON export/import. Built-in templates are
 * read-only (403). Same route prefix as SetupController.
 */
#[Route(defaults: ['_routeScope' => ['administration']])]
final class SetupTemplateController
{
    use SetupApiResponses;

    private const BASE = '/api/_action/muwa/agent/setup/template';
    private const SAVE_KEYS = ['id', 'technicalName', 'label', 'description', 'blueprint'];

    public function __construct(
        protected LoggerInterface $logger,
        private readonly TemplateConfigurator $templates
    )
    {}

    #[Route(path: self::BASE, name: 'api.action.muwa.agent.setup.template.save', defaults: [PlatformRequest::ATTRIBUTE_ACL => ['muwa_agent.editor']], methods: ['POST'])]
    public function save(Request $request): Response
    {
        return $this->handle(function () use ($request): array {
            $payload = $this->payload($request);
            $unknown = array_values(array_diff(array_map('strval', array_keys($payload)), self::SAVE_KEYS));
            $invalid = self::invalidSaveFields($payload);
            if ($unknown !== [] || $invalid !== []) {
                throw SetupException::invalidValues(array_merge($unknown, $invalid));
            }
            /** @var array{id?: string|null, technicalName: string, label: string, description?: string|null, blueprint: array<mixed>} $payload */

            return ['id' => $this->templates->save(
                $payload['id'] ?? null,
                $payload['technicalName'],
                $payload['label'],
                $payload['description'] ?? null,
                $payload['blueprint']
            )];
        });
    }

    #[Route(path: self::BASE . '/import', name: 'api.action.muwa.agent.setup.template.import', defaults: [PlatformRequest::ATTRIBUTE_ACL => ['muwa_agent.editor']], methods: ['POST'])]
    public function import(Request $request): Response
    {
        return $this->handle(fn (): array => ['id' => $this->templates->import($this->payload($request))]);
    }

    #[Route(path: self::BASE . '/{id}/duplicate', name: 'api.action.muwa.agent.setup.template.duplicate', defaults: [PlatformRequest::ATTRIBUTE_ACL => ['muwa_agent.editor']], methods: ['POST'])]
    public function duplicate(string $id, Request $request): Response
    {
        return $this->handle(function () use ($id, $request): array {
            $payload = $this->payload($request);
            $keys = array_map('strval', array_keys($payload));
            sort($keys);
            if ($keys !== ['label', 'technicalName'] || !is_string($payload['technicalName']) || !is_string($payload['label'])) {
                throw SetupException::invalidValues(['technicalName', 'label']);
            }

            return ['id' => $this->templates->duplicate($id, $payload['technicalName'], $payload['label'])];
        });
    }

    #[Route(path: self::BASE . '/{id}', name: 'api.action.muwa.agent.setup.template.delete', defaults: [PlatformRequest::ATTRIBUTE_ACL => ['muwa_agent.editor']], methods: ['DELETE'])]
    public function delete(string $id): Response
    {
        return $this->handle(function () use ($id): array {
            $this->templates->delete($id);

            return ['deleted' => true];
        });
    }

    #[Route(path: self::BASE . '/{id}/export', name: 'api.action.muwa.agent.setup.template.export', defaults: [PlatformRequest::ATTRIBUTE_ACL => ['muwa_agent.viewer']], methods: ['GET'])]
    public function export(string $id): Response
    {
        return $this->handle(function () use ($id): Response {
            $document = $this->templates->export($id);
            $json = json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION);

            return $this->download($json, 'application/json; charset=UTF-8', $document['technicalName'] . '.json');
        });
    }

    /**
     * Type gate only; the content rules (alias, lengths, blueprint) belong to
     * TemplateConfigurator and surface with its field names.
     *
     * @param array<mixed> $payload
     * @return list<string>
     */
    private static function invalidSaveFields(array $payload): array
    {
        $invalid = [];
        foreach (['technicalName', 'label'] as $name) {
            if (!is_string($payload[$name] ?? null)) {
                $invalid[] = $name;
            }
        }
        foreach (['id', 'description'] as $name) {
            if (isset($payload[$name]) && !is_string($payload[$name])) {
                $invalid[] = $name;
            }
        }
        if (!is_array($payload['blueprint'] ?? null)) {
            $invalid[] = 'blueprint';
        }

        return $invalid;
    }
}
