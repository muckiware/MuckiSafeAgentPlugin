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

use MuckiSafeAgentPlugin\Controller\Admin\BackupRunDeleteController;
use MuckiSafeAgentPlugin\Service\Hook\BackupRunDeleter;
use MuckiSafeAgentPlugin\Service\Hook\BackupRunDeletionException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class BackupRunDeleteControllerTest extends TestCase
{
    private const ID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function testRouteRequiresRunDeletePrivilegeAndHexId(): void
    {
        $attributes = (new \ReflectionMethod(BackupRunDeleteController::class, 'delete'))->getAttributes(Route::class);
        self::assertCount(1, $attributes);
        $route = $attributes[0]->newInstance();

        self::assertSame('/api/_action/muwa/agent/run/{id}', $route->path);
        self::assertSame(['muwa_agent.run_delete'], $route->defaults[PlatformRequest::ATTRIBUTE_ACL] ?? null);
        self::assertSame(['DELETE'], $route->methods);
        self::assertSame(['id' => '[0-9a-f]{32}'], $route->requirements);
    }

    public function testSuccessfulDeleteReturnsIdWithNoStore(): void
    {
        $deleter = $this->createMock(BackupRunDeleter::class);
        $deleter->expects(self::once())->method('delete')->with(self::ID);

        $response = (new BackupRunDeleteController(new NullLogger(), $deleter))->delete(self::ID);

        self::assertSame(Response::HTTP_OK, $response->getStatusCode());
        self::assertSame(['id' => self::ID], json_decode((string) $response->getContent(), true));
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function testRunningRunIsAConflict(): void
    {
        $response = $this->respondTo(BackupRunDeletionException::running());

        self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        self::assertSame(['error' => 'run_running'], json_decode((string) $response->getContent(), true));
    }

    public function testRunWithActiveJobsIsAConflict(): void
    {
        $response = $this->respondTo(BackupRunDeletionException::hasActiveJobs());

        self::assertSame(Response::HTTP_CONFLICT, $response->getStatusCode());
        self::assertSame(['error' => 'run_has_active_jobs'], json_decode((string) $response->getContent(), true));
    }

    public function testUnknownRunIsNotFound(): void
    {
        self::assertSame(Response::HTTP_NOT_FOUND, $this->respondTo(BackupRunDeletionException::notFound())->getStatusCode());
    }

    public function testUnexpectedFailureHidesDetails(): void
    {
        $response = $this->respondTo(new \RuntimeException('SQLSTATE secret detail'));

        self::assertSame(Response::HTTP_INTERNAL_SERVER_ERROR, $response->getStatusCode());
        self::assertSame(['error' => 'operation_failed'], json_decode((string) $response->getContent(), true));
    }

    private function respondTo(\Throwable $exception): Response
    {
        $deleter = $this->createMock(BackupRunDeleter::class);
        $deleter->method('delete')->willThrowException($exception);

        return (new BackupRunDeleteController(new NullLogger(), $deleter))->delete(self::ID);
    }
}
