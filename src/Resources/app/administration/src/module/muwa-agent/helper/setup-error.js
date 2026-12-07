/**
 * Error handling of the setup routes (body {error, fields?, detail?}).
 * - setupErrorMessage: translated text for the code, generic fallback.
 * - setupFieldErrors: server field paths -> `:error` objects of the wizard fields.
 * - resolveBlobError: download routes answer with a Blob; its JSON error body
 *   is parsed so the specific code (setup_not_found, ...) can be shown.
 */
const FIELD_CODE_MESSAGES = ['short_name_taken', 'hook_conflict', 'job_running'];

export function setupErrorData(exception) {
    const data = exception?.response?.data;
    const isBlob = typeof Blob !== 'undefined' && data instanceof Blob;

    return data && typeof data === 'object' && !isBlob ? data : {};
}

export function setupErrorCode(exception) {
    const code = setupErrorData(exception).error;

    return typeof code === 'string' ? code : '';
}

export function setupErrorMessage(vm, exception) {
    const code = setupErrorCode(exception);
    const key = `muwa-agent.errors.${code}`;

    return code && vm.$te(key) ? vm.$t(key) : vm.$t('muwa-agent.errors.operation_failed');
}

/**
 * Maps a server field path to the field the wizard renders: a rejected
 * folder entry as a whole (`values.folders.<key>`) is shown at its path input.
 */
export function normalizeSetupField(field) {
    const folder = /^values\.folders\.([^.]+)$/.exec(field);

    return folder ? `values.folders.${folder[1]}.path` : field;
}

export function setupErrorFields(exception) {
    const fields = setupErrorData(exception).fields;

    return Array.isArray(fields) ? fields.filter((field) => typeof field === 'string') : [];
}

export function setupFieldErrors(vm, exception) {
    const code = setupErrorCode(exception);
    const detail = FIELD_CODE_MESSAGES.includes(code)
        ? vm.$t(`muwa-agent.errors.${code}`)
        : vm.$t('muwa-agent.setup.wizard.fieldInvalid');
    const errors = {};

    setupErrorFields(exception).forEach((field) => {
        errors[normalizeSetupField(field)] = { code: 'MUWA_AGENT_SETUP_FIELD', detail };
    });

    return errors;
}

export async function resolveBlobError(exception) {
    const data = exception?.response?.data;
    if (typeof Blob === 'undefined' || !(data instanceof Blob)) {
        return exception;
    }
    try {
        exception.response.data = JSON.parse(await data.text());
    } catch (error) {
        exception.response.data = {};
    }

    return exception;
}
