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
     * Read-access-only action: ACL grants plus readability checks for the
     * folders with grantRead. Null if no folder needs read access.
     */
    public function buildPrepare(string $shortName, SetupInput $input): ?PhaseAction
    {
        $names = new AliasNames($shortName);
        $folders = array_values(array_filter($input->blueprint->folders, static fn ($folder): bool => $folder->grantRead));
        if ($folders === []) {
            return null;
        }
        $keys = array_map(static fn ($folder): string => $folder->key, $folders);
        $steps = [
            ...array_map(fn (string $key): array => $this->aclReadStep($names, $key), $keys),
            ...array_map(fn (string $key): array => $this->assertReadableStep($names->folderCheck($key)), $keys),
        ];

        return new PhaseAction(JobPhase::Pre, $this->encode($steps), IdempotencyClass::Safe);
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
        foreach ($blueprint->folders as $folder) {
            if ($folder->grantRead) {
                $steps[] = $this->aclReadStep($names, $folder->key);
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
    private function aclReadStep(AliasNames $names, string $folderKey): array
    {
        return [
            'primitive' => 'filesystem.acl.read',
            'pathAlias' => $names->folderPath($folderKey),
            'principalAlias' => $names->principal(),
        ];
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
