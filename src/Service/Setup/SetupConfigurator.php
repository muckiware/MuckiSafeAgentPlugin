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

use Doctrine\DBAL\Connection;
use Shopware\Core\Defaults;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\Uuid\Uuid;

/**
 * Single write path for setups. One DBAL transaction per save/delete: all
 * checks (short name, blueprint, values, running jobs, foreign hooks) run
 * before the first write; then actions (in place / new / deactivated, never
 * deleted), hooks (only the setup's own ones) and the setup row are written.
 *
 * The draft blueprint must equal its reference except for `folders` (and
 * those only when the reference is `foldersExtendable`) and `healthCheck`
 * (may be removed, or restored from the still existing template): the template's
 * blueprint for a new setup (templateId required), the stored copy for an
 * update (the draft templateId is ignored, the stored origin stays).
 * Hook target: `hooks` absent keeps the stored target, null removes the
 * hooks, an object sets or changes the target.
 */
final class SetupConfigurator
{
    private const TABLE = 'muwa_agent_setup';
    private const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    public function __construct(
        private readonly Connection $connection,
        private readonly SetupCompiler $compiler,
        private readonly SetupActionWriter $actions,
        private readonly SetupHookWriter $hooks,
        private readonly ActionBuilder $builder
    ) {
    }

    /**
     * @return array{id: string, actionIds: array<string, string>, hookIds: array<string, string>, preview: array{policy: array<string, mixed>, yaml: string, actions: array<string, PhaseAction>, instructions: list<array{title: string, commands: list<string>}>, policyHash: string}, pathsChanged: bool}
     */
    public function save(SetupDraft $draft, Context $context): array
    {
        return $this->connection->transactional(fn (): array => $this->saveInTransaction($draft, $context));
    }

    public function delete(string $id, Context $context): void
    {
        $this->connection->transactional(function () use ($id, $context): void {
            $stored = $this->load($id);
            $guarded = $stored['actionIds'];
            if ($stored['prepareActionId'] !== null) {
                $guarded['prepare'] = $stored['prepareActionId'];
            }
            $this->actions->assertNoActiveJobs($guarded);
            foreach ($stored['hookIds'] as $phase => $hookId) {
                $this->hooks->detach((string) $phase, $hookId, $stored['actionIds'], $context);
            }
            foreach ($stored['actionIds'] as $actionId) {
                $this->actions->deactivate($actionId);
            }
            if ($stored['prepareActionId'] !== null) {
                $this->actions->deactivate($stored['prepareActionId']);
            }
            $this->connection->delete(self::TABLE, ['id' => Uuid::fromHexToBytes($id)]);
        });
    }

    /**
     * Prepare action of an existing setup (legacy setups have none yet):
     * created or brought up to date from the stored definition. Null when the
     * setup has no folder with read access.
     */
    public function ensurePrepareAction(string $setupId): ?string
    {
        return $this->connection->transactional(function () use ($setupId): ?string {
            $stored = $this->load($setupId);
            $input = $this->compiler->storedInput($stored['blueprint'], $stored['values'], $stored['options']);
            $action = $this->builder->buildPrepare($stored['shortName'], $input);
            $this->actions->assertPrepareEditable($stored['prepareActionId'], $action);
            $setup = new SetupIdentity($stored['shortName'], $stored['name']);
            $id = $this->actions->syncPrepare($setup, $input, $action, $stored['prepareActionId']);
            if ($id !== $stored['prepareActionId']) {
                $bytes = $id === null ? null : Uuid::fromHexToBytes($id);
                $this->connection->update(self::TABLE, ['`prepare_action_id`' => $bytes], ['id' => Uuid::fromHexToBytes($setupId)]);
            }

            return $id;
        });
    }

