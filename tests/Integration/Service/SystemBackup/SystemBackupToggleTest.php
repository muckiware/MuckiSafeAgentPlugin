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
namespace MuckiSafeAgentPlugin\tests\Integration\Service\SystemBackup;

require_once dirname(__DIR__, 4) . '/src/Migration/Migration1796298149CreateSystemBackup.php';

use Doctrine\DBAL\Connection;
use MuckiFacilityPlugin\Schedule\ScheduleConfiguration;
use MuckiSafeAgentPlugin\Migration\Migration1796298149CreateSystemBackup;
use MuckiSafeAgentPlugin\Service\SystemBackup\HostEnvironment;
use MuckiSafeAgentPlugin\Service\SystemBackup\SystemBackupScope;
use MuckiSafeAgentPlugin\Service\SystemBackup\SystemBackupToggle;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;
use Shopware\Core\Framework\Uuid\Uuid;
use Shopware\Core\System\SystemConfig\SystemConfigService;

/**
 * Enable/disable against real Facility repositories whose backup paths lie
 * below /host, i.e. against the real host source guard.
 */
final class SystemBackupToggleTest extends TestCase
{
    use KernelTestBehaviour;

    private Connection $connection;
    private SystemConfigService $systemConfig;
    private string $repositoryId;
    private string $systemBackupId;
    private string $root;
    private mixed $originalConfig;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        (new Migration1796298149CreateSystemBackup())->update($this->connection);

        $systemConfig = self::getContainer()->get(SystemConfigService::class);
        self::assertInstanceOf(SystemConfigService::class, $systemConfig);
        $this->systemConfig = $systemConfig;
        $this->originalConfig = $systemConfig->get(SystemBackupToggle::CONFIG_KEY);

        $this->root = sys_get_temp_dir() . '/muwa-toggle-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/host/etc', 0777, true);
        file_put_contents($this->root . '/host/etc/os-release', "ID=test\n");

        $this->repositoryId = Uuid::randomHex();
        $this->systemBackupId = Uuid::randomHex();
        $repository = self::getContainer()->get('muwa_backup_repository.repository');
        self::assertInstanceOf(EntityRepository::class, $repository);
        SystemBackupScope::run(function (Context $context) use ($repository): void {
            $repository->create([[
                'id' => $this->repositoryId,
                'name' => 'toggle-integration-test',
                'type' => 'noneDatabase',
                'repositoryPassword' => 'test-only',
                'passwordSource' => 'manual',
                'preBackupCommandType' => 'none',
                'preBackupCommandArguments' => '',
                'postBackupCommandType' => 'none',
                'postBackupCommandArguments' => '',
                'repositoryPath' => '/var/backups/toggle-integration-test',
                'active' => true,
                'backupPaths' => [['id' => Uuid::randomHex(), 'isDefault' => false, 'backupPath' => '/host/etc', 'compress' => true, 'position' => 0]],
            ]], $context);
        }, true);

        $scheduleConfiguration = self::getContainer()->get(ScheduleConfiguration::class);
        self::assertInstanceOf(ScheduleConfiguration::class, $scheduleConfiguration);
        $scheduleConfiguration->configure($this->repositoryId, true, '15 4 * * *', 'Europe/Berlin');

        $this->connection->insert('muwa_agent_system_backup', [
            'id' => Uuid::fromHexToBytes($this->systemBackupId),
            'set_key' => 'custom',
            'host_path' => '/opt/toggle-' . $this->systemBackupId,
            'backup_repository_id' => Uuid::fromHexToBytes($this->repositoryId),
            'provisioned' => 0,
            'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s.v'),
        ]);
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement('DELETE FROM `muwa_agent_system_backup` WHERE `id` = UNHEX(:id)', ['id' => $this->systemBackupId]);
        $this->connection->executeStatement('DELETE FROM `muwa_backup_repository` WHERE `id` = UNHEX(:id)', ['id' => $this->repositoryId]);
        if ($this->originalConfig === null) {
            $this->systemConfig->delete(SystemBackupToggle::CONFIG_KEY);
        } else {
            $this->systemConfig->set(SystemBackupToggle::CONFIG_KEY, $this->originalConfig);
        }
        @unlink($this->root . '/host/etc/os-release');
        @rmdir($this->root . '/host/etc');
        @rmdir($this->root . '/host');
        @rmdir($this->root);
    }

    public function testDisableAndEnableSucceedAgainstRealGuardForHostSource(): void
    {
        $toggle = $this->toggle();

        $toggle->disable();

        self::assertFalse($toggle->isEnabled());
        self::assertSame(['active' => 0, 'schedule' => 0, 'saved_active' => 1, 'saved_schedule' => 1], $this->state());

        $toggle->enable();

        self::assertTrue($toggle->isEnabled());
        self::assertSame(['active' => 1, 'schedule' => 1, 'saved_active' => null, 'saved_schedule' => null], $this->state());
        self::assertSame('15 4 * * *', $this->connection->fetchOne(
            'SELECT `cron_expression` FROM `muwa_backup_schedule` WHERE `backup_repository_id` = UNHEX(:id)',
            ['id' => $this->repositoryId]
        ));
        $paths = $this->connection->fetchOne('SELECT `backup_paths` FROM `muwa_backup_repository` WHERE `id` = UNHEX(:id)', ['id' => $this->repositoryId]);
        self::assertSame('/host/etc', json_decode((string) $paths, true)[0]['backupPath'] ?? null);
    }

    public function testEnableKeepsRepositoryInactiveThatWasInactiveBeforeDisable(): void
    {
        $this->connection->executeStatement('UPDATE `muwa_backup_repository` SET `active` = 0 WHERE `id` = UNHEX(:id)', ['id' => $this->repositoryId]);
        $toggle = $this->toggle();

        $toggle->disable();
        $toggle->enable();

        self::assertSame(0, $this->state()['active']);
    }

    /**
     * @return array{active: int, schedule: int, saved_active: ?int, saved_schedule: ?int}
     */
    private function state(): array
    {
        $active = $this->connection->fetchOne('SELECT `active` FROM `muwa_backup_repository` WHERE `id` = UNHEX(:id)', ['id' => $this->repositoryId]);
        $schedule = $this->connection->fetchOne('SELECT `enabled` FROM `muwa_backup_schedule` WHERE `backup_repository_id` = UNHEX(:id)', ['id' => $this->repositoryId]);
        $saved = $this->connection->fetchAssociative('SELECT `saved_active`, `saved_schedule_enabled` FROM `muwa_agent_system_backup` WHERE `id` = UNHEX(:id)', ['id' => $this->systemBackupId]);
        self::assertIsArray($saved);

        return [
            'active' => (int) $active,
            'schedule' => (int) $schedule,
            'saved_active' => $saved['saved_active'] === null ? null : (int) $saved['saved_active'],
            'saved_schedule' => $saved['saved_schedule_enabled'] === null ? null : (int) $saved['saved_schedule_enabled'],
        ];
    }

    private function toggle(): SystemBackupToggle
    {
        $c = self::getContainer();
        $scheduleConfiguration = $c->get(ScheduleConfiguration::class);
        self::assertInstanceOf(ScheduleConfiguration::class, $scheduleConfiguration);

        return new SystemBackupToggle(
            $this->systemConfig,
            new HostEnvironment($this->root . '/host', $this->root . '/proc'),
            $c->get('muwa_agent_system_backup.repository'),
            $c->get('muwa_backup_repository.repository'),
            $c->get('muwa_backup_schedule.repository'),
            $scheduleConfiguration
        );
    }
}
