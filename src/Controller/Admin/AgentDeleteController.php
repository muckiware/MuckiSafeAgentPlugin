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
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use MuckiSafeAgentPlugin\Core\Defaults as PluginDefaults;
use MuckiSafeAgentPlugin\Service\Secret\AgentDeleter;
use MuckiSafeAgentPlugin\Service\Secret\AgentDeletionException;

/**
 * Deletes a revoked agent host. Guarded by the revoke privilege: deleting is
 * the follow-up step of a revocation, so existing provisioner roles keep working.
 */
#[Route(defaults: ['_routeScope' => ['administration']])]
final class AgentDeleteController
{
    private const STATUS = [
        AgentDeletionException::AGENT_NOT_FOUND => Response::HTTP_NOT_FOUND,
        AgentDeletionException::AGENT_NOT_REVOKED => Response::HTTP_CONFLICT,
        AgentDeletionException::AGENT_HAS_HOOKS => Response::HTTP_CONFLICT,
        AgentDeletionException::AGENT_HAS_ACTIVE_JOBS => Response::HTTP_CONFLICT,
    ];

    public function __construct(
        protected LoggerInterface $logger,
        private readonly AgentDeleter $deleter
    ) {
    }

    #[Route(path: '/api/_action/muwa/agent/{id}', name: 'api.action.muwa.agent.delete', requirements: ['id' => '[0-9a-f]{32}'], defaults: [PlatformRequest::ATTRIBUTE_ACL => ['muwa_agent.revoke']], methods: ['DELETE'])]
    public function delete(string $id): JsonResponse
    {
        try {
            $this->deleter->delete($id);
            return $this->noStore(['id' => $id]);
        } catch (AgentDeletionException $exception) {

            $this->logger->error($exception->getMessage(), PluginDefaults::DEFAULT_LOGGER_CONFIG);
            return $this->noStore(['error' => $exception->errorCode], self::STATUS[$exception->errorCode]);
        } catch (\InvalidArgumentException $exception) {

            $this->logger->error($exception->getMessage(), PluginDefaults::DEFAULT_LOGGER_CONFIG);
            return $this->noStore(['error' => 'invalid_request'], Response::HTTP_BAD_REQUEST);
        } catch (\Throwable $exception) {

            $this->logger->error($exception->getMessage(), PluginDefaults::DEFAULT_LOGGER_CONFIG);
            return $this->noStore(['error' => 'operation_failed'], Response::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    /** @param array<string, mixed> $payload */
    private function noStore(array $payload, int $status = Response::HTTP_OK): JsonResponse
    {
        $response = new JsonResponse($payload, $status);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->removeCacheControlDirective('private');
        return $response;
    }
}
