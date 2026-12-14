/**
 * Pure helpers of the setup wizard: which host values a blueprint needs
 * (Task 3 / ruling R5), UI prefills, option defaults, the SetupDraft parts
 * sent to /preview and /save, and which wizard step owns a server field.
 * The server (SetupValuesValidator) stays authoritative.
 */
export const DEFAULT_PRINCIPAL_ID = 33;
export const DEFAULT_MAX_ENTRIES = 100000;
export const LOCAL_IP_RANGE = '127.0.0.0/8';
export const STEP_TEMPLATE = 0;
export const STEP_BASICS = 1;
export const STEP_VALUES = 2;
export const STEP_OPTIONS = 3;
export const STEP_RESULT = 4;
export const STEP_HOOKS = 5;

const FOLDER_KEY_PATTERN = /^[a-z][a-z0-9]*(-[a-z0-9]+)*$/;
const FOLDER_KEY_MAX_LENGTH = 12;
const SHORT_NAME_MAX_LENGTH = 40;

export function clone(value) {
    return value === undefined || value === null ? value : JSON.parse(JSON.stringify(value));
}

/** Names of the string values the blueprint requires (order as in Task 3). */
export function neededValueKeys(blueprint) {
    const engine = blueprint?.database?.engine ?? 'none';
    const keys = [];
    const stopsContainer = blueprint?.runtime?.kind === 'docker' && blueprint.runtime.stopDuringBackup;
    if (blueprint?.containerCommand || stopsContainer) {
        keys.push('appContainer');
    }
    if (engine !== 'none') {
        keys.push('dbContainer', 'database');
    }
    if (engine === 'postgresql') {
        keys.push('dbUser');
    }
    if (blueprint?.runtime?.kind === 'systemd') {
        keys.push('unit');
    }
    if (blueprint?.database?.dumpLocation?.kind === 'own') {
        keys.push('dumpPath');
    }
    if (blueprint?.healthCheck) {
        keys.push('healthUrl');
    }

    return keys;
}

export function suggestIpRanges(url) {
    try {
        const host = new URL(url).hostname;

        return host === 'localhost' || /^127\./.test(host) ? [LOCAL_IP_RANGE] : [];
    } catch (error) {
        return [];
    }
}

export function healthUrlPrefill(healthCheck) {
    return healthCheck ? `http://localhost${healthCheck.defaultPath}` : '';
}

/** Full UI state for the values step; stored values (reopen) win over prefills. */
export function initialValues(blueprint, healthCheck, stored = {}) {
    const healthUrl = healthUrlPrefill(healthCheck);
    const values = {
        appContainer: '',
        dbContainer: '',
        database: blueprint?.database?.defaultDatabase ?? '',
        dbUser: blueprint?.database?.defaultUser ?? '',
        unit: blueprint?.runtime?.defaultUnit ?? '',
        dumpPath: '',
        healthUrl,
        allowedIpRanges: suggestIpRanges(healthUrl),
        principalUid: DEFAULT_PRINCIPAL_ID,
        principalGid: DEFAULT_PRINCIPAL_ID,
        sameHost: false,
        ...clone(stored ?? {}),
    };
    const storedFolders = stored?.folders && !Array.isArray(stored.folders) ? stored.folders : {};
    values.folders = {};
    (blueprint?.folders ?? []).forEach((folder) => {
        values.folders[folder.key] = { path: storedFolders[folder.key]?.path ?? '' };
    });

    return values;
}

/**
 * A stored setup without a `widenMode` key was saved before 0.9 and has not
 * received the update protection yet (same rule as ReadAccessUpgrade).
 */
export function lacksWidenMode(stored) {
    return stored !== null && typeof stored === 'object' && !Array.isArray(stored) && !('widenMode' in stored);
}

