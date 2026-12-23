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
namespace MuckiSafeAgentPlugin\Service\Action;

use MuckiSafeAgentPlugin\Service\Setup\SetupException;

/**
 * "Leserechte jetzt setzen" of a manually created action: turns the grants
 * chosen in the dialog (pre-filled from the action's own acl.read steps,
 * editable by the user) into a DSL-v1 definition that only consists of
 * `filesystem.acl.read` steps. The aliases must exist in the manually
 * maintained host policy; the agent rejects unknown ones (policy_rejected).
 */
final class ReadAccessDefinitionBuilder
{
    public const MAX_GRANTS = 50;
    private const ALIAS_PATTERN = '/^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/D';
    private const ALIAS_MAX_LENGTH = 64;
    private const RELATIVE_PATH_MAX_LENGTH = 4096;
    private const GRANT_KEYS = ['pathAlias', 'principalAlias', 'relativePath', 'widenMode'];

    /**
     * @param mixed $grants list of {pathAlias, principalAlias, relativePath?, widenMode?}
     *
     * @throws SetupException invalid_values naming the rejected fields (`grants.<n>.<field>`)
     */
    public function build(mixed $grants): string
    {
        if (!is_array($grants) || !array_is_list($grants) || $grants === [] || count($grants) > self::MAX_GRANTS) {
            throw SetupException::invalidValues(['grants']);
        }
        $steps = [];
        $fields = [];
        foreach ($grants as $index => $grant) {
            $step = $this->step($grant, 'grants.' . $index, $fields);
            if ($step !== null) {
                $steps[$this->identity($step)] = $step;
            }
        }
        if ($fields !== []) {
            throw SetupException::invalidValues($fields);
        }

        return json_encode(['version' => 1, 'steps' => array_values($steps)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param list<string> $fields collects the rejected field paths
     *
     * @return array<string, mixed>|null
     */
    private function step(mixed $grant, string $prefix, array &$fields): ?array
    {
        if (!is_array($grant) || array_diff(array_keys($grant), self::GRANT_KEYS) !== []) {
            $fields[] = $prefix;

            return null;
        }
        $step = ['primitive' => 'filesystem.acl.read'];
        foreach (['pathAlias', 'principalAlias'] as $key) {
            if (!self::isAlias($grant[$key] ?? null)) {
                $fields[] = $prefix . '.' . $key;
                continue;
            }
            $step[$key] = $grant[$key];
        }
        $relativePath = $grant['relativePath'] ?? null;
        if ($relativePath !== null && $relativePath !== '') {
            self::isRelativePath($relativePath) ? $step['relativePath'] = $relativePath : $fields[] = $prefix . '.relativePath';
        }
        $widenMode = $grant['widenMode'] ?? false;
        if (!is_bool($widenMode)) {
            $fields[] = $prefix . '.widenMode';
        } elseif ($widenMode) {
            $step['widenMode'] = true;
        }

        return $step;
    }

    /**
     * Same grant twice in the dialog: one step is enough.
     *
     * @param array<string, mixed> $step
     */
    private function identity(array $step): string
    {
        return json_encode($step, JSON_THROW_ON_ERROR);
    }

    private static function isAlias(mixed $value): bool
    {
        return is_string($value) && strlen($value) <= self::ALIAS_MAX_LENGTH && preg_match(self::ALIAS_PATTERN, $value) === 1;
    }

    /** Mirrors ActionDefinitionValidator::relativePath(); the configurator validates the result again. */
    private static function isRelativePath(mixed $value): bool
    {
        if (!is_string($value) || strlen($value) > self::RELATIVE_PATH_MAX_LENGTH || preg_match('//u', $value) !== 1) {
            return false;
        }
        if (str_starts_with($value, '/') || str_contains($value, '\\') || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
            return false;
        }

        if ($value === '.') {
            return true;
        }

        return array_intersect(explode('/', $value), ['', '.', '..']) === [];
    }
}
