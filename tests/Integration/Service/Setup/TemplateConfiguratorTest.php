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
namespace MuckiSafeAgentPlugin\tests\Integration\Service\Setup;

use Doctrine\DBAL\Connection;
use MuckiSafeAgentPlugin\Service\Setup\SetupException;
use MuckiSafeAgentPlugin\Service\Setup\TemplateConfigurator;
use MuckiSafeAgentPlugin\tests\Integration\Migration\SetupTables;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Task 8: own templates are created, duplicated, deleted and exchanged as
 * JSON documents; built-in templates are read-only.
 */
final class TemplateConfiguratorTest extends TestCase
{
    use KernelTestBehaviour;

    private const PLUGIN_ROOT = __DIR__ . '/../../../..';

    private Connection $connection;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        SetupTables::drop($connection);
        SetupTables::restore($connection);
    }

    protected function tearDown(): void
    {
        SetupTables::drop($this->connection);
    }

    public function testCannotEditOrDeleteBuiltIn(): void
    {
        $id = $this->templateId('nextcloud');
        $before = $this->row($id);

        $this->assertSetupException(SetupException::TEMPLATE_READ_ONLY, [], fn () => $this->configurator()->save($id, 'nextcloud', 'Changed', null, $this->blueprint('nextcloud')));
        $this->assertSetupException(SetupException::TEMPLATE_READ_ONLY, [], fn () => $this->configurator()->delete($id));
        self::assertSame($before, $this->row($id));
    }

    public function testDuplicateBuiltInIsEditable(): void
    {
        $builtIn = $this->templateId('nextcloud');
        $copy = $this->configurator()->duplicate($builtIn, 'my-nextcloud', 'My Nextcloud');

        $row = $this->row($copy);
        self::assertSame('0', (string) $row['built_in']);
        self::assertSame('my-nextcloud', $row['technical_name']);
        self::assertSame('My Nextcloud', $row['label']);
        self::assertSame($this->row($builtIn)['description'], $row['description']);
        self::assertSame($copy, $this->configurator()->save($copy, 'my-nextcloud', 'Renamed', "Line 1\nLine 2", $this->blueprint('nextcloud')));
        self::assertSame('Renamed', $this->row($copy)['label']);
        $this->configurator()->delete($copy);
        self::assertFalse($this->connection->fetchOne('SELECT 1 FROM `muwa_agent_setup_template` WHERE `id` = UNHEX(:id)', ['id' => $copy]));
    }

    public function testSaveValidatesInputAndStoresNormalizedBlueprint(): void
    {
        $blueprint = $this->blueprint('nextcloud');
        $id = $this->configurator()->save(null, 'own-one', 'Own one', null, $blueprint);
        self::assertFalse($this->configurator()->save($id, 'own-one', 'Own one', null, $blueprint) === '');

        $this->assertSetupException(SetupException::INVALID_VALUES, ['technicalName'], fn () => $this->configurator()->save(null, 'Bad Name', 'x', null, $blueprint));
        $this->assertSetupException(SetupException::INVALID_VALUES, ['technicalName'], fn () => $this->configurator()->save(null, 'nextcloud', 'x', null, $blueprint));
        $this->assertSetupException(SetupException::INVALID_VALUES, ['label'], fn () => $this->configurator()->save(null, 'other', "  \t", null, $blueprint));
        $this->assertSetupException(SetupException::INVALID_VALUES, ['label'], fn () => $this->configurator()->save(null, 'other', "a\nb", null, $blueprint));
        $this->assertSetupException(SetupException::INVALID_VALUES, ['label'], fn () => $this->configurator()->save(null, 'other', str_repeat('a', 256), null, $blueprint));
        $this->assertSetupException(SetupException::INVALID_VALUES, ['description'], fn () => $this->configurator()->save(null, 'other', 'x', "a\x07b", $blueprint));
        $this->assertSetupException(SetupException::INVALID_VALUES, ['description'], fn () => $this->configurator()->save(null, 'other', 'x', str_repeat('a', 2001), $blueprint));
        $this->assertSetupException(SetupException::INVALID_BLUEPRINT, ['version'], fn () => $this->configurator()->save(null, 'other', 'x', null, ['version' => 2] + $blueprint));
        $this->assertSetupException(SetupException::TEMPLATE_NOT_FOUND, [], fn () => $this->configurator()->save(Uuid::randomHex(), 'other', 'x', null, $blueprint));
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT COUNT(*) FROM `muwa_agent_setup_template` WHERE `built_in` = 0"));
    }

    public function testExportImportRoundTrip(): void
    {
        $id = $this->templateId('bitwarden');
        $document = $this->configurator()->export($id);

        self::assertSame(['format', 'version', 'technicalName', 'label', 'description', 'blueprint'], array_keys($document));
        self::assertSame('muckisafe-setup-template', $document['format']);
        self::assertSame(1, $document['version']);
        self::assertSame('bitwarden', $document['technicalName']);

        $imported = $this->configurator()->import($document);
        $row = $this->row($imported);
        self::assertSame('0', (string) $row['built_in']);
        self::assertSame('bitwarden-2', $row['technical_name']);
        self::assertSame($document['label'], $row['label']);
        self::assertSame($document['blueprint'], json_decode((string) $row['blueprint'], true));
        $second = $this->configurator()->export($imported);
        self::assertSame(['technicalName' => 'bitwarden-2'] + $second, ['technicalName' => 'bitwarden-2'] + array_replace($document, ['technicalName' => 'bitwarden-2']));
    }

    public function testImportRejectsInvalidBlueprint(): void
    {
        $document = $this->configurator()->export($this->templateId('bitwarden'));
        $count = (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `muwa_agent_setup_template`');

        $shell = $document;
        $shell['blueprint']['containerCommand']['argv'][0] = 'bash';
        $this->assertSetupException(SetupException::INVALID_BLUEPRINT, ['containerCommand.argv'], fn () => $this->configurator()->import($shell));

        $unknown = $document;
        $unknown['blueprint']['unknownKey'] = true;
        $this->assertSetupException(SetupException::INVALID_BLUEPRINT, ['unknownKey'], fn () => $this->configurator()->import($unknown));

        $extra = $document + ['extra' => 1];
        $this->assertSetupException(SetupException::INVALID_VALUES, ['extra'], fn () => $this->configurator()->import($extra));
        $this->assertSetupException(SetupException::INVALID_VALUES, ['format'], fn () => $this->configurator()->import(['format' => 'other'] + $document));
        $this->assertSetupException(SetupException::INVALID_VALUES, ['version'], fn () => $this->configurator()->import(['version' => 2] + $document));
        $missing = $document;
        unset($missing['label']);
        $this->assertSetupException(SetupException::INVALID_VALUES, ['label'], fn () => $this->configurator()->import($missing));
        self::assertSame($count, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `muwa_agent_setup_template`'));
    }

    public function testImportRenamesOnCollision(): void
    {
        $document = $this->configurator()->export($this->templateId('nextcloud'));
        $first = $this->configurator()->import($document);
        $second = $this->configurator()->import($document);
        self::assertSame('nextcloud-2', $this->row($first)['technical_name']);
        self::assertSame('nextcloud-3', $this->row($second)['technical_name']);

        $long = str_repeat('a', 64);
        $document['technicalName'] = $long;
        $one = $this->configurator()->import($document);
        $two = $this->configurator()->import($document);
        self::assertSame($long, $this->row($one)['technical_name']);
        self::assertSame(str_repeat('a', 62) . '-2', $this->row($two)['technical_name']);
    }

    public function testDeleteKeepsSetupCopy(): void
    {
        $template = $this->configurator()->duplicate($this->templateId('nextcloud'), 'to-delete', 'To delete');
        $setupId = Uuid::randomHex();
        $blueprint = (string) $this->row($template)['blueprint'];
        $this->connection->executeStatement(
            'INSERT INTO `muwa_agent_setup` (`id`, `name`, `short_name`, `template_id`, `blueprint`, `values`, `options`, `action_ids`, `hook_ids`, `created_at`) '
            . "VALUES (UNHEX(:id), 'S', 's', UNHEX(:template), :blueprint, '{}', '{}', '{}', '{}', :now)",
            ['id' => $setupId, 'template' => $template, 'blueprint' => $blueprint, 'now' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT)]
        );

        $this->configurator()->delete($template);

        $setup = $this->connection->fetchAssociative('SELECT `template_id`, `blueprint` FROM `muwa_agent_setup` WHERE `id` = UNHEX(:id)', ['id' => $setupId]);
        self::assertIsArray($setup);
        self::assertNull($setup['template_id']);
        self::assertSame(json_decode($blueprint, true), json_decode((string) $setup['blueprint'], true));
    }

    /**
     * @param list<string> $fields
     * @param callable(): mixed $call
     */
    private function assertSetupException(string $code, array $fields, callable $call): void
    {
        try {
            $call();
            self::fail('Expected SetupException ' . $code . '.');
        } catch (SetupException $exception) {
            self::assertSame($code, $exception->errorCode);
            self::assertSame($fields, $exception->fields);
        }
    }

    /** @return array<mixed> */
    private function blueprint(string $template): array
    {
        $file = (string) file_get_contents(self::PLUGIN_ROOT . '/src/Resources/setup-templates/' . $template . '.json');

        return json_decode($file, true, 64, JSON_THROW_ON_ERROR)['blueprint'];
    }

    /** @return array<string, mixed> */
    private function row(string $id): array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM `muwa_agent_setup_template` WHERE `id` = UNHEX(:id)', ['id' => $id]);
        self::assertIsArray($row);

        return $row;
    }

    private function templateId(string $technicalName): string
    {
        return (string) $this->connection->fetchOne(
            'SELECT LOWER(HEX(`id`)) FROM `muwa_agent_setup_template` WHERE `technical_name` = :name',
            ['name' => $technicalName]
        );
    }

    private function configurator(): TemplateConfigurator
    {
        $configurator = self::getContainer()->get(TemplateConfigurator::class);
        self::assertInstanceOf(TemplateConfigurator::class, $configurator);

        return $configurator;
    }
}
