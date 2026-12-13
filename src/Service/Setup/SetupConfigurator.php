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

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use MuckiSafeAgentPlugin\Service\SystemBackup\HostPath;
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
 *
 * Read mode (spec 5.1): a new setup gets the resolved mode; an existing setup
 * keeps its stored mode, except `capability` falls back to `acl` when the
 * conditions no longer hold (`readModeDowngraded`). `acl` never switches to
 * `capability` on save (only an explicit conversion does). resave() re-saves
 * a stored setup with an explicit mode (update protection: `acl`, conversion:
 * `capability`), see ReadAccessUpgrade and ReadModeConversion.
 *
 * /host sources (spec 5.3): a `capability` setup with a hook target writes
 * its folders and own dump path as `/host<path>` entries into the bound
 * Facility repository (ids in `backup_path_ids`, SetupSourceWriter). A save
 * that creates new /host paths (first binding, other repository, changed
 * source paths) needs `muwa_agent.system_backup`; renaming or options alone
 * do not. Retarget, removed hooks, a switch to `acl` and delete remove them
 * from the previous repository. A save that would switch a `capability`
 * setup with own sources back to `acl` needs the draft's `confirmDowngrade`
 * (ReadModeDowngradeException before any write); resave() never asks.
 */
final class SetupConfigurator
{
    private const TABLE = 'muwa_agent_setup';
    private const SOURCE_PRIVILEGE = 'muwa_agent.system_backup';
    private const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    public function __construct(
        private readonly Connection $connection,
        private readonly SetupCompiler $compiler,
        private readonly SetupActionWriter $actions,
        private readonly SetupHookWriter $hooks,
        private readonly ActionBuilder $builder,
        private readonly ReadModeResolver $readModes,
        private readonly SetupSourceWriter $sources
    ) {
    }

    /**
     * @return array{id: string, actionIds: array<string, string>, hookIds: array<string, string>, preview: array{policy: array<string, mixed>, yaml: string, actions: array<string, PhaseAction>, instructions: list<array{title: string, commands: list<string>}>, policyHash: string}, pathsChanged: bool, readMode: string, readModeDowngraded: bool}
     */
    public function save(SetupDraft $draft, Context $context): array
    {
        return $this->connection->transactional(fn (): array => $this->saveInTransaction($draft, $context));
    }

    /**
     * Re-saves a stored setup like save() (one transaction, hooks stay at the
     * stored target) with the options merged (top-level keys replaced). A
     * null mode applies the mode rule; an explicit mode overrides it. Unlike
     * save(), actions and hooks disabled by hand stay disabled (save() is the
     * wizard's explicit write and enables them, resave() is a side effect).
     *
     * @param array<string, mixed> $optionsOverride
     * @return array{id: string, actionIds: array<string, string>, hookIds: array<string, string>, preview: array{policy: array<string, mixed>, yaml: string, actions: array<string, PhaseAction>, instructions: list<array{title: string, commands: list<string>}>, policyHash: string}, pathsChanged: bool, readMode: string, readModeDowngraded: bool}
     */
    public function resave(string $id, array $optionsOverride, ?ReadMode $mode, Context $context): array
    {
        return $this->connection->transactional(function () use ($id, $optionsOverride, $mode, $context): array {
            $stored = $this->load($id);
            $draft = SetupDraft::fromPayload([
                'id' => $id,
                'name' => $stored['name'],
                'shortName' => $stored['shortName'],
                'blueprint' => $stored['blueprint'],
                'values' => $stored['values'],
                'options' => array_replace($stored['options'], $optionsOverride),
                // a side effect with an explicit mode, never a user's downgrade
                'confirmDowngrade' => true,
            ]);
            $disabled = $this->disabledIds($stored);
            $result = $this->saveInTransaction($draft, $context, $mode);
            $this->keepDisabled($disabled);

            return $result;
        });
    }

