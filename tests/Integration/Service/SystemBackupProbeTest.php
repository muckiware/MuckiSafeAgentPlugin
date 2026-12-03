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
namespace MuckiSafeAgentPlugin\tests\Integration\Service;

use MuckiFacilityPlugin\Services\SettingsInterface;
use MuckiSafeAgentPlugin\Service\SystemBackup\SystemBackupProbe;
use PHPUnit\Framework\TestCase;
use Shopware\Core\Framework\Test\TestCaseBase\KernelTestBehaviour;

/**
 * Runs the real restic binary against a fake host root. Skipped without a binary.
 */
final class SystemBackupProbeTest extends TestCase
{
    use KernelTestBehaviour;

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/muwa-probe-src-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/etc', 0777, true);
        file_put_contents($this->root . '/etc/hostname', "probe-host\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->root . '/etc/hostname');
        @rmdir($this->root . '/etc');
        @rmdir($this->root);
    }

    /**
     * @return list<string>
     */
    private function probeDirectories(): array
    {
        return glob(sys_get_temp_dir() . '/muwa-agent-probe-*') ?: [];
    }

    private function settings(): SettingsInterface
    {
        $settings = self::getContainer()->get(SettingsInterface::class);
        self::assertInstanceOf(SettingsInterface::class, $settings);
        if (!$settings->hasOwnResticBinaryPath() || !is_executable((string) $settings->getOwnResticBinaryPath())) {
            if (trim((string) shell_exec('command -v restic 2>/dev/null')) === '') {
                self::markTestSkipped('No restic binary available (neither Facility path nor PATH).');
            }
        }

        return $settings;
    }

    public function testReadableSourceIsReportedAndTemporaryRepositoryRemoved(): void
    {
        $before = $this->probeDirectories();

        $result = (new SystemBackupProbe($this->settings(), $this->root . '/etc'))->run();

        self::assertSame(['readable' => true, 'exitCode' => 0, 'message' => ''], $result);
        self::assertSame($before, $this->probeDirectories(), 'temporary repository must be removed');
    }

    public function testMissingSourceIsNotReadableAndTemporaryRepositoryRemoved(): void
    {
        $before = $this->probeDirectories();

        $result = (new SystemBackupProbe($this->settings(), $this->root . '/does-not-exist'))->run();

        self::assertFalse($result['readable']);
        self::assertNotSame(0, $result['exitCode']);
        self::assertSame($before, $this->probeDirectories());
        self::assertStringNotContainsString(sys_get_temp_dir() . '/muwa-agent-probe-', $result['message']);
    }
}
