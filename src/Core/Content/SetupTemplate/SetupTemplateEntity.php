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
namespace MuckiSafeAgentPlugin\Core\Content\SetupTemplate;

use Shopware\Core\Framework\DataAbstractionLayer\Entity;
use Shopware\Core\Framework\DataAbstractionLayer\EntityIdTrait;

final class SetupTemplateEntity extends Entity
{
    use EntityIdTrait;

    protected string $technicalName;
    protected string $label;
    protected ?string $description = null;
    protected bool $builtIn;

    /** @var array<string, mixed> */
    protected array $blueprint = [];

    public function getTechnicalName(): string
    {
        return $this->technicalName;
    }

    public function setTechnicalName(string $technicalName): void
    {
        $this->technicalName = $technicalName;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function setLabel(string $label): void
    {
        $this->label = $label;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): void
    {
        $this->description = $description;
    }

    public function isBuiltIn(): bool
    {
        return $this->builtIn;
    }

    public function setBuiltIn(bool $builtIn): void
    {
        $this->builtIn = $builtIn;
    }

    /** @return array<string, mixed> */
    public function getBlueprint(): array
    {
        return $this->blueprint;
    }

    /** @param array<string, mixed> $blueprint */
    public function setBlueprint(array $blueprint): void
    {
        $this->blueprint = $blueprint;
    }
}
