import template from './muwa-agent-action-read-access-modal.html.twig';
import './muwa-agent-action-read-access-modal.scss';
import { setupErrorCode, setupErrorFields, setupErrorMessage } from '../../helper/setup-error';
import { stepReports, PREPARE_TERMINAL_STATUSES, PREPARE_POLICY_RESULT_CODES } from '../../helper/setup-prepare';
import { emptyGrant, grantPayload, grantsFromDefinition, isGrantValid } from '../../helper/action-read-access';

const { Criteria } = Shopware.Data;

const POLL_INTERVAL_MS = 2000;
const POLL_FAILURE_WARNING_THRESHOLD = 3;
const FATAL_POLL_STATUS = [401, 403];

/**
 * "Leserechte jetzt setzen" of a manually created action (setups have their
 * own prepare modal). The grants are pre-filled from the action's
 * acl.read steps and can be changed, added or removed; the aliases must exist
 * in the host policy. The server stores them as derived action
 * `read-access-<action id>` and runs it as a prepare job on the chosen agent.
 * The status is polled every 2 seconds like in the setup prepare modal.
 */
export default {
    template,

    compatConfig: Shopware.compatConfig,

    inject: ['repositoryFactory', 'acl', 'muwaAgentApiService', 'muwaAgentSetupApiService'],

    emits: ['close'],

    props: {
        action: {
            type: Object,
            required: true,
        },
    },

    data() {
        const grants = grantsFromDefinition(this.action.definition);

        return {
            hosts: [],
            agentHostId: null,
            grants: grants.length > 0 ? grants : [emptyGrant()],
            prefilled: grants.length > 0,
            isStarting: false,
            jobId: null,
            jobStatus: null,
            startError: null,
            errorFields: [],
            pollFailures: 0,
            pollFatal: null,
            output: null,
            isLoadingOutput: false,
            timer: null,
            isUnmounted: false,
        };
    },

    computed: {
        isLocked() {
            return this.jobId !== null || this.isStarting;
        },

        hostOptions() {
            return this.hosts
                .filter((host) => host.enabled && !host.revokedAt)
                .map((host) => ({ value: host.id, label: host.name }));
        },

        areGrantsValid() {
            return this.grants.length > 0 && this.grants.every(isGrantValid);
        },

        canStart() {
            return Boolean(this.agentHostId) && this.areGrantsValid && !this.isLocked
                && this.acl.can('muwa_agent.executor');
        },

        reports() {
            return stepReports(this.jobStatus);
        },

        isPolling() {
            return this.jobId !== null && !this.isFinished;
        },

        isFinished() {
            return this.jobStatus !== null && PREPARE_TERMINAL_STATUSES.includes(this.jobStatus.status);
        },

        pollWarning() {
            return this.isPolling && this.pollFailures >= POLL_FAILURE_WARNING_THRESHOLD;
        },

        pollFatalText() {
            return setupErrorCode(this.pollFatal)
                ? setupErrorMessage(this, this.pollFatal)
                : this.$t('muwa-agent.setup.prepare.pollFailed');
        },

        startErrorText() {
            return this.startError ? setupErrorMessage(this, this.startError) : '';
        },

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
            return this.acl.can('muwa_agent.executor') && this.outcome !== null
                && this.outcome !== 'success' && this.outcome !== 'unreachable';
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
            if (this.agentHostId === null && this.hostOptions.length === 1) {
                this.agentHostId = this.hostOptions[0].value;
            }
        },

        onAddGrant() {
            const last = this.grants[this.grants.length - 1];
            this.grants.push({ ...emptyGrant(), principalAlias: last?.principalAlias ?? '' });
        },

        onRemoveGrant(index) {
            this.grants.splice(index, 1);
        },

        /** Server field path `grants.<n>.<field>` as `:error` of the input. */
        fieldError(index, field) {
            const paths = [`grants.${index}.${field}`, `grants.${index}`, 'grants'];
            if (!this.errorFields.some((path) => paths.includes(path))) {
                return null;
            }

            return { code: 'MUWA_AGENT_READ_ACCESS_FIELD', detail: this.$t('muwa-agent.setup.wizard.fieldInvalid') };
        },

        async onStart() {
            this.isStarting = true;
            this.startError = null;
            this.errorFields = [];
            this.pollFailures = 0;
            this.pollFatal = null;
            this.output = null;
            try {
                const result = await this.muwaAgentApiService.startActionReadAccess(
                    this.action.id,
                    this.agentHostId,
                    this.grants.map(grantPayload),
                );
                this.jobId = result.jobId;
                this.jobStatus = { status: 'queued', claimed: false, resultCode: null, resultSummary: null, finishedAt: null };
                this.schedulePoll();
            } catch (exception) {
                this.startError = exception;
                this.errorFields = setupErrorFields(exception);
            } finally {
                this.isStarting = false;
            }
        },

        /** After a finished job: change the grants and start again. */
        onReset() {
            this.stopPolling();
            this.jobId = null;
            this.jobStatus = null;
            this.output = null;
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
            if (setupErrorCode(exception) === 'prepare_job_not_found' || FATAL_POLL_STATUS.includes(exception?.response?.status)) {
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
