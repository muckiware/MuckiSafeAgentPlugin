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
require_once dirname(__DIR__, 3) . '/src/Migration/Migration1796500000AddPrepareJobs.php';
require_once __DIR__ . '/SetupTables.php';

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DBALException;
use MuckiSafeAgentPlugin\Migration\Migration1795132800CreateAgentSchema;
use MuckiSafeAgentPlugin\Migration\Migration1796400000CreateSetup;
use MuckiSafeAgentPlugin\Migration\Migration1796500000AddPrepareJobs;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;

final class PrepareJobMigrationTest extends TestCase
{
    use KernelTestBehaviour;

    private const TABLES = [
        'muwa_agent_nonce',
        'muwa_agent_job',
        'muwa_agent_backup_run',
        'muwa_agent_repository_hook',
        'muwa_agent_action',
        'muwa_agent_host',
    ];

    private Connection $connection;
    private string $actionId;
    private string $agentId;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $this->dropSchema();
        (new Migration1795132800CreateAgentSchema())->update($this->connection);
        (new Migration1796400000CreateSetup())->update($this->connection);

        $this->actionId = Uuid::randomBytes();
        $this->agentId = Uuid::randomBytes();
        $this->insertHostAndAction();
    }

    protected function tearDown(): void
    {
        $this->dropSchema();
    }

    public function testExistingJobsBecomeHook(): void
    {
        $runId = Uuid::randomBytes();
        $this->insertRun($runId);
        $jobId = Uuid::randomBytes();
        $this->insertJob($jobId, $runId, Uuid::randomBytes(), 'pre');

        (new Migration1796500000AddPrepareJobs())->update($this->connection);

        self::assertSame('hook', $this->connection->fetchOne('SELECT `kind` FROM `muwa_agent_job` WHERE `id` = :id', ['id' => $jobId]));
    }

    public function testMigrationIsIdempotent(): void
    {
        $migration = new Migration1796500000AddPrepareJobs();
        $migration->update($this->connection);
        $migration->update($this->connection);

        foreach (['muwa_agent_job_kind_before_insert', 'muwa_agent_job_kind_immutable_before_update'] as $trigger) {
            self::assertSame(1, (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = :name',
                ['name' => $trigger]
            ), $trigger);
        }
        self::assertSame(1, (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() '
            . 'AND TABLE_NAME = \'muwa_agent_job\' AND CONSTRAINT_NAME = \'chk_agent_job_kind\' AND CONSTRAINT_TYPE = \'CHECK\''
        ));
    }

    public function testCheckConstraintRejectsUnknownKind(): void
    {
        (new Migration1796500000AddPrepareJobs())->update($this->connection);

        $this->expectException(DBALException::class);
        $this->expectExceptionMessageMatches('/chk_agent_job_kind/');
        $this->insertJob(Uuid::randomBytes(), null, null, 'pre', 'bogus');
    }

    /** @return array<string, array{string, bool, bool, string}> */
    public static function inconsistentKinds(): array
    {
        return [
            'hook without run' => ['hook', false, true, 'pre'],
            'hook without repository' => ['hook', true, false, 'pre'],
            'prepare with run' => ['prepare', true, false, 'pre'],
            'prepare with repository' => ['prepare', false, true, 'pre'],
            'prepare with phase post' => ['prepare', false, false, 'post'],
        ];
    }

    #[DataProvider('inconsistentKinds')]
    public function testTriggerRejectsInconsistentKinds(string $kind, bool $withRun, bool $withRepository, string $phase): void
    {
        (new Migration1796500000AddPrepareJobs())->update($this->connection);
        $runId = null;
        if ($withRun) {
            $runId = Uuid::randomBytes();
            $this->insertRun($runId);
        }

        $this->expectException(DBALException::class);
        $this->expectExceptionMessage('Job kind does not match run, repository or phase');
        $this->insertJob(Uuid::randomBytes(), $runId, $withRepository ? Uuid::randomBytes() : null, $phase, $kind);
    }

    public function testTriggerAcceptsPrepareJob(): void
    {
        (new Migration1796500000AddPrepareJobs())->update($this->connection);
        $jobId = Uuid::randomBytes();

        $this->insertJob($jobId, null, null, 'pre', 'prepare');

        self::assertSame('prepare', $this->connection->fetchOne('SELECT `kind` FROM `muwa_agent_job` WHERE `id` = :id', ['id' => $jobId]));
    }

    public function testKindIsImmutable(): void
    {
        (new Migration1796500000AddPrepareJobs())->update($this->connection);
        $jobId = Uuid::randomBytes();
        $this->insertJob($jobId, null, null, 'pre', 'prepare');

        $this->expectException(DBALException::class);
        $this->expectExceptionMessage('Immutable job field cannot be changed');
        $this->connection->executeStatement('UPDATE `muwa_agent_job` SET `kind` = \'hook\' WHERE `id` = :id', ['id' => $jobId]);
    }

    /** @return array<string, array{bool, string}> */
    public static function immutableAssociations(): array
    {
        return [
            'hook job: run to NULL' => [true, 'UPDATE `muwa_agent_job` SET `backup_run_id` = NULL WHERE `id` = :id'],
            'hook job: repository to NULL' => [true, 'UPDATE `muwa_agent_job` SET `facility_repository_id` = NULL WHERE `id` = :id'],
            'prepare job: repository to value' => [false, 'UPDATE `muwa_agent_job` SET `facility_repository_id` = UNHEX(REPLACE(UUID(), \'-\', \'\')) WHERE `id` = :id'],
            'prepare job: run to value' => [false, 'UPDATE `muwa_agent_job` SET `backup_run_id` = UNHEX(REPLACE(UUID(), \'-\', \'\')) WHERE `id` = :id'],
        ];
    }

    #[DataProvider('immutableAssociations')]
    public function testRunAndRepositoryAreImmutable(bool $hook, string $update): void
    {
        (new Migration1796500000AddPrepareJobs())->update($this->connection);
        $jobId = Uuid::randomBytes();
        $runId = null;
        if ($hook) {
            $runId = Uuid::randomBytes();
            $this->insertRun($runId);
        }
        $this->insertJob($jobId, $runId, $hook ? Uuid::randomBytes() : null, 'pre', $hook ? 'hook' : 'prepare');

        $this->expectException(DBALException::class);
        $this->expectExceptionMessage('Immutable job field cannot be changed');
        $this->connection->executeStatement($update, ['id' => $jobId]);
    }

    public function testLegacyImmutableTriggerIsReplaced(): void
    {
        $migration = new Migration1796500000AddPrepareJobs();
        $migration->update($this->connection);
        $this->connection->executeStatement('DROP TRIGGER `muwa_agent_job_kind_immutable_before_update`');
        $this->connection->executeStatement(
            'CREATE TRIGGER `muwa_agent_job_kind_immutable_before_update` BEFORE UPDATE ON `muwa_agent_job` FOR EACH ROW '
            . 'BEGIN IF NOT (OLD.`kind` <=> NEW.`kind`) THEN SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'Immutable job field cannot be changed\'; END IF; END'
        );

        $migration->update($this->connection);
        $migration->update($this->connection);

        self::assertSame(1, (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = \'muwa_agent_job_kind_immutable_before_update\''
        ));
        self::assertStringContainsString('backup_run_id', (string) $this->connection->fetchOne(
            'SELECT ACTION_STATEMENT FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = \'muwa_agent_job_kind_immutable_before_update\''
        ));
    }

    public function testSetupHasPrepareActionColumn(): void
    {
        (new Migration1796500000AddPrepareJobs())->update($this->connection);

        $column = $this->connection->fetchAssociative(
            'SELECT COLUMN_TYPE, IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = \'muwa_agent_setup\' AND COLUMN_NAME = \'prepare_action_id\''
        );
        self::assertIsArray($column);
        self::assertSame('binary(16)', strtolower((string) $column['COLUMN_TYPE']));
        self::assertSame('YES', $column['IS_NULLABLE']);
    }

    private function insertHostAndAction(): void
    {
        $now = (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT);
        $this->connection->insert('muwa_agent_host', [
            'id' => $this->agentId,
            'name' => 'prepare-agent',
            'enabled' => 1,
            'key_id' => 'prepare-agent',
            'secret_ciphertext' => random_bytes(32),
            'secret_nonce' => random_bytes(24),
            'secret_key_version' => 1,
            'capabilities' => '[]',
            'created_at' => $now,
        ]);
        $this->connection->insert('muwa_agent_action', [
            'id' => $this->actionId,
            'technical_name' => 'prepare-test-action',
            'label' => 'Test',
            'enabled' => 1,
            'definition' => '{}',
            'definition_hash' => hash('sha256', '{}', true),
            'required_capabilities' => '[]',
            'default_timeout_seconds' => 60,
            'max_timeout_seconds' => 120,
            'retry_policy' => 'none',
            'idempotency_class' => 'safe',
            'created_at' => $now,
        ]);
    }

    private function insertRun(string $id): void
    {
        $now = (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT);
        $this->connection->insert('muwa_agent_backup_run', [
            'id' => $id,
            'facility_repository_id' => Uuid::randomBytes(),
            'source' => 'facility',
            'idempotency_key' => Uuid::randomHex(),
            'status' => 'running',
            'started_at' => $now,
            'created_at' => $now,
        ]);
    }

    private function insertJob(string $id, ?string $runId, ?string $repositoryId, string $phase, ?string $kind = null): void
    {
        $now = new \DateTimeImmutable();
        $phaseDeadline = $now->modify('+10 minutes');
        $row = [
            'id' => $id,
            'backup_run_id' => $runId,
            'agent_action_id' => $this->actionId,
            'facility_repository_id' => $repositoryId,
            'phase' => $phase,
            'action_definition' => '{}',
            'action_hash' => hash('sha256', '{}', true),
            'payload' => '{}',
            'idempotency_class' => 'safe',
            'idempotency_key' => Uuid::randomHex(),
            'status' => 'queued',
            'target_agent_id' => $this->agentId,
            'lease_version' => 1,
            'attempt' => 1,
            'max_attempts' => 1,
            'available_at' => $now->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            'phase_deadline' => $phaseDeadline->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            'execution_deadline' => $phaseDeadline->modify('-15 seconds')->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            'stop_deadline' => $phaseDeadline->modify('-10 seconds')->format(Defaults::STORAGE_DATE_TIME_FORMAT),
            'created_at' => $now->format(Defaults::STORAGE_DATE_TIME_FORMAT),
        ];
        if ($kind !== null) {
            $row['kind'] = $kind;
        }
        $this->connection->insert('muwa_agent_job', $row);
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
