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
                     'jellyfin' => 'jellyfin', 'database-folders' => 'app'] as $template => $shortName) {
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

    public function testBuildPrepareContainsOnlyAclAndChecks(): void
    {
        $action = (new ActionBuilder())->buildPrepare('nextcloud', self::input('nextcloud'));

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
        $action = (new ActionBuilder())->buildPrepare('bitwarden', self::input('bitwarden'));

        self::assertNotNull($action);
        self::assertStringNotContainsString('docker.container.exec', $action->definition);
        self::assertStringNotContainsString('bitwarden-backup-output', $action->definition);
        self::assertCount(2, $this->decode($action->definition)['steps']);
    }

    public function testBuildPrepareSkipsFoldersWithoutGrantRead(): void
    {
        $action = (new ActionBuilder())->buildPrepare('nextcloud', self::inputWithConfigNotGranted());

        self::assertNotNull($action);
        self::assertSame([
            ['primitive' => 'filesystem.acl.read', 'pathAlias' => 'nextcloud-data', 'principalAlias' => 'nextcloud-reader'],
            ['primitive' => 'filesystem.assert-readable', 'checkAlias' => 'nextcloud-data-readable'],
        ], $this->decode($action->definition)['steps']);
    }

    public function testBuildPrepareReturnsNullWithoutGrantRead(): void
    {
        self::assertNull((new ActionBuilder())->buildPrepare('paperless', self::input('paperless-ngx')));
    }

    public function testBuildPrepareIsSafe(): void
    {
        $action = (new ActionBuilder())->buildPrepare('nextcloud', self::input('nextcloud'));

        self::assertNotNull($action);
        self::assertSame(IdempotencyClass::Safe, $action->idempotencyClass);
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
            ['keep' => 3, 'maximumKeep' => 5]
        );

        $steps = json_decode((new ActionBuilder())->build('nextcloud', $input)['pre']->definition, true, 512, JSON_THROW_ON_ERROR)['steps'];

        self::assertSame(3, $steps[1]['keep']);
    }

    public function testMissingKeepThrows(): void
    {
        $input = self::input('nextcloud');
        $broken = new SetupInput($input->blueprint, $input->values, []);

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
     *
     * @param array<string, mixed> $definition
     * @return array<string, mixed>
     */
    private function shape(array $definition): array
    {
        foreach ($definition['steps'] as &$step) {
            foreach (array_keys($step) as $key) {
                if (str_ends_with((string) $key, 'Alias')) {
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
            default => [
                'dbContainer' => 'app-db', 'database' => 'app', 'dumpPath' => '/srv/dumps',
                'folders' => ['data' => ['path' => '/srv/data']],
            ],
        };
    }

    private static function input(string $template): SetupInput
    {
        return (new SetupValuesValidator())->validate(self::blueprint($template), self::values($template), []);
    }

    /** Nextcloud with stopDuringBackup: the app container stops, the health check moves to finally. */
    private static function dockerStopInput(string $appContainer): SetupInput
    {
        $data = json_decode((string) file_get_contents(self::TEMPLATE_DIRECTORY . '/nextcloud.json'), true, 512, JSON_THROW_ON_ERROR);
        $data['blueprint']['runtime']['stopDuringBackup'] = true;
        $data['blueprint']['healthCheck']['phase'] = 'finally';
        $blueprint = (new BlueprintValidator())->validate($data['blueprint']);

        return (new SetupValuesValidator())->validate($blueprint, ['appContainer' => $appContainer] + self::values('nextcloud'), []);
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

        return (new SetupValuesValidator())->validate($blueprint, self::values('nextcloud'), []);
    }

    private static function blueprint(string $template): Blueprint
    {
        $data = json_decode((string) file_get_contents(self::TEMPLATE_DIRECTORY . '/' . $template . '.json'), true, 512, JSON_THROW_ON_ERROR);

        return (new BlueprintValidator())->validate($data['blueprint']);
    }
}
