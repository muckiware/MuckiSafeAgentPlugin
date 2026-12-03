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
namespace MuckiSafeAgentPlugin\Service\SystemBackup;
use MuckiFacilityPlugin\Services\SettingsInterface;
use MuckiRestic\Library\Backup;
use MuckiRestic\Service\Helper;
use Symfony\Component\Process\Exception\ProcessFailedException;

/**
 * Read probe: backs up the host source into a throw-away restic repository
 * and maps restic's exit code. 0 = readable, 3 = some files not readable,
 * anything else = not readable with a short sanitized message. The random
 * password never leaves this method; the temporary repository is always removed.
 */
final class SystemBackupProbe
{
    private const EXIT_INCOMPLETE = 3;
    private const MAX_MESSAGE = 200;

    public function __construct(
        private readonly SettingsInterface $settings,
        private readonly string $sourcePath = '/host/etc',
    ) {
    }

    /**
     * @return array{readable: bool, exitCode: int, message: string}
     */
    public function run(): array
    {
        $directory = sys_get_temp_dir() . '/muwa-agent-probe-' . bin2hex(random_bytes(8));
        $password = bin2hex(random_bytes(24));

        try {
            if (!mkdir($directory, 0700) && !is_dir($directory)) {
                return ['readable' => false, 'exitCode' => -1, 'message' => 'The temporary probe repository could not be created.'];
            }

            return $this->probe($directory . '/repository', $password, $directory);
        } finally {
            $this->removeDirectory($directory);
        }
    }

    /**
     * @return array{readable: bool, exitCode: int, message: string}
     */
    private function probe(string $repositoryPath, #[\SensitiveParameter] string $password, string $directory): array
    {
        try {
            $client = $this->createClient($repositoryPath, $password);
            $client->createRepository();
            $client->setBackupPath($this->sourcePath);
            $client->createBackup();
        } catch (ProcessFailedException $e) {
            $exitCode = (int) $e->getProcess()->getExitCode();

            return [
                'readable' => false,
                'exitCode' => $exitCode,
                'message' => $exitCode === self::EXIT_INCOMPLETE
                    ? 'Some files below the host path are not readable.'
                    : $this->sanitize($e->getProcess()->getErrorOutput(), $password, $directory),
            ];
        } catch (\Throwable $e) {
            return ['readable' => false, 'exitCode' => -1, 'message' => $this->sanitize($e->getMessage(), $password, $directory)];
        }

        return ['readable' => true, 'exitCode' => 0, 'message' => ''];
    }

    private function createClient(string $repositoryPath, #[\SensitiveParameter] string $password): Backup
    {
        $client = Backup::create();
        if ($this->settings->hasOwnResticBinaryPath()) {
            $client->setBinaryPath((string) $this->settings->getOwnResticBinaryPath());
        }
        $client->setProcessTimeout($this->settings->getResticTimeout());
        $client->setRepositoryPath($repositoryPath);
        $client->setRepositoryPassword($password);
        $client->setJsonOutput(true);
        $client->setSkipPrepareBackup(true);

        return $client;
    }

    private function sanitize(string $text, #[\SensitiveParameter] string $password, string $directory): string
    {
        $text = str_replace([$password, $directory], ['***', '<tmp>'], $text);
        $line = trim(strtok(trim($text), "\n") ?: '');

        return $line === '' ? 'The host path could not be read.' : mb_substr($line, 0, self::MAX_MESSAGE);
    }

    /** Recursive and without following symlinks (restic helper). */
    private function removeDirectory(string $directory): void
    {
        if (is_dir($directory) && !is_link($directory)) {
            Helper::deleteDirectory($directory);
        }
    }
}
