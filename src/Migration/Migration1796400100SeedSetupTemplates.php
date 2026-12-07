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
namespace MuckiSafeAgentPlugin\Migration;

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Migration\MigrationStep;

/**
 * Seeds the built-in setup templates from src/Resources/setup-templates.
 * Upsert per technical_name (file base name); only rows with built_in = 1 are
 * overwritten, a user template with the same name stays untouched. Later
 * template changes ship as a new migration calling seed() again.
 */
final class Migration1796400100SeedSetupTemplates extends MigrationStep
{
    private const TABLE = 'muwa_agent_setup_template';

    public function getCreationTimestamp(): int
    {
        return 1796400100;
    }

    public function update(Connection $connection): void
    {
        self::seed($connection);
    }

    public function updateDestructive(Connection $connection): void
    {
    }

    public static function seed(Connection $connection): void
    {
        $now = (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT);
        $files = glob(dirname(__DIR__) . '/Resources/setup-templates/*.json') ?: [];
        sort($files);
        foreach ($files as $file) {
            $template = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            self::upsert($connection, basename($file, '.json'), $template, $now);
        }
    }

    /**
     * @param array<string, mixed> $template
     */
    private static function upsert(Connection $connection, string $name, array $template, string $now): void
    {
        $values = [
            'label' => (string) $template['label'],
            'description' => isset($template['description']) ? (string) $template['description'] : null,
            'blueprint' => json_encode($template['blueprint'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
        $existing = $connection->fetchAssociative(
            'SELECT `built_in` FROM `' . self::TABLE . '` WHERE `technical_name` = :name',
            ['name' => $name]
        );
        if ($existing === false) {
            $connection->insert(self::TABLE, $values + [
                'id' => random_bytes(16),
                'technical_name' => $name,
                'built_in' => 1,
                'created_at' => $now,
            ]);

            return;
        }
        if ((int) $existing['built_in'] !== 1) {
            return;
        }
        $connection->update(self::TABLE, $values + ['updated_at' => $now], ['technical_name' => $name, 'built_in' => 1]);
    }
}
