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

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Single write path for setup templates (own ones; built-in rows are
 * read-only). The stored blueprint is always the normalized
 * Blueprint::toArray() of the validated input, never the raw input. Setups
 * keep their own blueprint copy; deleting a template only detaches them
 * (template_id ON DELETE SET NULL). Export/import use a versioned JSON
 * document; an import never overwrites and renames a colliding technical name
 * to `-2`, `-3`, ...
 */
final class TemplateConfigurator
{
    public const FORMAT = 'muckisafe-setup-template';
    public const FORMAT_VERSION = 1;
    public const DESCRIPTION_MAX_LENGTH = 2000;

    private const TABLE = 'muwa_agent_setup_template';
    private const NAME_MAX_LENGTH = 64;
    private const DOCUMENT_KEYS = ['format', 'version', 'technicalName', 'label', 'description', 'blueprint'];
    private const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    public function __construct(
        private readonly Connection $connection,
        private readonly BlueprintValidator $validator
    ) {
    }

    /**
     * Creates (`$id` null) or updates an own template; returns its id.
     *
     * @param array<mixed> $blueprint
     */
    public function save(?string $id, string $technicalName, string $label, ?string $description, array $blueprint): string
    {
        return $this->connection->transactional(function () use ($id, $technicalName, $label, $description, $blueprint): string {
            if ($id !== null) {
                $this->loadOwn($id);
            }
            $this->assertTechnicalName($technicalName, $id);
            $this->assertText($label, $description);

            return $this->write($id, $technicalName, $label, $description, $this->normalize($blueprint));
        });
    }

    /** Copies any template (also a built-in one) into a new own template. */
    public function duplicate(string $id, string $technicalName, string $label): string
    {
        return $this->connection->transactional(function () use ($id, $technicalName, $label): string {
            $source = $this->load($id);
            $this->assertTechnicalName($technicalName, null);
            $this->assertText($label, $source['description']);

            return $this->write(null, $technicalName, $label, $source['description'], $this->normalize($source['blueprint']));
        });
    }

    public function delete(string $id): void
    {
        $this->connection->transactional(function () use ($id): void {
            $this->loadOwn($id);
            $this->connection->delete(self::TABLE, ['id' => Uuid::fromHexToBytes($id)]);
        });
    }

    /** @return array{format: string, version: int, technicalName: string, label: string, description: string|null, blueprint: array<mixed>} */
    public function export(string $id): array
    {
        $row = $this->load($id);

        return [
            'format' => self::FORMAT,
            'version' => self::FORMAT_VERSION,
            'technicalName' => $row['technicalName'],
            'label' => $row['label'],
            'description' => $row['description'],
            'blueprint' => $row['blueprint'],
        ];
    }

    /** @param array<mixed> $document */
    public function import(array $document): string
    {
        $this->assertDocument($document);
        $blueprint = $this->normalize($document['blueprint']);
        $label = $document['label'];
        $description = $document['description'];
        $technicalName = $document['technicalName'];
        $this->assertText($label, $description);
        if (!PolicyRules::isAlias($technicalName)) {
            throw SetupException::invalidValues(['technicalName']);
        }

        return $this->connection->transactional(
            fn (): string => $this->write(null, $this->freeName($technicalName), $label, $description, $blueprint)
        );
    }

    /**
     * @param array<mixed> $document
     * @phpstan-assert array{format: string, version: int, technicalName: string, label: string, description: string|null, blueprint: array<mixed>} $document
     */
    private function assertDocument(array $document): void
    {
        $fields = array_map('strval', array_keys(array_diff_key($document, array_flip(self::DOCUMENT_KEYS))));
        if ($fields === []) {
            $fields = $this->documentErrors($document);
        }
        if ($fields !== []) {
            throw SetupException::invalidValues($fields);
        }
    }

    /**
     * @param array<mixed> $document
     * @return list<string>
     */
    private function documentErrors(array $document): array
    {
        $errors = [];
        if (($document['format'] ?? null) !== self::FORMAT) {
            $errors[] = 'format';
        }
        if (($document['version'] ?? null) !== self::FORMAT_VERSION) {
            $errors[] = 'version';
        }
        foreach (['technicalName', 'label'] as $key) {
            if (!is_string($document[$key] ?? null)) {
                $errors[] = $key;
            }
        }
        if (!array_key_exists('description', $document) || !($document['description'] === null || is_string($document['description']))) {
            $errors[] = 'description';
        }
        if (!is_array($document['blueprint'] ?? null)) {
            $errors[] = 'blueprint';
        }

        return $errors;
    }

