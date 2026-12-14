import template from './muwa-agent-setup-prepare-modal.html.twig';
import { setupErrorCode, setupErrorMessage } from '../../helper/setup-error';
import {
    allFolders,
    grantReadFolders,
    stepReports,
    MAINTENANCE_PURPOSES,
    PREPARE_TERMINAL_STATUSES,
    PREPARE_POLICY_RESULT_CODES,
} from '../../helper/setup-prepare';

const { Criteria } = Shopware.Data;

const POLL_INTERVAL_MS = 2000;
const POLL_FAILURE_WARNING_THRESHOLD = 3;
const FATAL_POLL_STATUS = [401, 403];

/** Texts per variant: prepare is "grant" in mode acl and "check" in mode capability. */
const VARIANTS = {
    grant: {
        title: 'muwa-agent.setup.prepare.title',
        intro: 'muwa-agent.setup.prepare.intro',
        start: 'muwa-agent.setup.prepare.start',
        success: 'muwa-agent.setup.prepare.success',
    },
    check: {
        title: 'muwa-agent.setup.prepare.checkTitle',
        intro: 'muwa-agent.setup.prepare.checkIntro',
        start: 'muwa-agent.setup.prepare.start',
        success: 'muwa-agent.setup.prepare.checkSuccess',
    },
    gapCheck: {
        title: 'muwa-agent.setup.prepare.gapCheckTitle',
        intro: 'muwa-agent.setup.prepare.gapCheckIntro',
        start: 'muwa-agent.setup.prepare.start',
        success: 'muwa-agent.setup.prepare.gapCheckSuccess',
    },
    revokePreview: {
        title: 'muwa-agent.setup.prepare.revokeTitle',
        intro: 'muwa-agent.setup.prepare.revokeIntro',
        start: 'muwa-agent.setup.prepare.revokePreviewStart',
        success: 'muwa-agent.setup.prepare.revokePreviewSuccess',
    },
    revoke: {
        title: 'muwa-agent.setup.prepare.revokeTitle',
        intro: 'muwa-agent.setup.prepare.revokeIntro',
        start: 'muwa-agent.setup.prepare.revokeConfirmButton',
        success: 'muwa-agent.setup.prepare.revokeSuccess',
    },
};

/**
 * Maintenance job of a saved setup (`purpose`): "Leserechte jetzt setzen" /
 * "Zugriff prüfen" (prepare), "Lücken prüfen" (gapCheck, dry run) and
 * "Leserechte zurücknehmen" (revokePreview, then after confirmation revoke).
 * It starts the job and polls its status
 * every 2 seconds until it is final. A transient poll error keeps polling (a
 * warning shows after 3 failures in a row); only a vanished job (404
 * prepare_job_not_found) or a lost permission (401/403) ends it. The timer is
 * stopped when the modal is unmounted. The failure output is fetched on demand through the executor-only
 * output route, like in the run modal.
 */
