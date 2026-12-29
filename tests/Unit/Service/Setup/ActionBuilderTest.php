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

use MuckiSafeAgentPlugin\Core\Job\IdempotencyClass;
use MuckiSafeAgentPlugin\Core\Job\JobPhase;
use MuckiSafeAgentPlugin\Service\Action\ActionDefinitionValidator;
use MuckiSafeAgentPlugin\Service\Setup\ActionBuilder;
use MuckiSafeAgentPlugin\Service\Setup\Blueprint\Blueprint;
use MuckiSafeAgentPlugin\Service\Setup\BlueprintValidator;
use MuckiSafeAgentPlugin\Service\Setup\MaintenancePurpose;
use MuckiSafeAgentPlugin\Service\Setup\ReadMode;
use MuckiSafeAgentPlugin\Service\Setup\SetupInput;
use MuckiSafeAgentPlugin\Service\Setup\SetupValuesValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ActionBuilderTest extends TestCase
{
    private const TEMPLATE_DIRECTORY = __DIR__ . '/../../../../src/Resources/setup-templates';
    private const EXAMPLE_DIRECTORY = __DIR__ . '/../../../../examples/actions';

    #[DataProvider('templates')]
    public function testEveryBuiltInProducesValidActions(string $template, string $shortName): void
    {
        $actions = (new ActionBuilder())->build($shortName, self::input($template));

        self::assertNotSame([], $actions);
        foreach ($actions as $phase => $action) {
            self::assertSame($phase, $action->phase->value);
            (new ActionDefinitionValidator())->validate(json_decode($action->definition, false, 512, JSON_THROW_ON_ERROR));
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function templates(): iterable
    {
        foreach (['nextcloud' => 'nextcloud', 'immich' => 'immich', 'paperless-ngx' => 'paperless', 'bitwarden' => 'bitwarden',
                     'jellyfin' => 'jellyfin', 'database-folders' => 'app', 'timemachine' => 'timemachine'] as $template => $shortName) {
            yield $template => [$template, $shortName];
        }
    }

    public function testNextcloudPreOrderAndPostPhase(): void
    {
        $actions = (new ActionBuilder())->build('nextcloud', self::input('nextcloud'));

        self::assertSame(['pre', 'post'], array_keys($actions));
        self::assertSame([
            'version' => 1,
            'steps' => [
                ['primitive' => 'file.write-pipeline', 'sourceCommandAlias' => 'nextcloud-db-dump',
                    'destinationAlias' => 'nextcloud-db-dumps', 'transforms' => ['gzip'], 'nameFromRunId' => true],
                ['primitive' => 'file.retention', 'pathAlias' => 'nextcloud-dumps', 'manifestAlias' => 'nextcloud-db-dumps', 'keep' => 10],
                ['primitive' => 'filesystem.acl.read', 'pathAlias' => 'nextcloud-data', 'principalAlias' => 'nextcloud-reader'],
                ['primitive' => 'filesystem.acl.read', 'pathAlias' => 'nextcloud-config', 'principalAlias' => 'nextcloud-reader'],
                ['primitive' => 'filesystem.assert-readable', 'checkAlias' => 'nextcloud-data-readable'],
                ['primitive' => 'filesystem.assert-readable', 'checkAlias' => 'nextcloud-config-readable'],
                ['primitive' => 'filesystem.assert-readable', 'checkAlias' => 'nextcloud-db-dump-readable'],
            ],
        ], json_decode($actions['pre']->definition, true, 512, JSON_THROW_ON_ERROR));
        self::assertSame([
            'version' => 1,
            'steps' => [['primitive' => 'service.wait-http', 'endpointAlias' => 'nextcloud-health', 'expectedStatuses' => [200]]],
        ], json_decode($actions['post']->definition, true, 512, JSON_THROW_ON_ERROR));
    }

    public function testCapabilityModeHasNoAclReadAndCapabilityChecks(): void
    {
        $input = (new SetupValuesValidator())->validate(self::blueprint('nextcloud'), self::values('nextcloud'), [], ReadMode::Capability);

        $actions = (new ActionBuilder())->build('nextcloud', $input);

        $steps = $this->decode($actions['pre']->definition)['steps'];
        self::assertSame([], array_values(array_filter($steps, static fn (array $step): bool => $step['primitive'] === 'filesystem.acl.read')));
        self::assertSame([
            ['primitive' => 'filesystem.assert-readable', 'checkAlias' => 'nextcloud-data-readable'],
            ['primitive' => 'filesystem.assert-readable', 'checkAlias' => 'nextcloud-config-readable'],
            ['primitive' => 'filesystem.assert-readable', 'checkAlias' => 'nextcloud-db-dump-readable'],
        ], array_slice($steps, -3));
        self::assertCount(5, $steps);
    }

    public function testCapabilityModeIgnoresWidenMode(): void
    {
        $options = ['widenMode' => ['data' => true, 'config' => true]];
        $input = (new SetupValuesValidator())->validate(self::blueprint('nextcloud'), self::values('nextcloud'), $options, ReadMode::Capability);

        $definition = (new ActionBuilder())->build('nextcloud', $input)['pre']->definition;

        self::assertStringNotContainsString('widenMode', $definition);
        self::assertStringNotContainsString('filesystem.acl.read', $definition);
    }

    public function testAclModeWidenModeOnlyForOptedFolders(): void
    {
        $input = (new SetupValuesValidator())->validate(
            self::blueprint('nextcloud'),
            self::values('nextcloud'),
            ['widenMode' => ['config' => true, 'data' => false]],
            ReadMode::Acl
        );

        $actions = (new ActionBuilder())->build('nextcloud', $input);

        $aclSteps = array_values(array_filter(
            $this->decode($actions['pre']->definition)['steps'],
            static fn (array $step): bool => $step['primitive'] === 'filesystem.acl.read'
        ));
        self::assertSame([
            ['primitive' => 'filesystem.acl.read', 'pathAlias' => 'nextcloud-data', 'principalAlias' => 'nextcloud-reader'],
            ['primitive' => 'filesystem.acl.read', 'pathAlias' => 'nextcloud-config', 'principalAlias' => 'nextcloud-reader', 'widenMode' => true],
        ], $aclSteps);
        (new ActionDefinitionValidator())->validate(json_decode($actions['pre']->definition, false, 512, JSON_THROW_ON_ERROR));
    }

    public function testAclModeWithoutWidenModeOptionOmitsTheKey(): void
    {
        $definition = (new ActionBuilder())->build('nextcloud', self::input('nextcloud'))['pre']->definition;

        self::assertSame(ReadMode::Acl, self::input('nextcloud')->readMode);
        self::assertStringNotContainsString('widenMode', $definition);
    }

    public function testBuildPrepareContainsOnlyAclAndChecks(): void
    {
        $action = (new ActionBuilder())->buildMaintenance('nextcloud', self::input('nextcloud'), MaintenancePurpose::Prepare);

        self::assertNotNull($action);
        self::assertSame(JobPhase::Pre, $action->phase);
        self::assertSame([
            'version' => 1,
            'steps' => [
                ['primitive' => 'filesystem.acl.read', 'pathAlias' => 'nextcloud-data', 'principalAlias' => 'nextcloud-reader'],
                ['primitive' => 'filesystem.acl.read', 'pathAlias' => 'nextcloud-config', 'principalAlias' => 'nextcloud-reader'],
                ['primitive' => 'filesystem.assert-readable', 'checkAlias' => 'nextcloud-data-readable'],
                ['primitive' => 'filesystem.assert-readable', 'checkAlias' => 'nextcloud-config-readable'],
            ],
        ], $this->decode($action->definition));
    }

    public function testBuildPrepareOmitsContainerCommandSteps(): void
    {
        $action = (new ActionBuilder())->buildMaintenance('bitwarden', self::input('bitwarden'), MaintenancePurpose::Prepare);

        self::assertNotNull($action);
        self::assertStringNotContainsString('docker.container.exec', $action->definition);
        self::assertStringNotContainsString('bitwarden-backup-output', $action->definition);
        self::assertCount(2, $this->decode($action->definition)['steps']);
    }

    public function testBuildPrepareSkipsFoldersWithoutGrantRead(): void
    {
        $action = (new ActionBuilder())->buildMaintenance('nextcloud', self::inputWithConfigNotGranted(), MaintenancePurpose::Prepare);

        self::assertNotNull($action);
        self::assertSame([
            ['primitive' => 'filesystem.acl.read', 'pathAlias' => 'nextcloud-data', 'principalAlias' => 'nextcloud-reader'],
            ['primitive' => 'filesystem.assert-readable', 'checkAlias' => 'nextcloud-data-readable'],
        ], $this->decode($action->definition)['steps']);
    }

    public function testBuildPrepareReturnsNullWithoutGrantReadInAclMode(): void
    {
        self::assertNull((new ActionBuilder())->buildMaintenance('paperless', self::input('paperless-ngx'), MaintenancePurpose::Prepare));
    }

    public function testBuildPrepareIsSafe(): void
    {
        $action = (new ActionBuilder())->buildMaintenance('nextcloud', self::input('nextcloud'), MaintenancePurpose::Prepare);

        self::assertNotNull($action);
        self::assertSame(IdempotencyClass::Safe, $action->idempotencyClass);
    }

    public function testPrepareInCapabilityModeOnlyChecks(): void
    {
        $builder = new ActionBuilder();

        $nextcloud = $builder->buildMaintenance('nextcloud', self::capabilityInput('nextcloud'), MaintenancePurpose::Prepare);
        $paperless = $builder->buildMaintenance('paperless', self::capabilityInput('paperless-ngx'), MaintenancePurpose::Prepare);

        self::assertNotNull($nextcloud);
        self::assertSame([
            ['primitive' => 'filesystem.assert-readable', 'checkAlias' => 'nextcloud-data-readable'],
            ['primitive' => 'filesystem.assert-readable', 'checkAlias' => 'nextcloud-config-readable'],
        ], $this->decode($nextcloud->definition)['steps']);
        self::assertNotNull($paperless);
        self::assertSame(
            ['paperless-data-readable', 'paperless-media-readable', 'paperless-export-readable', 'paperless-consume-readable'],
            array_column($this->decode($paperless->definition)['steps'], 'checkAlias')
        );
        self::assertSame(IdempotencyClass::Safe, $paperless->idempotencyClass);
    }

    public function testGapCheckOnlyInAclMode(): void
    {
        $builder = new ActionBuilder();
        $options = ['widenMode' => ['config' => true]];
        $acl = (new SetupValuesValidator())->validate(self::blueprint('nextcloud'), self::values('nextcloud'), $options, ReadMode::Acl);
        $capability = (new SetupValuesValidator())->validate(self::blueprint('nextcloud'), self::values('nextcloud'), $options, ReadMode::Capability);

        $action = $builder->buildMaintenance('nextcloud', $acl, MaintenancePurpose::GapCheck);

        self::assertNotNull($action);
        self::assertSame(JobPhase::Pre, $action->phase);
        self::assertSame(IdempotencyClass::Safe, $action->idempotencyClass);
        self::assertSame([
            ['primitive' => 'filesystem.acl.read', 'pathAlias' => 'nextcloud-data', 'principalAlias' => 'nextcloud-reader', 'dryRun' => true],
            ['primitive' => 'filesystem.acl.read', 'pathAlias' => 'nextcloud-config', 'principalAlias' => 'nextcloud-reader',
                'widenMode' => true, 'dryRun' => true],
        ], $this->decode($action->definition)['steps']);
        (new ActionDefinitionValidator())->validate(json_decode($action->definition, false, 512, JSON_THROW_ON_ERROR));
        self::assertNull($builder->buildMaintenance('nextcloud', $capability, MaintenancePurpose::GapCheck));
        self::assertNull($builder->buildMaintenance('paperless', self::input('paperless-ngx'), MaintenancePurpose::GapCheck));
    }

    public function testRevokeActionCoversAllFoldersRegardlessOfGrantRead(): void
    {
        $builder = new ActionBuilder();

        $revoke = $builder->buildMaintenance('paperless', self::input('paperless-ngx'), MaintenancePurpose::Revoke);
        $preview = $builder->buildMaintenance('paperless', self::capabilityInput('paperless-ngx'), MaintenancePurpose::RevokePreview);

        self::assertNotNull($revoke);
        self::assertSame(IdempotencyClass::Safe, $revoke->idempotencyClass);
        self::assertSame(array_map(
            static fn (string $key): array => ['primitive' => 'filesystem.acl.revoke', 'pathAlias' => 'paperless-' . $key, 'principalAlias' => 'paperless-reader'],
            ['data', 'media', 'export', 'consume']
        ), $this->decode($revoke->definition)['steps']);
        self::assertNotNull($preview);
        self::assertSame(array_map(
            static fn (string $key): array => ['primitive' => 'filesystem.acl.revoke', 'pathAlias' => 'paperless-' . $key,
                'principalAlias' => 'paperless-reader', 'dryRun' => true],
            ['data', 'media', 'export', 'consume']
        ), $this->decode($preview->definition)['steps']);
        foreach ([$revoke, $preview] as $action) {
            (new ActionDefinitionValidator())->validate(json_decode($action->definition, false, 512, JSON_THROW_ON_ERROR));
        }
    }

    public function testRevokeIncludesOwnDumpPathOnly(): void
    {
        $builder = new ActionBuilder();

        $nextcloud = $builder->buildMaintenance('nextcloud', self::capabilityInput('nextcloud'), MaintenancePurpose::Revoke);
        $immich = $builder->buildMaintenance('immich', self::input('immich'), MaintenancePurpose::Revoke);

        self::assertNotNull($nextcloud);
        self::assertSame(
            ['nextcloud-data', 'nextcloud-config', 'nextcloud-dumps'],
            array_column($this->decode($nextcloud->definition)['steps'], 'pathAlias')
        );
        self::assertNotNull($immich);
        self::assertSame(
            ['immich-upload', 'immich-thumbs', 'immich-video', 'immich-profile'],
            array_column($this->decode($immich->definition)['steps'], 'pathAlias')
        );
    }

    public function testJellyfinHasStopPreAndStartFinally(): void
    {
        $actions = (new ActionBuilder())->build('jellyfin', self::input('jellyfin'));

        self::assertSame(['pre', 'finally'], array_keys($actions));
        self::assertSame($this->shape($this->example('jellyfin.json')), $this->shape($this->decode($actions['pre']->definition)));
        self::assertSame($this->shape($this->example('jellyfin-finally.json')), $this->shape($this->decode($actions['finally']->definition)));
        self::assertSame('jellyfin', $this->decode($actions['finally']->definition)['steps'][0]['serviceAlias']);
    }

    public function testPaperlessPreHasNoAclSteps(): void
    {
        $actions = (new ActionBuilder())->build('paperless', self::input('paperless-ngx'));

        self::assertStringNotContainsString('filesystem.acl.read', $actions['pre']->definition);
        self::assertSame($this->shape($this->example('paperless.json')), $this->shape($this->decode($actions['pre']->definition)));
        self::assertSame($this->shape($this->example('paperless-post.json')), $this->shape($this->decode($actions['post']->definition)));
    }

    public function testBitwardenAndImmichMatchExamplesStructurally(): void
    {
        $bitwarden = (new ActionBuilder())->build('bitwarden', self::input('bitwarden'))['pre'];
        $immich = (new ActionBuilder())->build('immich', self::input('immich'))['pre'];

        $steps = json_decode($bitwarden->definition, true, 512, JSON_THROW_ON_ERROR)['steps'];
        self::assertSame(
            ['docker.container.exec', 'filesystem.acl.read', 'filesystem.assert-readable', 'filesystem.assert-readable'],
            array_column($steps, 'primitive')
        );
        self::assertSame(
            array_column($this->example('immich.json')['steps'], 'primitive'),
            array_column(json_decode($immich->definition, true, 512, JSON_THROW_ON_ERROR)['steps'], 'primitive')
        );
    }

    public function testDockerStopStopsTheAppBeforeTheDumpOfASeparateDatabase(): void
    {
        $actions = (new ActionBuilder())->build('nextcloud', self::dockerStopInput('nextcloud-app-1'));

        self::assertSame(['pre', 'finally'], array_keys($actions));
        $pre = $this->decode($actions['pre']->definition)['steps'];
        self::assertSame(['primitive' => 'docker.container.control', 'containerAlias' => 'nextcloud-app', 'operation' => 'stop'], $pre[0]);
        self::assertSame(
            ['docker.container.control', 'file.write-pipeline', 'file.retention', 'filesystem.acl.read', 'filesystem.acl.read',
                'filesystem.assert-readable', 'filesystem.assert-readable', 'filesystem.assert-readable'],
            array_column($pre, 'primitive')
        );
        self::assertSame($this->shape($this->example('nextcloud-app-stop-finally.json')), $this->shape($this->decode($actions['finally']->definition)));
        self::assertSame('nextcloud-app', $this->decode($actions['finally']->definition)['steps'][0]['containerAlias']);
        self::assertSame(IdempotencyClass::NonRetryable, $actions['pre']->idempotencyClass);
        self::assertSame(IdempotencyClass::Safe, $actions['finally']->idempotencyClass);
    }

    public function testDockerStopFollowsTheDumpWhenTheDatabaseRunsInTheAppContainer(): void
    {
        $actions = (new ActionBuilder())->build('nextcloud', self::dockerStopInput('nextcloud-db-1'));

        self::assertSame(
            ['file.write-pipeline', 'file.retention', 'docker.container.control'],
            array_slice(array_column($this->decode($actions['pre']->definition)['steps'], 'primitive'), 0, 3)
        );
    }

    public function testTimeMachineStopsAndStartsOnlyTheSambaContainer(): void
    {
        $actions = (new ActionBuilder())->build('timemachine', self::capabilityInput('timemachine'));

        self::assertSame(['pre', 'finally'], array_keys($actions));
        self::assertSame([
            ['primitive' => 'docker.container.control', 'containerAlias' => 'timemachine-app', 'operation' => 'stop'],
            ['primitive' => 'filesystem.assert-readable', 'checkAlias' => 'timemachine-backups-readable'],
        ], $this->decode($actions['pre']->definition)['steps']);
        self::assertSame([
            ['primitive' => 'docker.container.control', 'containerAlias' => 'timemachine-app', 'operation' => 'start'],
        ], $this->decode($actions['finally']->definition)['steps']);
    }

    public function testTimeMachineReportsGapsInAclMode(): void
    {
        $actions = (new ActionBuilder())->build('timemachine', self::input('timemachine'));

        self::assertSame(
            ['docker.container.control', 'filesystem.acl.read', 'filesystem.assert-readable'],
            array_column($this->decode($actions['pre']->definition)['steps'], 'primitive')
        );
    }

    public function testNoServiceControlOnlyGrantsAndChecksFolders(): void
    {
        $blueprint = (new BlueprintValidator())->validate([
            'version' => 1,
            'runtime' => ['kind' => 'none', 'stopDuringBackup' => false],
            'database' => ['engine' => 'none'],
            'folders' => [
                ['key' => 'data', 'label' => 'Daten', 'recursive' => true, 'grantRead' => true, 'requiredRelativePaths' => [], 'largeTree' => false],
            ],
            'foldersExtendable' => false,
        ]);
        $input = (new SetupValuesValidator())->validate($blueprint, ['folders' => ['data' => ['path' => '/srv/data']]], [], ReadMode::Acl);

        $actions = (new ActionBuilder())->build('files', $input);

        self::assertSame(['pre'], array_keys($actions));
        self::assertSame([
            ['primitive' => 'filesystem.acl.read', 'pathAlias' => 'files-data', 'principalAlias' => 'files-reader'],
            ['primitive' => 'filesystem.assert-readable', 'checkAlias' => 'files-data-readable'],
        ], $this->decode($actions['pre']->definition)['steps']);
    }

    public function testIdempotencyClass(): void
    {
        $builder = new ActionBuilder();
        $nextcloud = $builder->build('nextcloud', self::input('nextcloud'));
        $jellyfin = $builder->build('jellyfin', self::input('jellyfin'));

        self::assertSame(IdempotencyClass::NonRetryable, $nextcloud['pre']->idempotencyClass);
        self::assertSame(IdempotencyClass::Safe, $nextcloud['post']->idempotencyClass);
        self::assertSame(IdempotencyClass::Safe, $jellyfin['pre']->idempotencyClass);
        self::assertSame(IdempotencyClass::Safe, $jellyfin['finally']->idempotencyClass);
    }

    public function testRetentionUsesDestinationPathAlias(): void
    {
        $actions = (new ActionBuilder())->build('immich', self::input('immich'));
        $steps = json_decode($actions['pre']->definition, true, 512, JSON_THROW_ON_ERROR)['steps'];

        self::assertSame(
            ['primitive' => 'file.retention', 'pathAlias' => 'immich-upload', 'manifestAlias' => 'immich-db-dumps', 'keep' => 10],
            $steps[1]
        );
    }

    public function testKeepComesFromOptions(): void
    {
        $input = (new SetupValuesValidator())->validate(
            self::blueprint('nextcloud'),
            self::values('nextcloud'),
            ['keep' => 3, 'maximumKeep' => 5], ReadMode::Acl
        );

        $steps = json_decode((new ActionBuilder())->build('nextcloud', $input)['pre']->definition, true, 512, JSON_THROW_ON_ERROR)['steps'];

        self::assertSame(3, $steps[1]['keep']);
    }

    public function testMissingKeepThrows(): void
    {
        $input = self::input('nextcloud');
        $broken = new SetupInput($input->blueprint, $input->values, [], ReadMode::Acl);

        $this->expectException(\LogicException::class);

        (new ActionBuilder())->build('nextcloud', $broken);
    }

    /** @return array<string, mixed> */
    private function example(string $file): array
    {
        return json_decode((string) file_get_contents(self::EXAMPLE_DIRECTORY . '/' . $file), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Drops the alias-valued fields (they differ by short name) so that the
     * generated definition can be compared with an example structurally.
     * widenMode is dropped as well: the examples set it on purpose (they
     * check private data), generated setups opt in per folder.
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private function shape(array $definition): array
    {
        foreach ($definition['steps'] as &$step) {
            foreach (array_keys($step) as $key) {
                if (str_ends_with((string) $key, 'Alias') || $key === 'widenMode') {
                    unset($step[$key]);
                }
            }
        }

        return $definition;
    }

    /** @return array<string, mixed> */
    private function decode(string $json): array
    {
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private static function values(string $template): array
    {
        return match ($template) {
            'nextcloud' => [
                'dbContainer' => 'nextcloud-db-1', 'database' => 'nextcloud', 'dumpPath' => '/srv/nextcloud/db-dumps',
                'healthUrl' => 'https://cloud.example.org/status.php', 'allowedIpRanges' => ['203.0.113.10/32'],
                'folders' => ['data' => ['path' => '/srv/nextcloud/data'], 'config' => ['path' => '/srv/nextcloud/html/config']],
            ],
            'immich' => [
                'dbContainer' => 'immich_postgres', 'database' => 'immich', 'dbUser' => 'postgres',
                'folders' => ['upload' => ['path' => '/opt/immich/library'], 'thumbs' => ['path' => '/opt/immich/library/thumbs'],
                    'video' => ['path' => '/opt/immich/library/encoded-video'], 'profile' => ['path' => '/opt/immich/library/profile']],
            ],
            'paperless-ngx' => [
                'healthUrl' => 'http://127.0.0.1:8091/', 'allowedIpRanges' => ['127.0.0.0/8'],
                'folders' => ['data' => ['path' => '/d/data'], 'media' => ['path' => '/d/media'],
                    'export' => ['path' => '/d/export'], 'consume' => ['path' => '/d/consume']],
            ],
            'bitwarden' => ['appContainer' => 'bitwarden-mssql', 'folders' => ['install' => ['path' => '/opt/bitwarden']]],
            'jellyfin' => [
                'unit' => 'jellyfin.service', 'healthUrl' => 'http://127.0.0.1:8096/System/Info/Public',
                'allowedIpRanges' => ['127.0.0.0/8'],
                'folders' => ['data' => ['path' => '/var/lib/jellyfin'], 'config' => ['path' => '/etc/jellyfin']],
            ],
            'timemachine' => [
                'appContainer' => 'muckisafe-timemachine-1',
                'folders' => ['backups' => ['path' => '/mnt/backup/timemachine']],
            ],
            default => [
                'dbContainer' => 'app-db', 'database' => 'app', 'dumpPath' => '/srv/dumps',
                'folders' => ['data' => ['path' => '/srv/data']],
            ],
        };
    }

    private static function input(string $template): SetupInput
    {
        return (new SetupValuesValidator())->validate(self::blueprint($template), self::values($template), [], ReadMode::Acl);
    }

    private static function capabilityInput(string $template): SetupInput
    {
        return (new SetupValuesValidator())->validate(self::blueprint($template), self::values($template), [], ReadMode::Capability);
    }

    /** Nextcloud with stopDuringBackup: the app container stops, the health check moves to finally. */
    private static function dockerStopInput(string $appContainer): SetupInput
    {
        $data = json_decode((string) file_get_contents(self::TEMPLATE_DIRECTORY . '/nextcloud.json'), true, 512, JSON_THROW_ON_ERROR);
        $data['blueprint']['runtime']['stopDuringBackup'] = true;
        $data['blueprint']['healthCheck']['phase'] = 'finally';
        $blueprint = (new BlueprintValidator())->validate($data['blueprint']);

        return (new SetupValuesValidator())->validate($blueprint, ['appContainer' => $appContainer] + self::values('nextcloud'), [], ReadMode::Acl);
    }

    private static function inputWithConfigNotGranted(): SetupInput
    {
        $data = json_decode((string) file_get_contents(self::TEMPLATE_DIRECTORY . '/nextcloud.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach ($data['blueprint']['folders'] as &$folder) {
            if ($folder['key'] === 'config') {
                $folder['grantRead'] = false;
            }
        }
        unset($folder);
        $blueprint = (new BlueprintValidator())->validate($data['blueprint']);

        return (new SetupValuesValidator())->validate($blueprint, self::values('nextcloud'), [], ReadMode::Acl);
    }

    private static function blueprint(string $template): Blueprint
    {
        $data = json_decode((string) file_get_contents(self::TEMPLATE_DIRECTORY . '/' . $template . '.json'), true, 512, JSON_THROW_ON_ERROR);

        return (new BlueprintValidator())->validate($data['blueprint']);
    }
}
