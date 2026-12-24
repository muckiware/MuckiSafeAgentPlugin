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
namespace MuckiSafeAgentPlugin\tests\Unit\Service\Hook;

use Doctrine\DBAL\Connection;
use MuckiSafeAgentPlugin\Service\Hook\BackupRunDeleter;
use MuckiSafeAgentPlugin\Service\Hook\BackupRunDeletionException;
use PHPUnit\Framework\TestCase;

final class BackupRunDeleterTest extends TestCase
{
    private const ID = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** @var list<string> */
    private array $statements = [];

    public function testRejectsInvalidId(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->deleter('succeeded', 0)->delete('nope');
    }

    public function testRejectsUnknownRun(): void
    {
        $this->expectDeletionError(BackupRunDeletionException::RUN_NOT_FOUND, false, 0);
    }

    public function testRejectsRunningRun(): void
    {
        $this->expectDeletionError(BackupRunDeletionException::RUN_RUNNING, 'running', 0);
    }

    public function testRejectsRunWithActiveJobs(): void
    {
        $this->expectDeletionError(BackupRunDeletionException::RUN_HAS_ACTIVE_JOBS, 'unknown', 1);
    }

    /** @return iterable<string, array{string}> */
    public static function finishedStatuses(): iterable
    {
        yield 'succeeded' => ['succeeded'];
        yield 'failed' => ['failed'];
        yield 'unknown' => ['unknown'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('finishedStatuses')]
    public function testDeletesFinishedRun(string $status): void
    {
        $this->deleter($status, 0)->delete(self::ID);

        self::assertSame(['DELETE FROM `muwa_agent_backup_run` WHERE `id` = UNHEX(:id)'], $this->statements);
    }

    private function expectDeletionError(string $code, string|false $status, int $activeJobs): void
    {
        try {
            $this->deleter($status, $activeJobs)->delete(self::ID);
            self::fail('Expected BackupRunDeletionException.');
        } catch (BackupRunDeletionException $exception) {
            self::assertSame($code, $exception->errorCode);
            self::assertSame([], $this->statements);
        }
    }

    private function deleter(string|false $status, int $activeJobs): BackupRunDeleter
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchOne')->willReturnCallback(static function (string $sql) use ($status, $activeJobs): int|string|false {
            return match (true) {
                str_contains($sql, 'FROM `muwa_agent_backup_run`') => $status,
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

        return new BackupRunDeleter($connection);
    }
}
