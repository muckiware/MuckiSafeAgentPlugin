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

require_once dirname(__DIR__, 4) . '/src/Migration/Migration1795478400CreateRollbackState.php';

use Doctrine\DBAL\Connection;
use MuckiSafeAgentPlugin\Migration\Migration1795478400CreateRollbackState;
use MuckiSafeAgentPlugin\Service\Setup\ReadModeResolver;
use MuckiSafeAgentPlugin\Service\Setup\SetupConfigurator;
use MuckiSafeAgentPlugin\Service\Setup\SetupDraft;
use MuckiSafeAgentPlugin\tests\Integration\Migration\SetupTables;
use MuckiSafeAgentPlugin\tests\Support\HostEnvironmentFiles;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Shared fixtures of the setup service integration tests (Task 11): fresh
 * setup and agent tables, a Facility repository, an agent host offering every
 * generated primitive and the container's configurator with a fake container
 * environment. Uses KernelTestBehaviour of the test class.
 */
trait SetupFixtures
{
    private Connection $connection;
    private string $repositoryId;
    private string $hostId;
    /** @var list<string> */
    private array $facilityRepositoryIds = [];
    /** @var list<HostEnvironmentFiles> */
    private array $environments = [];

    private function setUpSetupFixtures(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        SetupTables::drop($connection);
        $this->dropAgentSchema();
        SetupTables::restore($connection);
        (new Migration1795478400CreateRollbackState())->update($connection);
        $this->repositoryId = $this->insertFacilityRepository();
        $this->hostId = $this->insertHost();
    }

    private function tearDownSetupFixtures(): void
    {
        foreach ($this->environments as $environment) {
            $environment->remove();
        }
        SetupTables::drop($this->connection);
        $this->dropAgentSchema();
        foreach ($this->facilityRepositoryIds as $id) {
            $this->connection->executeStatement('DELETE FROM `muwa_backup_repository` WHERE `id` = UNHEX(:id)', ['id' => $id]);
        }
    }

    /**
     * @param array<string, mixed> $overrides
     * @param array<string, mixed> $values
     */
    private function draft(string $template, array $overrides = [], array $values = []): SetupDraft
    {
        $root = dirname(__DIR__, 4);
        $input = json_decode((string) file_get_contents($root . '/tests/Fixtures/setup/' . $template . '/input.json'), true, 64, JSON_THROW_ON_ERROR);
        $file = (string) file_get_contents($root . '/src/Resources/setup-templates/' . $template . '.json');

        return SetupDraft::fromPayload(array_merge([
            'name' => $input['name'],
            'shortName' => $input['shortName'],
            'templateId' => (string) $this->connection->fetchOne(
                'SELECT LOWER(HEX(`id`)) FROM `muwa_agent_setup_template` WHERE `technical_name` = :name',
                ['name' => $template]
            ),
            'blueprint' => json_decode($file, true, 64, JSON_THROW_ON_ERROR)['blueprint'],
            'values' => array_merge($input['values'], $values),
            'options' => $input['options'],
        ], $overrides));
    }

    /** @return array{facilityRepositoryId: string, agentHostId: string} */
    private function hooks(): array
    {
        return ['facilityRepositoryId' => $this->repositoryId, 'agentHostId' => $this->hostId];
    }

    /** The container's configurator with a fake container environment (HostEnvironment constructor seam). */
    private function configuratorIn(HostEnvironmentFiles $environment): SetupConfigurator
    {
        $this->environments[] = $environment;
        $base = self::getContainer()->get(SetupConfigurator::class);
        self::assertInstanceOf(SetupConfigurator::class, $base);
        $property = static fn (string $name): mixed => (new \ReflectionProperty(SetupConfigurator::class, $name))->getValue($base);

        return new SetupConfigurator(
            $this->connection,
            $property('compiler'),
            $property('actions'),
            $property('hooks'),
            $property('builder'),
            new ReadModeResolver($environment->environment()),
            $property('sources')
        );
    }

    /** @return list<array<string, mixed>> */
    private function sourceEntries(): array
    {
        $json = $this->connection->fetchOne('SELECT `backup_paths` FROM `muwa_backup_repository` WHERE `id` = UNHEX(:id)', ['id' => $this->repositoryId]);

        return $json === null || $json === false ? [] : json_decode((string) $json, true, 8, JSON_THROW_ON_ERROR);
    }

    /** Appends a foreign (user-made) backup path entry; returns its id. */
    private function appendForeignSource(string $path): string
    {
        $entries = $this->sourceEntries();
        $id = Uuid::randomHex();
        $entries[] = ['id' => $id, 'isDefault' => false, 'backupPath' => $path, 'compress' => false, 'position' => count($entries)];
        $this->connection->executeStatement(
            'UPDATE `muwa_backup_repository` SET `backup_paths` = :paths WHERE `id` = UNHEX(:id)',
            ['paths' => json_encode($entries, JSON_THROW_ON_ERROR), 'id' => $this->repositoryId]
        );

        return $id;
    }

    /** @return array<string, mixed> */
    private function setupRow(string $id): array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM `muwa_agent_setup` WHERE `id` = UNHEX(:id)', ['id' => $id]);
        self::assertIsArray($row);

        return $row;
    }

    private function actionDefinition(string $id): string
    {
        return (string) $this->connection->fetchOne('SELECT `definition` FROM `muwa_agent_action` WHERE `id` = UNHEX(:id)', ['id' => $id]);
    }

    private function insertFacilityRepository(): string
    {
        $id = Uuid::randomHex();
        $this->connection->insert('muwa_backup_repository', [
            'id' => Uuid::fromHexToBytes($id),
            'name' => 'setup-test-' . $id,
            'type' => 'local',
            'repository_path' => '/tmp/setup-test-' . $id,
            'repository_password' => 'unused',
            'pre_backup_command_type' => 'none',
            'pre_backup_command_arguments' => '',
            'post_backup_command_type' => 'none',
            'post_backup_command_arguments' => '',
            'created_at' => $this->now(),
        ]);
        $this->facilityRepositoryIds[] = $id;

        return $id;
    }

    /** The host offers every primitive the generated setup actions use. */
    private function insertHost(): string
    {
        $capabilities = ['filesystem.acl.revoke'];
        foreach (glob(dirname(__DIR__, 4) . '/tests/Fixtures/setup/*/{pre,post,finally}.json', GLOB_BRACE) ?: [] as $file) {
            preg_match_all('/"primitive":\s*"([^"]+)"/', (string) file_get_contents($file), $matches);
            $capabilities = array_merge($capabilities, $matches[1]);
        }
        $id = Uuid::randomHex();
        $this->connection->insert('muwa_agent_host', [
            'id' => Uuid::fromHexToBytes($id),
            'name' => 'setup-host',
            'enabled' => 1,
            'key_id' => 'setup-' . $id,
            'secret_ciphertext' => random_bytes(32),
            'secret_nonce' => random_bytes(24),
            'secret_key_version' => 1,
            'capabilities' => json_encode(array_values(array_unique($capabilities)), JSON_THROW_ON_ERROR),
            'created_at' => $this->now(),
        ]);

        return $id;
    }

    private function now(): string
    {
        return (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT);
    }

    private function dropAgentSchema(): void
    {
        $this->connection->executeStatement(
            'DROP TABLE IF EXISTS `muwa_agent_rollback`, `muwa_agent_nonce`, `muwa_agent_job`, `muwa_agent_backup_run`, '
            . '`muwa_agent_repository_hook`, `muwa_agent_action`, `muwa_agent_host`'
        );
    }
}