export default {
    template,

    compatConfig: Shopware.compatConfig,

    inject: ['repositoryFactory', 'acl', 'muwaAgentSetupApiService', 'muwaAgentApiService'],

    emits: ['close'],

    props: {
        setup: {
            type: Object,
            required: true,
        },
        purpose: {
            type: String,
            required: false,
            default: 'prepare',
            validator: (value) => MAINTENANCE_PURPOSES.includes(value),
        },
    },

    data() {
        return {
            hosts: [],
            agentHostId: this.setup.agentHostId ?? null,
            isStarting: false,
            jobId: null,
            jobStatus: null,
            startError: null,
            pollFailures: 0,
            pollFatal: null,
            output: null,
            isLoadingOutput: false,
            timer: null,
            isUnmounted: false,
            currentPurpose: this.purpose,
            confirmRevoke: false,
        };
    },

    computed: {
        texts() {
            if (this.currentPurpose === 'prepare') {
                return this.setup.readMode === 'capability' ? VARIANTS.check : VARIANTS.grant;
            }

            return VARIANTS[this.currentPurpose];
        },

        reports() {
            return stepReports(this.jobStatus);
        },

        /** The revoke preview succeeded: offer the real run (after a confirmation). */
        canRequestRevoke() {
            return this.currentPurpose === 'revokePreview' && this.outcome === 'success' && !this.confirmRevoke
                && this.acl.can('muwa_agent.executor');
        },

        /** acl grants and the gap check touch the grantRead folders; the capability check and revoke every folder. */
        folders() {
            const grantOnly = this.currentPurpose === 'gapCheck'
                || (this.currentPurpose === 'prepare' && this.setup.readMode !== 'capability');

            return grantOnly ? grantReadFolders(this.setup) : allFolders(this.setup);
        },

        hostOptions() {
            return this.hosts
                .filter((host) => (host.enabled && !host.revokedAt) || host.id === this.agentHostId)
                .map((host) => ({ value: host.id, label: host.name }));
        },

        isPolling() {
            return this.jobId !== null && !this.isFinished;
        },

        pollWarning() {
            return this.isPolling && this.pollFailures >= POLL_FAILURE_WARNING_THRESHOLD;
        },

        pollFatalText() {
            return setupErrorCode(this.pollFatal)
                ? setupErrorMessage(this, this.pollFatal)
                : this.$t('muwa-agent.setup.prepare.pollFailed');
        },

        isFinished() {
            return this.jobStatus !== null && PREPARE_TERMINAL_STATUSES.includes(this.jobStatus.status);
        },

        canStart() {
            return Boolean(this.agentHostId) && !this.isStarting && this.jobId === null && this.acl.can('muwa_agent.executor');
        },

        canReadOutput() {
            return this.acl.can('muwa_agent.executor');
        },

        startErrorText() {
            return this.startError ? setupErrorMessage(this, this.startError) : '';
        },

        /** Outcome of a finished job: success, policy hint, unreachable agent or a generic failure. */
        outcome() {
            if (!this.isFinished) {
                return null;
            }
            const { status, claimed, resultCode } = this.jobStatus;
            if (status === 'succeeded') {
                return 'success';
            }
            if (PREPARE_POLICY_RESULT_CODES.includes(resultCode)) {
                return 'policy';
            }
            if ((status === 'expired' || status === 'timed_out') && claimed === false) {
                return 'unreachable';
            }

            return 'failed';
        },

        canShowOutputLink() {
            return this.canReadOutput && this.outcome !== null && this.outcome !== 'success' && this.outcome !== 'unreachable';
        },
    },

    created() {
        this.loadHosts();
    },

    beforeUnmount() {
        this.isUnmounted = true;
        this.stopPolling();
    },

    methods: {
        async loadHosts() {
            try {
                this.hosts = Array.from(
                    await this.repositoryFactory.create('muwa_agent_host').search(new Criteria(1, 500), Shopware.Context.api),
                );
            } catch {
                this.hosts = [];
            }
        },

        async onStart() {
            this.isStarting = true;
            this.startError = null;
            this.pollFailures = 0;
            this.pollFatal = null;
            this.output = null;
            try {
                const result = await this.muwaAgentSetupApiService.startMaintenance(this.setup.id, this.currentPurpose, this.agentHostId);
                this.jobId = result.jobId;
                this.jobStatus = { status: 'queued', claimed: false, resultCode: null, resultSummary: null, finishedAt: null };
                this.schedulePoll();
            } catch (exception) {
                this.startError = exception;
            } finally {
                this.isStarting = false;
            }
        },

        schedulePoll() {
            this.stopPolling();
            if (this.isUnmounted) {
                return;
            }
            this.timer = setTimeout(() => this.poll(), POLL_INTERVAL_MS);
        },

        stopPolling() {
            if (this.timer !== null) {
                clearTimeout(this.timer);
                this.timer = null;
            }
        },

        isFatalPollError(exception) {
            return setupErrorCode(exception) === 'prepare_job_not_found'
                || FATAL_POLL_STATUS.includes(exception?.response?.status);
        },

        async poll() {
            this.timer = null;
            let status;
            try {
                status = await this.muwaAgentSetupApiService.prepareStatus(this.jobId);
            } catch (exception) {
                this.onPollError(exception);
                return;
            }
            if (this.isUnmounted) {
                return;
            }
            this.pollFailures = 0;
            this.jobStatus = status;
            if (!this.isFinished) {
                this.schedulePoll();
            }
        },

        onPollError(exception) {
            if (this.isUnmounted) {
                return;
            }
            if (this.isFatalPollError(exception)) {
                this.pollFatal = exception;
                this.jobId = null;
                this.jobStatus = null;
                return;
            }
            this.pollFailures += 1;
            this.schedulePoll();
        },

        onRequestRevoke() {
            this.confirmRevoke = true;
        },

        /** Confirmed: the same modal runs the real revoke on the same agent (executors only). */
        onConfirmRevoke() {
            if (!this.acl.can('muwa_agent.executor')) {
                return null;
            }
            this.stopPolling();
            this.confirmRevoke = false;
            this.currentPurpose = 'revoke';
            this.jobId = null;
            this.jobStatus = null;

            return this.onStart();
        },

        async onShowOutput() {
            this.isLoadingOutput = true;
            try {
                this.output = await this.muwaAgentApiService.jobOutput(this.jobId);
            } catch {
                this.output = { error: true };
            } finally {
                this.isLoadingOutput = false;
            }
        },
    },
};
