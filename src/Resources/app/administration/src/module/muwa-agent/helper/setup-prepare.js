/**
 * Helpers of "Leserechte vorbereiten": which folders of a setup get a read ACL
 * from the host agent and which job states are final.
 */
export const PREPARE_TERMINAL_STATUSES = ['succeeded', 'failed', 'timed_out', 'expired', 'unknown'];
export const PREPARE_POLICY_RESULT_CODES = ['action_rejected', 'policy_rejected', 'policy_unavailable'];

/** Folders of the blueprint with grantRead, with label and host path (as shown by the setup result). */
export function grantReadFolders(setup) {
    return blueprintFolders(setup, (folder) => folder.grantRead === true);
}

/** Every folder of the blueprint (capability check and revoke cover all of them). */
export function allFolders(setup) {
    return blueprintFolders(setup, () => true);
}

function blueprintFolders(setup, filter) {
    const folders = Array.isArray(setup?.blueprint?.folders) ? setup.blueprint.folders : [];

    return folders
        .filter(filter)
        .map((folder) => ({
            key: folder.key,
            label: folder.label,
            path: setup?.values?.folders?.[folder.key]?.path ?? '',
        }));
}

export function hasGrantReadFolder(setup) {
    return grantReadFolders(setup).length > 0;
}

/** Any blueprint folder: capability checks and revokes cover every folder, not only grantRead ones. */
export function hasFolder(setup) {
    return Array.isArray(setup?.blueprint?.folders) && setup.blueprint.folders.length > 0;
}

/** Purposes of the maintenance route (POST .../setup/{id}/maintenance/{purpose}). */
export const MAINTENANCE_PURPOSES = ['prepare', 'gapCheck', 'revokePreview', 'revoke'];

/** True when the read step of any folder may widen the visible mode (update protection or opt-in). */
export function widensMode(setup) {
    const flags = setup?.options?.widenMode;
    if (!flags || typeof flags !== 'object' || Array.isArray(flags)) {
        return false;
    }

    return Object.values(flags).some((flag) => flag === true);
}

/** Step reports of a job (acl.read / acl.revoke), only the well-formed entries. */
export function stepReports(status) {
    const reports = Array.isArray(status?.stepReports) ? status.stepReports : [];

    return reports.filter((report) => report && typeof report === 'object' && typeof report.primitive === 'string');
}
