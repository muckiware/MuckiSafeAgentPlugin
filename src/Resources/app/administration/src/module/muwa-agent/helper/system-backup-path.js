/**
 * Client-side mirror of the server path rules of the system backup
 * (HostPath::isUnderHost / HostPath::normalize), purely lexical. The server
 * stays authoritative; these checks only guide the user before setup.
 */
export const HOST_ROOT = 'host';

function segments(path) {
    const parts = [];
    String(path).split('/').forEach((segment) => {
        if (segment === '' || segment === '.') {
            return;
        }
        if (segment === '..') {
            parts.pop();
            return;
        }
        parts.push(segment);
    });

    return parts;
}

function isBlank(path) {
    return path === null || path === undefined || String(path).trim() === '';
}

/** Host view: the root directory itself cannot be backed up. */
export function isHostRoot(path) {
    if (isBlank(path)) {
        return false;
    }
    const value = String(path).trim();

    return value.startsWith('/') && segments(value).length === 0;
}

/** Container view: root, /host and everything below are rejected as repository or restore path. */
export function isRootOrUnderHost(path) {
    if (isBlank(path)) {
        return false;
    }
    const parts = segments(String(path).trim());

    return parts.length === 0 || parts[0] === HOST_ROOT;
}
