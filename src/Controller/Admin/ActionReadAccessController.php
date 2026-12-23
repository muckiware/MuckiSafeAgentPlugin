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

use MuckiSafeAgentPlugin\Service\Action\ActionReadAccessExecutor;
use MuckiSafeAgentPlugin\Service\Setup\SetupException;

/**
 * "Leserechte jetzt setzen" of a manually created action: starts a prepare
 * job with the given acl.read grants on an agent. The status is polled
 * through the prepare job route of SetupPrepareController.
 */
#[Route(defaults: ['_routeScope' => ['administration']])]
final class ActionReadAccessController
{
    use SetupApiResponses;

    public function __construct(
        protected LoggerInterface $logger,
        private readonly ActionReadAccessExecutor $executor
    )
    {}

    #[Route(path: '/api/_action/muwa/agent/action/{id}/read-access', name: 'api.action.muwa.agent.action.read_access.start', requirements: ['id' => '[0-9a-f]{32}'], defaults: [PlatformRequest::ATTRIBUTE_ACL => ['muwa_agent.executor']], methods: ['POST'])]
    public function start(string $id, Request $request): Response
    {
        return $this->handle(function () use ($id, $request): array {
            $payload = $this->payload($request);
            $agentHostId = $payload['agentHostId'] ?? null;
            if (!is_string($agentHostId) || preg_match('/^[0-9a-f]{32}$/D', $agentHostId) !== 1) {
                throw new SetupException(self::INVALID_REQUEST, 'Invalid request.');
            }

            return ['jobId' => $this->executor->start($id, $agentHostId, $payload['grants'] ?? null)];
        });
    }
}
