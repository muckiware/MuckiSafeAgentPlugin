import template from './muwa-agent-setup-step-reports.html.twig';

const REVOKE_PRIMITIVE = 'filesystem.acl.revoke';

/**
 * Report of the read access steps of a job (acl.read: gaps; acl.revoke:
 * removed entries, changed visible modes, kept foreign entries, hard links).
 * The agent sends at most 50 paths per step: for acl.read the skipped
 * objects, for acl.revoke the objects whose visible mode changed.
 */
export default {
    template,

    compatConfig: Shopware.compatConfig,

    props: {
        reports: { type: Array, required: true },
    },

    computed: {
        rows() {
            return this.reports.map((report, index) => ({
                key: `${report.step ?? index}-${report.primitive}`,
                step: Number.isInteger(report.step) ? report.step + 1 : index + 1,
                isRevoke: report.primitive === REVOKE_PRIMITIVE,
                dryRun: report.dryRun === true,
                visited: report.visited ?? 0,
                changed: report.changed ?? 0,
                skipped: report.skipped ?? 0,
                modeChanged: report.modeChanged ?? 0,
                foreignKept: report.foreignKept ?? 0,
                paths: Array.isArray(report.paths) ? report.paths : [],
            }));
        },
    },
};