/**
 * Options of the wizard. `stored` is null for a new setup. For a stored setup
 * without `widenMode` the update protection is taken over: every folder of
 * the blueprint widens like up to 0.8 (as ReadAccessUpgrade would set it);
 * otherwise saving would mark the setup as protected with all switches off.
 */
export function initialOptions(blueprint, stored = null) {
    const options = {
        keep: 10,
        maximumKeep: 10,
        maximumBytes: 21474836480,
        failOnError: true,
        defaultTimeoutSeconds: 600,
        maxTimeoutSeconds: 1800,
        ...clone(stored ?? {}),
    };
    const storedEntries = stored?.maxEntries && !Array.isArray(stored.maxEntries) ? stored.maxEntries : {};
    const storedWiden = stored?.widenMode && !Array.isArray(stored.widenMode) ? stored.widenMode : {};
    const inheritProtection = lacksWidenMode(stored);
    options.maxEntries = {};
    options.widenMode = {};
    (blueprint?.folders ?? []).forEach((folder) => {
        options.maxEntries[folder.key] = storedEntries[folder.key] ?? DEFAULT_MAX_ENTRIES;
        options.widenMode[folder.key] = inheritProtection || storedWiden[folder.key] === true;
    });

    return options;
}

/** `values` of the SetupDraft: only what the blueprint needs, never extra keys. */
export function draftValues(blueprint, values) {
    const draft = {};
    neededValueKeys(blueprint).forEach((key) => {
        draft[key] = typeof values[key] === 'string' ? values[key].trim() : '';
    });
    if (blueprint.healthCheck) {
        draft.allowedIpRanges = Array.isArray(values.allowedIpRanges) ? values.allowedIpRanges : [];
    }
    draft.folders = {};
    blueprint.folders.forEach((folder) => {
        draft.folders[folder.key] = { path: (values.folders[folder.key]?.path ?? '').trim() };
    });
    draft.principalUid = values.principalUid;
    draft.principalGid = values.principalGid;
    draft.sameHost = values.sameHost === true;

    return draft;
}

/**
 * `options` of the SetupDraft; maxEntries and widenMode (per folder opt-in
 * "Sichtbare Rechte erweitern erlauben", only effective in mode acl) carry
 * exactly the blueprint's folders.
 */
export function draftOptions(blueprint, options) {
    const maxEntries = {};
    const widenMode = {};
    blueprint.folders.forEach((folder) => {
        maxEntries[folder.key] = options.maxEntries[folder.key] ?? DEFAULT_MAX_ENTRIES;
        widenMode[folder.key] = options.widenMode?.[folder.key] === true;
    });

    return { ...options, maxEntries, widenMode };
}

/** Wizard step (index) that renders a server field; null when no step does. */
export function stepOfField(field) {
    if (['name', 'shortName', 'templateId', 'id'].includes(field)) {
        return STEP_BASICS;
    }
    if (/^(values|blueprint)(\.|$)/.test(field)) {
        return STEP_VALUES;
    }
    if (/^options(\.|$)/.test(field)) {
        return STEP_OPTIONS;
    }
    if (/^(hooks|phase)(\.|$)/.test(field)) {
        return STEP_HOOKS;
    }

    return null;
}

export function isShortName(value) {
    return typeof value === 'string' && value.length <= SHORT_NAME_MAX_LENGTH && FOLDER_KEY_PATTERN.test(value);
}

/** Ruling R11: equal, or one is a dash prefix of the other. */
export function shortNamesCollide(a, b) {
    return a === b || a.startsWith(`${b}-`) || b.startsWith(`${a}-`);
}

export function isFolderKey(value) {
    return typeof value === 'string' && value.length <= FOLDER_KEY_MAX_LENGTH && FOLDER_KEY_PATTERN.test(value);
}

/** Folder the wizard adds to an extendable blueprint (same shape the validator builds). */
export function addedFolder(key, label) {
    return { key, label, recursive: true, grantRead: true, requiredRelativePaths: [], largeTree: false };
}
