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
namespace MuckiSafeAgentPlugin\tests\Integration\Migration;

require_once dirname(__DIR__, 3) . '/src/Migration/Migration1795132800CreateAgentSchema.php';
require_once dirname(__DIR__, 3) . '/src/Migration/Migration1796400000CreateSetup.php';
require_once dirname(__DIR__, 3) . '/src/Migration/Migration1796400100SeedSetupTemplates.php';
require_once dirname(__DIR__, 3) . '/src/Migration/Migration1798502400AddTimeMachineSetupTemplate.php';


use Doctrine\DBAL\Connection;
use MuckiSafeAgentPlugin\Migration\Migration1795132800CreateAgentSchema;
use MuckiSafeAgentPlugin\Migration\Migration1796400000CreateSetup;
use MuckiSafeAgentPlugin\Migration\Migration1796400100SeedSetupTemplates;
use MuckiSafeAgentPlugin\Migration\Migration1798502400AddTimeMachineSetupTemplate;
use MuckiSafeAgentPlugin\Service\Setup\BlueprintValidator;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;

final class SeedSetupTemplatesTest extends TestCase
{
    use KernelTestBehaviour;

    private const TABLE = 'muwa_agent_setup_template';
    private const NAMES = ['bitwarden', 'database-folders', 'immich', 'jellyfin', 'nextcloud', 'paperless-ngx', 'timemachine'];

    private Connection $connection;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $this->dropTables();
        (new Migration1795132800CreateAgentSchema())->update($this->connection);
        (new Migration1796400000CreateSetup())->update($this->connection);
    }

    protected function tearDown(): void
    {
        $this->dropTables();
    }

    public function testSeedsBuiltInsAndKeepsUserTemplates(): void
    {
        $this->insertTemplate('my-own', 'Mine', 0, '{"keep":"me"}');
        $this->insertTemplate('nextcloud', 'Hacked', 1, '{"old":true}');

        (new Migration1796400100SeedSetupTemplates())->update($this->connection);
        (new Migration1796400100SeedSetupTemplates())->update($this->connection);

        $builtIn = $this->connection->fetchFirstColumn('SELECT `technical_name` FROM `' . self::TABLE . '` WHERE `built_in` = 1 ORDER BY `technical_name`');
        self::assertSame(self::NAMES, $builtIn);
        self::assertSame(8, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `' . self::TABLE . '`'));

        $own = $this->connection->fetchAssociative('SELECT * FROM `' . self::TABLE . '` WHERE `technical_name` = \'my-own\'');
        self::assertIsArray($own);
        self::assertSame('Mine', $own['label']);
        self::assertSame(0, (int) $own['built_in']);
        self::assertSame(['keep' => 'me'], json_decode((string) $own['blueprint'], true));

        $nextcloud = $this->connection->fetchAssociative('SELECT * FROM `' . self::TABLE . '` WHERE `technical_name` = \'nextcloud\'');
        self::assertIsArray($nextcloud);
        self::assertSame('Nextcloud', $nextcloud['label']);
        self::assertNotEmpty($nextcloud['description']);
        $file = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/src/Resources/setup-templates/nextcloud.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertEquals($file['blueprint'], json_decode((string) $nextcloud['blueprint'], true));
    }

    public function testSeededBlueprintsAreValidAndMatchFiles(): void
    {
        (new Migration1796400100SeedSetupTemplates())->update($this->connection);

        foreach (self::NAMES as $name) {
            $file = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/src/Resources/setup-templates/' . $name . '.json'), true, 512, JSON_THROW_ON_ERROR);
            $row = $this->connection->fetchAssociative('SELECT * FROM `' . self::TABLE . '` WHERE `technical_name` = :n', ['n' => $name]);
            self::assertIsArray($row);
            $stored = json_decode((string) $row['blueprint'], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($file['label'], $row['label']);
            self::assertSame($file['description'], $row['description']);
            self::assertEquals($file['blueprint'], $stored);
            (new BlueprintValidator())->validate($stored);
        }
    }

    public function testRerunUpdatesLabelButKeepsIdAndCreatedAt(): void
    {
        (new Migration1796400100SeedSetupTemplates())->update($this->connection);
        $before = $this->connection->fetchAssociative('SELECT `id`, `created_at` FROM `' . self::TABLE . '` WHERE `technical_name` = \'jellyfin\'');
        $this->connection->executeStatement('UPDATE `' . self::TABLE . '` SET `label` = \'Old\' WHERE `technical_name` = \'jellyfin\'');

        Migration1796400100SeedSetupTemplates::seed($this->connection);

        $after = $this->connection->fetchAssociative('SELECT `id`, `created_at`, `label`, `updated_at` FROM `' . self::TABLE . '` WHERE `technical_name` = \'jellyfin\'');
        self::assertIsArray($before);
        self::assertIsArray($after);
        self::assertSame($before['id'], $after['id']);
        self::assertSame($before['created_at'], $after['created_at']);
        self::assertSame('Jellyfin', $after['label']);
        self::assertNotNull($after['updated_at']);
    }

    public function testUpdateAddsTimeMachineOnce(): void
    {
        (new Migration1796400100SeedSetupTemplates())->update($this->connection);
        $this->connection->delete(self::TABLE, ['technical_name' => 'timemachine']);

        (new Migration1798502400AddTimeMachineSetupTemplate())->update($this->connection);
        (new Migration1798502400AddTimeMachineSetupTemplate())->update($this->connection);

        $rows = $this->connection->fetchFirstColumn('SELECT `built_in` FROM `' . self::TABLE . '` WHERE `technical_name` = \'timemachine\'');
        self::assertSame([1], array_map('intval', $rows));
    }

    public function testUpdateKeepsAnOwnTimeMachineTemplate(): void
    {
        $this->insertTemplate('timemachine', 'Mine', 0, '{"keep":"me"}');

        (new Migration1798502400AddTimeMachineSetupTemplate())->update($this->connection);

        $row = $this->connection->fetchAssociative('SELECT `label`, `built_in`, `blueprint` FROM `' . self::TABLE . '` WHERE `technical_name` = \'timemachine\'');
        self::assertIsArray($row);
        self::assertSame('Mine', $row['label']);
        self::assertSame(['keep' => 'me'], json_decode((string) $row['blueprint'], true));
        self::assertSame(0, (int) $row['built_in']);
    }

    private function insertTemplate(string $name, string $label, int $builtIn, string $blueprint): void
    {
        $this->connection->insert(self::TABLE, [
            'id' => random_bytes(16),
            'technical_name' => $name,
            'label' => $label,
            'built_in' => $builtIn,
            'blueprint' => $blueprint,
            'created_at' => '2026-01-01 00:00:00.000',
        ]);
    }

    private function dropTables(): void
    {
        $this->connection->executeStatement('DROP TABLE IF EXISTS `' . Migration1796400000CreateSetup::SETUP_TABLE . '`');
        $this->connection->executeStatement('DROP TABLE IF EXISTS `' . self::TABLE . '`');
    }
}
