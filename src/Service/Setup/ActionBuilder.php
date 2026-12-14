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
namespace MuckiSafeAgentPlugin\Service\Setup;

use MuckiSafeAgentPlugin\Core\Job\IdempotencyClass;
use MuckiSafeAgentPlugin\Core\Job\JobPhase;
use MuckiSafeAgentPlugin\Service\Setup\Blueprint\HealthCheck;

/**
 * Turns a validated setup into DSL-v1 action definitions per phase. All aliases
 * come from AliasNames and match the ones PolicyBuilder emits.
 *
 * Read mode (spec 5.2/5.6): `capability` reads without ACLs, so the pre phase
 * has no acl.read; `acl` grants per folder with grantRead and passes
 * `widenMode: true` only for folders whose option is on. Maintenance actions
 * (prepare, gap check, revoke) come from buildMaintenance().
 */
final class ActionBuilder
{
    /**
     * @return array<string, PhaseAction> key = phase value; empty phases are missing
     */
    public function build(string $shortName, SetupInput $input): array
    {
        $names = new AliasNames($shortName);
        $steps = [
            JobPhase::Pre->value => $this->preSteps($names, $input),
            JobPhase::Post->value => $this->postSteps($names, $input),
            JobPhase::Finally->value => $this->finallySteps($names, $input),
        ];

        $result = [];
        foreach ($steps as $phase => $list) {
            if ($list === []) {
                continue;
            }
            $result[$phase] = new PhaseAction(
                JobPhase::from($phase),
                $this->encode($list),
                $this->idempotencyClass($phase, $list)
            );
        }

        return $result;
    }

    /**
     * Maintenance action of a setup, run as a prepare job (spec 5.2/5.7/5.8):
     * - Prepare: `acl` grants (acl.read, widenMode per option) and checks the
     *   folders with grantRead; `capability` only checks all folders.
     * - GapCheck: `acl` only, acl.read as dry run for the grantRead folders.
     * - RevokePreview/Revoke: acl.revoke (dry run / for real) for all folders
     *   and the own dump path, in both modes (earlier grants are revoked too).
     * Null when the purpose has nothing to do.
     */
    public function buildMaintenance(string $shortName, SetupInput $input, MaintenancePurpose $purpose): ?PhaseAction
    {
        $names = new AliasNames($shortName);
        $steps = match ($purpose) {
            MaintenancePurpose::Prepare => $this->prepareSteps($names, $input),
            MaintenancePurpose::GapCheck => $this->gapCheckSteps($names, $input),
            MaintenancePurpose::RevokePreview => $this->revokeSteps($names, $input, true),
            MaintenancePurpose::Revoke => $this->revokeSteps($names, $input, false),
        };

        return $steps === [] ? null : new PhaseAction(JobPhase::Pre, $this->encode($steps), IdempotencyClass::Safe);
    }

