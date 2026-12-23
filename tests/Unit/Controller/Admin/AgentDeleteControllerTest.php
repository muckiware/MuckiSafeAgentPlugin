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
namespace MuckiSafeAgentPlugin\tests\Unit\Controller\Admin;

use MuckiSafeAgentPlugin\Controller\Admin\AgentDeleteController;
use MuckiSafeAgentPlugin\Service\Secret\AgentDeleter;
use MuckiSafeAgentPlugin\Service\Secret\AgentDeletionException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class AgentDeleteControllerTest extends TestCase
{
    private const ID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function testRouteRequiresRevokePrivilegeAndHexId(): void
    {
        $attributes = (new \ReflectionMethod(AgentDeleteController::class, 'delete'))->getAttributes(Route::class);
        self::assertCount(1, $attributes);
        $route = $attributes[0]->newInstance();

        self::assertSame(['muwa_agent.revoke'], $route->defaults[PlatformRequest::ATTRIBUTE_ACL] ?? null);
        self::assertSame(['DELETE'], $route->methods);
        self::assertSame(['id' => '[0-9a-f]{32}'], $route->requirements);
    }

    public function testSuccessfulDeleteReturnsIdWithNoStore(): void
    {
        $deleter = $this->createMock(AgentDeleter::class);
        $deleter->expects(self::once())->method('delete')->with(self::ID);

        $response = (new AgentDeleteController(new NullLogger(), $deleter))->delete(self::ID);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(['id' => self::ID], json_decode((string) $response->getContent(), true));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function testNotRevokedAgentIsAConflict(): void
    {
        $deleter = $this->createMock(AgentDeleter::class);
        $deleter->method('delete')->willThrowException(AgentDeletionException::notRevoked());

        $response = (new AgentDeleteController(new NullLogger(), $deleter))->delete(self::ID);

        self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        self::assertSame(['error' => 'agent_not_revoked'], json_decode((string) $response->getContent(), true));
    }

    public function testUnknownAgentIsNotFound(): void
    {
        $deleter = $this->createMock(AgentDeleter::class);
        $deleter->method('delete')->willThrowException(AgentDeletionException::notFound());

        $response = (new AgentDeleteController(new NullLogger(), $deleter))->delete(self::ID);

        self::assertSame(Response::HTTP_NOT_FOUND, $response->getStatusCode());
    }

    public function testUnexpectedFailureHidesDetails(): void
    {
        $deleter = $this->createMock(AgentDeleter::class);
        $deleter->method('delete')->willThrowException(new \RuntimeException('SQLSTATE secret detail'));

        $response = (new AgentDeleteController(new NullLogger(), $deleter))->delete(self::ID);

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertSame(['error' => 'operation_failed'], json_decode((string) $response->getContent(), true));
    }
}
