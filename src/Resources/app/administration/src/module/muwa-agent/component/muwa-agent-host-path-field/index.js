import { isHostRoot } from '../../helper/system-backup-path';

/**
 * Path field with folder browser over the host mount: lists and returns paths
 * in the host view (/etc, not /host/etc), served by the system backup route.
 * The host root "/" cannot be backed up; the field warns about it and refuses
 * to choose it.
 */
export default {
    compatConfig: Shopware.compatConfig,

    data() {
        return {
            requestDirectories: '/_action/muwa/agent/system-backup/host-directories',
        };
    },

    computed: {
        canBrowse() {
            return !this.disabled && this.acl.can('muwa_agent.system_backup');
        },

        dumpPathWarning() {
            return isHostRoot(this.value) ? this.$t('muwa-agent.systemBackup.pathField.hostRoot') : null;
        },
    },

    methods: {
        chooseFolder() {
            if (this.listing && isHostRoot(this.listing.path)) {
                this.loadError = this.$t('muwa-agent.systemBackup.pathField.hostRoot');
                this.loadErrorDetail = null;
                return;
            }
            this.$super('chooseFolder');
        },

        getErrorMessage(exception) {
            const error = this.getFirstError(exception);
            if (error?.code === 'MUWA_AGENT_SYSTEM_BACKUP_HOST_NOT_MOUNTED') {
                return this.$t('muwa-agent.systemBackup.errors.MUWA_AGENT_SYSTEM_BACKUP_HOST_NOT_MOUNTED');
            }
            if (error?.code === 'MUWA_AGENT_SYSTEM_BACKUP_INVALID_INPUT') {
                return this.$t('muwa-backup-repository.pathField.invalidPath');
            }

            return this.$t('muwa-backup-repository.pathField.loadError');
        },
    },
};
