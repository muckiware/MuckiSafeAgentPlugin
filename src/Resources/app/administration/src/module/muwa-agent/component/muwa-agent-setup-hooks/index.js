import template from './muwa-agent-setup-hooks.html.twig';
import './muwa-agent-setup-hooks.scss';
import { setupErrorCode, setupErrorFields } from '../../helper/setup-error';
import { hasFolder, hasGrantReadFolder } from '../../helper/setup-prepare';

const { Criteria } = Shopware.Data;

/**
 * Step 6 (Hooks, optional): Facility repository and agent for one hook per
 * phase of the setup. The page saves (`hooks: {...}` or `hooks: null`); this
 * component shows per phase which conflict blocks it (HOOK_CONFLICT with the
 * owning action, JOB_RUNNING), plus legacy-hook and capability hints and,
 * in mode capability, that the sources are written (system backup right). The
 * server checks remain authoritative.
 */
export default {
    template,

    compatConfig: Shopware.compatConfig,

    inject: ['repositoryFactory', 'acl'],

    emits: ['save-hooks', 'remove-hooks', 'finish'],

    props: {
        actionIds: { type: Object, required: true },
        hookTarget: { type: Object, required: false, default: null },
        prepareSetup: { type: Object, required: false, default: null },
        readMode: { type: String, required: false, default: null },
        defaultAgentHostId: { type: String, required: false, default: null },
        error: { type: [Object, Error], required: false, default: null },
        isSaving: { type: Boolean, required: false, default: false },
        canEdit: { type: Boolean, required: false, default: false },
    },

    data() {
        return {
            repositories: [],
            hosts: [],
            actions: [],
            facilityUnavailable: false,
            conflictOwners: {},
            showPrepare: false,
            form: {
                facilityRepositoryId: this.hookTarget?.facilityRepositoryId ?? null,
                agentHostId: this.hookTarget?.agentHostId ?? this.defaultAgentHostId ?? null,
            },
        };
    },

    computed: {
        phases() {
            return Object.keys(this.actionIds);
        },

        repositoryOptions() {
            return this.repositories.map((repository) => ({ value: repository.id, label: repository.name }));
        },

        hostOptions() {
            return this.hosts
                .filter((host) => (host.enabled && !host.revokedAt) || host.id === this.form.agentHostId)
                .map((host) => ({ value: host.id, label: host.name }));
        },

        legacyFields() {
            const repository = this.repositories.find((item) => item.id === this.form.facilityRepositoryId);
            if (!repository) {
                return [];
            }

            return ['preBackupCommandType', 'postBackupCommandType']
                .filter((field) => repository[field] && repository[field] !== 'none');
        },

        missingCapabilities() {
            const host = this.hosts.find((item) => item.id === this.form.agentHostId);
            if (!host) {
                return [];
            }
            const available = Array.isArray(host.capabilities) ? host.capabilities : [];
            const required = this.actions.flatMap((action) => action.requiredCapabilities ?? []);

            return [...new Set(required)].filter((capability) => !available.includes(capability));
        },

        /** Setting read access needs a grantRead folder; the check in mode capability covers every folder. */
        canPrepare() {
            if (!this.acl.can('muwa_agent.executor') || !this.prepareSetup?.id) {
                return false;
            }

            return this.isCapability ? hasFolder(this.prepareSetup) : hasGrantReadFolder(this.prepareSetup);
        },

        /** Mode capability: saving the hooks writes the /host sources, which needs the system backup privilege. */
        isCapability() {
            return this.readMode === 'capability';
        },

        lacksSourcePrivilege() {
            return this.isCapability && !this.acl.can('muwa_agent.system_backup');
        },

        errorFields() {
            return setupErrorFields(this.error);
        },

        isComplete() {
            return Boolean(this.form.facilityRepositoryId && this.form.agentHostId);
        },
    },

    watch: {
        error() {
            this.conflictOwners = {};
            if (setupErrorCode(this.error) === 'hook_conflict') {
                this.loadConflictOwners();
            }
        },
    },

    created() {
        this.load();
    },

    methods: {
        async load() {
            const search = (entity, criteria) => this.repositoryFactory.create(entity).search(criteria, Shopware.Context.api);
            const actionCriteria = new Criteria(1, 25);
            actionCriteria.setIds(Object.values(this.actionIds));
            const [hosts, actions] = await Promise.all([
                search('muwa_agent_host', new Criteria(1, 500)),
                this.phases.length > 0 ? search('muwa_agent_action', actionCriteria) : [],
            ]);
            this.hosts = Array.from(hosts);
            this.actions = Array.from(actions);
            try {
                const repositoryCriteria = new Criteria(1, 500);
                repositoryCriteria.addSorting(Criteria.sort('name', 'ASC'));
                this.repositories = Array.from(await search('muwa_backup_repository', repositoryCriteria));
            } catch (exception) {
                this.facilityUnavailable = true;
            }
        },

        /** Names the action that owns each conflicting hook (fields `hooks.<phase>`). */
        async loadConflictOwners() {
            const phases = this.errorFields.filter((field) => field.startsWith('hooks.')).map((field) => field.slice(6));
            if (phases.length === 0 || !this.form.facilityRepositoryId) {
                return;
            }
            const criteria = new Criteria(1, 25);
            criteria.addFilter(Criteria.equals('facilityRepositoryId', this.form.facilityRepositoryId));
            criteria.addFilter(Criteria.equalsAny('phase', phases));
            const hooks = Array.from(await this.repositoryFactory.create('muwa_agent_repository_hook').search(criteria, Shopware.Context.api));
            const actionCriteria = new Criteria(1, 25);
            actionCriteria.setIds(hooks.map((hook) => hook.agentActionId).filter(Boolean));
            const actions = hooks.length > 0
                ? Array.from(await this.repositoryFactory.create('muwa_agent_action').search(actionCriteria, Shopware.Context.api))
                : [];
            const owners = {};
            hooks.forEach((hook) => {
                owners[hook.phase] = actions.find((action) => action.id === hook.agentActionId)?.technicalName ?? '–';
            });
            this.conflictOwners = owners;
        },

        phaseError(phase) {
            if (this.errorFields.includes(`hooks.${phase}`)) {
                return this.$t('muwa-agent.setup.hooks.phaseConflict', { action: this.conflictOwners[phase] ?? '…' });
            }
            if (this.errorFields.includes(`phase.${phase}`)) {
                return this.$t('muwa-agent.setup.hooks.phaseJobRunning');
            }

            return null;
        },

        onSave() {
            this.$emit('save-hooks', {
                facilityRepositoryId: this.form.facilityRepositoryId,
                agentHostId: this.form.agentHostId,
            });
        },
    },
};
