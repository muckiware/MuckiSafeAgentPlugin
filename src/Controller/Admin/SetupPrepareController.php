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

use MuckiSafeAgentPlugin\Service\Setup\MaintenancePurpose;
use MuckiSafeAgentPlugin\Service\Setup\SetupException;
use MuckiSafeAgentPlugin\Service\Setup\SetupPrepareExecutor;

/** Starts the prepare job (read access) of a setup on an agent and reports its status. */
#[Route(defaults: ['_routeScope' => ['administration']])]
final class SetupPrepareController
{
    use SetupApiResponses;

    private const BASE = '/api/_action/muwa/agent/setup';

    public function __construct(
        protected LoggerInterface $logger,
        private readonly SetupPrepareExecutor $executor
    )
    {}

    #[Route(path: self::BASE . '/{id}/prepare', name: 'api.action.muwa.agent.setup.prepare.start', defaults: [PlatformRequest::ATTRIBUTE_ACL => ['muwa_agent.executor']], methods: ['POST'])]
    public function start(string $id, Request $request): Response
    {
        return $this->startPurpose($id, $request, MaintenancePurpose::Prepare);
    }

    #[Route(path: self::BASE . '/{id}/maintenance/{purpose}', name: 'api.action.muwa.agent.setup.maintenance.start', defaults: [PlatformRequest::ATTRIBUTE_ACL => ['muwa_agent.executor']], methods: ['POST'])]
    public function startMaintenance(string $id, string $purpose, Request $request): Response
    {
        return $this->startPurpose($id, $request, MaintenancePurpose::tryFrom($purpose));
    }

    private function startPurpose(string $id, Request $request, ?MaintenancePurpose $purpose): Response
    {
        return $this->handle(function () use ($id, $request, $purpose): array {
            $agentHostId = $this->payload($request)['agentHostId'] ?? null;
            if (!is_string($agentHostId) || $purpose === null) {
                throw new SetupException(self::INVALID_REQUEST, 'Invalid request.');
            }

            return ['jobId' => $this->executor->start($this->hexId($id), $this->hexId($agentHostId), $purpose)];
        });
    }

    #[Route(path: self::BASE . '/prepare-job/{jobId}', name: 'api.action.muwa.agent.setup.prepare.status', defaults: [PlatformRequest::ATTRIBUTE_ACL => ['muwa_agent.executor']], methods: ['GET'])]
    public function status(string $jobId): Response
    {
        return $this->handle(fn (): array => $this->executor->status($this->hexId($jobId)));
    }

    private function hexId(string $id): string
    {
        if (preg_match('/^[0-9a-f]{32}$/D', $id) !== 1) {
            throw new SetupException(self::INVALID_REQUEST, 'Invalid request.');
        }

        return $id;
    }
}