    /**
     * What a read mode conversion needs of a stored setup: its values, hook
     * target, own /host entry ids and host source paths (without /host).
     *
     * @return array{values: array<mixed>, target: array{facilityRepositoryId: string, agentHostId: string}|null, backupPathIds: list<string>, sourcePaths: list<string>}
     */
    public function sourceState(string $id): array
    {
        $stored = $this->load($id);
        $input = $this->compiler->storedInput($stored['blueprint'], $stored['values'], $stored['options'], $stored['readMode']);

        return [
            'values' => $stored['values'],
            'target' => $stored['target'],
            'backupPathIds' => $stored['backupPathIds'],
            'sourcePaths' => SetupSourceWriter::sourcePaths($input),
        ];
    }

    public function delete(string $id, Context $context): void
    {
        $this->connection->transactional(function () use ($id, $context): void {
            $stored = $this->load($id);
            $maintenanceIds = array_filter($stored['maintenanceIds'], static fn (?string $actionId): bool => $actionId !== null);
            $this->actions->assertNoActiveJobs($stored['actionIds'] + $maintenanceIds);
            foreach ($stored['hookIds'] as $phase => $hookId) {
                $this->hooks->detach((string) $phase, $hookId, $stored['actionIds'], $context);
            }
            if ($stored['target'] !== null) {
                $this->sources->remove($stored['target']['facilityRepositoryId'], $stored['backupPathIds']);
            }
            foreach ([...array_values($stored['actionIds']), ...array_values($maintenanceIds)] as $actionId) {
                $this->actions->deactivate($actionId);
            }
            $this->connection->delete(self::TABLE, ['id' => Uuid::fromHexToBytes($id)]);
        });
    }

    /**
     * Maintenance action of an existing setup (legacy setups have none yet):
     * created or brought up to date from the stored definition. Null when the
     * purpose has nothing to do for the setup (e.g. no folder with read
     * access, gap check in mode `capability`).
     */
    public function ensureMaintenanceAction(string $setupId, MaintenancePurpose $purpose = MaintenancePurpose::Prepare): ?string
    {
        return $this->connection->transactional(function () use ($setupId, $purpose): ?string {
            $stored = $this->load($setupId);
            $input = $this->compiler->storedInput($stored['blueprint'], $stored['values'], $stored['options'], $stored['readMode']);
            $actions = [$purpose->value => $this->builder->buildMaintenance($stored['shortName'], $input, $purpose)];
            $this->actions->assertMaintenanceEditable($stored['maintenanceIds'], $actions);
            $setup = new SetupIdentity($stored['shortName'], $stored['name']);
            $ids = $this->actions->syncMaintenance($setup, $input, $actions, $stored['maintenanceIds']) + $stored['maintenanceIds'];
            if (!array_key_exists($purpose->value, $stored['maintenanceIds']) || $ids[$purpose->value] !== $stored['maintenanceIds'][$purpose->value]) {
                $this->connection->update(self::TABLE, self::quoted(self::maintenanceColumns($ids)), ['id' => Uuid::fromHexToBytes($setupId)]);
            }

            return $ids[$purpose->value];
        });
    }

    /**
     * Dry run of save() for the wizard: the same checks (short name,
     * blueprint, values) and generators, no write and no hook handling.
     *
     * @return array{preview: array{policy: array<string, mixed>, yaml: string, actions: array<string, PhaseAction>, instructions: list<array{title: string, commands: list<string>}>, policyHash: string}, pathsChanged: bool, readMode: string, readModeDowngraded: bool}
     */
    public function preview(SetupDraft $draft): array
    {
        $stored = $draft->id === null ? null : $this->load($draft->id);
        $this->assertShortName($draft, $stored);
        $readMode = $this->readMode($draft, $stored);
        $compiled = $this->compileDraft($draft, $stored, $readMode['mode']);

        return ['preview' => $compiled['preview'], 'pathsChanged' => $compiled['pathsChanged']]
            + ['readMode' => $readMode['mode']->value, 'readModeDowngraded' => $readMode['downgraded']];
    }

    /** True when the short names would produce overlapping aliases (equal, or one is the other plus `-...`). */
    public static function shortNamesCollide(string $shortName, string $other): bool
    {
        return $shortName === $other || str_starts_with($shortName, $other . '-') || str_starts_with($other, $shortName . '-');
    }

