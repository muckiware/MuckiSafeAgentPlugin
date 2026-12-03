/**
 * Maps an API error of the system backup routes to a translated message.
 * Known codes have their own snippet and get the server detail; without a
 * detail an <CODE>_NO_DETAIL variant (if any) avoids a dangling colon.
 * Facility takeover codes (MUWA_TAKEOVER_*) show the server detail; everything
 * else falls back to a generic text.
 */
export function systemBackupErrorMessage(vm, exception) {
    const error = exception?.response?.data?.errors?.[0] ?? {};
    const code = typeof error.code === 'string' ? error.code : '';
    const detail = typeof error.detail === 'string' ? error.detail : '';
    const key = `muwa-agent.systemBackup.errors.${code}`;

    if (code && !detail && vm.$te(`${key}_NO_DETAIL`)) {
        return vm.$t(`${key}_NO_DETAIL`);
    }
    if (code && vm.$te(key)) {
        return vm.$t(key, { detail });
    }
    if (code.startsWith('MUWA_TAKEOVER_')) {
        return vm.$t('muwa-agent.systemBackup.errors.takeover', { detail: detail || code });
    }

    return vm.$t('muwa-agent.systemBackup.errors.generic', { detail: detail || code });
}
