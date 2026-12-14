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
    const message = code && vm.$te(key) ? vm.$t(key) : vm.$t('muwa-agent.errors.operation_failed');
    const reasons = setupErrorReasons(vm, exception);

    return reasons.length > 0 ? `${message} ${reasons.join(', ')}` : message;
}

/** Translated unmet conditions of conversion_not_possible (body {error, reasons}). */
export function setupErrorReasons(vm, exception) {
    const reasons = setupErrorData(exception).reasons;

    return Array.isArray(reasons) ? readModeReasons(vm, reasons) : [];
}

/** Condition keys of the read mode resolver (sameHost, hostMount, ...) as labels. */
export function readModeReasons(vm, reasons) {
    return reasons
        .filter((reason) => typeof reason === 'string')
        .map((reason) => {
            const key = `muwa-agent.setup.readMode.reasons.${reason}`;

            return vm.$te(key) ? vm.$t(key) : reason;
        });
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
