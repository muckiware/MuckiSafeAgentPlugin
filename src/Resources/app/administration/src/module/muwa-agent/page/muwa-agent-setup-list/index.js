import template from './muwa-agent-setup-list.html.twig';
import './muwa-agent-setup-list.scss';
import { setupErrorMessage, resolveBlobError } from '../../helper/setup-error';
import { hasGrantReadFolder } from '../../helper/setup-prepare';

const { Criteria } = Shopware.Data;
const { Mixin } = Shopware;

/**
 * Setups ("Einrichtungen") and their templates. Opening, creating and
 * editing happens in the wizard and builder pages; this page lists, downloads,
 * duplicates, exports, imports and deletes.
 */
export default {
    template,

    compatConfig: Shopware.compatConfig,

    inject: ['repositoryFactory', 'acl', 'muwaAgentSetupApiService'],

    mixins: [
        Mixin.getByName('notification'),
    ],

    data() {
        return {
            setups: [],
            templates: [],
            hosts: [],
            isLoading: false,
            isBusy: false,
            deleteSetup: null,
            prepareSetup: null,
            deleteTemplate: null,
            duplicateSource: null,
            duplicateForm: { technicalName: '', label: '' },
            importFile: null,
        };
    },

    computed: {
        canEdit() {
            return this.acl.can('muwa_agent.editor');
        },

        setupColumns() {
            return [
                { property: 'name', label: this.$t('muwa-agent.setup.nameLabel'), primary: true },
                { property: 'templateId', label: this.$t('muwa-agent.setup.templateLabel'), sortable: false },
                { property: 'agentHostId', label: this.$t('muwa-agent.setup.agentLabel'), sortable: false },
                { property: 'updatedAt', label: this.$t('muwa-agent.setup.updatedLabel') },
            ];
        },

        templateColumns() {
            return [
                { property: 'label', label: this.$t('muwa-agent.setup.templateNameLabel'), primary: true },
                { property: 'builtIn', label: this.$t('muwa-agent.setup.builtInLabel'), sortable: false },
            ];
        },

        removeCommand() {
            if (!this.deleteSetup) {
                return '';
            }

            return `sudo rm /etc/mucki-agent/policies/${this.deleteSetup.shortName}.yaml`;
        },

        isDuplicateValid() {
            return this.duplicateForm.technicalName.trim() !== '' && this.duplicateForm.label.trim() !== '';
        },
    },

    created() {
        this.loadAll();
    },

    methods: {
        loadAll() {
            this.isLoading = true;

            const setupCriteria = new Criteria(1, 100);
            setupCriteria.addSorting(Criteria.sort('name', 'ASC'));
            const templateCriteria = new Criteria(1, 100);
            templateCriteria.addSorting(Criteria.sort('label', 'ASC'));

            return Promise.all([
                this.repositoryFactory.create('muwa_agent_setup').search(setupCriteria, Shopware.Context.api),
                this.repositoryFactory.create('muwa_agent_setup_template').search(templateCriteria, Shopware.Context.api),
                this.repositoryFactory.create('muwa_agent_host').search(new Criteria(1, 100), Shopware.Context.api),
            ]).then(([setups, templates, hosts]) => {
                this.setups = Array.from(setups);
                this.templates = Array.from(templates);
                this.hosts = Array.from(hosts);
            }).catch((exception) => {
                this.notifyError(exception);
            }).finally(() => {
                this.isLoading = false;
            });
        },

        canPrepare(setup) {
            return this.acl.can('muwa_agent.executor') && hasGrantReadFolder(setup);
        },

        templateLabel(setup) {
            return this.templates.find((entry) => entry.id === setup.templateId)?.label ?? '–';
        },

        agentName(setup) {
            return this.hosts.find((entry) => entry.id === setup.agentHostId)?.name ?? '–';
        },

        notifyError(exception) {
            this.createNotificationError({
                title: this.$t('global.default.error'),
                message: setupErrorMessage(this, exception),
            });
        },

        notifySuccess(key) {
            this.createNotificationSuccess({
                title: this.$t('global.default.success'),
                message: this.$t(key),
            });
        },

        onNewSetup() {
            this.$router.push({ name: 'muwa.agent.setup.wizard' });
        },

        onOpenSetup(setup) {
            this.$router.push({ name: 'muwa.agent.setup.wizard', params: { id: setup.id } });
        },

        onStartTemplate(entry) {
            this.$router.push({ name: 'muwa.agent.setup.wizard', query: { templateId: entry.id } });
        },

        onNewTemplate() {
            this.$router.push({ name: 'muwa.agent.setup.builder' });
        },

        onEditTemplate(entry) {
            this.$router.push({ name: 'muwa.agent.setup.builder', params: { id: entry.id } });
        },

        onDownloadPolicy(setup) {
            return this.muwaAgentSetupApiService.downloadPolicy(setup.id).catch(async (exception) => {
                this.notifyError(await resolveBlobError(exception));
            });
        },

        onExportTemplate(entry) {
            return this.muwaAgentSetupApiService.exportTemplate(entry.id).catch(async (exception) => {
                this.notifyError(await resolveBlobError(exception));
            });
        },

        onConfirmDeleteSetup() {
            const setup = this.deleteSetup;
            this.isBusy = true;

            return this.muwaAgentSetupApiService.remove(setup.id).then(() => {
                this.deleteSetup = null;
                this.notifySuccess('muwa-agent.setup.deleteSuccess');

                return this.loadAll();
            }).catch((exception) => {
                this.notifyError(exception);
            }).finally(() => {
                this.isBusy = false;
            });
        },

        onConfirmDeleteTemplate() {
            const entry = this.deleteTemplate;
            this.isBusy = true;

            return this.muwaAgentSetupApiService.removeTemplate(entry.id).then(() => {
                this.deleteTemplate = null;
                this.notifySuccess('muwa-agent.setup.templateDeleteSuccess');

                return this.loadAll();
            }).catch((exception) => {
                this.notifyError(exception);
            }).finally(() => {
                this.isBusy = false;
            });
        },

        onDuplicateTemplate(entry) {
            this.duplicateSource = entry;
            this.duplicateForm = { technicalName: `${entry.technicalName}-copy`, label: entry.label };
        },

        onConfirmDuplicate() {
            const source = this.duplicateSource;
            this.isBusy = true;

            return this.muwaAgentSetupApiService.duplicateTemplate(
                source.id,
                this.duplicateForm.technicalName.trim(),
                this.duplicateForm.label.trim(),
            ).then(() => {
                this.duplicateSource = null;
                this.notifySuccess('muwa-agent.setup.duplicateSuccess');

                return this.loadAll();
            }).catch((exception) => {
                this.notifyError(exception);
            }).finally(() => {
                this.isBusy = false;
            });
        },

        async onImportFile(file) {
            if (!file) {
                return;
            }
            this.isBusy = true;
            try {
                const document = JSON.parse(await file.text());
                await this.muwaAgentSetupApiService.importTemplate(document);
                this.notifySuccess('muwa-agent.setup.importSuccess');
                await this.loadAll();
            } catch (exception) {
                if (exception instanceof SyntaxError) {
                    this.createNotificationError({
                        title: this.$t('global.default.error'),
                        message: this.$t('muwa-agent.setup.importInvalidFile'),
                    });
                } else {
                    this.notifyError(exception);
                }
            } finally {
                this.importFile = null;
                this.isBusy = false;
            }
        },
    },
};
