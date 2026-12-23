/**
 * Pure helpers of the template builder ("Baukasten"): builder state <->
 * Blueprint JSON (version 1) and server field paths -> builder controls.
 * SQLite is no engine: it becomes `engine: none` + systemd + stop (the
 * database file lies in a folder); with Docker it blocks saving. Stopping
 * works for both runtimes: systemd stops the unit, Docker the app container.
 * Runtime `none` has no service control: only folders (and an optional
 * post health check) go into the blueprint; the database and command state
 * is kept so that switching back restores it.
 */
export const RESERVED_FOLDER_KEYS = ['reader', 'db', 'app', 'db-dump', 'db-dumps', 'dumps', 'backup', 'health'];
export const FOLDER_KEY_MAX_LENGTH = 12;
export const ENGINES = ['none', 'mariadb', 'mysql', 'postgresql'];
export const DB_CHOICES = [...ENGINES, 'sqlite'];
export const RUNTIME_KINDS = ['docker', 'systemd', 'none'];

const ALIAS = /^[a-z][a-z0-9]*(-[a-z0-9]+)*$/;
const DEFAULT_REDIRECT_STATUS = '302';

export function isAlias(value) {
    return value.length <= 64 && ALIAS.test(value);
}

export function slugify(value) {
    const slug = value.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^[^a-z]+/, '').replace(/-+$/, '');

    return slug.slice(0, 64).replace(/-+$/, '');
}

export function emptyFolder() {
    return { key: '', label: '', recursive: true, grantRead: true, requiredPaths: '', largeTree: false };
}

export function emptyState() {
    return {
        technicalName: '',
        label: '',
        description: '',
        notice: null,
        runtimeKind: 'docker',
        defaultUnit: '',
        stopDuringBackup: false,
        dbChoice: 'none',
        defaultDatabase: '',
        defaultUser: '',
        dumpKind: 'own',
        dumpFolderKey: '',
        dumpDirectory: '',
        useCommand: false,
        argv: '',
        timeoutSeconds: 600,
        outputFolderKey: '',
        outputDirectory: '',
        outputSuffix: '',
        folders: [emptyFolder()],
        foldersExtendable: false,
        useHealthCheck: false,
        healthPath: '',
        healthStatuses: '200',
        redirectPath: '',
        redirectStatus: DEFAULT_REDIRECT_STATUS,
        extraLocations: {},
        jsonFields: {},
    };
}

export function hasServiceControl(state) {
    return state.runtimeKind !== 'none';
}

export function isSqliteWithDocker(state) {
    return state.dbChoice === 'sqlite' && state.runtimeKind === 'docker';
}

function lines(text) {
    return text.split('\n').map((line) => line.trim()).filter((line) => line !== '');
}

function statusList(text, extra) {
    const list = text.split(/[,\s]+/).filter((item) => item !== '').map(Number);
    if (extra !== null) {
        list.push(extra);
    }

    return [...new Set(list)].sort((a, b) => a - b);
}

function folderToBlueprint(folder) {
    return {
        key: folder.key.trim(),
        label: folder.label.trim(),
        recursive: folder.recursive,
        grantRead: folder.grantRead,
        requiredRelativePaths: lines(folder.requiredPaths),
        largeTree: folder.largeTree,
    };
}

function runtimeToBlueprint(state) {
    if (!hasServiceControl(state)) {
        return { kind: 'none', stopDuringBackup: false };
    }
    const systemd = state.runtimeKind === 'systemd';
    const stop = state.stopDuringBackup || (systemd && state.dbChoice === 'sqlite');
    const runtime = { kind: state.runtimeKind, stopDuringBackup: stop };
    if (systemd && state.defaultUnit.trim() !== '') {
        runtime.defaultUnit = state.defaultUnit.trim();
    }

    return runtime;
}

function databaseToBlueprint(state) {
    const engine = ENGINES.includes(state.dbChoice) ? state.dbChoice : 'none';
    if (engine === 'none' || !hasServiceControl(state)) {
        return { engine: 'none' };
    }
    const database = { engine };
    if (state.defaultDatabase.trim() !== '') {
        database.defaultDatabase = state.defaultDatabase.trim();
    }
    if (state.defaultUser.trim() !== '') {
        database.defaultUser = state.defaultUser.trim();
    }
    database.dumpLocation = state.dumpKind === 'folder'
        ? { kind: 'folder', folderKey: state.dumpFolderKey, directory: state.dumpDirectory.trim() }
        : { kind: 'own' };

    return database;
}