    /** @return list<array<string, mixed>> */
    private function prepareSteps(AliasNames $names, SetupInput $input): array
    {
        if ($input->readMode === ReadMode::Capability) {
            return array_map(fn ($folder): array => $this->assertReadableStep($names->folderCheck($folder->key)), $input->blueprint->folders);
        }
        $keys = $this->grantedFolderKeys($input);

        return [
            ...array_map(fn (string $key): array => $this->aclReadStep($names, $input, $key), $keys),
            ...array_map(fn (string $key): array => $this->assertReadableStep($names->folderCheck($key)), $keys),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function gapCheckSteps(AliasNames $names, SetupInput $input): array
    {
        if ($input->readMode !== ReadMode::Acl) {
            return [];
        }

        return array_map(
            fn (string $key): array => $this->aclReadStep($names, $input, $key) + ['dryRun' => true],
            $this->grantedFolderKeys($input)
        );
    }

    /** @return list<array<string, mixed>> */
    private function revokeSteps(AliasNames $names, SetupInput $input, bool $dryRun): array
    {
        $aliases = array_map(static fn ($folder): string => $names->folderPath($folder->key), $input->blueprint->folders);
        $database = $input->blueprint->database;
        if ($database->hasDump() && !$database->dumpsIntoFolder()) {
            $aliases[] = $names->dumpPath();
        }
        $flags = $dryRun ? ['dryRun' => true] : [];

        return array_map(
            static fn (string $alias): array => ['primitive' => 'filesystem.acl.revoke', 'pathAlias' => $alias, 'principalAlias' => $names->principal()] + $flags,
            array_values(array_unique($aliases))
        );
    }

    /** @return list<string> keys of the folders with grantRead */
    private function grantedFolderKeys(SetupInput $input): array
    {
        $keys = [];
        foreach ($input->blueprint->folders as $folder) {
            if ($folder->grantRead) {
                $keys[] = $folder->key;
            }
        }

        return $keys;
    }

    /** @return list<array<string, mixed>> */
    private function preSteps(AliasNames $names, SetupInput $input): array
    {
        $blueprint = $input->blueprint;
        $steps = $blueprint->runtime->stopsService() ? [$this->serviceControl($names, 'stop')] : [];
        if ($blueprint->containerCommand !== null) {
            $steps[] = [
                'primitive' => 'docker.container.exec',
                'containerAlias' => $names->appContainer(),
                'commandAlias' => $names->containerCommand(),
                'arguments' => new \stdClass(),
            ];
        }
        array_push($steps, ...$this->dumpAndContainerStopSteps($names, $input));
        if ($input->readMode === ReadMode::Acl) {
            foreach ($blueprint->folders as $folder) {
                if ($folder->grantRead) {
                    $steps[] = $this->aclReadStep($names, $input, $folder->key);
                }
            }
        }

        return array_merge($steps, $this->checkSteps($names, $input));
    }

    /**
     * The app container stops after its own container command and, to keep
     * the dump consistent, before a dump of a separate database container.
     * If the database runs in the app container itself, the dump needs it
     * running, so the container stops after the dump.
     *
     * @return list<array<string, mixed>>
     */
    private function dumpAndContainerStopSteps(AliasNames $names, SetupInput $input): array
    {
        $dump = $input->blueprint->database->hasDump() ? $this->dumpSteps($names, $input) : [];
        if (!$input->blueprint->runtime->stopsContainer()) {
            return $dump;
        }
        $stop = $this->containerControl($names, 'stop');
        $dbContainer = $input->values['dbContainer'] ?? null;

        return $dbContainer === $input->values['appContainer'] ? [...$dump, $stop] : [$stop, ...$dump];
    }

    /** @return list<array<string, mixed>> */
    private function dumpSteps(AliasNames $names, SetupInput $input): array
    {
        $database = $input->blueprint->database;
        $retentionPath = $database->dumpsIntoFolder()
            ? $names->folderPath($database->dumpLocation['folderKey'] ?? '')
            : $names->dumpPath();
        $keep = $input->options['keep'] ?? null;
        if (!is_int($keep)) {
            throw new \LogicException('Setup input has no integer option "keep".');
        }

        return [
            [
                'primitive' => 'file.write-pipeline',
                'sourceCommandAlias' => $names->dumpCommand(),
                'destinationAlias' => $names->dumpDestination(),
                'transforms' => ['gzip'],
                'nameFromRunId' => true,
            ],
            [
                'primitive' => 'file.retention',
                'pathAlias' => $retentionPath,
                'manifestAlias' => $names->dumpDestination(),
                'keep' => $keep,
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    private function checkSteps(AliasNames $names, SetupInput $input): array
    {
        $blueprint = $input->blueprint;
        $aliases = [];
        foreach ($blueprint->folders as $folder) {
            $aliases[] = $names->folderCheck($folder->key);
        }
        if ($blueprint->containerCommand !== null) {
            $aliases[] = $names->commandOutputCheck();
        }
        if ($blueprint->database->hasDump()) {
            $aliases[] = $names->dumpCheck();
        }

        return array_map(
            fn (string $alias): array => $this->assertReadableStep($alias),
            $aliases
        );
    }

    /** @return array<string, mixed> */
    private function aclReadStep(AliasNames $names, SetupInput $input, string $folderKey): array
    {
        $step = [
            'primitive' => 'filesystem.acl.read',
            'pathAlias' => $names->folderPath($folderKey),
            'principalAlias' => $names->principal(),
        ];
        $widenMode = $input->options['widenMode'] ?? [];
        if ($input->readMode === ReadMode::Acl && is_array($widenMode) && ($widenMode[$folderKey] ?? false) === true) {
            $step['widenMode'] = true;
        }

        return $step;
    }

    /** @return array<string, mixed> */
    private function assertReadableStep(string $checkAlias): array
    {
        return ['primitive' => 'filesystem.assert-readable', 'checkAlias' => $checkAlias];
    }

    /** @return list<array<string, mixed>> */
    private function postSteps(AliasNames $names, SetupInput $input): array
    {
        $health = $input->blueprint->healthCheck;
        if ($health === null || $health->phase !== HealthCheck::PHASE_POST) {
            return [];
        }

        return [$this->waitHttp($names, $health)];
    }

    /** @return list<array<string, mixed>> */
    private function finallySteps(AliasNames $names, SetupInput $input): array
    {
        $runtime = $input->blueprint->runtime;
        if (!$runtime->stopDuringBackup) {
            return [];
        }
        $steps = [$runtime->stopsContainer() ? $this->containerControl($names, 'start') : $this->serviceControl($names, 'start')];
        $health = $input->blueprint->healthCheck;
        if ($health !== null && $health->phase === HealthCheck::PHASE_FINALLY) {
            $steps[] = $this->waitHttp($names, $health);
        }

        return $steps;
    }

    /** @return array<string, mixed> */
    private function serviceControl(AliasNames $names, string $operation): array
    {
        return ['primitive' => 'service.control', 'serviceAlias' => $names->service(), 'operation' => $operation];
    }

    /** @return array<string, mixed> */
    private function containerControl(AliasNames $names, string $operation): array
    {
        return ['primitive' => 'docker.container.control', 'containerAlias' => $names->appContainer(), 'operation' => $operation];
    }

    /** @return array<string, mixed> */
    private function waitHttp(AliasNames $names, HealthCheck $health): array
    {
        return [
            'primitive' => 'service.wait-http',
            'endpointAlias' => $names->endpoint(),
            'expectedStatuses' => $health->expectedStatuses,
        ];
    }

    /** @param list<array<string, mixed>> $steps */
    private function idempotencyClass(string $phase, array $steps): IdempotencyClass
    {
        if ($phase !== JobPhase::Pre->value) {
            return IdempotencyClass::Safe;
        }
        foreach ($steps as $step) {
            if (in_array($step['primitive'], ['docker.container.exec', 'file.write-pipeline', 'file.retention'], true)) {
                return IdempotencyClass::NonRetryable;
            }
        }

        return IdempotencyClass::Safe;
    }

    /** @param list<array<string, mixed>> $steps */
    private function encode(array $steps): string
    {
        return json_encode(
            ['version' => 1, 'steps' => $steps],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
        );
    }
}
