import template from './muwa-agent-action-list.html.twig';
import { isReadAccessAction } from '../../helper/action-read-access';
import { managesAction } from '../../helper/managed-action';

const { Criteria } = Shopware.Data;
const { Mixin } = Shopware;

/** Order in which the references of an action in use are named. */
const USAGES = ['repositoryHooks', 'jobs', 'setups'];

/**
 * Actions: technical name, status, idempotency class, timeouts and the
 * server-derived required capabilities. Editing happens on the detail page.
 * Deleting goes through the action route, which refuses actions that are
 * still referenced by a repository hook, a job or a setup.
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
            actions: null,
            setups: [],
            isLoading: false,
            isDeleting: false,
            deleteAction: null,
            readAccessAction: null,
        };
    },

    computed: {
        repository() {
            return this.repositoryFactory.create('muwa_agent_action');
        },

        canEdit() {
            return this.acl.can('muwa_agent.editor');
        },

        /** "Leserechte jetzt setzen" starts a prepare job: executors only (server: same ACL). */
        canExecute() {
            return this.acl.can('muwa_agent.executor');
        },

        columns() {
            return [
                {
                    property: 'label',
                    dataIndex: 'label',
                    label: this.$t('muwa-agent.action.labelLabel'),
                    allowResize: true,
                    primary: true,
                    routerLink: 'muwa.agent.actionDetail',
                }, {
                    property: 'technicalName',
                    dataIndex: 'technicalName',
                    label: this.$t('muwa-agent.action.technicalNameLabel'),
                    allowResize: true,
                }, {
                    property: 'enabled',
                    dataIndex: 'enabled',
                    label: this.$t('muwa-agent.action.enabledLabel'),
                    allowResize: true,
                    align: 'center',
                }, {
                    property: 'idempotencyClass',
                    dataIndex: 'idempotencyClass',
                    label: this.$t('muwa-agent.action.idempotencyClassLabel'),
                    allowResize: true,
                }, {
                    property: 'maxTimeoutSeconds',
                    dataIndex: 'maxTimeoutSeconds',
                    label: this.$t('muwa-agent.action.maxTimeoutSecondsLabel'),
                    allowResize: true,
                }, {
                    property: 'requiredCapabilities',
                    label: this.$t('muwa-agent.action.requiredCapabilitiesLabel'),
                    allowResize: true,
                    sortable: false,
                },
            ];
        },
    },

    created() {
        this.getList();
    },

    methods: {
        getList() {
            this.isLoading = true;

            const criteria = new Criteria(1, 100);
            criteria.addSorting(Criteria.sort('label', 'ASC'));

            return Promise.all([
                this.repository.search(criteria, Shopware.Context.api),
                this.loadSetups(),
            ]).then(([actions, setups]) => {
                this.setups = setups;
                this.actions = actions;
            }).finally(() => {
                this.isLoading = false;
            });
        },

        /** Without the setups the list still works; it only cannot tell which actions they own. */
        loadSetups() {
            return this.repositoryFactory
                .create('muwa_agent_setup')
                .search(new Criteria(1, 500), Shopware.Context.api)
                .then((result) => Array.from(result))
                .catch(() => []);
        },

        /** Only for manually created actions, not for derived ones (`read-access-<id>`): setups set or check read access through their own jobs. */
        canOfferReadAccess(action) {
            return !isReadAccessAction(action) && !this.setups.some((setup) => managesAction(setup, action.id));
        },

        onConfirmDelete() {
            const action = this.deleteAction;
            this.isDeleting = true;

            return this.muwaAgentApiService.deleteAction(action.id).then(() => {
                this.deleteAction = null;
                this.createNotificationSuccess({
                    title: this.$t('global.default.success'),
                    message: this.$t('muwa-agent.action.deleteSuccess', { label: action.label }),
                });

                return this.getList();
            }).catch((exception) => {
                this.deleteAction = null;
                this.createNotificationError({
                    title: this.$t('global.default.error'),
                    message: this.deleteErrorMessage(exception),
                });
            }).finally(() => {
                this.isDeleting = false;
            });
        },

        deleteErrorMessage(exception) {
            const data = exception?.response?.data ?? {};
            if (data.error !== 'action_in_use') {
                return this.$t(data.error === 'action_not_found'
                    ? 'muwa-agent.action.deleteNotFound'
                    : 'muwa-agent.action.deleteFailed');
            }
            const fields = Array.isArray(data.fields) ? data.fields : [];
            const usages = USAGES.filter((usage) => fields.includes(usage))
                .map((usage) => this.$t(`muwa-agent.action.usages.${usage}`));

            return this.$t('muwa-agent.action.deleteInUse', { usages: usages.join(', ') });
        },

        /** The derived read access action may be new or changed: reload the list. */
        onCloseReadAccess() {
            this.readAccessAction = null;

            return this.getList();
        },

        formatCapabilities(action) {
            const capabilities = Array.isArray(action.requiredCapabilities) ? action.requiredCapabilities : [];

            return capabilities.length > 0 ? capabilities.join(', ') : '–';
        },
    },
};
