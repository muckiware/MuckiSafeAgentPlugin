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

namespace MuckiSafeAgentPlugin\tests\Unit\Subscriber;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use MuckiSafeAgentPlugin\Subscriber\SystemBackupRepositoryDeletedSubscriber;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityWriteResult;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityDeletedEvent;
use Shopware\Core\Framework\Uuid\Uuid;

final class SystemBackupRepositoryDeletedSubscriberTest extends TestCase
{
    public function testSubscribesToFacilityRepositoryDeletion(): void
    {
        self::assertSame(
            ['muwa_backup_repository.deleted' => 'onRepositoryDeleted'],
            SystemBackupRepositoryDeletedSubscriber::getSubscribedEvents()
        );
    }

    public function testClearsLinkOfDeletedRepositoriesInOneStatement(): void
    {
        $first = Uuid::randomHex();
        $second = Uuid::randomHex();
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::once())->method('executeStatement')->with(
            'UPDATE `muwa_agent_system_backup` SET `backup_repository_id` = NULL WHERE `backup_repository_id` IN (:ids)',
            ['ids' => [Uuid::fromHexToBytes($first), Uuid::fromHexToBytes($second)]],
            ['ids' => ArrayParameterType::BINARY]
        )->willReturn(1);

        (new SystemBackupRepositoryDeletedSubscriber($connection))->onRepositoryDeleted($this->event([$first, $second, 'not-a-uuid']));
    }

    public function testNoStatementWithoutValidIds(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('executeStatement');

        (new SystemBackupRepositoryDeletedSubscriber($connection))->onRepositoryDeleted($this->event(['not-a-uuid']));
    }

    /** @param list<string> $ids */
    private function event(array $ids): EntityDeletedEvent
    {
        $results = array_map(
            static fn (string $id): EntityWriteResult => new EntityWriteResult($id, [], 'muwa_backup_repository', EntityWriteResult::OPERATION_DELETE),
            $ids
        );

        return new EntityDeletedEvent('muwa_backup_repository', $results, Context::createDefaultContext());
    }
}
