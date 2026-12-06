import template from './muwa-agent-system-backup-set.html.twig';
import './muwa-agent-system-backup-set.scss';
import { systemBackupErrorMessage } from '../../helper/system-backup-error';
import { isHostRoot, isRootOrUnderHost } from '../../helper/system-backup-path';

const { Mixin } = Shopware;

/**
 * Slug of a host path for the suggested custom paths: /opt/foo -> opt-foo.
 */
export function slugify(hostPath) {
    return String(hostPath)
        .toLowerCase()
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '');
}

/**
 * One backup set: the setup form while nothing is set up, the established
 * state afterwards (link into Facility, last statistics, reapply, release).
 */
export default {
    template,

    compatConfig: Shopware.compatConfig,

    inject: ['muwaAgentSystemBackupApiService'],

    mixins: [
        Mixin.getByName('notification'),
    ],

    emits: ['changed', 'cancel'],

    props: {
        setKey: {
            type: String,
            required: true,
        },
        hostPath: {
            type: String,
            required: true,
        },
        set: {
            type: Object,
            required: false,
            default: null,
        },
        suggestion: {
            type: Object,
            required: false,
            default: null,
        },
        customPattern: {
            type: Object,
            required: false,
            default: null,
        },
        facilityRepositories: {
            type: Array,
            required: true,
        },
        canManage: {
            type: Boolean,
            required: true,
        },
    },

    data() {
        return {
            form: {
                mode: 'new',
                hostPath: this.hostPath,
                repositoryPath: this.suggestion?.repositoryPath ?? '',
                restorePath: this.suggestion?.restorePath ?? '',
                password: '',
                passwordRepeat: '',
                linkRepositoryId: null,
            },
            pathsTouched: false,
            isSaving: false,
            isWorking: false,
            showReleaseModal: false,
        };
    },

    computed: {
        dateFilter() {
            return Shopware.Filter.getByName('date');
        },

        isCustom() {
            return this.setKey === 'custom';
        },

        isNewMode() {
            return this.form.mode === 'new';
        },

        isLinkMode() {
            return this.form.mode === 'link';
        },

        title() {
            return this.$t('muwa-agent.systemBackup.setTitle', { path: this.set?.hostPath ?? (this.form.hostPath || '…') });
        },

        modeOptions() {
            return [
                { value: 'new', name: this.$t('muwa-agent.systemBackup.modeNew') },
                { value: 'takeover', name: this.$t('muwa-agent.systemBackup.modeTakeover') },
                { value: 'link', name: this.$t('muwa-agent.systemBackup.modeLink') },
            ];
        },

        repositoryOptions() {
            return this.facilityRepositories.map((repository) => ({ value: repository.id, label: repository.name }));
        },

        passwordMismatch() {
            return this.isNewMode && this.form.password !== this.form.passwordRepeat;
        },

        isComplete() {
            if (this.isCustom && (this.form.hostPath.trim() === '' || isHostRoot(this.form.hostPath))) {
                return false;
            }
            if (this.isLinkMode) {
                return !!this.form.linkRepositoryId;
            }

            return this.form.repositoryPath.trim() !== ''
                && this.form.restorePath.trim() !== ''
                && !isRootOrUnderHost(this.form.repositoryPath)
                && !isRootOrUnderHost(this.form.restorePath)
                && this.form.password !== ''
                && !this.passwordMismatch;
        },

        repositoryRoute() {
            return this.set?.backupRepositoryId
                ? { name: 'muwa.backup.repository.detail', params: { id: this.set.backupRepositoryId } }
                : null;
        },

        lastBackupText() {
            if (!this.set?.lastBackupAt) {
                return '–';
            }

            return this.dateFilter(this.set.lastBackupAt, { hour: '2-digit', minute: '2-digit', second: '2-digit' });
        },
    },

    watch: {
        // The suggestions arrive with the loaded state, after the form was created.
        suggestion(value) {
            if (value && !this.pathsTouched && !this.isCustom) {
                this.form.repositoryPath = value.repositoryPath;
                this.form.restorePath = value.restorePath;
            }
        },

        'form.hostPath'() {
            this.applyCustomSuggestion();
        },
    },

    methods: {
        applyCustomSuggestion() {
            if (!this.isCustom || this.pathsTouched || !this.customPattern) {
                return;
            }
            const name = slugify(this.form.hostPath);
            this.form.repositoryPath = name ? this.customPattern.repositoryPath.replace('{name}', name) : '';
            this.form.restorePath = name ? this.customPattern.restorePath.replace('{name}', name) : '';
        },

        onRepositoryPath(value) {
            this.pathsTouched = true;
            this.form.repositoryPath = value;
        },

        onRestorePath(value) {
            this.pathsTouched = true;
            this.form.restorePath = value;
        },

        payload() {
            const base = {
                mode: this.form.mode,
                setKey: this.setKey,
                hostPath: this.isCustom ? this.form.hostPath.trim() : this.hostPath,
            };
            if (this.isLinkMode) {
                return { ...base, linkRepositoryId: this.form.linkRepositoryId };
            }

            return {
                ...base,
                repositoryPath: this.form.repositoryPath.trim(),
                restorePath: this.form.restorePath.trim(),
                password: this.form.password,
                ...(this.isNewMode ? { passwordRepeat: this.form.passwordRepeat } : {}),
            };
        },

        async onSetup() {
            if (!this.isComplete || this.isSaving) {
                return;
            }
            this.isSaving = true;
            try {
                await this.muwaAgentSystemBackupApiService.setup(this.payload());
                this.form.password = '';
                this.form.passwordRepeat = '';
                this.createNotificationSuccess({
                    title: this.$t('global.default.success'),
                    message: this.$t('muwa-agent.systemBackup.setupSuccess'),
                });
                this.$emit('changed');
            } catch (exception) {
                this.notifyError(exception);
            } finally {
                this.isSaving = false;
            }
        },

        async onReapply() {
            this.isWorking = true;
            try {
                await this.muwaAgentSystemBackupApiService.reapply(this.set.id);
                this.createNotificationSuccess({
                    title: this.$t('global.default.success'),
                    message: this.$t('muwa-agent.systemBackup.reapplySuccess'),
                });
                this.$emit('changed');
            } catch (exception) {
                this.notifyError(exception);
            } finally {
                this.isWorking = false;
            }
        },

        async onRelease() {
            this.isWorking = true;
            try {
                await this.muwaAgentSystemBackupApiService.release(this.set.id);
                this.showReleaseModal = false;
                this.createNotificationSuccess({
                    title: this.$t('global.default.success'),
                    message: this.$t('muwa-agent.systemBackup.releaseSuccess'),
                });
                this.$emit('changed');
            } catch (exception) {
                this.showReleaseModal = false;
                this.notifyError(exception);
            } finally {
                this.isWorking = false;
            }
        },

        notifyError(exception) {
            this.createNotificationError({
                title: this.$t('global.default.error'),
                message: systemBackupErrorMessage(this, exception),
            });
        },
    },
};