    /** @return array{id: string, actionIds: array<string, string>, hookIds: array<string, string>, preview: array{policy: array<string, mixed>, yaml: string, actions: array<string, PhaseAction>, instructions: list<array{title: string, commands: list<string>}>, policyHash: string}, pathsChanged: bool, readMode: string, readModeDowngraded: bool} */
    private function saveInTransaction(SetupDraft $draft, Context $context, ?ReadMode $forcedMode = null): array
    {
        $stored = $draft->id === null ? null : $this->load($draft->id);
        $this->assertShortName($draft, $stored);
        $readMode = $forcedMode === null ? $this->readMode($draft, $stored) : ['mode' => $forcedMode, 'downgraded' => false];
        $compiled = $this->compileDraft($draft, $stored, $readMode['mode']);
        $plan = $this->checkBeforeWrite($draft, $stored, $compiled, $context);
        $ids = $this->writeLinked($draft, $stored, $compiled + $plan, $context);
        $id = $this->writeRow($draft, $stored, $compiled, $ids);

        return ['id' => $id, 'actionIds' => $ids['actionIds'], 'hookIds' => $ids['hookIds'], 'preview' => $compiled['preview'], 'pathsChanged' => $compiled['pathsChanged']]
            + ['readMode' => $readMode['mode']->value, 'readModeDowngraded' => $readMode['downgraded']];
    }

    /**
     * Writes everything the setup row links to: actions, maintenance actions,
     * hooks (dropped phases, retarget, attach) and /host sources.
     *
     * @param array{actionIds: array<string, string>, hookIds: array<string, string>, maintenanceIds: array<string, string|null>, backupPathIds: list<string>, target: array{facilityRepositoryId: string, agentHostId: string}|null}|null $stored
     * @param array{input: SetupInput, preview: array{actions: array<string, PhaseAction>}, target: array{facilityRepositoryId: string, agentHostId: string}|null, removed: array<string, string>, retarget: bool, maintenance: array<string, PhaseAction|null>} $work compiled draft plus the checked plan
     * @return array{actionIds: array<string, string>, hookIds: array<string, string>, target: array{facilityRepositoryId: string, agentHostId: string}|null, maintenanceIds: array<string, string|null>, backupPathIds: list<string>}
     */
    private function writeLinked(SetupDraft $draft, ?array $stored, array $work, Context $context): array
    {
        $input = $work['input'];
        $actionIds = $this->actions->sync($draft, $input, $work['preview']['actions'], $stored['actionIds'] ?? []);
        $setup = new SetupIdentity($draft->shortName, $draft->name);
        $maintenanceIds = $this->actions->syncMaintenance($setup, $input, $work['maintenance'], $stored['maintenanceIds'] ?? []);
        $hookIds = $this->detachRemoved($work['removed'], $stored['hookIds'] ?? [], $context);
        if ($work['retarget']) {
            $hookIds = $this->detachAll($hookIds, $stored['actionIds'] ?? [], $context);
        }
        if ($work['target'] !== null) {
            $hookIds = $this->hooks->attach($work['target'], $actionIds, $input->options, $context);
        }
        $backupPathIds = $this->syncSources($stored, $work['target'], $input);

        return ['actionIds' => $actionIds, 'hookIds' => $hookIds, 'target' => $work['target'], 'maintenanceIds' => $maintenanceIds, 'backupPathIds' => $backupPathIds];
    }

    /**
     * All checks of a save that need the compiled draft, before the first write.
     *
     * @param array{actionIds: array<string, string>, hookIds: array<string, string>, maintenanceIds: array<string, string|null>, target: array{facilityRepositoryId: string, agentHostId: string}|null, readMode: ReadMode, backupPathIds: list<string>}|null $stored
     * @param array{input: SetupInput, preview: array{actions: array<string, PhaseAction>}} $compiled
     * @return array{target: array{facilityRepositoryId: string, agentHostId: string}|null, removed: array<string, string>, retarget: bool, maintenance: array<string, PhaseAction|null>}
     */
    private function checkBeforeWrite(SetupDraft $draft, ?array $stored, array $compiled, Context $context): array
    {
        $phaseActions = $compiled['preview']['actions'];
        $target = $draft->hooksGiven ? $draft->hooks : ($stored['target'] ?? null);
        $this->assertDowngradeConfirmed($draft, $stored, $compiled['input']->readMode);
        $this->assertMayWriteSources($target, $compiled['input'], $stored, $context);
        $removed = array_diff_key($stored['actionIds'] ?? [], $phaseActions);
        $retarget = $stored !== null && $stored['target'] !== $target;
        $this->assertNoActiveJobs($stored, $removed, $retarget);
        $maintenance = $this->buildMaintenance($draft->shortName, $compiled['input']);
        $this->actions->assertMaintenanceEditable($stored['maintenanceIds'] ?? [], $maintenance);
        if ($target !== null) {
            $owner = ['hookIds' => $stored['hookIds'] ?? [], 'actionIds' => $stored['actionIds'] ?? []];
            $this->hooks->assertNoConflict($target, array_keys($phaseActions), $owner, $context);
        }

        return ['target' => $target, 'removed' => $removed, 'retarget' => $retarget, 'maintenance' => $maintenance];
    }

