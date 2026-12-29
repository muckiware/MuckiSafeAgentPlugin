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

use MuckiSafeAgentPlugin\Service\Setup\AliasNames;
use MuckiSafeAgentPlugin\Service\Setup\Blueprint\Blueprint;
use MuckiSafeAgentPlugin\Service\Setup\Blueprint\Database;
use MuckiSafeAgentPlugin\Service\Setup\Blueprint\Folder;
use MuckiSafeAgentPlugin\Service\Setup\Blueprint\Runtime;
use MuckiSafeAgentPlugin\Service\Setup\BlueprintValidator;
use MuckiSafeAgentPlugin\Service\Setup\PolicyBuilder;
use MuckiSafeAgentPlugin\Service\Setup\PolicyRules;
use MuckiSafeAgentPlugin\Service\Setup\PolicyYamlRenderer;
use MuckiSafeAgentPlugin\Service\Setup\ReadMode;
use MuckiSafeAgentPlugin\Service\Setup\SetupException;
use MuckiSafeAgentPlugin\Service\Setup\SetupInput;
use MuckiSafeAgentPlugin\Service\Setup\SetupValuesValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class PolicyBuilderTest extends TestCase
{
    private const TEMPLATE_DIRECTORY = __DIR__ . '/../../../../src/Resources/setup-templates';

    public function testAliasesStayWithin64Chars(): void
    {
        $names = new AliasNames(str_repeat('a', 40));
        $longestKey = str_repeat('k', 12);

        $aliases = [
            $names->principal(), $names->dbContainer(), $names->appContainer(), $names->dumpCommand(),
            $names->containerCommand(), $names->dumpPath(), $names->dumpDestination(), $names->dumpCheck(),
            $names->folderPath($longestKey), $names->folderCheck($longestKey), $names->commandOutputCheck(),
            $names->service(), $names->endpoint(),
        ];

        foreach ($aliases as $alias) {
            self::assertTrue(PolicyRules::isAlias($alias), $alias);
            self::assertLessThanOrEqual(PolicyRules::ALIAS_MAX_LENGTH, strlen($alias), $alias);
        }
        self::assertSame(62, strlen($names->folderCheck($longestKey)));
    }

    public function testAliasNamesFollowShortNameRoleScheme(): void
    {
        $names = new AliasNames('cloud2');

        self::assertSame(
            ['cloud2-reader', 'cloud2-db', 'cloud2-app', 'cloud2-db-dump', 'cloud2-backup', 'cloud2-dumps', 'cloud2-db-dumps',
                'cloud2-db-dump-readable', 'cloud2-data', 'cloud2-data-readable', 'cloud2-backup-output', 'cloud2', 'cloud2-health'],
            [$names->principal(), $names->dbContainer(), $names->appContainer(), $names->dumpCommand(), $names->containerCommand(),
                $names->dumpPath(), $names->dumpDestination(), $names->dumpCheck(), $names->folderPath('data'),
                $names->folderCheck('data'), $names->commandOutputCheck(), $names->service(), $names->endpoint()]
        );
    }

    public function testAliasNamesRejectInvalidShortName(): void
    {
        $this->expectException(SetupException::class);

        new AliasNames('Bad_Name');
    }

    public function testNextcloudPolicyMatchesExpected(): void
    {
        $policy = (new PolicyBuilder())->build('nextcloud', self::nextcloudInput());

        self::assertSame([
            'version' => 1,
            'principals' => ['nextcloud-reader' => ['uid' => 33, 'gid' => 33]],
            'containers' => ['nextcloud-db' => ['name' => 'nextcloud-db-1']],
            'commands' => [
                'nextcloud-db-dump' => [
                    'containerAlias' => 'nextcloud-db',
                    'argv' => ['mariadb-dump', '--defaults-extra-file=/etc/mysql/backup.cnf', '--single-transaction', '--quick',
                        '--routines', '--triggers', '--events', '--default-character-set=utf8mb4', '--databases', 'nextcloud'],
                    'timeoutSeconds' => 1200,
                ],
            ],
            'paths' => [
                'nextcloud-dumps' => ['root' => '/srv/nextcloud/db-dumps', 'recursive' => false],
                'nextcloud-data' => ['root' => '/srv/nextcloud/data', 'recursive' => true, 'maxEntries' => 3000000],
                'nextcloud-config' => ['root' => '/srv/nextcloud/html/config', 'recursive' => true],
            ],
            'destinations' => [
                'nextcloud-db-dumps' => [
                    'pathAlias' => 'nextcloud-dumps', 'directory' => '.', 'prefix' => 'nextcloud-db-dump-', 'suffix' => '.sql.gz',
                    'owner' => 33, 'group' => 33, 'mode' => '0640', 'maximumBytes' => 21474836480, 'maximumKeep' => 14,
                ],
            ],
            'checks' => [
                'nextcloud-data-readable' => ['pathAlias' => 'nextcloud-data', 'readableBy' => 'nextcloud-reader', 'recursive' => true],
                'nextcloud-config-readable' => [
                    'pathAlias' => 'nextcloud-config', 'readableBy' => 'nextcloud-reader', 'relativePaths' => ['config.php'],
                ],
                'nextcloud-db-dump-readable' => [
                    'destinationAlias' => 'nextcloud-db-dumps', 'readableBy' => 'nextcloud-reader', 'minimumSize' => 1,
                ],
            ],
            'endpoints' => [
                'nextcloud-health' => [
                    'url' => 'https://cloud.example.org/status.php',
                    'expectedStatuses' => [200],
                    'allowedIpRanges' => ['203.0.113.10/32'],
                    'timeoutSeconds' => 120,
                    'intervalSeconds' => 2,
                    'jsonFields' => ['installed' => true, 'maintenance' => false],
                ],
            ],
        ], $policy);
    }

    public function testImmichDumpLivesInsideUploadFolder(): void
    {
        $policy = (new PolicyBuilder())->build('immich', self::input('immich', self::immichValues()));

        self::assertArrayNotHasKey('immich-dumps', $policy['paths']);
        self::assertSame(['immich-upload', 'immich-thumbs', 'immich-video', 'immich-profile'], array_keys($policy['paths']));
        self::assertSame('immich-upload', $policy['destinations']['immich-db-dumps']['pathAlias']);
        self::assertSame('backups', $policy['destinations']['immich-db-dumps']['directory']);
        self::assertSame(['name' => 'immich_postgres'], $policy['containers']['immich-db']);
        self::assertSame(
            ['pg_dump', '--clean', '--if-exists', '--dbname=immich', '--username=postgres'],
            $policy['commands']['immich-db-dump']['argv']
        );
        self::assertArrayNotHasKey('endpoints', $policy);
    }

    public function testMysqlUsesMysqldump(): void
    {
        $raw = self::rawBlueprint('database-folders');
        $raw['database']['engine'] = 'mysql';
        $input = (new SetupValuesValidator())->validate((new BlueprintValidator())->validate($raw), self::databaseFoldersValues(), [], ReadMode::Acl);

        $argv = (new PolicyBuilder())->build('app', $input)['commands']['app-db-dump']['argv'];

        self::assertSame('mysqldump', $argv[0]);
        self::assertSame(['--databases', 'app'], array_slice($argv, -2));
    }

    #[DataProvider('collidingFolderKeys')]
    public function testBuilderRejectsAliasCollision(string $key): void
    {
        $blueprint = new Blueprint(
            Blueprint::VERSION,
            new Runtime(Runtime::KIND_DOCKER, false),
            new Database(Database::ENGINE_MARIADB, null, null, ['kind' => Database::DUMP_OWN]),
            null,
            [new Folder($key, 'Colliding', true, true, [], false)],
            false
        );
        $values = [
            'dbContainer' => 'app-db', 'database' => 'app', 'dumpPath' => '/srv/dumps',
            'folders' => [$key => ['path' => '/srv/' . $key]], 'principalUid' => 33, 'principalGid' => 33, 'sameHost' => false,
        ];
        $options = ['keep' => 10, 'maximumKeep' => 10, 'maximumBytes' => 1024, 'maxEntries' => [$key => 100000],
            'failOnError' => true, 'defaultTimeoutSeconds' => 600, 'maxTimeoutSeconds' => 1800];

        try {
            (new PolicyBuilder())->build('app', new SetupInput($blueprint, $values, $options, ReadMode::Acl));
            self::fail('Expected SetupException.');
        } catch (SetupException $exception) {
            self::assertSame(SetupException::INVALID_VALUES, $exception->errorCode);
            self::assertSame(['policy'], $exception->fields);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function collidingFolderKeys(): iterable
    {
        yield 'path dumps' => ['dumps'];
        yield 'check db-dump' => ['db-dump'];
    }

    public function testOmitsEmptySections(): void
    {
        $policy = (new PolicyBuilder())->build('paperless', self::input('paperless-ngx', self::paperlessValues()));

        self::assertSame(['version', 'principals', 'paths', 'checks', 'endpoints'], array_keys($policy));
        self::assertSame([302 => '/accounts/login/?next=/'], $policy['endpoints']['paperless-health']['locations']);
        self::assertArrayNotHasKey('jsonFields', $policy['endpoints']['paperless-health']);
    }

    public function testJellyfinDefinesServiceAndRelativePathChecks(): void
    {
        $policy = (new PolicyBuilder())->build('jellyfin', self::input('jellyfin', self::jellyfinValues()));

        self::assertSame(['version', 'principals', 'services', 'paths', 'checks', 'endpoints'], array_keys($policy));
        self::assertSame(
            ['unit' => 'jellyfin.service', 'stopTimeoutSeconds' => 30, 'startTimeoutSeconds' => 120, 'requireEmptyCgroupAfterStop' => true],
            $policy['services']['jellyfin']
        );
        self::assertSame(['.', 'data', 'data/jellyfin.db'], $policy['checks']['jellyfin-data-readable']['relativePaths']);
        self::assertArrayNotHasKey('recursive', $policy['checks']['jellyfin-data-readable']);
    }

    public function testBitwardenContainerCommandAndOutputCheck(): void
    {
        $policy = (new PolicyBuilder())->build('vault', self::input('bitwarden', self::bitwardenValues()));

        self::assertSame(['version', 'principals', 'containers', 'commands', 'paths', 'checks'], array_keys($policy));
        self::assertSame(['vault-app' => ['name' => 'bitwarden-mssql']], $policy['containers']);
        self::assertSame(
            ['vault-backup' => ['containerAlias' => 'vault-app', 'argv' => ['/backup-db.sh'], 'timeoutSeconds' => 600]],
            $policy['commands']
        );
        self::assertSame([
            'pathAlias' => 'vault-install',
            'readableBy' => 'vault-reader',
            'match' => ['directory' => 'bwdata/mssql/backups', 'suffix' => '.BAK', 'createdByCurrentRun' => true, 'minimumSize' => 1],
        ], $policy['checks']['vault-backup-output']);
    }

    public function testCapabilityModeHasNoAclReadAndCapabilityChecks(): void
    {
        $nextcloud = (new SetupValuesValidator())->validate(self::blueprint('nextcloud'), self::nextcloudInput()->values, [], ReadMode::Capability);
        $bitwarden = (new SetupValuesValidator())->validate(self::blueprint('bitwarden'), self::bitwardenValues(), [], ReadMode::Capability);

        $checks = (new PolicyBuilder())->build('nextcloud', $nextcloud)['checks']
            + (new PolicyBuilder())->build('vault', $bitwarden)['checks'];

        self::assertSame(
            ['nextcloud-data-readable', 'nextcloud-config-readable', 'nextcloud-db-dump-readable', 'vault-install-readable', 'vault-backup-output'],
            array_keys($checks)
        );
        foreach ($checks as $alias => $check) {
            self::assertSame(PolicyRules::READ_CAPABILITY_DAC_READ_SEARCH, $check['readCapability'] ?? null, $alias);
        }
        self::assertSame('dacReadSearch', PolicyRules::READ_CAPABILITY_DAC_READ_SEARCH);
    }

    public function testAclModeChecksHaveNoReadCapability(): void
    {
        foreach (self::allTemplatePolicies() as $policy) {
            foreach ($policy['checks'] as $check) {
                self::assertArrayNotHasKey('readCapability', $check);
            }
        }
    }

    public function testReadModeChangesOnlyTheChecks(): void
    {
        $acl = (new PolicyBuilder())->build('nextcloud', self::nextcloudInput());
        $capability = (new PolicyBuilder())->build(
            'nextcloud',
            (new SetupValuesValidator())->validate(self::blueprint('nextcloud'), self::nextcloudInput()->values, self::nextcloudInput()->options, ReadMode::Capability)
        );

        unset($acl['checks'], $capability['checks']);
        self::assertSame($acl, $capability);
    }

    public function testRenderedYamlParsesBackToPolicy(): void
    {
        foreach (self::allTemplatePolicies() as $name => $policy) {
            $yaml = self::render($policy, 'Setup ' . $name, ['sudo systemctl reload mucki-agent']);

            self::assertSame($policy, Yaml::parse($yaml), $name);
        }
    }

    public function testRenderEndsWithRenderBody(): void
    {
        $policy = (new PolicyBuilder())->build('nextcloud', self::nextcloudInput());
        $renderer = new PolicyYamlRenderer();

        $yaml = self::render($policy, 'Nextcloud', []);

        self::assertStringEndsWith("\n\n" . $renderer->renderBody($policy), $yaml);
        self::assertStringStartsWith("version: 1\n", $renderer->renderBody($policy));
    }

    public function testModeIsQuotedString(): void
    {
        $yaml = self::render((new PolicyBuilder())->build('nextcloud', self::nextcloudInput()), 'Nextcloud', []);

        self::assertStringContainsString("mode: '0640'", $yaml);
        self::assertStringContainsString("maximumBytes: 21474836480\n", $yaml);
    }

    public function testLocationsKeepIntegerKeys(): void
    {
        $policy = (new PolicyBuilder())->build('paperless', self::input('paperless-ngx', self::paperlessValues()));

        $yaml = self::render($policy, 'Paperless', []);

        self::assertStringContainsString("    locations:\n      302: '/accounts/login/?next=/'\n", $yaml);
        self::assertSame([302 => '/accounts/login/?next=/'], Yaml::parse($yaml)['endpoints']['paperless-health']['locations']);
    }

    public function testHeaderCommentsEveryCommandLine(): void
    {
        $commands = [
            'sudo install -d -o 33 -g 33 -m 0750 /srv/nextcloud/db-dumps',
            "sudo tee /srv/nextcloud/secrets/backup.cnf >/dev/null <<'EOF'\n[client]\nuser=nextcloud\n\npassword=<PASSWORT EINTRAGEN>\nEOF",
        ];
        $policy = (new PolicyBuilder())->build('nextcloud', self::nextcloudInput());

        $header = self::header(self::render($policy, 'Nextcloud', $commands), $policy);

        self::assertSame([
            '# Generated by MuckiSafe setup wizard',
            '# Setup: Nextcloud',
            '# Generated at: 2026-12-06 14:05 UTC',
            '# Do not edit by hand: reopen the setup in the administration and download again.',
            '#',
            '# sudo install -d -o 33 -g 33 -m 0750 /srv/nextcloud/db-dumps',
            "# sudo tee /srv/nextcloud/secrets/backup.cnf >/dev/null <<'EOF'",
            '# [client]',
            '# user=nextcloud',
            '#',
            '# password=<PASSWORT EINTRAGEN>',
            '# EOF',
            '',
        ], $header);
    }

    public function testHeaderNeutralizesLineBreaksInName(): void
    {
        $policy = (new PolicyBuilder())->build('nextcloud', self::nextcloudInput());
        $name = "x\nversion: 2\nservices: {}\rchecks: []\u{2028}a\u{2029}b\u{85}c\x0bd\x7fe\x00f\x1b";

        $yaml = self::render($policy, $name, []);

        self::assertSame($policy, Yaml::parse($yaml));
        self::assertHeaderIsComment($yaml, $policy);
        self::assertContains('# Setup: x version: 2 services: {} checks: [] a b c d e f', self::header($yaml, $policy));
    }

    public function testHeaderNeutralizesLineBreaksInCommands(): void
    {
        $policy = (new PolicyBuilder())->build('nextcloud', self::nextcloudInput());
        $commands = ["echo a\nversion: 2", "b\r\nservices: {}\rc", "d\u{2028}e\u{2029}f\u{85}g", "h\x0bi\x7fj\x00k\tl\x1bm", "bad \xff utf8"];

        $yaml = self::render($policy, 'Nextcloud', $commands);

        self::assertSame($policy, Yaml::parse($yaml));
        self::assertHeaderIsComment($yaml, $policy);
        self::assertContains('# version: 2', self::header($yaml, $policy));
        self::assertContains('# h i j k l m', self::header($yaml, $policy));
        self::assertTrue(mb_check_encoding($yaml, 'UTF-8'));
    }

    public function testRenderRejectsCharactersYamlCannotCarry(): void
    {
        $policy = (new PolicyBuilder())->build('nextcloud', self::nextcloudInput());
        $policy['endpoints']['nextcloud-health']['jsonFields']['version'] = "a\u{80}b";

        $this->expectException(SetupException::class);

        (new PolicyYamlRenderer())->renderBody($policy);
    }

    public function testRenderEscapesControlCharactersInValues(): void
    {
        $policy = (new PolicyBuilder())->build('nextcloud', self::nextcloudInput());
        $policy['endpoints']['nextcloud-health']['jsonFields']['version'] = "a\nb\x01c\u{85}d";

        $body = (new PolicyYamlRenderer())->renderBody($policy);

        self::assertSame($policy, Yaml::parse($body));
        self::assertStringNotContainsString("\x01", $body);
    }

    #[DataProvider('maxEntriesCases')]
    public function testMaxEntriesOnlyWhenNotDefault(int $maxEntries, bool $expected): void
    {
        $input = (new SetupValuesValidator())->validate(
            self::blueprint('database-folders'),
            self::databaseFoldersValues(),
            ['maxEntries' => ['data' => $maxEntries]], ReadMode::Acl
        );

        $path = (new PolicyBuilder())->build('app', $input)['paths']['app-data'];

        self::assertSame($expected, array_key_exists('maxEntries', $path));
    }

    /** @return iterable<string, array{int, bool}> */
    public static function maxEntriesCases(): iterable
    {
        yield 'default' => [100000, false];
        yield 'raised' => [100001, true];
        yield 'lowered' => [5, true];
    }

    /** @param array<string, mixed> $policy */
    private static function assertHeaderIsComment(string $yaml, array $policy): void
    {
        foreach (self::header($yaml, $policy) as $line) {
            self::assertTrue($line === '' || str_starts_with($line, '#'), 'Uncommented header line: ' . $line);
        }
    }

    /**
     * @param array<string, mixed> $policy
     * @return list<string>
     */
    private static function header(string $yaml, array $policy): array
    {
        $body = (new PolicyYamlRenderer())->renderBody($policy);
        self::assertStringEndsWith($body, $yaml);

        return explode("\n", substr($yaml, 0, strlen($yaml) - strlen($body) - 1));
    }

    /**
     * @param array<string, mixed> $policy
     * @param list<string> $commands
     */
    private static function render(array $policy, string $name, array $commands): string
    {
        $generatedAt = new \DateTimeImmutable('2026-12-06 14:05:00', new \DateTimeZone('UTC'));

        return (new PolicyYamlRenderer())->render($policy, $name, $generatedAt, $commands);
    }

    /** @return array<string, array<string, mixed>> */
    private static function allTemplatePolicies(): array
    {
        $builder = new PolicyBuilder();

        return [
            'nextcloud' => $builder->build('nextcloud', self::nextcloudInput()),
            'immich' => $builder->build('immich', self::input('immich', self::immichValues())),
            'paperless' => $builder->build('paperless', self::input('paperless-ngx', self::paperlessValues())),
            'bitwarden' => $builder->build('vault', self::input('bitwarden', self::bitwardenValues())),
            'jellyfin' => $builder->build('jellyfin', self::input('jellyfin', self::jellyfinValues())),
            'database-folders' => $builder->build('app', self::input('database-folders', self::databaseFoldersValues())),
            'timemachine' => $builder->build('timemachine', self::input('timemachine', self::timeMachineValues())),
        ];
    }

    public function testTimeMachineChecksOnlyTheRootFolder(): void
    {
        $input = (new SetupValuesValidator())->validate(self::blueprint('timemachine'), self::timeMachineValues(), [], ReadMode::Capability);

        $policy = (new PolicyBuilder())->build('timemachine', $input);

        self::assertSame(['timemachine-app'], array_keys($policy['containers']));
        self::assertSame(['.'], $policy['checks']['timemachine-backups-readable']['relativePaths']);
        self::assertArrayNotHasKey('recursive', $policy['checks']['timemachine-backups-readable']);
    }

    public function testTimeMachineNeedsTheContainerName(): void
    {
        try {
            self::input('timemachine', ['folders' => ['backups' => ['path' => '/mnt/backup/timemachine']]]);
            self::fail('Expected SetupException');
        } catch (SetupException $exception) {
            self::assertSame(['values.appContainer'], $exception->fields);
        }
    }

    public function testDockerStopReleasesOnlyTheAppContainerForControl(): void
    {
        $raw = self::rawBlueprint('nextcloud');
        $raw['runtime']['stopDuringBackup'] = true;
        $raw['healthCheck']['phase'] = 'finally';
        $values = ['appContainer' => 'nextcloud-app-1'] + self::nextcloudInput()->values;
        $input = (new SetupValuesValidator())->validate((new BlueprintValidator())->validate($raw), $values, [], ReadMode::Acl);

        $policy = (new PolicyBuilder())->build('nextcloud', $input);

        self::assertSame([
            'nextcloud-db' => ['name' => 'nextcloud-db-1'],
            'nextcloud-app' => ['name' => 'nextcloud-app-1', 'control' => [
                'stopTimeoutSeconds' => PolicyBuilder::CONTAINER_STOP_TIMEOUT_SECONDS,
                'startTimeoutSeconds' => PolicyBuilder::CONTAINER_START_TIMEOUT_SECONDS,
            ]],
        ], $policy['containers']);
        self::assertArrayNotHasKey('services', $policy);
    }

    private static function nextcloudInput(): SetupInput
    {
        $values = [
            'dbContainer' => 'nextcloud-db-1',
            'database' => 'nextcloud',
            'dumpPath' => '/srv/nextcloud/db-dumps',
            'healthUrl' => 'https://cloud.example.org/status.php',
            'allowedIpRanges' => ['203.0.113.10/32'],
            'folders' => ['data' => ['path' => '/srv/nextcloud/data'], 'config' => ['path' => '/srv/nextcloud/html/config']],
        ];
        $options = [
            'keep' => 14, 'maximumKeep' => 14, 'maximumBytes' => 21474836480,
            'maxEntries' => ['data' => 3000000], 'defaultTimeoutSeconds' => 1200,
        ];

        return (new SetupValuesValidator())->validate(self::blueprint('nextcloud'), $values, $options, ReadMode::Acl);
    }

    /** @param array<string, mixed> $values */
    private static function input(string $template, array $values): SetupInput
    {
        return (new SetupValuesValidator())->validate(self::blueprint($template), $values, [], ReadMode::Acl);
    }

    /** @return array<string, mixed> */
    private static function rawBlueprint(string $template): array
    {
        $data = json_decode((string) file_get_contents(self::TEMPLATE_DIRECTORY . '/' . $template . '.json'), true, 512, JSON_THROW_ON_ERROR);

        return $data['blueprint'];
    }

    private static function blueprint(string $template): Blueprint
    {
        return (new BlueprintValidator())->validate(self::rawBlueprint($template));
    }

    /** @return array<string, mixed> */
    private static function immichValues(): array
    {
        $folders = [];
        foreach (['upload' => '', 'thumbs' => '/thumbs', 'video' => '/encoded-video', 'profile' => '/profile'] as $key => $suffix) {
            $folders[$key] = ['path' => '/opt/immich/library' . $suffix];
        }

        return ['dbContainer' => 'immich_postgres', 'database' => 'immich', 'dbUser' => 'postgres', 'folders' => $folders];
    }

    /** @return array<string, mixed> */
    private static function paperlessValues(): array
    {
        $folders = [];
        foreach (['data', 'media', 'export', 'consume'] as $key) {
            $folders[$key] = ['path' => '/data/dokumente/' . $key];
        }

        return ['healthUrl' => 'http://127.0.0.1:8091/', 'allowedIpRanges' => ['127.0.0.0/8'], 'folders' => $folders];
    }

    /** @return array<string, mixed> */
    private static function jellyfinValues(): array
    {
        return [
            'unit' => 'jellyfin.service',
            'healthUrl' => 'http://127.0.0.1:8096/System/Info/Public',
            'allowedIpRanges' => ['127.0.0.0/8'],
            'folders' => ['data' => ['path' => '/var/lib/jellyfin'], 'config' => ['path' => '/etc/jellyfin']],
        ];
    }

    /** @return array<string, mixed> */
    private static function bitwardenValues(): array
    {
        return ['appContainer' => 'bitwarden-mssql', 'folders' => ['install' => ['path' => '/opt/bitwarden']]];
    }

    /** @return array<string, mixed> */
    private static function timeMachineValues(): array
    {
        return ['appContainer' => 'muckisafe-timemachine-1', 'folders' => ['backups' => ['path' => '/mnt/backup/timemachine']]];
    }

    /** @return array<string, mixed> */
    private static function databaseFoldersValues(): array
    {
        return ['dbContainer' => 'app-db', 'database' => 'app', 'dumpPath' => '/srv/dumps', 'folders' => ['data' => ['path' => '/srv/data']]];
    }
}
