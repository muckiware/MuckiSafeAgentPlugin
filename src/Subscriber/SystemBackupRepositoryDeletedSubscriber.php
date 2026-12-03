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

namespace MuckiSafeAgentPlugin\Subscriber;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use MuckiSafeAgentPlugin\Core\Content\SystemBackup\SystemBackupDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Event\EntityDeletedEvent;
use Shopware\Core\Framework\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * muwa_agent_system_backup has no foreign key to the Facility table. When a
 * Facility repository is deleted through the DAL, its link is cleared here:
 * a stale id would keep the /host guard open for a client-chosen id on create.
 */
final class SystemBackupRepositoryDeletedSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return ['muwa_backup_repository.deleted' => 'onRepositoryDeleted'];
    }

    public function onRepositoryDeleted(EntityDeletedEvent $event): void
    {
        $ids = [];
        foreach ($event->getIds() as $id) {
            if (\is_string($id) && Uuid::isValid($id)) {
                $ids[] = Uuid::fromHexToBytes($id);
            }
        }
        if ($ids === []) {
            return;
        }

        $this->connection->executeStatement(
            'UPDATE `' . SystemBackupDefinition::ENTITY_NAME . '` SET `backup_repository_id` = NULL WHERE `backup_repository_id` IN (:ids)',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::BINARY]
        );
    }
}
