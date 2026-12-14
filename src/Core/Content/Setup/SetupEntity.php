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

use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityIdTrait;

final class SetupEntity extends Entity
{
    use EntityIdTrait;

    protected string $name;
    protected string $shortName;
    protected ?string $templateId = null;
    protected ?string $facilityRepositoryId = null;
    protected ?string $agentHostId = null;
    protected ?string $policyHash = null;
    protected ?string $prepareActionId = null;
    protected string $readMode = 'acl';

    /** @var array<mixed>|null */
    protected ?array $backupPathIds = null;

    /** @var array<mixed>|null */
    protected ?array $maintenanceActionIds = null;

    /** @var array<mixed> */
    protected array $blueprint = [];

    /** @var array<mixed> */
    protected array $values = [];

    /** @var array<mixed> */
    protected array $options = [];

    /** @var array<mixed> */
    protected array $actionIds = [];

    /** @var array<mixed> */
    protected array $hookIds = [];

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getShortName(): string
    {
        return $this->shortName;
    }

    public function setShortName(string $shortName): void
    {
        $this->shortName = $shortName;
    }

    public function getTemplateId(): ?string
    {
        return $this->templateId;
    }

    public function setTemplateId(?string $templateId): void
    {
        $this->templateId = $templateId;
    }

    public function getFacilityRepositoryId(): ?string
    {
        return $this->facilityRepositoryId;
    }

    public function setFacilityRepositoryId(?string $facilityRepositoryId): void
    {
        $this->facilityRepositoryId = $facilityRepositoryId;
    }

    public function getAgentHostId(): ?string
    {
        return $this->agentHostId;
    }

    public function setAgentHostId(?string $agentHostId): void
    {
        $this->agentHostId = $agentHostId;
    }

    public function getPolicyHash(): ?string
    {
        return $this->policyHash;
    }

    public function setPolicyHash(?string $policyHash): void
    {
        $this->policyHash = $policyHash;
    }

    /** @return array<mixed> */
    public function getBlueprint(): array
    {
        return $this->blueprint;
    }

    /** @param array<mixed> $blueprint */
    public function setBlueprint(array $blueprint): void
    {
        $this->blueprint = $blueprint;
    }

    /** @return array<mixed> */
    public function getValues(): array
    {
        return $this->values;
    }

    /** @param array<mixed> $values */
    public function setValues(array $values): void
    {
        $this->values = $values;
    }

    /** @return array<mixed> */
    public function getOptions(): array
    {
        return $this->options;
    }

    /** @param array<mixed> $options */
    public function setOptions(array $options): void
    {
        $this->options = $options;
    }

    /** @return array<mixed> */
    public function getActionIds(): array
    {
        return $this->actionIds;
    }

    /** @param array<mixed> $actionIds */
    public function setActionIds(array $actionIds): void
    {
        $this->actionIds = $actionIds;
    }

    /** @return array<mixed> */
    public function getHookIds(): array
    {
        return $this->hookIds;
    }

    /** @param array<mixed> $hookIds */
    public function setHookIds(array $hookIds): void
    {
        $this->hookIds = $hookIds;
    }

    public function getPrepareActionId(): ?string
    {
        return $this->prepareActionId;
    }

    public function setPrepareActionId(?string $prepareActionId): void
    {
        $this->prepareActionId = $prepareActionId;
    }

    public function getReadMode(): string
    {
        return $this->readMode;
    }

    public function setReadMode(string $readMode): void
    {
        $this->readMode = $readMode;
    }

    /** @return array<mixed>|null */
    public function getBackupPathIds(): ?array
    {
        return $this->backupPathIds;
    }

    /** @param array<mixed>|null $backupPathIds */
    public function setBackupPathIds(?array $backupPathIds): void
    {
        $this->backupPathIds = $backupPathIds;
    }

    /** @return array<mixed>|null */
    public function getMaintenanceActionIds(): ?array
    {
        return $this->maintenanceActionIds;
    }

    /** @param array<mixed>|null $maintenanceActionIds */
    public function setMaintenanceActionIds(?array $maintenanceActionIds): void
    {
        $this->maintenanceActionIds = $maintenanceActionIds;
    }
}