    /**
     * A capability setup with a hook target writes /host sources into the
     * Facility repository: like the system backup, creating new /host paths
     * needs `muwa_agent.system_backup` besides the editor privilege. A save
     * that keeps the repository and the source paths (rename, options) does
     * not. Contexts without an admin source (system, CLI) are allowed.
     *
     * @param array{facilityRepositoryId: string, agentHostId: string}|null $target
     * @param array{target: array{facilityRepositoryId: string, agentHostId: string}|null, backupPathIds: list<string>}|null $stored
     * @throws SetupException missing_privilege
     */
    private function assertMayWriteSources(?array $target, SetupInput $input, ?array $stored, Context $context): void
    {
        if ($target === null || $input->readMode !== ReadMode::Capability || $context->isAllowed(self::SOURCE_PRIVILEGE)) {
            return;
        }
        if (!$this->createsHostPaths($target['facilityRepositoryId'], $input, $stored)) {
            return;
        }

        throw new SetupException(SetupException::MISSING_PRIVILEGE, sprintf('Missing privilege "%s".', self::SOURCE_PRIVILEGE), ['hooks']);
    }

    /**
     * True when the save would write /host paths the repository does not
     * hold as the setup's own entries yet: first binding, another repository
     * or a changed set of source paths.
     *
     * @param array{target: array{facilityRepositoryId: string, agentHostId: string}|null, backupPathIds: list<string>}|null $stored
     */
    private function createsHostPaths(string $repositoryId, SetupInput $input, ?array $stored): bool
    {
        if ($stored === null || ($stored['target']['facilityRepositoryId'] ?? null) !== $repositoryId) {
            return true;
        }
        $wanted = array_map(HostPath::toSource(...), SetupSourceWriter::sourcePaths($input));
        $owned = $this->sources->ownPaths($repositoryId, $stored['backupPathIds']);
        sort($wanted, SORT_STRING);
        sort($owned, SORT_STRING);

        return $wanted !== $owned;
    }

    /**
     * Spec F3: a save that switches a `capability` setup back to `acl` removes
     * its own /host sources; without `confirmDowngrade` it stops here, before
     * any write, and names the sources.
     *
     * @param array{target: array{facilityRepositoryId: string, agentHostId: string}|null, readMode: ReadMode, backupPathIds: list<string>}|null $stored
     * @throws ReadModeDowngradeException
     */
    private function assertDowngradeConfirmed(SetupDraft $draft, ?array $stored, ReadMode $mode): void
    {
        $repositoryId = $stored['target']['facilityRepositoryId'] ?? null;
        if ($draft->confirmDowngrade || $repositoryId === null || $stored === null
            || $stored['readMode'] !== ReadMode::Capability || $mode !== ReadMode::Acl) {
            return;
        }
        $sources = $this->sources->ownPaths($repositoryId, $stored['backupPathIds']);
        if ($sources !== []) {
            throw new ReadModeDowngradeException($repositoryId, $sources);
        }
    }

