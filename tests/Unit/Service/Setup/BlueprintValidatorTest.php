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
use MuckiSafeAgentPlugin\Service\Setup\SetupException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BlueprintValidatorTest extends TestCase
{
    private const TEMPLATE_DIRECTORY = __DIR__ . '/../../../../src/Resources/setup-templates';

    public function testAllBuiltInTemplatesExist(): void
    {
        $names = array_map(static fn (string $file): string => basename($file, '.json'), self::templateFiles());
        sort($names);

        self::assertSame(['bitwarden', 'database-folders', 'immich', 'jellyfin', 'nextcloud', 'paperless-ngx', 'timemachine'], $names);
    }

    #[DataProvider('builtInTemplates')]
    public function testBuiltInTemplatesAreValid(string $file): void
    {
        $template = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($template);
        self::assertSame(['label', 'description', 'blueprint'], array_keys($template));
        self::assertIsString($template['label']);
        self::assertNotSame('', $template['label']);
        self::assertIsString($template['description']);

        $blueprint = (new BlueprintValidator())->validate($template['blueprint']);

        self::assertInstanceOf(Blueprint::class, $blueprint);
        self::assertSame($template['blueprint'], $blueprint->toArray());
    }

    /** @return iterable<string, array{string}> */
    public static function builtInTemplates(): iterable
    {
        foreach (self::templateFiles() as $file) {
            yield basename($file, '.json') => [$file];
        }
    }

    public function testExposesTypedValues(): void
    {
        $blueprint = (new BlueprintValidator())->validate(self::validBlueprint());

        self::assertSame(1, $blueprint->version);
        self::assertSame('docker', $blueprint->runtime->kind);
        self::assertSame('mariadb', $blueprint->database->engine);
        self::assertSame('nextcloud', $blueprint->database->defaultDatabase);
        self::assertSame(['kind' => 'own'], $blueprint->database->dumpLocation);
        self::assertCount(2, $blueprint->folders);
        self::assertSame('config', $blueprint->folders[1]->key);
        self::assertSame(['config.php'], $blueprint->folders[1]->requiredRelativePaths);
        self::assertNotNull($blueprint->healthCheck);
        self::assertSame([200], $blueprint->healthCheck->expectedStatuses);
        self::assertSame(['installed' => true, 'maintenance' => false], $blueprint->healthCheck->jsonFields);
        self::assertNull($blueprint->containerCommand);
        self::assertNull($blueprint->notice);
    }

    public function testRejectsUnknownKey(): void
    {
        $raw = self::validBlueprint();
        $raw['runtime']['extra'] = true;
        $raw['unexpected'] = 1;

        $exception = self::rejection($raw);

        self::assertContains('runtime.extra', $exception->fields);
        self::assertContains('unexpected', $exception->fields);
    }

    public function testRejectsShellArgv(): void
    {
        $raw = self::validBlueprint();
        $raw['containerCommand'] = [
            'argv' => ['bash', '-c', 'x'],
            'timeoutSeconds' => 600,
            'outputFolderKey' => 'data',
            'outputDirectory' => 'backups',
            'outputSuffix' => '.BAK',
        ];

        self::assertSame(['containerCommand.argv'], self::rejection($raw)->fields);
    }

    public function testRejectsFinallyHealthCheckWithoutStop(): void
    {
        $raw = self::validBlueprint();
        $raw['healthCheck']['phase'] = 'finally';

        self::assertSame(['healthCheck.phase'], self::rejection($raw)->fields);
    }

    public function testDockerStopStopsTheContainerNotAService(): void
    {
        $raw = self::validBlueprint();
        $raw['runtime']['stopDuringBackup'] = true;
        $raw['healthCheck']['phase'] = 'finally';

        $blueprint = (new BlueprintValidator())->validate($raw);

        self::assertTrue($blueprint->runtime->stopsContainer());
        self::assertFalse($blueprint->runtime->stopsService());
        self::assertSame($raw, $blueprint->toArray());
    }

    public function testRejectsEmptyBlueprint(): void
    {
        $raw = [
            'version' => 1,
            'runtime' => ['kind' => 'docker', 'stopDuringBackup' => false],
            'database' => ['engine' => 'none'],
            'folders' => [],
            'foldersExtendable' => true,
        ];

        self::assertSame(['blueprint'], self::rejection($raw)->fields);
    }

    public function testRejectsDanglingFolderKey(): void
    {
        $raw = self::validBlueprint();
        $raw['database']['dumpLocation'] = ['kind' => 'folder', 'folderKey' => 'missing', 'directory' => 'backups'];

        self::assertSame(['database.dumpLocation.folderKey'], self::rejection($raw)->fields);
    }

    public function testRejectsDanglingOutputFolderKey(): void
    {
        $raw = self::validBlueprint();
        $raw['containerCommand'] = [
            'argv' => ['/backup-db.sh'],
            'timeoutSeconds' => 600,
            'outputFolderKey' => 'missing',
            'outputDirectory' => 'backups',
            'outputSuffix' => '.BAK',
        ];

        self::assertSame(['containerCommand.outputFolderKey'], self::rejection($raw)->fields);
    }

    public function testRejectsReservedFolderKey(): void
    {
        $raw = self::validBlueprint();
        $raw['folders'][0]['key'] = 'dumps';

        self::assertSame(['folders.0.key'], self::rejection($raw)->fields);
    }

    public function testSystemdStopAllowsFinallyHealthCheck(): void
    {
        $raw = self::validBlueprint();
        $raw['runtime'] = ['kind' => 'systemd', 'stopDuringBackup' => true, 'defaultUnit' => 'nextcloud.service'];
        $raw['healthCheck']['phase'] = 'finally';

        $blueprint = (new BlueprintValidator())->validate($raw);

        self::assertTrue($blueprint->runtime->stopDuringBackup);
        self::assertSame('nextcloud.service', $blueprint->runtime->defaultUnit);
        self::assertSame($raw, $blueprint->toArray());
    }

    public function testNoServiceControlAcceptsFoldersAndPostHealthCheck(): void
    {
        $raw = self::foldersOnlyBlueprint();

        $blueprint = (new BlueprintValidator())->validate($raw);

        self::assertTrue($blueprint->runtime->isNone());
        self::assertFalse($blueprint->runtime->stopsService());
        self::assertFalse($blueprint->runtime->stopsContainer());
        self::assertSame($raw, $blueprint->toArray());
    }

    /** @param list<string> $fields */
    #[DataProvider('invalidFoldersOnlyCases')]
    public function testNoServiceControlRejectsServiceFeatures(\Closure $mutate, array $fields): void
    {
        $raw = self::foldersOnlyBlueprint();
        $mutate($raw);

        self::assertSame($fields, self::rejection($raw)->fields);
    }

    /** @return iterable<string, array{\Closure, list<string>}> */
    public static function invalidFoldersOnlyCases(): iterable
    {
        yield 'stop' => [static function (array &$raw): void { $raw['runtime']['stopDuringBackup'] = true; }, ['runtime.stopDuringBackup']];
        yield 'unit' => [static function (array &$raw): void { $raw['runtime']['defaultUnit'] = 'x.service'; }, ['runtime.defaultUnit']];
        yield 'database' => [static function (array &$raw): void {
            $raw['database'] = ['engine' => 'mariadb', 'dumpLocation' => ['kind' => 'own']];
        }, ['database.engine']];
        yield 'container command' => [static function (array &$raw): void {
            $raw['containerCommand'] = ['argv' => ['/x.sh'], 'timeoutSeconds' => 60, 'outputFolderKey' => 'data', 'outputDirectory' => '.', 'outputSuffix' => '.BAK'];
        }, ['containerCommand']];
        yield 'finally health check' => [static function (array &$raw): void { $raw['healthCheck']['phase'] = 'finally'; }, ['healthCheck.phase']];
        yield 'no folders' => [static function (array &$raw): void { $raw['folders'] = []; unset($raw['healthCheck']); }, ['blueprint']];
    }

    /** @param list<string> $fields */
    #[DataProvider('invalidCases')]
    public function testRejectsInvalidValues(\Closure $mutate, array $fields): void
    {
        $raw = self::validBlueprint();
        $mutate($raw);

        self::assertSame($fields, self::rejection($raw)->fields);
    }

    /** @return iterable<string, array{\Closure, list<string>}> */
    public static function invalidCases(): iterable
    {
        yield 'version 2' => [static function (array &$raw): void { $raw['version'] = 2; }, ['version']];
        yield 'missing runtime' => [static function (array &$raw): void { unset($raw['runtime']); }, ['runtime']];
        yield 'runtime kind' => [static function (array &$raw): void { $raw['runtime']['kind'] = 'podman'; }, ['runtime.kind']];
        yield 'unit with docker' => [static function (array &$raw): void { $raw['runtime']['defaultUnit'] = 'x.service'; }, ['runtime.defaultUnit']];
        yield 'bad unit' => [static function (array &$raw): void {
            $raw['runtime'] = ['kind' => 'systemd', 'stopDuringBackup' => false, 'defaultUnit' => 'x.timer'];
        }, ['runtime.defaultUnit']];
        yield 'engine sqlite' => [static function (array &$raw): void { $raw['database']['engine'] = 'sqlite'; }, ['database.engine']];
        yield 'none with dump' => [static function (array &$raw): void { $raw['database']['engine'] = 'none'; }, ['database.defaultDatabase', 'database.dumpLocation']];
        yield 'missing dump' => [static function (array &$raw): void { unset($raw['database']['dumpLocation']); }, ['database.dumpLocation']];
        yield 'dump kind' => [static function (array &$raw): void { $raw['database']['dumpLocation'] = ['kind' => 'tmp']; }, ['database.dumpLocation.kind']];
        yield 'dump directory' => [static function (array &$raw): void {
            $raw['database']['dumpLocation'] = ['kind' => 'folder', 'folderKey' => 'data', 'directory' => '../x'];
        }, ['database.dumpLocation.directory']];
        yield 'own with directory' => [static function (array &$raw): void {
            $raw['database']['dumpLocation'] = ['kind' => 'own', 'directory' => 'x'];
        }, ['database.dumpLocation.directory']];
        yield 'folder key too long' => [static function (array &$raw): void { $raw['folders'][0]['key'] = 'abcdefghijklm'; }, ['folders.0.key']];
        yield 'folder key no alias' => [static function (array &$raw): void { $raw['folders'][0]['key'] = 'Data'; }, ['folders.0.key']];
        yield 'duplicate folder key' => [static function (array &$raw): void { $raw['folders'][1]['key'] = 'data'; }, ['folders.1.key']];
        yield 'folder recursive string' => [static function (array &$raw): void { $raw['folders'][0]['recursive'] = 'yes'; }, ['folders.0.recursive']];
        yield 'folder label empty' => [static function (array &$raw): void { $raw['folders'][0]['label'] = ''; }, ['folders.0.label']];
        yield 'folder path unsafe' => [static function (array &$raw): void { $raw['folders'][1]['requiredRelativePaths'] = ['/etc/passwd']; }, ['folders.1.requiredRelativePaths']];
        yield 'folder checks nothing' => [static function (array &$raw): void { $raw['folders'][0]['recursive'] = false; }, ['folders.0.recursive']];
        yield 'folders not a list' => [static function (array &$raw): void { $raw['folders'] = ['a' => $raw['folders'][0]]; }, ['folders']];
        yield 'statuses unsorted' => [static function (array &$raw): void { $raw['healthCheck']['expectedStatuses'] = [302, 200]; }, ['healthCheck.expectedStatuses']];
        yield 'statuses duplicate' => [static function (array &$raw): void { $raw['healthCheck']['expectedStatuses'] = [200, 200]; }, ['healthCheck.expectedStatuses']];
        yield 'status out of range' => [static function (array &$raw): void { $raw['healthCheck']['expectedStatuses'] = [99]; }, ['healthCheck.expectedStatuses']];
        yield 'statuses empty' => [static function (array &$raw): void { $raw['healthCheck']['expectedStatuses'] = []; }, ['healthCheck.expectedStatuses']];
        yield 'statuses 17' => [static function (array &$raw): void { $raw['healthCheck']['expectedStatuses'] = range(200, 216); }, ['healthCheck.expectedStatuses']];
        yield 'health path' => [static function (array &$raw): void { $raw['healthCheck']['defaultPath'] = '//evil'; }, ['healthCheck.defaultPath']];
        yield 'location not expected' => [static function (array &$raw): void { $raw['healthCheck']['locations'] = [302 => '/login']; }, ['healthCheck.locations']];
        yield 'json field array' => [static function (array &$raw): void { $raw['healthCheck']['jsonFields'] = ['a' => [1]]; }, ['healthCheck.jsonFields']];
        yield 'phase' => [static function (array &$raw): void { $raw['healthCheck']['phase'] = 'pre'; }, ['healthCheck.phase']];
        yield 'timeout' => [static function (array &$raw): void {
            $raw['containerCommand'] = ['argv' => ['/x.sh'], 'timeoutSeconds' => 1801, 'outputFolderKey' => 'data', 'outputDirectory' => '.', 'outputSuffix' => '.BAK'];
        }, ['containerCommand.timeoutSeconds']];
        yield 'suffix' => [static function (array &$raw): void {
            $raw['containerCommand'] = ['argv' => ['/x.sh'], 'timeoutSeconds' => 60, 'outputFolderKey' => 'data', 'outputDirectory' => '.', 'outputSuffix' => '*.BAK'];
        }, ['containerCommand.outputSuffix']];
        yield 'notice empty' => [static function (array &$raw): void { $raw['notice'] = ''; }, ['notice']];
        yield 'extendable missing' => [static function (array &$raw): void { unset($raw['foldersExtendable']); }, ['foldersExtendable']];
    }

    /** @return array<string, mixed> */
    private static function foldersOnlyBlueprint(): array
    {
        return [
            'version' => 1,
            'runtime' => ['kind' => 'none', 'stopDuringBackup' => false],
            'database' => ['engine' => 'none'],
            'folders' => [
                ['key' => 'data', 'label' => 'Daten', 'recursive' => true, 'grantRead' => true, 'requiredRelativePaths' => [], 'largeTree' => false],
            ],
            'foldersExtendable' => true,
            'healthCheck' => ['phase' => 'post', 'defaultPath' => '/', 'expectedStatuses' => [200]],
        ];
    }

    /** @return array<string, mixed> */
    private static function validBlueprint(): array
    {
        return [
            'version' => 1,
            'runtime' => ['kind' => 'docker', 'stopDuringBackup' => false],
            'database' => ['engine' => 'mariadb', 'defaultDatabase' => 'nextcloud', 'dumpLocation' => ['kind' => 'own']],
            'folders' => [
                ['key' => 'data', 'label' => 'Daten', 'recursive' => true, 'grantRead' => true, 'requiredRelativePaths' => [], 'largeTree' => true],
                ['key' => 'config', 'label' => 'Konfiguration', 'recursive' => true, 'grantRead' => true, 'requiredRelativePaths' => ['config.php'], 'largeTree' => false],
            ],
            'foldersExtendable' => false,
            'healthCheck' => [
                'phase' => 'post',
                'defaultPath' => '/status.php',
                'expectedStatuses' => [200],
                'jsonFields' => ['installed' => true, 'maintenance' => false],
            ],
        ];
    }

    /** @param array<mixed> $raw */
    private static function rejection(array $raw): SetupException
    {
        try {
            (new BlueprintValidator())->validate($raw);
        } catch (SetupException $exception) {
            self::assertSame(SetupException::INVALID_BLUEPRINT, $exception->errorCode);

            return $exception;
        }
        self::fail('Blueprint was accepted.');
    }

    /** @return list<string> */
    private static function templateFiles(): array
    {
        $files = glob(self::TEMPLATE_DIRECTORY . '/*.json');

        return $files === false ? [] : $files;
    }
}
