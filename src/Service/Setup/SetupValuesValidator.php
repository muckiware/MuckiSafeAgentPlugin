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

use MuckiSafeAgentPlugin\Service\Setup\Blueprint\Blueprint;
use MuckiSafeAgentPlugin\Service\Setup\Blueprint\Database;
use MuckiSafeAgentPlugin\Service\Setup\Blueprint\Folder;
use MuckiSafeAgentPlugin\Service\SystemBackup\HostPath;

/**
 * Validates the host values and options a user enters for a Blueprint.
 * Collects all errors (field paths `values.*` / `options.*`) and throws once.
 * Blueprint defaults (defaultUnit, ...) are not injected (the UI pre-fills
 * them); only option defaults are applied.
 */
final class SetupValuesValidator
{
    private const DEFAULT_PRINCIPAL_ID = 33;
    private const DEFAULT_MAX_ENTRIES = 100000;
    private const MAX_ENTRIES_LIMIT = 10000000;
    private const MAX_KEEP = 10000;
    private const DEFAULT_MAX_BYTES = 21474836480;
    private const MAX_BYTES = 1099511627776;
    private const MIN_TIMEOUT_SECONDS = 45;
    private const MAX_IP_RANGES = 16;
    private const OPTION_KEYS = [
        'keep', 'maximumKeep', 'maximumBytes', 'maxEntries', 'failOnError', 'defaultTimeoutSeconds', 'maxTimeoutSeconds', 'widenMode',
    ];
    private const VALUE_KEYS = [
        'appContainer', 'dbContainer', 'database', 'dbUser', 'unit', 'dumpPath', 'healthUrl', 'allowedIpRanges',
        'folders', 'principalUid', 'principalGid', 'sameHost',
    ];

    /**
     * The read mode is not validated here; it is decided by SetupConfigurator
     * (ReadModeResolver) and only carried into the SetupInput.
     *
     * @param array<mixed> $values
     * @param array<mixed> $options
     */
    public function validate(Blueprint $blueprint, array $values, array $options, ReadMode $readMode): SetupInput
    {
        $errors = [];
        $effective = $this->extendBlueprint($blueprint, $values, $errors);
        $normalizedValues = $this->values($effective, $blueprint, $values, $errors);
        $normalizedOptions = $this->options($effective, $options, $errors);
        if ($errors !== []) {
            throw SetupException::invalidValues(array_values(array_unique($errors)));
        }

        return new SetupInput($effective, $normalizedValues, $normalizedOptions, $readMode);
    }

    /**
     * @param array<mixed> $values
     * @param list<string> $errors
     */
    private function extendBlueprint(Blueprint $blueprint, array $values, array &$errors): Blueprint
    {
        $folders = $blueprint->folders;
        $input = $values['folders'] ?? null;
        if (!is_array($input)) {
            return $blueprint;
        }
        foreach ($input as $rawKey => $entry) {
            $key = (string) $rawKey;
            if ($blueprint->folder($key) !== null) {
                continue;
            }
            if (!$blueprint->foldersExtendable || !PolicyRules::isFolderKey($key)) {
                $errors[] = 'values.folders.' . $key;
                continue;
            }
            $label = is_array($entry) ? ($entry['label'] ?? null) : null;
            if (!is_string($label) || !self::isLabel($label)) {
                $errors[] = 'values.folders.' . $key . '.label';
                continue;
            }
            $folders[] = new Folder($key, $label, true, true, [], false);
        }

        return $folders === $blueprint->folders ? $blueprint : new Blueprint(
            $blueprint->version,
            $blueprint->runtime,
            $blueprint->database,
            $blueprint->containerCommand,
            $folders,
            $blueprint->foldersExtendable,
            $blueprint->healthCheck,
            $blueprint->notice
        );
    }

    /**
     * @param array<mixed> $values
     * @param list<string> $errors
     * @return array<string, mixed>
     */
    private function values(Blueprint $effective, Blueprint $original, array $values, array &$errors): array
    {
        foreach (array_keys($values) as $name) {
            if (!in_array($name, self::VALUE_KEYS, true)) {
                $errors[] = 'values.' . $name;
            }
        }
        $normalized = [];
        foreach ($this->stringRules($effective) as $name => [$needed, $valid]) {
            $this->stringValue($normalized, $values, $name, $needed, $valid, $errors);
        }
        $this->ipRanges($normalized, $values, $effective->healthCheck !== null, $errors);
        $normalized['folders'] = $this->folderPaths($effective, $original, $values, $errors);
        foreach (['principalUid', 'principalGid'] as $name) {
            $normalized[$name] = $this->principal($values, $name, $errors);
        }
        $sameHost = $values['sameHost'] ?? false;
        if (!is_bool($sameHost)) {
            $errors[] = 'values.sameHost';
        }
        $normalized['sameHost'] = $sameHost === true;

        return $normalized;
    }

