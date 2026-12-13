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
namespace MuckiSafeAgentPlugin\Core\Content\Setup;

use Shopware\Core\Framework\DataAbstractionLayer\EntityDefinition;
use Shopware\Core\Framework\DataAbstractionLayer\Field\CreatedAtField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\PrimaryKey;
use Shopware\Core\Framework\DataAbstractionLayer\Field\Flag\Required;
use Shopware\Core\Framework\DataAbstractionLayer\Field\IdField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\JsonField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\StringField;
use Shopware\Core\Framework\DataAbstractionLayer\Field\UpdatedAtField;
use Shopware\Core\Framework\DataAbstractionLayer\FieldCollection;

final class SetupDefinition extends EntityDefinition
{
    public const ENTITY_NAME = 'muwa_agent_setup';

    public function getEntityName(): string
    {
        return self::ENTITY_NAME;
    }

    public function getEntityClass(): string
    {
        return SetupEntity::class;
    }

    public function getCollectionClass(): string
    {
        return SetupCollection::class;
    }

    protected function defineFields(): FieldCollection
    {
        return new FieldCollection([
            (new IdField('id', 'id'))->addFlags(new PrimaryKey(), new Required()),
            (new StringField('name', 'name'))->addFlags(new Required()),
            (new StringField('short_name', 'shortName', 40))->addFlags(new Required()),
            // No FkField/association: the FKs exist in the schema only (ON DELETE SET NULL).
            new IdField('template_id', 'templateId'),
            (new JsonField('blueprint', 'blueprint'))->addFlags(new Required()),
            (new JsonField('values', 'values'))->addFlags(new Required()),
            (new JsonField('options', 'options'))->addFlags(new Required()),
            (new JsonField('action_ids', 'actionIds'))->addFlags(new Required()),
            (new JsonField('hook_ids', 'hookIds'))->addFlags(new Required()),
            new IdField('prepare_action_id', 'prepareActionId'),
            new StringField('read_mode', 'readMode', 16),
            new JsonField('backup_path_ids', 'backupPathIds'),
            new JsonField('maintenance_action_ids', 'maintenanceActionIds'),
            new IdField('facility_repository_id', 'facilityRepositoryId'),
            new IdField('agent_host_id', 'agentHostId'),
            new StringField('policy_hash', 'policyHash', 64),
            new CreatedAtField(),
            new UpdatedAtField(),
        ]);
    }
}
