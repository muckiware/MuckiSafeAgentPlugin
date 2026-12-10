import template from './muwa-agent-setup-prepare-modal.html.twig';
import { setupErrorCode, setupErrorMessage } from '../../helper/setup-error';
import { grantReadFolders, PREPARE_TERMINAL_STATUSES, PREPARE_POLICY_RESULT_CODES } from '../../helper/setup-prepare';

const { Criteria } = Shopware.Data;

const POLL_INTERVAL_MS = 2000;
const POLL_FAILURE_WARNING_THRESHOLD = 3;
const FATAL_POLL_STATUS = [401, 403];

/**
 * "Leserechte jetzt setzen": starts the prepare job of a saved setup (the host
 * agent grants the read ACLs of the grantRead folders) and polls its status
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
        };
    },

    computed: {
        folders() {
            return grantReadFolders(this.setup);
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
                const result = await this.muwaAgentSetupApiService.prepare(this.setup.id, this.agentHostId);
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