    /**
     * /host sources (spec 5.3): removed from the previous repository when the
     * repository changes, the hooks go away or the mode is no longer
     * `capability`; (re)written in the target repository in mode `capability`.
     *
     * @param array{backupPathIds: list<string>, target: array{facilityRepositoryId: string, agentHostId: string}|null}|null $stored
     * @param array{facilityRepositoryId: string, agentHostId: string}|null $target
     * @return list<string> own entry ids now stored
     */
    private function syncSources(?array $stored, ?array $target, SetupInput $input): array
    {
        $owned = $stored['backupPathIds'] ?? [];
        $previous = $stored['target']['facilityRepositoryId'] ?? null;
        $writes = $target !== null && $input->readMode === ReadMode::Capability;
        if ($previous !== null && (!$writes || $previous !== $target['facilityRepositoryId'])) {
            $this->sources->remove($previous, $owned);
            $owned = [];
        }
        if (!$writes) {
            return [];
        }

        return $this->sources->write($target['facilityRepositoryId'], SetupSourceWriter::sourcePaths($input), $owned);
    }

    /**
     * @param array{actionIds: array<string, string>, maintenanceIds: array<string, string|null>, hookIds: array<string, string>} $stored
     * @return array<string, list<string>> table => ids of the setup's disabled rows
     */
    private function disabledIds(array $stored): array
    {
        $actionIds = array_filter([...array_values($stored['actionIds']), ...array_values($stored['maintenanceIds'])], 'is_string');

        return [
            'muwa_agent_action' => $this->disabledRows('muwa_agent_action', array_values($actionIds)),
            'muwa_agent_repository_hook' => $this->disabledRows('muwa_agent_repository_hook', array_values($stored['hookIds'])),
        ];
    }

    /**
     * @param list<string> $ids
     * @return list<string>
     */
    private function disabledRows(string $table, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return array_map('strval', $this->connection->fetchFirstColumn(
            'SELECT LOWER(HEX(`id`)) FROM `' . $table . '` WHERE `enabled` = 0 AND `id` IN (:ids)',
            ['ids' => array_map(Uuid::fromHexToBytes(...), $ids)],
            ['ids' => ArrayParameterType::BINARY]
        ));
    }

    /** @param array<string, list<string>> $disabled table => ids */
    private function keepDisabled(array $disabled): void
    {
        foreach ($disabled as $table => $ids) {
            if ($ids !== []) {
                $this->connection->executeStatement(
                    'UPDATE `' . $table . '` SET `enabled` = 0 WHERE `id` IN (:ids)',
                    ['ids' => array_map(Uuid::fromHexToBytes(...), $ids)],
                    ['ids' => ArrayParameterType::BINARY]
                );
            }
        }
    }

    /** @return array<string, PhaseAction|null> purpose value => action (null: nothing to do) */
    private function buildMaintenance(string $shortName, SetupInput $input): array
    {
        $actions = [];
        foreach (MaintenancePurpose::cases() as $purpose) {
            $actions[$purpose->value] = $this->builder->buildMaintenance($shortName, $input, $purpose);
        }

        return $actions;
    }

    /**
     * Mode rule of spec 5.1 (see class comment). Resolved from the raw draft
     * values; a non-boolean sameHost never confirms and fails validation anyway.
     *
     * @param array{readMode: ReadMode}|null $stored
     * @return array{mode: ReadMode, downgraded: bool}
     */
    private function readMode(SetupDraft $draft, ?array $stored): array
    {
        $resolved = $this->readModes->resolve($draft->values);
        if ($stored === null) {
            return ['mode' => $resolved, 'downgraded' => false];
        }
        $downgraded = $stored['readMode'] === ReadMode::Capability && $resolved !== ReadMode::Capability;

        return ['mode' => $downgraded ? ReadMode::Acl : $stored['readMode'], 'downgraded' => $downgraded];
    }