    /**
     * Dry run of save() for the wizard: the same checks (short name,
     * blueprint, values) and generators, no write and no hook handling.
     *
     * @return array{preview: array{policy: array<string, mixed>, yaml: string, actions: array<string, PhaseAction>, instructions: list<array{title: string, commands: list<string>}>, policyHash: string}, pathsChanged: bool}
     */
    public function preview(SetupDraft $draft): array
    {
        $stored = $draft->id === null ? null : $this->load($draft->id);
        $this->assertShortName($draft, $stored);
        $compiled = $this->compileDraft($draft, $stored);

        return ['preview' => $compiled['preview'], 'pathsChanged' => $compiled['pathsChanged']];
    }

    /** True when the short names would produce overlapping aliases (equal, or one is the other plus `-...`). */
    public static function shortNamesCollide(string $shortName, string $other): bool
    {
        return $shortName === $other || str_starts_with($shortName, $other . '-') || str_starts_with($other, $shortName . '-');
    }

    /** @return array{id: string, actionIds: array<string, string>, hookIds: array<string, string>, preview: array{policy: array<string, mixed>, yaml: string, actions: array<string, PhaseAction>, instructions: list<array{title: string, commands: list<string>}>, policyHash: string}, pathsChanged: bool} */
    private function saveInTransaction(SetupDraft $draft, Context $context): array
    {
        $stored = $draft->id === null ? null : $this->load($draft->id);
        $this->assertShortName($draft, $stored);
        $compiled = $this->compileDraft($draft, $stored);
        $phaseActions = $compiled['preview']['actions'];
        $removed = array_diff_key($stored['actionIds'] ?? [], $phaseActions);
        $target = $draft->hooksGiven ? $draft->hooks : ($stored['target'] ?? null);
        $retarget = $stored !== null && $stored['target'] !== $target;
        $this->assertNoActiveJobs($stored, $removed, $retarget);
        $prepare = $this->builder->buildPrepare($draft->shortName, $compiled['input']);
        $this->actions->assertPrepareEditable($stored['prepareActionId'] ?? null, $prepare);
        if ($target !== null) {
            $owner = ['hookIds' => $stored['hookIds'] ?? [], 'actionIds' => $stored['actionIds'] ?? []];
            $this->hooks->assertNoConflict($target, array_keys($phaseActions), $owner, $context);
        }

        $actionIds = $this->actions->sync($draft, $compiled['input'], $phaseActions, $stored['actionIds'] ?? []);
        $setup = new SetupIdentity($draft->shortName, $draft->name);
        $prepareId = $this->actions->syncPrepare($setup, $compiled['input'], $prepare, $stored['prepareActionId'] ?? null);
        $storedActionIds = $stored['actionIds'] ?? [];
        $hookIds = $this->detachRemoved($removed, $stored['hookIds'] ?? [], $context);
        if ($retarget) {
            $hookIds = $this->detachAll($hookIds, $storedActionIds, $context);
        }
        if ($target !== null) {
            $hookIds = $this->hooks->attach($target, $actionIds, $compiled['input']->options, $context);
        }
        $id = $this->writeRow($draft, $stored, $compiled, ['actionIds' => $actionIds, 'hookIds' => $hookIds, 'target' => $target, 'prepareId' => $prepareId]);

        return ['id' => $id, 'actionIds' => $actionIds, 'hookIds' => $hookIds, 'preview' => $compiled['preview'], 'pathsChanged' => $compiled['pathsChanged']];
    }

    /**
     * @param array{blueprint: array<mixed>, values: array<mixed>, options: array<mixed>, templateId: string|null}|null $stored
     * @return array{input: SetupInput, preview: array{policy: array<string, mixed>, yaml: string, actions: array<string, PhaseAction>, instructions: list<array{title: string, commands: list<string>}>, policyHash: string}, pathsChanged: bool}
     */
    private function compileDraft(SetupDraft $draft, ?array $stored): array
    {
        return $stored === null
            ? $this->compiler->compile($draft, $this->templateBlueprint($draft), null, null)
            : $this->compiler->compile($draft, $stored['blueprint'], $this->storedTemplateBlueprint($stored['templateId']), $stored);
    }

