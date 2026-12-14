<?php declare(strict_types=1);
/**
 * MuckiSafeAgentPlugin
 * @category SW6 Plugin
 * @package MuckiSafeAgent
 * @copyright Copyright (c) 2026 by Muckiware
 * @license MIT
 * @author Muckiware
 */

namespace MuckiSafeAgentPlugin\tests\Unit\Service\Setup;

use MuckiSafeAgentPlugin\Service\Setup\BlueprintValidator;
use MuckiSafeAgentPlugin\Service\Setup\HostInstructionsBuilder;
use MuckiSafeAgentPlugin\Service\Setup\ReadMode;
use MuckiSafeAgentPlugin\Service\Setup\SetupInput;
use MuckiSafeAgentPlugin\Service\Setup\SetupValuesValidator;
use PHPUnit\Framework\TestCase;

final class HostInstructionsBuilderTest extends TestCase
{
    private const TEMPLATE_DIRECTORY = __DIR__ . '/../../../../src/Resources/setup-templates';

    public function testNextcloudInstructions(): void
    {
        $steps = (new HostInstructionsBuilder())->build('nextcloud', self::nextcloud(), true);

        self::assertSame([
            'muwa-agent.setup.host.dumpDirectory',
            'muwa-agent.setup.host.credentials',
            'muwa-agent.setup.host.countEntries',
            'muwa-agent.setup.host.install',
            'muwa-agent.setup.host.sources',
        ], array_column($steps, 'title'));
        self::assertSame(['sudo install -d -o 33 -g 33 -m 0750 /srv/nextcloud/db-dumps'], $steps[0]['commands']);
        self::assertSame(['sudo find /srv/nextcloud/data | wc -l'], $steps[2]['commands']);
        self::assertSame([
            'sudo install -o root -g root -m 0644 nextcloud.yaml /etc/mucki-agent/policies/nextcloud.yaml',
            'sudo mucki-agent config validate --config /etc/mucki-agent/config.yaml',
            'sudo ./install.sh',
        ], $steps[3]['commands']);
        self::assertSame(
            ['/srv/nextcloud/data', '/srv/nextcloud/html/config', '/srv/nextcloud/db-dumps'],
            $steps[4]['commands']
        );
    }

    public function testCredentialStepShape(): void
    {
        $credentials = (new HostInstructionsBuilder())->build('nextcloud', self::nextcloud(), true)[1]['commands'];

        self::assertSame([
            'sudo install -d -m 0750 /srv/nextcloud/secrets',
            "sudo tee /srv/nextcloud/secrets/backup.cnf >/dev/null <<'EOF'",
            '[client]',
            'user=<DB-BENUTZER EINTRAGEN>',
            'password=<PASSWORT EINTRAGEN>',
            'EOF',
            'sudo chmod 0600 /srv/nextcloud/secrets/backup.cnf',
            '#    docker-compose.yml, Dienst der Datenbank:  - /srv/nextcloud/secrets/backup.cnf:/etc/mysql/backup.cnf:ro',
        ], $credentials);
    }

    public function testCredentialStepOnlyForMariadb(): void
    {
        $immich = (new HostInstructionsBuilder())->build('immich', self::immich(), false);
        $titles = array_column($immich, 'title');

        self::assertNotContains('muwa-agent.setup.host.credentials', $titles);
        self::assertSame(['sudo install -d -o 33 -g 33 -m 0750 /opt/immich/library/backups'], $immich[0]['commands']);
        self::assertSame('muwa-agent.setup.host.dumpDirectory', $titles[0]);
    }

    public function testNoDumpNoDirectoryStep(): void
    {
        $steps = (new HostInstructionsBuilder())->build('vault', self::input('bitwarden', [
            'appContainer' => 'bitwarden-mssql', 'folders' => ['install' => ['path' => '/opt/bitwarden']],
        ]), false);

        self::assertSame(['muwa-agent.setup.host.install', 'muwa-agent.setup.host.sources'], array_column($steps, 'title'));
    }

    public function testReloadWhenPathsUnchanged(): void
    {
        $steps = (new HostInstructionsBuilder())->build('nextcloud', self::nextcloud(), false);
        $install = $steps[3]['commands'];

        self::assertSame('sudo systemctl reload mucki-agent', $install[2]);
        self::assertNotContains('sudo ./install.sh', $install);
    }

    public function testInstructionsNeverContainSecrets(): void
    {
        $steps = (new HostInstructionsBuilder())->build('nextcloud', self::nextcloud(), true);
        $lines = array_merge(...array_column($steps, 'commands'));

        $credentials = array_values(array_filter($lines, static fn (string $line): bool => str_contains($line, '=')
            && (str_starts_with($line, 'user=') || str_starts_with($line, 'password='))));
        self::assertSame(['user=<DB-BENUTZER EINTRAGEN>', 'password=<PASSWORT EINTRAGEN>'], $credentials);
        foreach ($lines as $line) {
            self::assertDoesNotMatchRegularExpression('/password=(?!<PASSWORT EINTRAGEN>$)/', $line);
        }
    }