function healthToBlueprint(state) {
    const redirect = state.redirectPath.trim();
    const redirectStatus = redirect === '' ? null : Number(state.redirectStatus);
    const health = {
        phase: runtimeToBlueprint(state).stopDuringBackup ? 'finally' : 'post',
        defaultPath: state.healthPath.trim(),
        expectedStatuses: statusList(state.healthStatuses, redirectStatus),
    };
    const locations = { ...state.extraLocations };
    if (redirectStatus !== null) {
        locations[String(redirectStatus)] = redirect;
    }
    if (Object.keys(locations).length > 0) {
        health.locations = locations;
    }
    if (Object.keys(state.jsonFields).length > 0) {
        health.jsonFields = state.jsonFields;
    }

    return health;
}

export function buildBlueprint(state) {
    const blueprint = {
        version: 1,
        runtime: runtimeToBlueprint(state),
        database: databaseToBlueprint(state),
    };
    if (state.useCommand && hasServiceControl(state)) {
        blueprint.containerCommand = {
            argv: lines(state.argv),
            timeoutSeconds: Number(state.timeoutSeconds),
            outputFolderKey: state.outputFolderKey,
            outputDirectory: state.outputDirectory.trim(),
            outputSuffix: state.outputSuffix.trim(),
        };
    }
    blueprint.folders = state.folders.map(folderToBlueprint);
    blueprint.foldersExtendable = state.foldersExtendable;
    if (state.useHealthCheck) {
        blueprint.healthCheck = healthToBlueprint(state);
    }
    if (state.notice) {
        blueprint.notice = state.notice;
    }

    return blueprint;
}

function applyHealth(state, health) {
    state.useHealthCheck = true;
    state.healthPath = health.defaultPath;
    const locations = { ...(health.locations ?? {}) };
    const [first] = Object.keys(locations);
    if (first !== undefined) {
        state.redirectStatus = first;
        state.redirectPath = locations[first];
        delete locations[first];
    }
    state.extraLocations = locations;
    state.healthStatuses = health.expectedStatuses.filter((status) => String(status) !== first).join(', ');
    state.jsonFields = { ...(health.jsonFields ?? {}) };
}

export function stateFromTemplate(entry) {
    const blueprint = entry.blueprint;
    const state = { ...emptyState(), technicalName: entry.technicalName, label: entry.label, description: entry.description ?? '' };
    state.notice = blueprint.notice ?? null;
    state.runtimeKind = blueprint.runtime.kind;
    state.defaultUnit = blueprint.runtime.defaultUnit ?? '';
    state.stopDuringBackup = blueprint.runtime.stopDuringBackup;
    const database = blueprint.database;
    state.dbChoice = database.engine;
    state.defaultDatabase = database.defaultDatabase ?? '';
    state.defaultUser = database.defaultUser ?? '';
    state.dumpKind = database.dumpLocation?.kind ?? 'own';
    state.dumpFolderKey = database.dumpLocation?.folderKey ?? '';
    state.dumpDirectory = database.dumpLocation?.directory ?? '';
    if (blueprint.containerCommand) {
        const command = blueprint.containerCommand;
        Object.assign(state, {
            useCommand: true,
            argv: command.argv.join('\n'),
            timeoutSeconds: command.timeoutSeconds,
            outputFolderKey: command.outputFolderKey,
            outputDirectory: command.outputDirectory,
            outputSuffix: command.outputSuffix,
        });
    }
    state.folders = blueprint.folders.map((folder) => ({
        key: folder.key,
        label: folder.label,
        recursive: folder.recursive,
        grantRead: folder.grantRead,
        requiredPaths: folder.requiredRelativePaths.join('\n'),
        largeTree: folder.largeTree,
    }));
    state.foldersExtendable = blueprint.foldersExtendable;
    if (blueprint.healthCheck) {
        applyHealth(state, blueprint.healthCheck);
    }

    return state;
}

/**
 * Server field path -> the builder control that shows it. Index suffixes
 * beyond the control (`requiredRelativePaths.1`, `locations.302`) belong to
 * the control; a control reads every error that starts with its own path.
 */
export function fieldMessage(errors, path) {
    const hit = Object.keys(errors).find((key) => key === path || key.startsWith(`${path}.`));

    return hit === undefined ? null : errors[hit];
}

export function localFolderMessages(folders) {
    const messages = {};
    folders.forEach((folder, index) => {
        const key = folder.key.trim();
        if (key !== '' && RESERVED_FOLDER_KEYS.includes(key)) {
            messages[`folders.${index}.key`] = 'reserved';
        } else if (key !== '' && (!isAlias(key) || key.length > FOLDER_KEY_MAX_LENGTH)) {
            messages[`folders.${index}.key`] = 'invalid';
        } else if (key !== '' && folders.findIndex((other) => other.key.trim() === key) !== index) {
            messages[`folders.${index}.key`] = 'duplicate';
        }
    });

    return messages;
}
