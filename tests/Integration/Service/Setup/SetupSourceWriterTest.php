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
namespace MuckiSafeAgentPlugin\tests\Integration\Service\Setup;

use Doctrine\DBAL\Connection;
use MuckiSafeAgentPlugin\Service\Setup\SetupSourceWriter;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Task 9 (spec 5.3/5.4): the setup writes its /host sources into the
 * Facility repository through the DAL (host source guard included) and only
 * ever replaces or removes its own entries.
 */
final class SetupSourceWriterTest extends TestCase
{
    use KernelTestBehaviour;

    private Connection $connection;
    private string $repositoryId;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $this->repositoryId = Uuid::randomHex();
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement('DELETE FROM `muwa_backup_repository` WHERE `id` = UNHEX(:id)', ['id' => $this->repositoryId]);
    }

    public function testWriteKeepsForeignEntries(): void
    {
        $foreign = [self::entry('/var/www/html/files', 0, true), self::entry('/var/www/html/media', 1)];
        $old = self::entry('/host/srv/old', 2);
        $this->insertRepository([$foreign[0], $old, $foreign[1]]);

        $ids = $this->writer()->write($this->repositoryId, ['/srv/a', '/srv/b'], [$old['id']]);

        self::assertCount(2, $ids);
        self::assertSame([
            $foreign[0],
            $foreign[1],
            ['id' => $ids[0], 'isDefault' => false, 'backupPath' => '/host/srv/a', 'compress' => true, 'position' => 2],
            ['id' => $ids[1], 'isDefault' => false, 'backupPath' => '/host/srv/b', 'compress' => true, 'position' => 3],
        ], $this->entries());
    }

    public function testRewriteKeepsIdsOfUnchangedPaths(): void
    {
        $this->insertRepository([self::entry('/var/www/html/files', 0, true)]);
        $first = $this->writer()->write($this->repositoryId, ['/srv/a', '/srv/b'], []);

        $second = $this->writer()->write($this->repositoryId, ['/srv/a', '/srv/c'], $first);

        self::assertSame($first[0], $second[0]);
        self::assertNotSame($first[1], $second[1]);
        self::assertSame(['/var/www/html/files', '/host/srv/a', '/host/srv/c'], array_column($this->entries(), 'backupPath'));
    }

    public function testRemoveKeepsForeignEntries(): void
    {
        $foreign = self::entry('/var/www/html/files', 0, true);
        $this->insertRepository([$foreign]);
        $ids = $this->writer()->write($this->repositoryId, ['/srv/a'], []);

        $this->writer()->remove($this->repositoryId, $ids);

        self::assertSame([$foreign], $this->entries());
    }

    public function testRemoveFromMissingRepositoryIsNoop(): void
    {
        $this->writer()->remove(Uuid::randomHex(), [Uuid::randomHex()]);

        $this->addToAssertionCount(1);
    }

    private function writer(): SetupSourceWriter
    {
        $writer = self::getContainer()->get(SetupSourceWriter::class);
        self::assertInstanceOf(SetupSourceWriter::class, $writer);

        return $writer;
    }

    /** @return array{id: string, isDefault: bool, backupPath: string, compress: bool, position: int} */
    private static function entry(string $path, int $position, bool $isDefault = false): array
    {
        return ['id' => Uuid::randomHex(), 'isDefault' => $isDefault, 'backupPath' => $path, 'compress' => false, 'position' => $position];
    }

    /** @param list<array<string, mixed>> $entries */
    private function insertRepository(array $entries): void
    {
        $this->connection->insert('muwa_backup_repository', [
            'id' => Uuid::fromHexToBytes($this->repositoryId),
            'name' => 'source-test-' . $this->repositoryId,
            'type' => 'local',
            'repository_path' => '/tmp/source-test-' . $this->repositoryId,
            'repository_password' => 'unused',
            'pre_backup_command_type' => 'none',
            'pre_backup_command_arguments' => '',
            'post_backup_command_type' => 'none',
            'post_backup_command_arguments' => '',
            'backup_paths' => json_encode($entries, JSON_THROW_ON_ERROR),
            'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s.v'),
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function entries(): array
    {
        $json = $this->connection->fetchOne('SELECT `backup_paths` FROM `muwa_backup_repository` WHERE `id` = UNHEX(:id)', ['id' => $this->repositoryId]);

        return json_decode((string) $json, true, 8, JSON_THROW_ON_ERROR);
    }
}
