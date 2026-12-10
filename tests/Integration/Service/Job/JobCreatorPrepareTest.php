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
namespace MuckiSafeAgentPlugin\tests\Integration\Service\Job;

require_once dirname(__DIR__, 4) . '/src/Migration/Migration1795132800CreateAgentSchema.php';
require_once dirname(__DIR__, 4) . '/src/Migration/Migration1795478400CreateRollbackState.php';
require_once dirname(__DIR__, 4) . '/src/Migration/Migration1796400000CreateSetup.php';
require_once dirname(__DIR__, 4) . '/src/Migration/Migration1796500000AddPrepareJobs.php';
require_once dirname(__DIR__, 2) . '/Migration/SetupTables.php';

use Doctrine\DBAL\Connection;
use MuckiSafeAgentPlugin\Migration\Migration1795132800CreateAgentSchema;
use MuckiSafeAgentPlugin\Migration\Migration1795478400CreateRollbackState;
use MuckiSafeAgentPlugin\Migration\Migration1796400000CreateSetup;
use MuckiSafeAgentPlugin\Migration\Migration1796500000AddPrepareJobs;
use MuckiSafeAgentPlugin\Service\Action\ActionDefinitionDecoder;
use MuckiSafeAgentPlugin\Service\Action\ActionValidator;
use MuckiSafeAgentPlugin\Service\Job\JobClaimer;
use MuckiSafeAgentPlugin\Service\Job\JobCreator;
use MuckiSafeAgentPlugin\Service\Job\PrepareWindow;
use MuckiSafeAgentPlugin\Service\Protocol\ProtocolSchemaValidator;
use MuckiSafeAgentPlugin\Service\Rollback\RollbackActiveException;
use MuckiSafeAgentPlugin\tests\Integration\Migration\SetupTables;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

final class JobCreatorPrepareTest extends TestCase
{
    use KernelTestBehaviour;

    private const TABLES = [
        'muwa_agent_rollback',
        'muwa_agent_nonce',
        'muwa_agent_job',
        'muwa_agent_backup_run',
        'muwa_agent_repository_hook',
        'muwa_agent_action',
        'muwa_agent_host',
    ];