    public function testNoLineContainsRawLineBreaks(): void
    {
        foreach (['nextcloud' => self::nextcloud(), 'immich' => self::immich()] as $name => $input) {
            $steps = (new HostInstructionsBuilder())->build($name, $input, true);
            foreach (array_merge(...array_column($steps, 'commands')) as $line) {
                self::assertDoesNotMatchRegularExpression('/[\r\n]/', $line);
            }
        }
    }

    public function testCredentialHintQuotesUnusualSecretsPath(): void
    {
        $steps = (new HostInstructionsBuilder())->build('nextcloud', self::input('nextcloud', [
            'dbContainer' => 'nextcloud-db-1', 'database' => 'nextcloud', 'dumpPath' => '/srv/my cloud/db-dumps',
            'healthUrl' => 'https://cloud.example.org/status.php', 'allowedIpRanges' => ['203.0.113.10/32'],
            'folders' => ['data' => ['path' => '/srv/nextcloud/data'], 'config' => ['path' => '/srv/nextcloud/html/config']],
        ]), true);

        self::assertStringContainsString(
            "- '/srv/my cloud/secrets/backup.cnf':/etc/mysql/backup.cnf:ro",
            end($steps[1]['commands'])
        );
    }

    public function testCredentialStepWarnsWhenSecretsLieInsideBackedUpFolder(): void
    {
        $credentials = (new HostInstructionsBuilder())->build('nextcloud', self::input('nextcloud', [
            'dbContainer' => 'nextcloud-db-1', 'database' => 'nextcloud', 'dumpPath' => '/srv/nextcloud/data/db-dumps',
            'healthUrl' => 'https://cloud.example.org/status.php', 'allowedIpRanges' => ['203.0.113.10/32'],
            'folders' => ['data' => ['path' => '/srv/nextcloud/data'], 'config' => ['path' => '/srv/nextcloud/html/config']],
        ]), true)[1]['commands'];

        self::assertSame('sudo install -d -m 0750 /srv/nextcloud/data/secrets', $credentials[0]);
        self::assertSame(
            '#    Achtung: /srv/nextcloud/data/secrets liegt im gesicherten Ordner /srv/nextcloud/data und landet damit im Backup;'
            . ' das Verzeichnis besser ausserhalb der gesicherten Ordner anlegen.',
            end($credentials)
        );
        self::assertCount(9, $credentials);
    }

    public function testCredentialStepWarnsWhenSecretsDirectoryIsAFolder(): void
    {
        $credentials = (new HostInstructionsBuilder())->build('nextcloud', self::input('nextcloud', [
            'dbContainer' => 'nextcloud-db-1', 'database' => 'nextcloud', 'dumpPath' => '/srv/nextcloud/db-dumps',
            'healthUrl' => 'https://cloud.example.org/status.php', 'allowedIpRanges' => ['203.0.113.10/32'],
            'folders' => ['data' => ['path' => '/srv/nextcloud/secrets'], 'config' => ['path' => '/srv/nextcloud/html/config']],
        ]), true)[1]['commands'];

        self::assertStringStartsWith('#    Achtung: /srv/nextcloud/secrets liegt im gesicherten Ordner /srv/nextcloud/secrets ', end($credentials));
    }

    public function testCredentialStepHasNoWarningForSiblingPrefix(): void
    {
        $credentials = (new HostInstructionsBuilder())->build('nextcloud', self::input('nextcloud', [
            'dbContainer' => 'nextcloud-db-1', 'database' => 'nextcloud', 'dumpPath' => '/srv/nextcloud/db-dumps',
            'healthUrl' => 'https://cloud.example.org/status.php', 'allowedIpRanges' => ['203.0.113.10/32'],
            'folders' => ['data' => ['path' => '/srv/nextcloud/sec'], 'config' => ['path' => '/srv/nextcloud/secrets-old']],
        ]), true)[1]['commands'];

        self::assertCount(8, $credentials);
        self::assertStringNotContainsString('Achtung', implode("\n", $credentials));
    }

    public function testQuotesUnusualPaths(): void
    {
        $steps = (new HostInstructionsBuilder())->build('vault', self::input('bitwarden', [
            'appContainer' => 'bitwarden-mssql', 'folders' => ['install' => ['path' => "/opt/my bit'warden"]],
        ]), false);

        self::assertSame(["/opt/my bit'warden"], $steps[1]['commands']);
    }

