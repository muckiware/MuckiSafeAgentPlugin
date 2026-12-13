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

use MuckiSafeAgentPlugin\Service\Setup\Blueprint\Blueprint;
use MuckiSafeAgentPlugin\Service\Setup\BlueprintValidator;
use MuckiSafeAgentPlugin\Service\Setup\ReadMode;
use MuckiSafeAgentPlugin\Service\Setup\SetupException;
use MuckiSafeAgentPlugin\Service\Setup\SetupValuesValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SetupValuesValidatorTest extends TestCase
{
    private const TEMPLATE_DIRECTORY = __DIR__ . '/../../../../src/Resources/setup-templates';
    private const OPTIONS = ['keep' => 7, 'maximumKeep' => 30, 'maximumBytes' => 1073741824];

    /** @param array<string, mixed> $values */
    #[DataProvider('invalidHostValues')]
    public function testRejectsInvalidHostValues(string $template, array $values, string $field): void
    {
        $this->expectFields($template, $values, self::OPTIONS, [$field]);
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function invalidHostValues(): iterable
    {
        yield 'hex container id' => ['nextcloud', ['dbContainer' => 'abc123def456'] + self::nextcloud(), 'values.dbContainer'];
        yield 'container with space' => ['nextcloud', ['dbContainer' => 'my db'] + self::nextcloud(), 'values.dbContainer'];
        yield 'missing database' => ['nextcloud', array_diff_key(self::nextcloud(), ['database' => 1]), 'values.database'];
        yield 'database with slash' => ['nextcloud', ['database' => 'a/b'] + self::nextcloud(), 'values.database'];
        yield 'relative dump path' => ['nextcloud', ['dumpPath' => 'backups/db'] + self::nextcloud(), 'values.dumpPath'];
        yield 'dump path with dotdot' => ['nextcloud', ['dumpPath' => '/srv/../etc'] + self::nextcloud(), 'values.dumpPath'];
        yield 'relative folder path' => ['nextcloud', self::withFolderPath('nextcloud', 'data', 'srv/data'), 'values.folders.data.path'];
        yield 'trailing slash folder path' => ['nextcloud', self::withFolderPath('nextcloud', 'config', '/srv/config/'), 'values.folders.config.path'];
        yield 'health url without scheme' => ['nextcloud', ['healthUrl' => 'cloud.example.com/status.php'] + self::nextcloud(), 'values.healthUrl'];
        yield 'health url with userinfo' => ['nextcloud', ['healthUrl' => 'https://u:p@cloud.example.com/'] + self::nextcloud(), 'values.healthUrl'];
        yield 'missing ip ranges' => ['nextcloud', array_diff_key(self::nextcloud(), ['allowedIpRanges' => 1]), 'values.allowedIpRanges'];
        yield 'empty ip ranges' => ['nextcloud', ['allowedIpRanges' => []] + self::nextcloud(), 'values.allowedIpRanges'];
        yield 'non canonical cidr' => ['nextcloud', ['allowedIpRanges' => ['10.0.0.5/8']] + self::nextcloud(), 'values.allowedIpRanges'];
        yield 'too many ip ranges' => ['nextcloud', ['allowedIpRanges' => array_map(static fn (int $i): string => '10.' . $i . '.0.0/16', range(1, 17))] + self::nextcloud(), 'values.allowedIpRanges'];
        yield 'bad unit' => ['jellyfin', ['unit' => 'jellyfin'] + self::jellyfin(), 'values.unit'];
        yield 'missing dbUser for postgres' => ['immich', array_diff_key(self::immich(), ['dbUser' => 1]), 'values.dbUser'];
        yield 'missing app container' => ['bitwarden', array_diff_key(self::bitwarden(), ['appContainer' => 1]), 'values.appContainer'];
        yield 'dbUser for mariadb rejected' => ['nextcloud', ['dbUser' => 'root'] + self::nextcloud(), 'values.dbUser'];
        yield 'app container without command or stop rejected' => ['nextcloud', ['appContainer' => 'nextcloud-app'] + self::nextcloud(), 'values.appContainer'];
        yield 'unit for docker rejected' => ['nextcloud', ['unit' => 'x.service'] + self::nextcloud(), 'values.unit'];
        yield 'dumpPath for folder dump rejected' => ['immich', ['dumpPath' => '/srv/dump'] + self::immich(), 'values.dumpPath'];
        yield 'database for engine none rejected' => ['bitwarden', ['database' => 'x'] + self::bitwarden(), 'values.database'];
        yield 'health url without health check rejected' => ['bitwarden', ['healthUrl' => 'https://x.example/'] + self::bitwarden(), 'values.healthUrl'];
        yield 'unknown key' => ['nextcloud', ['bogus' => 1] + self::nextcloud(), 'values.bogus'];
        yield 'string uid' => ['nextcloud', ['principalUid' => '33'] + self::nextcloud(), 'values.principalUid'];
        yield 'non bool sameHost' => ['nextcloud', ['sameHost' => 'yes'] + self::nextcloud(), 'values.sameHost'];
        yield 'extra key on existing folder' => ['nextcloud', self::withFolder('nextcloud', 'data', ['path' => '/srv/data', 'label' => 'X']), 'values.folders.data.label'];
    }

    public function testPathsLongerThan255BytesAreFieldErrors(): void
    {
        $long = '/' . str_repeat('ä', 128);
        $values = self::nextcloud();
        $values['folders']['data']['path'] = $long;
        $values['dumpPath'] = $long;

        $this->expectFields('nextcloud', $values, self::OPTIONS, ['values.dumpPath', 'values.folders.data.path']);

        $values['folders']['data']['path'] = '/' . str_repeat('a', 254);
        $values['dumpPath'] = '/' . str_repeat('b', 254);
        $input = (new SetupValuesValidator())->validate(self::blueprint('nextcloud'), $values, self::OPTIONS, ReadMode::Acl);
        self::assertSame('/' . str_repeat('b', 254), $input->values['dumpPath']);
    }

    public function testCollectsAllFieldErrors(): void
    {
        $values = ['dbContainer' => 'my db', 'database' => 'a/b', 'dumpPath' => 'x', 'principalGid' => 0] + self::nextcloud();

        $this->expectFields('nextcloud', $values, self::OPTIONS + ['maxEntries' => ['data' => 0]], [
            'values.dbContainer', 'values.database', 'values.dumpPath', 'values.principalGid', 'options.maxEntries.data',
        ]);
    }

    public function testAcceptsValidValuesAndAppliesDefaults(): void
    {
        $input = (new SetupValuesValidator())->validate(self::blueprint('nextcloud'), self::nextcloud(), self::OPTIONS, ReadMode::Acl);

        self::assertSame([
            'dbContainer' => 'nextcloud-db',
            'database' => 'nextcloud',
            'dumpPath' => '/srv/dumps',
            'healthUrl' => 'https://cloud.example.com/status.php',
            'allowedIpRanges' => ['10.0.0.0/8'],
            'folders' => ['data' => ['path' => '/srv/data'], 'config' => ['path' => '/srv/config']],
            'principalUid' => 33,
            'principalGid' => 33,
            'sameHost' => false,
        ], $input->values);
        self::assertSame(self::blueprint('nextcloud')->toArray(), $input->blueprint->toArray());
    }

    public function testAppliesOptionDefaults(): void
    {
        $input = (new SetupValuesValidator())->validate(self::blueprint('nextcloud'), self::nextcloud(), self::OPTIONS, ReadMode::Acl);

        self::assertSame([
            'keep' => 7,
            'maximumKeep' => 30,
            'maximumBytes' => 1073741824,
            'maxEntries' => ['data' => 100000, 'config' => 100000],
            'failOnError' => true,
            'defaultTimeoutSeconds' => 600,
            'maxTimeoutSeconds' => 1800,
            'widenMode' => ['data' => false, 'config' => false],
        ], $input->options);
        self::assertSame(ReadMode::Acl, $input->readMode);
    }

    public function testWidenModeMissingKeysAreFalse(): void
    {
        $input = (new SetupValuesValidator())->validate(self::blueprint('nextcloud'), self::nextcloud(), self::OPTIONS + ['widenMode' => ['config' => true]], ReadMode::Acl);

        self::assertSame(['data' => false, 'config' => true], $input->options['widenMode']);
    }

    public function testUnknownWidenModeKeyIsRejected(): void
    {
        $this->expectFields('nextcloud', self::nextcloud(), self::OPTIONS + ['widenMode' => ['nope' => true, 'data' => true]], ['options.widenMode.nope']);
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function invalidWidenMode(): iterable
    {
        yield 'not a map' => [true, 'options.widenMode'];
        yield 'string flag' => [['data' => 'yes'], 'options.widenMode.data'];
        yield 'int flag' => [['config' => 1], 'options.widenMode.config'];
    }

    #[DataProvider('invalidWidenMode')]
    public function testRejectsInvalidWidenMode(mixed $widenMode, string $field): void
    {
        $this->expectFields('nextcloud', self::nextcloud(), self::OPTIONS + ['widenMode' => $widenMode], [$field]);
    }

    public function testCapabilityModeStoresWidenModeAndKeepsTheMode(): void
    {
        $input = (new SetupValuesValidator())->validate(
            self::blueprint('nextcloud'),
            self::nextcloud(),
            self::OPTIONS + ['widenMode' => ['data' => true]],
            ReadMode::Capability
        );

        self::assertSame(ReadMode::Capability, $input->readMode);
        self::assertSame(['data' => true, 'config' => false], $input->options['widenMode']);
    }

    public function testWidenModeCoversAddedFolders(): void
    {
        $original = self::blueprint('database-folders');
        $values = self::databaseFolders();
        $values['folders']['media'] = ['path' => '/srv/media', 'label' => 'Medien'];

        $input = (new SetupValuesValidator())->validate($original, $values, self::OPTIONS + ['widenMode' => ['media' => true]], ReadMode::Acl);

        self::assertSame(['data' => false, 'media' => true], $input->options['widenMode']);
    }

    public function testMissingKeepAndMaximumsGetDefaults(): void
    {
        $input = (new SetupValuesValidator())->validate(self::blueprint('nextcloud'), self::nextcloud(), [], ReadMode::Acl);

        self::assertSame(10, $input->options['keep']);
        self::assertSame(10, $input->options['maximumKeep']);
        self::assertSame(21474836480, $input->options['maximumBytes']);
    }

    public function testExplicitOptionsAreKept(): void
    {
        $options = self::OPTIONS + ['maxEntries' => ['config' => 50], 'failOnError' => false, 'defaultTimeoutSeconds' => 45, 'maxTimeoutSeconds' => 45];
        $input = (new SetupValuesValidator())->validate(self::blueprint('nextcloud'), self::nextcloud(), $options, ReadMode::Acl);

        self::assertSame(['data' => 100000, 'config' => 50], $input->options['maxEntries']);
        self::assertFalse($input->options['failOnError']);
        self::assertSame(45, $input->options['maxTimeoutSeconds']);
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('invalidOptions')]
    public function testRejectsInvalidOptions(array $options, string $field): void
    {
        $this->expectFields('nextcloud', self::nextcloud(), $options, [$field]);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidOptions(): iterable
    {
        yield 'keep zero' => [['keep' => 0] + self::OPTIONS, 'options.keep'];
        yield 'maximumKeep too large' => [['maximumKeep' => 10001] + self::OPTIONS, 'options.maximumKeep'];
        yield 'maximumBytes zero' => [['maximumBytes' => 0] + self::OPTIONS, 'options.maximumBytes'];
        yield 'timeout too small' => [['defaultTimeoutSeconds' => 44] + self::OPTIONS, 'options.defaultTimeoutSeconds'];
        yield 'max timeout too large' => [['maxTimeoutSeconds' => 1801] + self::OPTIONS, 'options.maxTimeoutSeconds'];
        yield 'max timeout below default' => [['defaultTimeoutSeconds' => 900, 'maxTimeoutSeconds' => 600] + self::OPTIONS, 'options.maxTimeoutSeconds'];
        yield 'failOnError string' => [['failOnError' => 'no'] + self::OPTIONS, 'options.failOnError'];
        yield 'maxEntries unknown folder' => [['maxEntries' => ['nope' => 5]] + self::OPTIONS, 'options.maxEntries.nope'];
        yield 'maxEntries too large' => [['maxEntries' => ['data' => 10000001]] + self::OPTIONS, 'options.maxEntries.data'];
        yield 'unknown option' => [['bogus' => 1] + self::OPTIONS, 'options.bogus'];
    }

    public function testKeepMustNotExceedMaximumKeep(): void
    {
        $this->expectFields('nextcloud', self::nextcloud(), ['keep' => 31, 'maximumKeep' => 30] + self::OPTIONS, ['options.keep']);
    }

    public function testExtendableFoldersAddedToBlueprintCopy(): void
    {
        $values = self::databaseFolders();
        $values['folders']['media'] = ['path' => '/srv/media', 'label' => 'Medien'];
        $original = self::blueprint('database-folders');

        $input = (new SetupValuesValidator())->validate($original, $values, self::OPTIONS + ['maxEntries' => ['media' => 5]], ReadMode::Acl);

        self::assertCount(1, $original->folders);
        self::assertCount(2, $input->blueprint->folders);
        $added = $input->blueprint->folder('media');
        self::assertNotNull($added);
        self::assertSame('Medien', $added->label);
        self::assertTrue($added->recursive);
        self::assertTrue($added->grantRead);
        self::assertSame([], $added->requiredRelativePaths);
        self::assertSame(['data' => ['path' => '/srv/data'], 'media' => ['path' => '/srv/media']], $input->values['folders']);
        self::assertSame(['data' => 100000, 'media' => 5], $input->options['maxEntries']);
        self::assertEquals($input->blueprint, (new BlueprintValidator())->validate($input->blueprint->toArray()));
    }

    /** @param array<string, mixed> $folder */
    #[DataProvider('invalidAddedFolders')]
    public function testRejectsInvalidAddedFolders(string $key, array $folder, string $field): void
    {
        $values = self::databaseFolders();
        $values['folders'][$key] = $folder;

        $this->expectFields('database-folders', $values, self::OPTIONS, [$field]);
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function invalidAddedFolders(): iterable
    {
        yield 'missing label' => ['media', ['path' => '/srv/media'], 'values.folders.media.label'];
        yield 'blank label' => ['media', ['path' => '/srv/media', 'label' => '  '], 'values.folders.media.label'];
        yield 'control char label' => ['media', ['path' => '/srv/media', 'label' => "a\nb"], 'values.folders.media.label'];
        yield 'long label' => ['media', ['path' => '/srv/media', 'label' => str_repeat('a', 256)], 'values.folders.media.label'];
        yield 'bad key uppercase' => ['Media', ['path' => '/srv/media', 'label' => 'M'], 'values.folders.Media'];
        yield 'key too long' => ['abcdefghijklm', ['path' => '/srv/media', 'label' => 'M'], 'values.folders.abcdefghijklm'];
        yield 'bad path' => ['media', ['path' => 'media', 'label' => 'M'], 'values.folders.media.path'];
    }

    public function testRejectsReservedAddedFolderKey(): void
    {
        $values = self::databaseFolders();
        $values['folders']['db-dump'] = ['path' => '/srv/db-dump', 'label' => 'Dump'];

        $this->expectFields('database-folders', $values, self::OPTIONS, ['values.folders.db-dump']);
    }

    public function testUnknownFolderRejectedWhenNotExtendable(): void
    {
        $values = self::nextcloud();
        $values['folders']['extra'] = ['path' => '/srv/extra', 'label' => 'Extra'];

        $this->expectFields('nextcloud', $values, self::OPTIONS, ['values.folders.extra']);
    }

    public function testRejectsPrivilegedPrincipal(): void
    {
        $this->expectFields('nextcloud', ['principalUid' => 0] + self::nextcloud(), self::OPTIONS, ['values.principalUid']);
    }

    public function testAcceptsOtherBlueprints(): void
    {
        $validator = new SetupValuesValidator();

        $immich = $validator->validate(self::blueprint('immich'), self::immich(), self::OPTIONS, ReadMode::Acl);
        self::assertSame('postgres', $immich->values['dbUser']);
        self::assertArrayNotHasKey('dumpPath', $immich->values);
        $jellyfin = $validator->validate(self::blueprint('jellyfin'), self::jellyfin(), self::OPTIONS, ReadMode::Acl);
        self::assertSame('jellyfin.service', $jellyfin->values['unit']);
        $bitwarden = $validator->validate(self::blueprint('bitwarden'), self::bitwarden() + ['sameHost' => true, 'principalUid' => 1000], self::OPTIONS, ReadMode::Acl);
        self::assertSame('bitwarden-api', $bitwarden->values['appContainer']);
        self::assertSame(1000, $bitwarden->values['principalUid']);
        self::assertTrue($bitwarden->values['sameHost']);
    }

    public function testDockerStopNeedsTheAppContainer(): void
    {
        $data = json_decode((string) file_get_contents(self::TEMPLATE_DIRECTORY . '/nextcloud.json'), true, 512, JSON_THROW_ON_ERROR);
        $data['blueprint']['runtime']['stopDuringBackup'] = true;
        $data['blueprint']['healthCheck']['phase'] = 'finally';
        $blueprint = (new BlueprintValidator())->validate($data['blueprint']);

        try {
            (new SetupValuesValidator())->validate($blueprint, self::nextcloud(), self::OPTIONS, ReadMode::Acl);
            self::fail('Expected SetupException.');
        } catch (SetupException $exception) {
            self::assertSame(['values.appContainer'], $exception->fields);
        }
        $input = (new SetupValuesValidator())->validate($blueprint, ['appContainer' => 'nextcloud-app'] + self::nextcloud(), self::OPTIONS, ReadMode::Acl);
        self::assertSame('nextcloud-app', $input->values['appContainer']);
    }

    /**
     * @param array<mixed> $values
     * @param array<mixed> $options
     * @param list<string> $fields
     */
    private function expectFields(string $template, array $values, array $options, array $fields): void
    {
        try {
            (new SetupValuesValidator())->validate(self::blueprint($template), $values, $options, ReadMode::Acl);
            self::fail('Expected SetupException.');
        } catch (SetupException $exception) {
            self::assertSame(SetupException::INVALID_VALUES, $exception->errorCode);
            $actual = $exception->fields;
            sort($actual);
            sort($fields);
            self::assertSame($fields, $actual);
        }
    }

    private static function blueprint(string $template): Blueprint
    {
        $data = json_decode((string) file_get_contents(self::TEMPLATE_DIRECTORY . '/' . $template . '.json'), true, 512, JSON_THROW_ON_ERROR);

        return (new BlueprintValidator())->validate($data['blueprint']);
    }

    /** @return array<string, mixed> */
    private static function nextcloud(): array
    {
        return [
            'dbContainer' => 'nextcloud-db',
            'database' => 'nextcloud',
            'dumpPath' => '/srv/dumps',
            'healthUrl' => 'https://cloud.example.com/status.php',
            'allowedIpRanges' => ['10.0.0.0/8'],
            'folders' => ['data' => ['path' => '/srv/data'], 'config' => ['path' => '/srv/config']],
        ];
    }

    /** @return array<string, mixed> */
    private static function immich(): array
    {
        $folders = [];
        foreach (['upload', 'thumbs', 'video', 'profile'] as $key) {
            $folders[$key] = ['path' => '/srv/immich/' . $key];
        }

        return ['dbContainer' => 'immich-db', 'database' => 'immich', 'dbUser' => 'postgres', 'folders' => $folders];
    }

    /** @return array<string, mixed> */
    private static function jellyfin(): array
    {
        return [
            'unit' => 'jellyfin.service',
            'healthUrl' => 'http://localhost:8096/System/Info/Public',
            'allowedIpRanges' => ['127.0.0.0/8'],
            'folders' => ['data' => ['path' => '/var/lib/jellyfin'], 'config' => ['path' => '/etc/jellyfin']],
        ];
    }

    /** @return array<string, mixed> */
    private static function bitwarden(): array
    {
        return ['appContainer' => 'bitwarden-api', 'folders' => ['install' => ['path' => '/opt/bitwarden']]];
    }

    /** @return array<string, mixed> */
    private static function databaseFolders(): array
    {
        return ['dbContainer' => 'app-db', 'database' => 'app', 'dumpPath' => '/srv/dumps', 'folders' => ['data' => ['path' => '/srv/data']]];
    }

    /** @return array<string, mixed> */
    private static function withFolderPath(string $template, string $key, string $path): array
    {
        return self::withFolder($template, $key, ['path' => $path]);
    }

    /**
     * @param array<string, mixed> $folder
     * @return array<string, mixed>
     */
    private static function withFolder(string $template, string $key, array $folder): array
    {
        self::assertNotSame('', $template);
        $values = self::nextcloud();
        $values['folders'][$key] = $folder;

        return $values;
    }
}
