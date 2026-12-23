/**
 * Helpers of "Leserechte jetzt setzen" for a manually created action: the
 * dialog is pre-filled with the action's own acl.read steps and the user may
 * add, change or remove grants before the prepare job starts.
 */
export const READ_PRIMITIVE = 'filesystem.acl.read';

/** Technical names of the derived read access actions (ActionReadAccessExecutor::TECHNICAL_NAME_PREFIX). */
export const READ_ACCESS_PREFIX = 'read-access-';

export const ALIAS_PATTERN = /^[a-z][a-z0-9]*(?:-[a-z0-9]+)*$/;

export function emptyGrant() {
    return { pathAlias: '', principalAlias: '', relativePath: '', widenMode: false };
}

function parseDefinition(definition) {
    if (definition && typeof definition === 'object') {
        return definition;
    }
    try {
        return JSON.parse(definition);
    } catch {
        return null;
    }
}

/** The acl.read steps of a definition (JSON text or object) as dialog grants, without duplicates. */
export function grantsFromDefinition(definition) {
    const parsed = parseDefinition(definition);
    const steps = Array.isArray(parsed?.steps) ? parsed.steps : [];
    const seen = new Set();

    return steps
        .filter((step) => step && step.primitive === READ_PRIMITIVE)
        .map((step) => ({
            pathAlias: typeof step.pathAlias === 'string' ? step.pathAlias : '',
            principalAlias: typeof step.principalAlias === 'string' ? step.principalAlias : '',
            relativePath: typeof step.relativePath === 'string' ? step.relativePath : '',
            widenMode: step.widenMode === true,
        }))
        .filter((grant) => {
            const key = JSON.stringify(grant);
            if (seen.has(key)) {
                return false;
            }
            seen.add(key);

            return true;
        });
}

export function isAlias(value) {
    return typeof value === 'string' && value.length <= 64 && ALIAS_PATTERN.test(value);
}

export function isGrantValid(grant) {
    return isAlias(grant.pathAlias.trim()) && isAlias(grant.principalAlias.trim());
}

/** Request payload: relativePath only when set, widenMode only when on. */
export function grantPayload(grant) {
    const payload = { pathAlias: grant.pathAlias.trim(), principalAlias: grant.principalAlias.trim() };
    const relativePath = grant.relativePath.trim();
    if (relativePath !== '') {
        payload.relativePath = relativePath;
    }
    if (grant.widenMode) {
        payload.widenMode = true;
    }

    return payload;
}

export function isReadAccessAction(action) {
    return typeof action?.technicalName === 'string' && action.technicalName.startsWith(READ_ACCESS_PREFIX);
}