    public function testDockerStopChecksAgentVersionAndRestartPolicy(): void
    {
        $data = json_decode((string) file_get_contents(self::TEMPLATE_DIRECTORY . '/nextcloud.json'), true, 512, JSON_THROW_ON_ERROR);
        $data['blueprint']['runtime']['stopDuringBackup'] = true;
        $data['blueprint']['healthCheck']['phase'] = 'finally';
        $blueprint = (new BlueprintValidator())->validate($data['blueprint']);
        $input = (new SetupValuesValidator())->validate($blueprint, ['appContainer' => 'nextcloud-app-1'] + self::nextcloud()->values, [], ReadMode::Acl);

        $steps = (new HostInstructionsBuilder())->build('nextcloud', $input, true);

        $titles = array_column($steps, 'title');
        self::assertSame(array_search('muwa-agent.setup.host.install', $titles, true) - 1, array_search('muwa-agent.setup.host.containerControl', $titles, true));
        $commands = $steps[array_search('muwa-agent.setup.host.containerControl', $titles, true)]['commands'];
        self::assertSame('mucki-agent --version', $commands[0]);
        self::assertContains("docker inspect --format '{{.HostConfig.RestartPolicy.Name}}' nextcloud-app-1", $commands);
        self::assertNotContains('muwa-agent.setup.host.containerControl', array_column((new HostInstructionsBuilder())->build('nextcloud', self::nextcloud(), true), 'title'));
    }

    public function testCapabilityModeNamesAgentVersion(): void
    {
        $capability = new SetupInput(
            self::nextcloud()->blueprint,
            self::nextcloud()->values,
            self::nextcloud()->options,
            ReadMode::Capability
        );

        $steps = (new HostInstructionsBuilder())->build('nextcloud', $capability, true);

        $titles = array_column($steps, 'title');
        $index = array_search('muwa-agent.setup.host.agentVersion', $titles, true);
        self::assertIsInt($index);
        self::assertSame(array_search('muwa-agent.setup.host.install', $titles, true) - 1, $index);
        $commands = $steps[$index]['commands'];
        self::assertSame('mucki-agent --version', $commands[0]);
        self::assertStringContainsString('0.9.0', implode("\n", $commands));
        self::assertStringContainsString('Plugin', implode("\n", $commands));
        self::assertNotContains(
            'muwa-agent.setup.host.agentVersion',
            array_column((new HostInstructionsBuilder())->build('nextcloud', self::nextcloud(), true), 'title')
        );
    }

    public function testCapabilityModeHasOneVersionCheckWithContainerControl(): void
    {
        $data = json_decode((string) file_get_contents(self::TEMPLATE_DIRECTORY . '/nextcloud.json'), true, 512, JSON_THROW_ON_ERROR);
        $data['blueprint']['runtime']['stopDuringBackup'] = true;
        $data['blueprint']['healthCheck']['phase'] = 'finally';
        $blueprint = (new BlueprintValidator())->validate($data['blueprint']);
        $input = (new SetupValuesValidator())->validate(
            $blueprint,
            ['appContainer' => 'nextcloud-app-1'] + self::nextcloud()->values,
            [],
            ReadMode::Capability
        );

        $lines = array_merge(...array_column((new HostInstructionsBuilder())->build('nextcloud', $input, true), 'commands'));

        self::assertCount(1, array_keys($lines, 'mucki-agent --version', true));
    }

    private static function nextcloud(): SetupInput
    {
        return self::input('nextcloud', [
            'dbContainer' => 'nextcloud-db-1', 'database' => 'nextcloud', 'dumpPath' => '/srv/nextcloud/db-dumps',
            'healthUrl' => 'https://cloud.example.org/status.php', 'allowedIpRanges' => ['203.0.113.10/32'],
            'folders' => ['data' => ['path' => '/srv/nextcloud/data'], 'config' => ['path' => '/srv/nextcloud/html/config']],
        ]);
    }

    private static function immich(): SetupInput
    {
        return self::input('immich', [
            'dbContainer' => 'immich_postgres', 'database' => 'immich', 'dbUser' => 'postgres',
            'folders' => ['upload' => ['path' => '/opt/immich/library'], 'thumbs' => ['path' => '/opt/immich/library/thumbs'],
                'video' => ['path' => '/opt/immich/library/encoded-video'], 'profile' => ['path' => '/opt/immich/library/profile']],
        ]);
    }

    /** @param array<string, mixed> $values */
    private static function input(string $template, array $values): SetupInput
    {
        $data = json_decode((string) file_get_contents(self::TEMPLATE_DIRECTORY . '/' . $template . '.json'), true, 512, JSON_THROW_ON_ERROR);
        $blueprint = (new BlueprintValidator())->validate($data['blueprint']);

        return (new SetupValuesValidator())->validate($blueprint, $values, [], ReadMode::Acl);
    }
}
