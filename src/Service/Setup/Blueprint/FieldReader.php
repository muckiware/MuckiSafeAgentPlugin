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
namespace MuckiSafeAgentPlugin\Service\Setup\Blueprint;

/**
 * Strictly typed reads from decoded JSON that collect the dotted paths of
 * every rejected field instead of failing on the first one. One instance per
 * validation run.
 *
 * @internal
 */
final class FieldReader
{
    /** @var list<string> */
    private array $errors = [];

    public static function path(string $prefix, string|int $key): string
    {
        return $prefix === '' ? (string) $key : $prefix . '.' . $key;
    }

    public function fail(string $path): void
    {
        if (!in_array($path, $this->errors, true)) {
            $this->errors[] = $path;
        }
    }

    /** @return list<string> */
    public function errors(): array
    {
        return $this->errors;
    }

    public function errorCount(): int
    {
        return count($this->errors);
    }

    /**
     * A JSON object; every key outside $allowedKeys is rejected.
     *
     * @param array<mixed> $raw
     * @param list<string> $allowedKeys
     * @return array<mixed>|null
     */
    public function object(array $raw, string|int $key, string $prefix, array $allowedKeys, bool $required = true): ?array
    {
        $path = self::path($prefix, $key);
        if (!array_key_exists($key, $raw)) {
            if ($required) {
                $this->fail($path);
            }

            return null;
        }
        $value = $raw[$key];
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            $this->fail($path);

            return null;
        }
        $this->rejectUnknown($value, $allowedKeys, $path);

        return $value;
    }

    /**
     * @param array<mixed> $data
     * @param list<string> $allowedKeys
     */
    public function rejectUnknown(array $data, array $allowedKeys, string $prefix): void
    {
        foreach (array_keys($data) as $key) {
            if (!in_array($key, $allowedKeys, true)) {
                $this->fail(self::path($prefix, $key));
            }
        }
    }

    /**
     * @param array<mixed> $raw
     * @param \Closure(string): bool $rule
     */
    public function string(array $raw, string $key, string $prefix, \Closure $rule, bool $required = true): ?string
    {
        if (!array_key_exists($key, $raw) && !$required) {
            return null;
        }
        $value = $raw[$key] ?? null;
        if (!is_string($value) || !$rule($value)) {
            $this->fail(self::path($prefix, $key));

            return null;
        }

        return $value;
    }

    /** @param array<mixed> $raw */
    public function bool(array $raw, string $key, string $prefix): ?bool
    {
        $value = $raw[$key] ?? null;
        if (!is_bool($value)) {
            $this->fail(self::path($prefix, $key));

            return null;
        }

        return $value;
    }

    /** @param array<mixed> $raw */
    public function int(array $raw, string $key, string $prefix, int $minimum, int $maximum): ?int
    {
        $value = $raw[$key] ?? null;
        if (!is_int($value) || $value < $minimum || $value > $maximum) {
            $this->fail(self::path($prefix, $key));

            return null;
        }

        return $value;
    }

    /**
     * A JSON array (an empty JSON object decodes the same and is accepted).
     *
     * @param array<mixed> $raw
     * @return list<mixed>|null
     */
    public function list(array $raw, string $key, string $prefix): ?array
    {
        $value = $raw[$key] ?? null;
        if (!is_array($value) || !array_is_list($value)) {
            $this->fail(self::path($prefix, $key));

            return null;
        }

        return $value;
    }

    /**
     * An optional JSON object of free keys, empty when absent.
     *
     * @param array<mixed> $raw
     * @return array<mixed>|null
     */
    public function map(array $raw, string $key, string $prefix): ?array
    {
        if (!array_key_exists($key, $raw)) {
            return [];
        }
        $value = $raw[$key];
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            $this->fail(self::path($prefix, $key));

            return null;
        }

        return $value;
    }
}