    private Connection $connection;
    private string $hostId;
    private string $actionId;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $this->dropSchema();
        (new Migration1795132800CreateAgentSchema())->update($connection);
        (new Migration1795478400CreateRollbackState())->update($connection);
        (new Migration1796400000CreateSetup())->update($connection);
        (new Migration1796500000AddPrepareJobs())->update($connection);
        $this->hostId = $this->insertHost(['fs.read']);
        $this->actionId = $this->insertAction(['fs.read']);
    }

    protected function tearDown(): void
    {
        // Like the other job suites: leave no setup tables behind (they would block later host-table drops).
        $this->dropSchema();
    }

    public function testCreatePrepareInsertsPrepareJob(): void
    {
        $jobId = $this->createPrepare('insert');

        $row = $this->fetchJob($jobId);
        self::assertSame('prepare', $row['kind']);
        self::assertNull($row['backup_run_id']);
        self::assertNull($row['facility_repository_id']);
        self::assertSame('pre', $row['phase']);
        self::assertSame(3, (int) $row['max_attempts']);
        self::assertSame('safe', $row['idempotency_class']);
        self::assertSame('queued', $row['status']);
    }

    public function testPrepareJobIsClaimedAsPre(): void
    {
        $jobId = $this->createPrepare('claim');

        $response = (new JobClaimer($this->connection))->claim($this->hostId);

        self::assertNotNull($response->job);
        self::assertSame('pre', $response->job->phase);
        self::assertSame(substr($jobId, 0, 8) . '-' . substr($jobId, 8, 4) . '-' . substr($jobId, 12, 4)
            . '-' . substr($jobId, 16, 4) . '-' . substr($jobId, 20), $response->job->id);
        $schema = json_decode(
            (string) file_get_contents(dirname(__DIR__, 4) . '/resources/schema/protocol/v1/claim-response.schema.json'),
            false,
            32,
            JSON_THROW_ON_ERROR
        );
        $wire = json_decode(json_encode($response->toArray(), JSON_THROW_ON_ERROR), false, 32, JSON_THROW_ON_ERROR);
        self::assertInstanceOf(\stdClass::class, $schema);
        self::assertInstanceOf(\stdClass::class, $wire);
        self::assertNull((new ProtocolSchemaValidator())->firstViolation($schema, $wire));
    }

    public function testCreatePrepareRespectsRollback(): void
    {
        $this->connection->executeStatement('UPDATE `muwa_agent_rollback` SET `active` = 1');

        try {
            $this->createPrepare('rollback');
            self::fail('Expected RollbackActiveException.');
        } catch (RollbackActiveException) {
            self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM `muwa_agent_job`'));
        }
    }

    public function testCreatePrepareRejectsMissingCapability(): void
    {
        $this->connection->update('muwa_agent_host', ['capabilities' => '[]'], ['id' => Uuid::fromHexToBytes($this->hostId)]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Target host lacks a required capability.');
        $this->createPrepare('capability');
    }

    public function testHookCreateStillSetsKindHook(): void
    {
        $runId = Uuid::randomHex();
        $now = (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT);
        $this->connection->insert('muwa_agent_backup_run', [
            'id' => Uuid::fromHexToBytes($runId),
            'facility_repository_id' => Uuid::randomBytes(),
            'source' => 'facility',
            'idempotency_key' => Uuid::randomHex(),
            'status' => 'running',
            'started_at' => $now,
            'created_at' => $now,
        ]);
        $utc = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        $jobId = $this->creator()->create(
            $runId,
            $this->actionId,
            Uuid::randomHex(),
            $this->hostId,
            'pre',
            $utc->modify('-1 second'),
            $utc->modify('+10 minutes'),
            3,
            'hook'
        );

        $row = $this->fetchJob($jobId);
        self::assertSame('hook', $row['kind']);
        self::assertSame($runId, bin2hex((string) $row['backup_run_id']));
        self::assertNotNull($row['facility_repository_id']);
    }

    private function creator(): JobCreator
    {
        $creator = self::getContainer()->get(JobCreator::class);
        self::assertInstanceOf(JobCreator::class, $creator);

        return $creator;
    }

    private function createPrepare(string $key): string
    {
        $utc = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return $this->creator()->createPrepare(
            $this->actionId,
            $this->hostId,
            new PrepareWindow($utc->modify('-1 second'), $utc->modify('+10 minutes')),
            $key
        );
    }

    /** @return array<string, mixed> */
    private function fetchJob(string $jobId): array
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM `muwa_agent_job` WHERE `id` = UNHEX(:id)', ['id' => $jobId]);
        self::assertIsArray($row);

        return $row;
    }

    /** @param list<string> $capabilities */
    private function insertHost(array $capabilities): string
    {
        $id = Uuid::randomHex();
        $this->connection->insert('muwa_agent_host', [
            'id' => Uuid::fromHexToBytes($id),
            'name' => 'prepare-host',
            'enabled' => 1,
            'key_id' => Uuid::randomHex(),
            'secret_ciphertext' => random_bytes(32),
            'secret_nonce' => random_bytes(24),
            'secret_key_version' => 1,
            'capabilities' => json_encode($capabilities, JSON_THROW_ON_ERROR),
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);

        return $id;
    }

    /** @param list<string> $required */
    private function insertAction(array $required): string
    {
        $id = Uuid::randomHex();
        $raw = '{"version":1,"steps":[{"primitive":"service.control","serviceAlias":"backup","operation":"stop"}]}';
        $canonical = (new ActionValidator())->canonicalize((new ActionDefinitionDecoder())->decode($raw));
        $this->connection->insert('muwa_agent_action', [
            'id' => Uuid::fromHexToBytes($id),
            'technical_name' => Uuid::randomHex(),
            'label' => 'Prepare action',
            'enabled' => 1,
            'definition' => $canonical,
            'definition_hash' => hash('sha256', $canonical, true),
            'required_capabilities' => json_encode($required, JSON_THROW_ON_ERROR),
            'default_timeout_seconds' => 60,
            'max_timeout_seconds' => 600,
            'retry_policy' => 'none',
            'idempotency_class' => 'safe',
            'created_at' => (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ]);

        return $id;
    }

    private function dropSchema(): void
    {
        SetupTables::drop($this->connection);
        $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (self::TABLES as $table) {
            $this->connection->executeStatement('DROP TABLE IF EXISTS `' . $table . '`');
        }
        $this->connection->executeStatement('SET FOREIGN_KEY_CHECKS=1');
    }
}
