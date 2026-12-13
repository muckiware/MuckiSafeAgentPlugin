import template from './muwa-agent-setup-list.html.twig';
import './muwa-agent-setup-list.scss';
import { setupErrorMessage, resolveBlobError } from '../../helper/setup-error';
import { hasFolder, hasGrantReadFolder, widensMode } from '../../helper/setup-prepare';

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
            preparePurpose: 'prepare',
            conversionSetup: null,
            gapSetup: null,
            readAccess: {},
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

        /** The conversion writes /host sources: editor plus system backup privilege (server: same ACL). */
        canConvert() {
            return this.acl.can('muwa_agent.editor') && this.acl.can('muwa_agent.system_backup');
        },

        isExecutor() {
            return this.acl.can('muwa_agent.executor');
        },

        setupColumns() {
            return [
                { property: 'name', label: this.$t('muwa-agent.setup.nameLabel'), primary: true },
                { property: 'templateId', label: this.$t('muwa-agent.setup.templateLabel'), sortable: false },
                { property: 'agentHostId', label: this.$t('muwa-agent.setup.agentLabel'), sortable: false },
                { property: 'readMode', label: this.$t('muwa-agent.setup.readMode.label'), sortable: false },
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
                this.loadReadAccess(),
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

        /** Derived read state (convertible, newest gap); the list still works without it. */
        loadReadAccess() {
            return this.muwaAgentSetupApiService.readAccess().then((result) => {
                const entries = Array.isArray(result?.setups) ? result.setups : [];
                this.readAccess = Object.fromEntries(entries.map((entry) => [entry.id, entry]));
            }).catch(() => {
                this.readAccess = {};
            });
        },

        /** "Leserechte jetzt setzen" and "Lücken prüfen" (mode acl) need a folder with grantRead. */
        canPrepare(setup) {
            return this.isExecutor && hasGrantReadFolder(setup);
        },

        /** Prepare job: acl grants the grantRead folders, capability checks every folder (also without grantRead). */
        canCheckAccess(setup) {
            return this.isExecutor && (this.isAcl(setup) ? hasGrantReadFolder(setup) : hasFolder(setup));
        },

        /** Revoke covers every folder in both modes (earlier grants), also without grantRead. */
        canRevoke(setup) {
            return this.isExecutor && hasFolder(setup);
        },

        readMode(setup) {
            return setup.readMode === 'capability' ? 'capability' : 'acl';
        },

        isAcl(setup) {
            return this.readMode(setup) === 'acl';
        },

        /** Warn badge: the acl.read step of a folder may widen the visible mode. */
        isWidening(setup) {
            return this.isAcl(setup) && widensMode(setup);
        },

        isConvertible(setup) {
            return this.isAcl(setup) && this.readAccess[setup.id]?.convertible === true;
        },

        /** Saved before 0.9.0 and not yet protected: `bin/console muwa:agent:setup:protect`. */
        isUnprotected(setup) {
            return this.readAccess[setup.id]?.unprotected === true;
        },

        /** The bound agent lacks filesystem.acl.revoke (older than 0.9.0): backups fail until it is updated. */
        isAgentOutdated(setup) {
            return this.readAccess[setup.id]?.agentOutdated === true;
        },

        gap(setup) {
            return this.isAcl(setup) ? (this.readAccess[setup.id]?.gap ?? null) : null;
        },

        gapDate(gap) {
            return this.$d(new Date(gap.finishedAt), 'long');
        },

        onMaintenance(setup, purpose) {
            this.preparePurpose = purpose;
            this.prepareSetup = setup;
        },

        onCloseMaintenance() {
            this.prepareSetup = null;
            this.loadReadAccess();
        },

        /** After the conversion: offer "Leserechte zurücknehmen" (revoke preview first). */
        onConversionRevoke(purpose) {
            const setup = this.conversionSetup;
            this.conversionSetup = null;
            this.onMaintenance(setup, purpose);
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