    /** @return array<string, array{bool, \Closure(string): bool}> */
    private function stringRules(Blueprint $blueprint): array
    {
        $database = $blueprint->database;
        $identifier = static fn (string $value): bool => preg_match(BlueprintValidator::DATABASE_IDENTIFIER_PATTERN, $value) === 1;

        return [
            'appContainer' => [$blueprint->containerCommand !== null || $blueprint->runtime->stopsContainer(), PolicyRules::isContainerName(...)],
            'dbContainer' => [$database->hasDump(), PolicyRules::isContainerName(...)],
            'database' => [$database->hasDump(), $identifier],
            'dbUser' => [$database->engine === Database::ENGINE_POSTGRESQL, $identifier],
            'unit' => [$blueprint->runtime->isSystemd(), PolicyRules::isUnit(...)],
            'dumpPath' => [($database->dumpLocation['kind'] ?? null) === Database::DUMP_OWN, self::isHostPath(...)],
            'healthUrl' => [$blueprint->healthCheck !== null, PolicyRules::isProbeUrl(...)],
        ];
    }

    /**
     * @param array<string, mixed> $normalized
     * @param array<mixed> $values
     * @param \Closure(string): bool $valid
     * @param list<string> $errors
     */
    private function stringValue(array &$normalized, array $values, string $name, bool $needed, \Closure $valid, array &$errors): void
    {
        if (!array_key_exists($name, $values)) {
            if ($needed) {
                $errors[] = 'values.' . $name;
            }

            return;
        }
        if (!$needed || !is_string($values[$name]) || !$valid($values[$name])) {
            $errors[] = 'values.' . $name;

            return;
        }
        $normalized[$name] = $values[$name];
    }

    /**
     * @param array<string, mixed> $normalized
     * @param array<mixed> $values
     * @param list<string> $errors
     */
    private function ipRanges(array &$normalized, array $values, bool $needed, array &$errors): void
    {
        $present = array_key_exists('allowedIpRanges', $values);
        if (!$present) {
            if ($needed) {
                $errors[] = 'values.allowedIpRanges';
            }

            return;
        }
        $ranges = $values['allowedIpRanges'];
        if (!$needed || !is_array($ranges) || !array_is_list($ranges) || $ranges === [] || count($ranges) > self::MAX_IP_RANGES) {
            $errors[] = 'values.allowedIpRanges';

            return;
        }
        foreach ($ranges as $range) {
            if (!is_string($range) || !PolicyRules::isCanonicalCidr($range)) {
                $errors[] = 'values.allowedIpRanges';

                return;
            }
        }
        $normalized['allowedIpRanges'] = $ranges;
    }

    /**
     * @param array<mixed> $values
     * @param list<string> $errors
     * @return array<string, array{path: string}>
     */
    private function folderPaths(Blueprint $effective, Blueprint $original, array $values, array &$errors): array
    {
        $input = $values['folders'] ?? [];
        if (!is_array($input)) {
            $errors[] = 'values.folders';

            return [];
        }
        $paths = [];
        foreach ($effective->folders as $folder) {
            $entry = $input[$folder->key] ?? null;
            $path = is_array($entry) ? ($entry['path'] ?? null) : null;
            if (!is_string($path) || !self::isHostPath($path)) {
                $errors[] = 'values.folders.' . $folder->key . '.path';
                continue;
            }
            $allowed = $original->folder($folder->key) === null ? ['path', 'label'] : ['path'];
            foreach (array_diff(array_map('strval', array_keys((array) $entry)), $allowed) as $extra) {
                $errors[] = 'values.folders.' . $folder->key . '.' . $extra;
            }
            $paths[$folder->key] = ['path' => $path];
        }

        return $paths;
    }

    /**
     * @param array<mixed> $values
     * @param list<string> $errors
     */
    private function principal(array $values, string $name, array &$errors): int
    {
        $value = $values[$name] ?? self::DEFAULT_PRINCIPAL_ID;
        if (!is_int($value) || !PolicyRules::isUnprivilegedId($value)) {
            $errors[] = 'values.' . $name;

            return self::DEFAULT_PRINCIPAL_ID;
        }

        return $value;
    }

