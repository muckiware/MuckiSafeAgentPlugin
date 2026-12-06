import { isRootOrUnderHost } from '../../helper/system-backup-path';

/**
 * Facility path field with folder browser (container view) for the
 * repository and restore path of the system backup.
 *
 * - The Facility field only browses with the Facility editor role; the system
 *   backup role bundles muwa_backup_repository:update, which is what the
 *   Facility browse route checks, so it may browse as well.
 * - "/" and paths at or below /host are rejected by the server; the field
 *   warns about them and refuses to choose such a folder.
 */
export default {
    compatConfig: Shopware.compatConfig,

    computed: {
        canBrowse() {
            return !this.disabled
                && (this.acl.can('muwa_backup_repository.editor') || this.acl.can('muwa_agent.system_backup'));
        },

        dumpPathWarning() {
            return isRootOrUnderHost(this.value) ? this.$t('muwa-agent.systemBackup.pathField.rootOrUnderHost') : null;
        },
    },

    methods: {
        chooseFolder() {
            if (this.listing && isRootOrUnderHost(this.listing.path)) {
                this.loadError = this.$t('muwa-agent.systemBackup.pathField.rootOrUnderHost');
                this.loadErrorDetail = null;
                return;
            }
            this.$super('chooseFolder');
        },
    },
};