    /**
     * @param array{blueprint: array<mixed>, values: array<mixed>, options: array<mixed>, templateId: string|null}|null $stored
     * @return array{input: SetupInput, preview: array{policy: array<string, mixed>, yaml: string, actions: array<string, PhaseAction>, instructions: list<array{title: string, commands: list<string>}>, policyHash: string}, pathsChanged: bool}
     */
    private function compileDraft(SetupDraft $draft, ?array $stored, ReadMode $readMode): array
    {
        return $stored === null
            ? $this->compiler->compile($draft, $this->templateBlueprint($draft), null, null, $readMode)
            : $this->compiler->compile($draft, $stored['blueprint'], $this->storedTemplateBlueprint($stored['templateId']), $stored, $readMode);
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
     * @param array{actionIds: array<string, string>, hookIds: array<string, string>, target: array{facilityRepositoryId: string, agentHostId: string}|null, maintenanceIds: array<string, string|null>, backupPathIds: list<string>} $ids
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
            'facility_repository_id' => $ids['target'] === null ? null : Uuid::fromHexToBytes($ids['target']['facilityRepositoryId']),
            'agent_host_id' => $ids['target'] === null ? null : Uuid::fromHexToBytes($ids['target']['agentHostId']),
            'policy_hash' => $compiled['preview']['policyHash'],
            'read_mode' => $input->readMode->value,
            'backup_path_ids' => $ids['backupPathIds'] === [] ? null : json_encode($ids['backupPathIds'], self::JSON_FLAGS),
        ] + self::maintenanceColumns($ids['maintenanceIds']);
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
     * @return array{id: string, name: string, maintenanceIds: array<string, string|null>, shortName: string, templateId: string|null, blueprint: array<mixed>, values: array<mixed>, options: array<mixed>, actionIds: array<string, string>, hookIds: array<string, string>, target: array{facilityRepositoryId: string, agentHostId: string}|null, readMode: ReadMode, backupPathIds: list<string>}
     */
    private function load(string $id): array
    {
        $row = preg_match('/^[0-9a-f]{32}$/D', $id) !== 1 ? false : $this->connection->fetchAssociative(
            'SELECT `name`, LOWER(HEX(`prepare_action_id`)) AS `prepare`, `short_name`, `blueprint`, `values`, `options`, `action_ids`, `hook_ids`, `maintenance_action_ids`, '
            . 'LOWER(HEX(`facility_repository_id`)) AS `repository`, LOWER(HEX(`agent_host_id`)) AS `host`, LOWER(HEX(`template_id`)) AS `template`, `read_mode`, `backup_path_ids` '
            . 'FROM `' . self::TABLE . '` WHERE `id` = UNHEX(:id) FOR UPDATE',
            ['id' => $id]
        );
        if ($row === false) {
            throw new SetupException(SetupException::SETUP_NOT_FOUND, 'The setup does not exist.');
        }

        return [
            'id' => $id,
            'name' => (string) $row['name'],
            'maintenanceIds' => self::maintenanceIds($row['prepare'], $row['maintenance_action_ids']),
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
            'readMode' => ReadMode::tryFrom((string) $row['read_mode']) ?? ReadMode::Acl,
            'backupPathIds' => $row['backup_path_ids'] === null ? [] : array_values(array_map('strval', self::decode($row['backup_path_ids']))),
        ];
    }

    /**
     * Prepare lives in `prepare_action_id`, the other purposes in the
     * `maintenance_action_ids` map (only the keys known so far).
     *
     * @param array<string, string|null> $ids purpose value => action id
     * @return array{prepare_action_id?: string|null, maintenance_action_ids: string}
     */
    private static function maintenanceColumns(array $ids): array
    {
        $columns = [];
        if (array_key_exists(MaintenancePurpose::Prepare->value, $ids)) {
            $prepareId = $ids[MaintenancePurpose::Prepare->value];
            $columns['prepare_action_id'] = $prepareId === null ? null : Uuid::fromHexToBytes($prepareId);
        }
        unset($ids[MaintenancePurpose::Prepare->value]);
        $columns['maintenance_action_ids'] = json_encode((object) $ids, self::JSON_FLAGS);

        return $columns;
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

    /**
     * Stored maintenance action ids, prepare included; a purpose without key
     * (legacy setup) has no action yet.
     *
     * @return array<string, string|null> purpose value => action id
     */
    private static function maintenanceIds(mixed $prepareId, mixed $json): array
    {
        $ids = [MaintenancePurpose::Prepare->value => $prepareId === null ? null : (string) $prepareId];
        $stored = $json === null ? [] : self::decode($json);
        foreach (MaintenancePurpose::stored() as $purpose) {
            if (array_key_exists($purpose->value, $stored)) {
                $ids[$purpose->value] = is_string($stored[$purpose->value]) ? $stored[$purpose->value] : null;
            }
        }

        return $ids;
    }

    /** @return array<mixed> */
    private static function decode(mixed $json): array
    {
        $decoded = json_decode((string) $json, true, 512, JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }
}