    /**
     * @param array<mixed> $options
     * @param list<string> $errors
     * @return array<string, mixed>
     */
    private function options(Blueprint $effective, array $options, array &$errors): array
    {
        foreach (array_keys($options) as $name) {
            if (!in_array($name, self::OPTION_KEYS, true)) {
                $errors[] = 'options.' . $name;
            }
        }
        $keep = $this->intOption($options, 'keep', 10, 1, self::MAX_KEEP, $errors);
        $maximumKeep = $this->intOption($options, 'maximumKeep', 10, 1, self::MAX_KEEP, $errors);
        if ($keep !== null && $maximumKeep !== null && $keep > $maximumKeep) {
            $errors[] = 'options.keep';
        }
        $default = $this->intOption($options, 'defaultTimeoutSeconds', 600, self::MIN_TIMEOUT_SECONDS, PolicyRules::MAX_TIMEOUT_SECONDS, $errors);
        $maxTimeout = $this->intOption($options, 'maxTimeoutSeconds', PolicyRules::MAX_TIMEOUT_SECONDS, self::MIN_TIMEOUT_SECONDS, PolicyRules::MAX_TIMEOUT_SECONDS, $errors);
        if ($default !== null && $maxTimeout !== null && $maxTimeout < $default) {
            $errors[] = 'options.maxTimeoutSeconds';
        }
        $failOnError = $options['failOnError'] ?? true;
        if (!is_bool($failOnError)) {
            $errors[] = 'options.failOnError';
        }

        return [
            'keep' => $keep,
            'maximumKeep' => $maximumKeep,
            'maximumBytes' => $this->intOption($options, 'maximumBytes', self::DEFAULT_MAX_BYTES, 1, self::MAX_BYTES, $errors),
            'maxEntries' => $this->maxEntries($effective, $options, $errors),
            'failOnError' => $failOnError === true,
            'defaultTimeoutSeconds' => $default,
            'maxTimeoutSeconds' => $maxTimeout,
            'widenMode' => $this->widenMode($effective, $options, $errors),
        ];
    }

    /**
     * @param array<mixed> $options
     * @param list<string> $errors
     */
    private function intOption(array $options, string $name, ?int $default, int $minimum, int $maximum, array &$errors): ?int
    {
        $value = array_key_exists($name, $options) ? $options[$name] : $default;
        if (!is_int($value) || $value < $minimum || $value > $maximum) {
            $errors[] = 'options.' . $name;

            return null;
        }

        return $value;
    }

    /**
     * @param array<mixed> $options
     * @param list<string> $errors
     * @return array<string, int>
     */
    private function maxEntries(Blueprint $effective, array $options, array &$errors): array
    {
        $input = $options['maxEntries'] ?? [];
        if (!is_array($input)) {
            $errors[] = 'options.maxEntries';

            return [];
        }
        foreach ($input as $key => $value) {
            if ($effective->folder((string) $key) === null || !is_int($value) || $value < 1 || $value > self::MAX_ENTRIES_LIMIT) {
                $errors[] = 'options.maxEntries.' . $key;
            }
        }
        $entries = [];
        foreach ($effective->folders as $folder) {
            $value = $input[$folder->key] ?? self::DEFAULT_MAX_ENTRIES;
            $entries[$folder->key] = is_int($value) ? $value : self::DEFAULT_MAX_ENTRIES;
        }

        return $entries;
    }

    /**
     * Spec 5.6: per folder opt-in to widen the visible mode in acl.read.
     * Missing folders are false; stored in every read mode, only ReadMode::Acl
     * uses it.
     *
     * @param array<mixed> $options
     * @param list<string> $errors
     * @return array<string, bool>
     */
    private function widenMode(Blueprint $effective, array $options, array &$errors): array
    {
        $input = $options['widenMode'] ?? [];
        if (!is_array($input)) {
            $errors[] = 'options.widenMode';

            return [];
        }
        foreach ($input as $key => $value) {
            if ($effective->folder((string) $key) === null || !is_bool($value)) {
                $errors[] = 'options.widenMode.' . $key;
            }
        }
        $flags = [];
        foreach ($effective->folders as $folder) {
            $flags[$folder->key] = ($input[$folder->key] ?? false) === true;
        }

        return $flags;
    }

    /**
     * A clean absolute path that HostPath::normalize() accepts (at most 255
     * bytes), so a capability setup can always write it as /host source.
     */
    private static function isHostPath(string $path): bool
    {
        return PolicyRules::isCleanAbsolutePath($path) && strlen($path) <= HostPath::MAX_LENGTH;
    }

    private static function isLabel(string $label): bool
    {
        return trim($label) !== '' && mb_check_encoding($label, 'UTF-8') && mb_strlen($label) <= BlueprintValidator::LABEL_MAX_LENGTH
            && preg_match('/[\x00-\x1f\x7f]/', $label) !== 1;
    }
}