    /**
     * @param array{actionIds: array<string, string>, hookIds: array<string, string>}|null $stored
     * @param array<string, string> $removed phase => action id of dropped phases
     */
    private function assertNoActiveJobs(?array $stored, array $removed, bool $retarget): void
    {
        if ($stored === null) {
            return;
        }
        $affected = $removed;
        if ($retarget) {
            $affected += array_intersect_key($stored['actionIds'], $stored['hookIds']);
        }
        $this->actions->assertNoActiveJobs($affected);
    }

    /**
     * Dropped phases: own hook deleted (a re-pointed one is only forgotten),
     * action deactivated and detached.
     *
     * @param array<string, string> $removed phase => action id
     * @param array<string, string> $hookIds phase => hook id
     * @return array<string, string> remaining hook ids
     */
    private function detachRemoved(array $removed, array $hookIds, Context $context): array
    {
        foreach ($removed as $phase => $actionId) {
            if (isset($hookIds[$phase])) {
                $this->hooks->detach((string) $phase, $hookIds[$phase], $removed, $context);
                unset($hookIds[$phase]);
            }
            $this->actions->deactivate($actionId);
        }

        return $hookIds;
    }

    /**
     * Target change (other repository/agent or no hooks): the hooks at the
     * previous target are removed before new ones are bound (re-pointed,
     * now foreign hooks stay and are only forgotten).
     *
     * @param array<string, string> $hookIds
     * @param array<string, string> $actionIds stored phase => action id
     * @return array<string, string> always empty
     */
    private function detachAll(array $hookIds, array $actionIds, Context $context): array
    {
        foreach ($hookIds as $phase => $hookId) {
            $this->hooks->detach((string) $phase, $hookId, $actionIds, $context);
        }

        return [];
    }

    /** @param array{shortName: string}|null $stored */
    private function assertShortName(SetupDraft $draft, ?array $stored): void
    {
        if ($stored !== null) {
            if ($stored['shortName'] !== $draft->shortName) {
                throw SetupException::invalidValues(['shortName']);
            }

            return;
        }
        $existing = $this->connection->fetchFirstColumn('SELECT `short_name` FROM `' . self::TABLE . '` FOR UPDATE');
        foreach ($existing as $other) {
            if (self::shortNamesCollide($draft->shortName, (string) $other)) {
                throw new SetupException(
                    SetupException::SHORT_NAME_TAKEN,
                    sprintf('The short name collides with the existing setup "%s".', (string) $other),
                    ['shortName']
                );
            }
        }
    }

    /**
     * Reference blueprint of a new setup (spec 5.4): the template's blueprint.
     * A new setup requires a template; an update ignores the draft templateId.
     *
     * @return array<mixed>
     */
    private function templateBlueprint(SetupDraft $draft): array
    {
        if ($draft->templateId === null) {
            throw SetupException::invalidValues(['templateId']);
        }
        $blueprint = $this->connection->fetchOne(
            'SELECT `blueprint` FROM `muwa_agent_setup_template` WHERE `id` = UNHEX(:id)',
            ['id' => $draft->templateId]
        );
        if ($blueprint === false) {
            throw new SetupException(SetupException::TEMPLATE_NOT_FOUND, 'The template does not exist.', ['templateId']);
        }

        return self::decode($blueprint);
    }

    /**
     * Current blueprint of an update's template (null when detached or deleted);
     * its health check may be restored after it was removed (R14).
     *
     * @return array<mixed>|null
     */
    private function storedTemplateBlueprint(?string $templateId): ?array
    {
        if ($templateId === null) {
            return null;
        }
        $blueprint = $this->connection->fetchOne(
            'SELECT `blueprint` FROM `muwa_agent_setup_template` WHERE `id` = UNHEX(:id)',
            ['id' => $templateId]
        );

        return $blueprint === false ? null : self::decode($blueprint);
    }

