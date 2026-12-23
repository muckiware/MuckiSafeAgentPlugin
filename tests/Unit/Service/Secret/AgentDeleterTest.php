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
namespace MuckiSafeAgentPlugin\tests\Unit\Service\Secret;

require_once dirname(__DIR__, 4) . '/src/Migration/Migration1795305600CreateSecretState.php';
foreach (glob(dirname(__DIR__, 4) . '/src/Service/Secret/*.php') ?: [] as $secretServiceFile) {
    require_once $secretServiceFile;
}

use Doctrine\DBAL\Connection;
use MuckiSafeAgentPlugin\Service\Secret\AgentDeleter;
use MuckiSafeAgentPlugin\Service\Secret\AgentDeletionException;
use MuckiSafeAgentPlugin\Service\Secret\SecretWriteGuard;
use PHPUnit\Framework\TestCase;

final class AgentDeleterTest extends TestCase
{
    private const ID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** @var list<string> */
    private array $statements = [];

    public function testRejectsInvalidId(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->deleter(['revoked_at' => '2026-01-01 00:00:00.000'], 0, 0)->delete('nope');
    }

    public function testRejectsUnknownAgent(): void
    {
        $this->expectDeletionError(AgentDeletionException::AGENT_NOT_FOUND, false, 0, 0);
    }

    public function testRejectsAgentThatIsNotRevoked(): void
    {
        $this->expectDeletionError(AgentDeletionException::AGENT_NOT_REVOKED, ['revoked_at' => null], 0, 0);
    }

    public function testRejectsAgentWithRepositoryHooks(): void
    {
        $this->expectDeletionError(AgentDeletionException::AGENT_HAS_HOOKS, ['revoked_at' => '2026-01-01 00:00:00.000'], 1, 0);
    }

    public function testRejectsAgentWithActiveJobs(): void
    {
        $this->expectDeletionError(AgentDeletionException::AGENT_HAS_ACTIVE_JOBS, ['revoked_at' => '2026-01-01 00:00:00.000'], 0, 1);
    }

    public function testDeletesJobHistoryBeforeTheHost(): void
    {
        $this->deleter(['revoked_at' => '2026-01-01 00:00:00.000'], 0, 0)->delete(self::ID);

        self::assertCount(3, $this->statements);
        self::assertStringContainsString('`muwa_agent_job` WHERE `target_agent_id`', $this->statements[0]);
        self::assertStringContainsString('`muwa_agent_job` WHERE `completion_agent_id`', $this->statements[1]);
        self::assertStringStartsWith('DELETE FROM `muwa_agent_host`', $this->statements[2]);
    }

    /** @param array<string, mixed>|false $host */
    private function expectDeletionError(string $code, array|false $host, int $hooks, int $activeJobs): void
    {
        try {
            $this->deleter($host, $hooks, $activeJobs)->delete(self::ID);
            self::fail('Expected AgentDeletionException.');
        } catch (AgentDeletionException $exception) {
            self::assertSame($code, $exception->errorCode);
            self::assertSame([], $this->statements);
        }
    }

    /** @param array<string, mixed>|false $host */
    private function deleter(array|false $host, int $hooks, int $activeJobs): AgentDeleter
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAssociative')->willReturn($host);
        $connection->method('fetchOne')->willReturnCallback(static function (string $sql) use ($hooks, $activeJobs): int|string {
            return match (true) {
                $sql === 'SELECT DATABASE()' => 'db_test',
                str_starts_with($sql, 'SELECT GET_LOCK'), str_starts_with($sql, 'SELECT RELEASE_LOCK') => 1,
                str_contains($sql, '`muwa_agent_repository_hook`') => $hooks,
                str_contains($sql, '`muwa_agent_job`') => $activeJobs,
                default => throw new \LogicException('Unexpected SQL: ' . $sql),
            };
        });
        $connection->method('transactional')->willReturnCallback(
            static fn (\Closure $operation): mixed => $operation($connection)
        );
        $connection->method('executeStatement')->willReturnCallback(function (string $sql): int {
            $this->statements[] = $sql;
            return 1;
        });

        return new AgentDeleter($connection, new SecretWriteGuard($connection));
    }
}
