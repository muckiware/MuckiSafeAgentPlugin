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
namespace MuckiSafeAgentPlugin\Service\Setup;

/**
 * Admin payload of the setup wizard, checked for shape only. The blueprint
 * copy, values and options are validated by BlueprintValidator and
 * SetupValuesValidator inside SetupConfigurator.
 *
 * - `templateId` is required for a new setup and ignored on an update (the
 *   stored origin and blueprint copy stay the reference), see SetupConfigurator.
 * - `hooks` key absent (`hooksGiven` false): keep the stored hook target;
 *   `hooks: null`: remove the setup's hooks; `hooks: {...}`: set/change target.
 * - `confirmDowngrade` (optional bool, default false): the user confirmed that
 *   a switch from `capability` back to `acl` removes the setup's /host sources
 *   (ReadModeDowngradeException otherwise).
 */
final readonly class SetupDraft
{
    public const NAME_MAX_LENGTH = 255;

    private const REQUIRED = ['name', 'shortName', 'blueprint', 'values', 'options'];
    private const OPTIONAL = ['id', 'templateId', 'hooks', 'confirmDowngrade'];
    /** Sorted, compared against the sorted payload keys. */
    private const HOOK_KEYS = ['agentHostId', 'facilityRepositoryId'];

    /**
     * @param array<mixed> $blueprint
     * @param array<mixed> $values
     * @param array<mixed> $options
     * @param array{facilityRepositoryId: string, agentHostId: string}|null $hooks
     */
    private function __construct(
        public ?string $id,
        public string $name,
        public string $shortName,
        public ?string $templateId,
        public array $blueprint,
        public array $values,
        public array $options,
        public ?array $hooks,
        public bool $hooksGiven,
        public bool $confirmDowngrade
    ) {
    }

    /** @param array<mixed> $payload */
    public static function fromPayload(array $payload): self
    {
        $keys = array_map('strval', array_keys($payload));
        $shapeErrors = array_merge(array_diff(self::REQUIRED, $keys), array_diff($keys, self::REQUIRED, self::OPTIONAL));
        if ($shapeErrors !== []) {
            throw SetupException::invalidValues(array_values($shapeErrors));
        }
        $invalid = array_keys(array_filter(self::fieldChecks($payload), static fn (bool $valid): bool => !$valid));
        if ($invalid !== []) {
            throw SetupException::invalidValues(array_map('strval', $invalid));
        }

        return new self(
            $payload['id'] ?? null,
            trim($payload['name']),
            $payload['shortName'],
            $payload['templateId'] ?? null,
            $payload['blueprint'],
            $payload['values'],
            $payload['options'],
            self::hooks($payload['hooks'] ?? null),
            array_key_exists('hooks', $payload),
            ($payload['confirmDowngrade'] ?? false) === true
        );
    }

    /**
     * @param array<mixed> $payload
     * @return array<string, bool>
     */
    private static function fieldChecks(array $payload): array
    {
        $name = is_string($payload['name']) ? trim($payload['name']) : '';
        $hooks = $payload['hooks'] ?? null;

        return [
            'id' => self::isOptionalId($payload['id'] ?? null),
            'name' => $name !== '' && mb_strlen($name) <= self::NAME_MAX_LENGTH,
            'shortName' => is_string($payload['shortName']) && PolicyRules::isShortName($payload['shortName']),
            'templateId' => self::isOptionalId($payload['templateId'] ?? null),
            'blueprint' => is_array($payload['blueprint']),
            'values' => is_array($payload['values']),
            'options' => is_array($payload['options']),
            'hooks' => $hooks === null || (is_array($hooks) && self::isHooks($hooks)),
            'confirmDowngrade' => is_bool($payload['confirmDowngrade'] ?? false),
        ];
    }

    /** @param array<mixed> $hooks */
    private static function isHooks(array $hooks): bool
    {
        $keys = array_keys($hooks);
        sort($keys);
        if ($keys !== self::HOOK_KEYS) {
            return false;
        }

        return self::isId($hooks['facilityRepositoryId']) && self::isId($hooks['agentHostId']);
    }

    /**
     * Normalizes the key order so stored and requested targets compare with ===.
     *
     * @param array<mixed>|null $hooks
     * @return array{facilityRepositoryId: string, agentHostId: string}|null
     */
    private static function hooks(?array $hooks): ?array
    {
        if ($hooks === null) {
            return null;
        }

        return ['facilityRepositoryId' => (string) $hooks['facilityRepositoryId'], 'agentHostId' => (string) $hooks['agentHostId']];
    }

    private static function isOptionalId(mixed $value): bool
    {
        return $value === null || self::isId($value);
    }

    private static function isId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{32}$/D', $value) === 1;
    }
}