    /**
     * @param array{id: string}|null $stored
     * @param array{input: SetupInput, preview: array{policyHash: string}} $compiled
     * @param array{actionIds: array<string, string>, hookIds: array<string, string>, target: array{facilityRepositoryId: string, agentHostId: string}|null, prepareId: string|null} $ids
     */
    private function writeRow(SetupDraft $draft, ?array $stored, array $compiled, array $ids): string
    {
        $now = (new \DateTimeImmutable())->format(Defaults::STORAGE_DATE_TIME_FORMAT);
        $input = $compiled['input'];
        $row = [
            'name' => $draft->name,
            'blueprint' => json_encode($input->blueprint->toArray(), self::JSON_FLAGS),
            'values' => json_encode($input->values, self::JSON_FLAGS),
            'options' => json_encode($input->options, self::JSON_FLAGS),
            'action_ids' => json_encode((object) $ids['actionIds'], self::JSON_FLAGS),
            'hook_ids' => json_encode((object) $ids['hookIds'], self::JSON_FLAGS),
            'prepare_action_id' => $ids['prepareId'] === null ? null : Uuid::fromHexToBytes($ids['prepareId']),
            'facility_repository_id' => $ids['target'] === null ? null : Uuid::fromHexToBytes($ids['target']['facilityRepositoryId']),
            'agent_host_id' => $ids['target'] === null ? null : Uuid::fromHexToBytes($ids['target']['agentHostId']),
            'policy_hash' => $compiled['preview']['policyHash'],
        ];
        if ($stored !== null) {
            $this->connection->update(self::TABLE, self::quoted($row + ['updated_at' => $now]), ['id' => Uuid::fromHexToBytes($stored['id'])]);

            return $stored['id'];
        }
        $id = Uuid::randomHex();
        $this->connection->insert(self::TABLE, self::quoted($row + [
            'id' => Uuid::fromHexToBytes($id),
            'short_name' => $draft->shortName,
            'template_id' => $draft->templateId === null ? null : Uuid::fromHexToBytes($draft->templateId),
            'created_at' => $now,
        ]));

        return $id;
    }

    /**
     * @return array{id: string, name: string, prepareActionId: string|null, shortName: string, templateId: string|null, blueprint: array<mixed>, values: array<mixed>, options: array<mixed>, actionIds: array<string, string>, hookIds: array<string, string>, target: array{facilityRepositoryId: string, agentHostId: string}|null}
     */
    private function load(string $id): array
    {
        $row = preg_match('/^[0-9a-f]{32}$/D', $id) !== 1 ? false : $this->connection->fetchAssociative(
            'SELECT `name`, LOWER(HEX(`prepare_action_id`)) AS `prepare`, `short_name`, `blueprint`, `values`, `options`, `action_ids`, `hook_ids`, '
            . 'LOWER(HEX(`facility_repository_id`)) AS `repository`, LOWER(HEX(`agent_host_id`)) AS `host`, LOWER(HEX(`template_id`)) AS `template` '
            . 'FROM `' . self::TABLE . '` WHERE `id` = UNHEX(:id) FOR UPDATE',
            ['id' => $id]
        );
        if ($row === false) {
            throw new SetupException(SetupException::SETUP_NOT_FOUND, 'The setup does not exist.');
        }

        return [
            'id' => $id,
            'name' => (string) $row['name'],
            'prepareActionId' => $row['prepare'] === null ? null : (string) $row['prepare'],
            'shortName' => (string) $row['short_name'],
            'templateId' => $row['template'] === null ? null : (string) $row['template'],
            'blueprint' => self::decode($row['blueprint']),
            'values' => self::decode($row['values']),
            'options' => self::decode($row['options']),
            'actionIds' => array_map('strval', self::decode($row['action_ids'])),
            'hookIds' => array_map('strval', self::decode($row['hook_ids'])),
            'target' => $row['repository'] === null || $row['host'] === null
                ? null
                : ['facilityRepositoryId' => (string) $row['repository'], 'agentHostId' => (string) $row['host']],
        ];
    }

    /**
     * DBAL does not quote column names; `values` is a reserved word.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function quoted(array $row): array
    {
        $quoted = [];
        foreach ($row as $column => $value) {
            $quoted['`' . $column . '`'] = $value;
        }

        return $quoted;
    }

    /** @return array<mixed> */
    private static function decode(mixed $json): array
    {
        $decoded = json_decode((string) $json, true, 512, JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }
}
