/**
 * Helpers of "Leserechte vorbereiten": which folders of a setup get a read ACL
 * from the host agent and which job states are final.
 */
export const PREPARE_TERMINAL_STATUSES = ['succeeded', 'failed', 'timed_out', 'expired', 'unknown'];
export const PREPARE_POLICY_RESULT_CODES = ['action_rejected', 'policy_rejected', 'policy_unavailable'];

/** Folders of the blueprint with grantRead, with label and host path (as shown by the setup result). */
export function grantReadFolders(setup) {
    const folders = Array.isArray(setup?.blueprint?.folders) ? setup.blueprint.folders : [];

    return folders
        .filter((folder) => folder.grantRead === true)
        .map((folder) => ({
            key: folder.key,
            label: folder.label,
            path: setup?.values?.folders?.[folder.key]?.path ?? '',
        }));
}

export function hasGrantReadFolder(setup) {
    return grantReadFolders(setup).length > 0;
}
