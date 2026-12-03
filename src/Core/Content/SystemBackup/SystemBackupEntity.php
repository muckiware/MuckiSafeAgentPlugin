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

use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityIdTrait;

final class SystemBackupEntity extends Entity
{
    use EntityIdTrait;

    protected string $setKey;
    protected string $hostPath;
    protected ?string $backupRepositoryId = null;
    protected bool $provisioned;
    protected ?bool $savedActive = null;
    protected ?bool $savedScheduleEnabled = null;

    public function getSetKey(): string
    {
        return $this->setKey;
    }

    public function setSetKey(string $setKey): void
    {
        $this->setKey = $setKey;
    }

    public function getHostPath(): string
    {
        return $this->hostPath;
    }

    public function setHostPath(string $hostPath): void
    {
        $this->hostPath = $hostPath;
    }

    public function getBackupRepositoryId(): ?string
    {
        return $this->backupRepositoryId;
    }

    public function setBackupRepositoryId(?string $backupRepositoryId): void
    {
        $this->backupRepositoryId = $backupRepositoryId;
    }

    public function getProvisioned(): bool
    {
        return $this->provisioned;
    }

    public function setProvisioned(bool $provisioned): void
    {
        $this->provisioned = $provisioned;
    }

    public function getSavedActive(): ?bool
    {
        return $this->savedActive;
    }

    public function setSavedActive(?bool $savedActive): void
    {
        $this->savedActive = $savedActive;
    }

    public function getSavedScheduleEnabled(): ?bool
    {
        return $this->savedScheduleEnabled;
    }

    public function setSavedScheduleEnabled(?bool $savedScheduleEnabled): void
    {
        $this->savedScheduleEnabled = $savedScheduleEnabled;
    }
}
