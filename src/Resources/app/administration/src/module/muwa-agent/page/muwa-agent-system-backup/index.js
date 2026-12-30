import template from './muwa-agent-system-backup.html.twig';
import './muwa-agent-system-backup.scss';
import { systemBackupErrorMessage } from '../../helper/system-backup-error';
import { readModeReasons } from '../../helper/setup-error';

const { Mixin } = Shopware;
const { Criteria } = Shopware.Data;

/**
 * "Systemsicherung": backs up /etc and /var (and further paths) of the host
 * the instance runs on. The page shows the global switch, the host status and
 * one block per backup set; everything is decided by the server routes, the
 * checks here only guide the user.
 */
export default {
    template,

    compatConfig: Shopware.compatConfig,

    inject: ['acl', 'repositoryFactory', 'muwaAgentSystemBackupApiService'],

    mixins: [
        Mixin.getByName('notification'),
    ],

    data() {
        return {
            state: null,
            facilityRepositories: [],
            isLoading: false,
            isToggling: false,
            isProbing: false,
            probeResult: null,
            addingCustom: false,
        };
    },

    computed: {
        canManage() {
            return this.acl.can('muwa_agent.system_backup');
        },

        enabled() {
            return this.state?.enabled === true;
        },

        status() {
            return this.state?.status ?? {};
        },

        hostMounted() {
            return this.status.hostMounted === true;
        },

        /** Setup warnings: no update protection yet, capability setups whose conditions fail. */
        readAccess() {
            const readAccess = this.state?.readAccess ?? {};

            return {
                unprotectedCount: Number(readAccess.unprotectedCount ?? 0),
                capabilityWithout: (readAccess.capabilityWithoutCapability ?? []).map((entry) => ({
                    id: entry.id,
                    name: entry.name,
                    reasons: readModeReasons(this, entry.reasons ?? []).join(', '),
                })),
            };
        },

        sets() {
            return this.state?.sets ?? [];
        },

        setCards() {
            const suggestions = this.state?.suggestions ?? {};
            const cards = [];

            [['etc', '/etc'], ['var', '/var']].forEach(([setKey, hostPath]) => {
                cards.push({
                    key: setKey,
                    setKey,
                    hostPath,
                    set: this.sets.find((item) => item.setKey === setKey) ?? null,
                    suggestion: suggestions[setKey] ?? null,
                });
            });
            this.sets.filter((item) => item.setKey === 'custom').forEach((item) => {
                cards.push({ key: item.id, setKey: 'custom', hostPath: item.hostPath, set: item, suggestion: null });
            });
            if (this.addingCustom) {
                cards.push({ key: 'new-custom', setKey: 'custom', hostPath: '', set: null, suggestion: null });
            }

            return cards;
        },

        linkedRepositoryIds() {
            return this.sets.map((item) => item.backupRepositoryId).filter(Boolean);
        },

        availableRepositories() {
            return this.facilityRepositories.filter((repository) => !this.linkedRepositoryIds.includes(repository.id));
        },
    },

    created() {
        this.loadAll();
    },

    methods: {
        async loadAll() {
            await Promise.all([this.loadState(), this.loadFacilityRepositories()]);
        },

        async loadState() {
            this.isLoading = true;
            try {
                this.state = await this.muwaAgentSystemBackupApiService.state();
            } catch (exception) {
                this.notifyError(exception);
            } finally {
                this.isLoading = false;
            }
        },

        async loadFacilityRepositories() {
            const criteria = new Criteria(1, 500);
            criteria.addSorting(Criteria.sort('name', 'ASC'));
            // System backups read /host, so only repositories in a local folder can be linked (not SFTP/S3).
            criteria.addFilter(Criteria.equals('locationType', 'local'));
            try {
                const result = await this.repositoryFactory.create('muwa_backup_repository').search(criteria);
                this.facilityRepositories = Array.from(result);
            } catch {
                // Only needed for the mode "verknüpfen"; the other modes work without it.
                this.facilityRepositories = [];
            }
        },

        async onToggle(value) {
            if (!this.canManage || this.isToggling) {
                return;
            }
            this.isToggling = true;
            try {
                await this.muwaAgentSystemBackupApiService.toggle(value === true);
            } catch (exception) {
                this.notifyError(exception);
            } finally {
                this.isToggling = false;
                await this.loadState();
            }
        },

        async onProbe() {
            this.isProbing = true;
            this.probeResult = null;
            try {
                this.probeResult = await this.muwaAgentSystemBackupApiService.probe();
            } catch (exception) {
                this.notifyError(exception);
            } finally {
                this.isProbing = false;
            }
        },

        onSetChanged() {
            this.addingCustom = false;
            this.loadAll();
        },

        notifyError(exception) {
            this.createNotificationError({
                title: this.$t('global.default.error'),
                message: systemBackupErrorMessage(this, exception),
            });
        },
    },
};
