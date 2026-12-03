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
namespace MuckiSafeAgentPlugin\Core\Content\SystemBackup;

use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\BoolField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\CreatedAtField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\WriteProtected;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\UpdatedAtField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;

final class SystemBackupDefinition extends EntityDefinition
{
    public const ENTITY_NAME = 'muwa_agent_system_backup';

    public const SET_ETC = 'etc';
    public const SET_VAR = 'var';
    public const SET_CUSTOM = 'custom';

    public function getEntityName(): string
    {
        return self::ENTITY_NAME;
    }

    public function getEntityClass(): string
    {
        return SystemBackupEntity::class;
    }

    public function getCollectionClass(): string
    {
        return SystemBackupCollection::class;
    }

    protected function defineFields(): FieldCollection
    {
        $system = static fn (): WriteProtected => new WriteProtected(Context::SYSTEM_SCOPE);

        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
            (new StringField('set_key', 'setKey'))->addFlags(new Required(), $system()),
            (new StringField('host_path', 'hostPath'))->addFlags(new Required(), $system()),
            // No FkField: no cross-plugin foreign key to the Facility repository table.
            (new IdField('backup_repository_id', 'backupRepositoryId'))->addFlags($system()),
            (new BoolField('provisioned', 'provisioned'))->addFlags(new Required(), $system()),
            (new BoolField('saved_active', 'savedActive'))->addFlags($system()),
            (new BoolField('saved_schedule_enabled', 'savedScheduleEnabled'))->addFlags($system()),
            new CreatedAtField(),
            new UpdatedAtField(),
        ]);
    }
}