    /**
     * @param array<mixed> $blueprint
     * @return array<mixed>
     */
    private function normalize(array $blueprint): array
    {
        return $this->validator->validate($blueprint)->toArray();
    }

    private function assertTechnicalName(string $technicalName, ?string $ownId): void
    {
        if (!PolicyRules::isAlias($technicalName)) {
            throw SetupException::invalidValues(['technicalName']);
        }
        $other = $this->connection->fetchOne(
            'SELECT LOWER(HEX(`id`)) FROM `' . self::TABLE . '` WHERE `technical_name` = :name',
            ['name' => $technicalName]
        );
        if ($other !== false && $other !== $ownId) {
            throw SetupException::invalidValues(['technicalName']);
        }
    }

    private function assertText(string $label, ?string $description): void
    {
        $errors = [];
        if (trim($label) === '' || mb_strlen($label) > BlueprintValidator::LABEL_MAX_LENGTH || preg_match('/[[:cntrl:]]/u', $label) !== 0) {
            $errors[] = 'label';
        }
        if ($description !== null && (mb_strlen($description) > self::DESCRIPTION_MAX_LENGTH || preg_match('/[^\P{Cc}\n]/u', $description) !== 0)) {
            $errors[] = 'description';
        }
        if ($errors !== []) {
            throw SetupException::invalidValues($errors);
        }
    }

    /** First free name: the wanted one, else `base-2`, `base-3`, ... (base truncated to fit). */
    private function freeName(string $wanted): string
    {
        $taken = array_flip($this->connection->fetchFirstColumn('SELECT `technical_name` FROM `' . self::TABLE . '` FOR UPDATE'));
        $name = $wanted;
        for ($counter = 2; isset($taken[$name]); ++$counter) {
            $suffix = '-' . $counter;
            $name = rtrim(substr($wanted, 0, self::NAME_MAX_LENGTH - strlen($suffix)), '-') . $suffix;
        }

        return $name;
    }

    /** @param array<mixed> $blueprint normalized */
    private function write(?string $id, string $technicalName, string $label, ?string $description, array $blueprint): string
    {
        $now = (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT);
        $row = [
            'technical_name' => $technicalName,
            'label' => $label,
            'description' => $description,
            'blueprint' => json_encode($blueprint, self::JSON_FLAGS),
        ];
        if ($id !== null) {
            $this->connection->update(self::TABLE, $row + ['updated_at' => $now], ['id' => Uuid::fromHexToBytes($id)]);

            return $id;
        }
        $id = Uuid::randomHex();
        $this->connection->insert(self::TABLE, $row + ['id' => Uuid::fromHexToBytes($id), 'built_in' => 0, 'created_at' => $now]);

        return $id;
    }

    /** @return array{id: string, technicalName: string, label: string, description: string|null, builtIn: bool, blueprint: array<mixed>} */
    private function loadOwn(string $id): array
    {
        $row = $this->load($id);
        if ($row['builtIn']) {
            throw new SetupException(SetupException::TEMPLATE_READ_ONLY, 'Built-in templates cannot be changed or deleted.');
        }

        return $row;
    }

    /** @return array{id: string, technicalName: string, label: string, description: string|null, builtIn: bool, blueprint: array<mixed>} */
    private function load(string $id): array
    {
        $row = preg_match('/^[0-9a-f]{32}$/D', $id) !== 1 ? false : $this->connection->fetchAssociative(
            'SELECT `technical_name`, `label`, `description`, `built_in`, `blueprint` FROM `' . self::TABLE . '` WHERE `id` = UNHEX(:id) FOR UPDATE',
            ['id' => $id]
        );
        if ($row === false) {
            throw new SetupException(SetupException::TEMPLATE_NOT_FOUND, 'The template does not exist.');
        }
        $blueprint = json_decode((string) $row['blueprint'], true, 512, JSON_THROW_ON_ERROR);

        return [
            'id' => $id,
            'technicalName' => (string) $row['technical_name'],
            'label' => (string) $row['label'],
            'description' => $row['description'] === null ? null : (string) $row['description'],
            'builtIn' => (int) $row['built_in'] === 1,
            'blueprint' => is_array($blueprint) ? $blueprint : [],
        ];
    }
}
