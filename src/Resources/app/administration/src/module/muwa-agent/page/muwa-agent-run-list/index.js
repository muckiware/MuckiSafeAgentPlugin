import template from './muwa-agent-run-list.html.twig';
import { statusVariant, formatDuration } from '../../helper/status';

const { Mixin } = Shopware;
const { Criteria } = Shopware.Data;

/**
 * List of backup runs, newest first. A run opens a modal with its jobs;
 * failure tails there require the executor role. Finished runs can be deleted
 * (with their jobs) through the run route by the deleter role.
 */
export default {
    template,

    compatConfig: Shopware.compatConfig,

    inject: ['repositoryFactory', 'acl', 'muwaAgentApiService'],

    mixins: [
        Mixin.getByName('notification'),
    ],

    data() {
        return {
            runs: null,
            repositoryNames: {},
            isLoading: false,
            selectedRun: null,
            runToDelete: null,
            isDeleting: false,
        };
    },

    computed: {
        runRepository() {
            return this.repositoryFactory.create('muwa_agent_backup_run');
        },

        canDelete() {
            return this.acl.can('muwa_agent.deleter');
        },

        dateFilter() {
            return Shopware.Filter.getByName('date');
        },

        columns() {
            return [
                { property: 'startedAt', dataIndex: 'startedAt', label: this.$t('muwa-agent.run.startedAtLabel'), primary: true },
                { property: 'facilityRepositoryId', label: this.$t('muwa-agent.hook.repositoryLabel'), sortable: false },
                { property: 'status', dataIndex: 'status', label: this.$t('muwa-agent.run.statusLabel') },
                { property: 'duration', label: this.$t('muwa-agent.run.durationLabel'), sortable: false },
                { property: 'primaryErrorCode', dataIndex: 'primaryErrorCode', label: this.$t('muwa-agent.run.primaryErrorLabel') },
                { property: 'readGapCount', dataIndex: 'readGapCount', label: this.$t('muwa-agent.run.readGapLabel') },
            ];
        },
    },

    created() {
        this.loadRepositoryNames();
        this.getList();
    },

    methods: {
        async loadRepositoryNames() {
            const result = await this.repositoryFactory.create('muwa_backup_repository')
                .search(new Criteria(1, 500), Shopware.Context.api);
            this.repositoryNames = Object.fromEntries(Array.from(result).map((item) => [item.id, item.name]));
        },

        getList() {
            this.isLoading = true;
            const criteria = new Criteria(1, 25);
            criteria.addSorting(Criteria.sort('startedAt', 'DESC'));

            return this.runRepository.search(criteria, Shopware.Context.api).then((result) => {
                this.runs = result;
            }).finally(() => {
                this.isLoading = false;
            });
        },

        repositoryName(run) {
            return this.repositoryNames[run.facilityRepositoryId] ?? this.$t('muwa-agent.hook.unknownReference');
        },

        isDeletable(run) {
            return this.canDelete && run.status !== 'running';
        },

        onRequestDelete(run) {
            this.runToDelete = run;
        },

        onCancelDelete() {
            this.runToDelete = null;
        },

        async onConfirmDelete() {
            const run = this.runToDelete;
            this.isDeleting = true;

            try {
                await this.muwaAgentApiService.deleteRun(run.id);
                this.createNotificationSuccess({
                    title: this.$t('global.default.success'),
                    message: this.$t('muwa-agent.run.deleteSuccess', { date: this.formatDate(run.startedAt) }),
                });
            } catch (exception) {
                this.notifyApiError(exception);
            } finally {
                this.isDeleting = false;
                this.runToDelete = null;
            }

            await this.getList();
        },

        notifyApiError(exception) {
            const code = exception?.response?.data?.error;
            const key = `muwa-agent.errors.${code}`;
            const message = code && this.$te(key) ? this.$t(key) : this.$t('muwa-agent.errors.operation_failed');

            this.createNotificationError({
                title: this.$t('global.default.error'),
                message,
            });
        },

        statusVariant,

        formatDuration,

        formatDate(value) {
            return value ? this.dateFilter(value, { hour: '2-digit', minute: '2-digit', second: '2-digit' }) : '–';
        },
    },
};
