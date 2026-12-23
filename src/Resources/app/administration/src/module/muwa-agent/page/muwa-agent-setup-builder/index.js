import template from './muwa-agent-setup-builder.html.twig';
import './muwa-agent-setup-builder.scss';
import * as Builder from '../../helper/setup-builder';
import { setupErrorMessage, setupFieldErrors } from '../../helper/setup-error';

const { Mixin } = Shopware;

const PREVIEW_DELAY_MS = 400;
const PHASES = ['pre', 'post', 'finally'];
const LOCAL_MESSAGES = {
    reserved: 'muwa-agent.setup.builder.folderKeyReserved',
    invalid: 'muwa-agent.setup.builder.folderKeyInvalid',
    duplicate: 'muwa-agent.setup.builder.folderKeyDuplicate',
};

/**
 * Template builder ("Baukasten"): five questions build a Blueprint (version 1)
 * that is saved as a user template. Every change is validated by the server
 * (debounced); the answer is the plain-text preview, 422 field errors show at
 * the controls. Pure state <-> Blueprint mapping lives in helper/setup-builder.
 */
export default {
    template,

    compatConfig: Shopware.compatConfig,

    inject: ['repositoryFactory', 'acl', 'muwaAgentSetupApiService'],

    mixins: [
        Mixin.getByName('notification'),
    ],

    props: {
        routeTemplateId: { type: String, required: false, default: null },
        returnTo: { type: String, required: false, default: null },
    },

    data() {
        return {
            state: Builder.emptyState(),
            entry: null,
            nameTouched: false,
            previewSteps: [],
            previewFailed: false,
            serverErrors: {},
            saveErrors: {},
            isLoading: false,
            isSaving: false,
            timer: null,
            sequence: 0,
        };
    },

    computed: {
        canEdit() {
            return this.acl.can('muwa_agent.editor');
        },

        isBuiltIn() {
            return Boolean(this.entry?.builtIn);
        },

        isReadOnly() {
            return !this.canEdit || this.isBuiltIn;
        },

        isSystemd() {
            return this.state.runtimeKind === 'systemd';
        },

        hasServiceControl() {
            return Builder.hasServiceControl(this.state);
        },

        stopsDuringBackup() {
            return Builder.buildBlueprint(this.state).runtime.stopDuringBackup;
        },

        isSqlite() {
            return this.state.dbChoice === 'sqlite';
        },

        sqliteBlocked() {
            return this.hasServiceControl && Builder.isSqliteWithDocker(this.state);
        },

        hasDatabase() {
            return this.hasServiceControl && Builder.ENGINES.includes(this.state.dbChoice) && this.state.dbChoice !== 'none';
        },

        blueprint() {
            return Builder.buildBlueprint(this.state);
        },

        runtimeOptions() {
            return Builder.RUNTIME_KINDS.map((value) => ({ value, label: this.$t(`muwa-agent.setup.builder.runtime.${value}`) }));
        },

        databaseOptions() {
            return Builder.DB_CHOICES.map((value) => ({ value, label: this.$t(`muwa-agent.setup.builder.database.${value}`) }));
        },

        dumpOptions() {
            return ['own', 'folder'].map((value) => ({ value, label: this.$t(`muwa-agent.setup.builder.dump.${value}`) }));
        },

        folderKeyOptions() {
            return this.state.folders
                .map((folder) => folder.key.trim())
                .filter((key) => key !== '')
                .map((key) => ({ value: key, label: key }));
        },

        localErrors() {
            const errors = {};
            Object.entries(Builder.localFolderMessages(this.state.folders)).forEach(([path, code]) => {
                errors[path] = { code: 'MUWA_AGENT_SETUP_FIELD', detail: this.$t(LOCAL_MESSAGES[code]) };
            });

            return errors;
        },

        errors() {
            return { ...this.serverErrors, ...this.saveErrors, ...this.localErrors };
        },

        phaseGroups() {
            return PHASES
                .map((phase) => ({ phase, steps: this.previewSteps.filter((step) => step.phase === phase) }))
                .filter((group) => group.steps.length > 0);
        },

        technicalNameError() {
            const name = this.state.technicalName;
            if (name !== '' && !Builder.isAlias(name)) {
                return { code: 'MUWA_AGENT_SETUP_FIELD', detail: this.$t('muwa-agent.setup.builder.technicalNameInvalid') };
            }

            return this.errors.technicalName ?? null;
        },

        canSave() {
            return !this.isReadOnly && !this.sqliteBlocked && !this.isSaving
                && this.state.label.trim() !== '' && this.state.technicalName !== '' && this.technicalNameError === null
                && Object.keys(this.localErrors).length === 0 && !this.previewFailed && this.previewSteps.length > 0;
        },
    },

    watch: {
        blueprint: {
            handler() {
                this.schedulePreview();
            },
            deep: true,
        },
    },

    created() {
        this.loadTemplate();
    },

    beforeUnmount() {
        clearTimeout(this.timer);
    },

    methods: {
        async loadTemplate() {
            if (!this.routeTemplateId) {
                this.schedulePreview();

                return;
            }
            this.isLoading = true;
            try {
                this.entry = await this.repositoryFactory.create('muwa_agent_setup_template').get(this.routeTemplateId, Shopware.Context.api);
                if (this.entry) {
                    this.state = Builder.stateFromTemplate(this.entry);
                    this.nameTouched = true;
                }
            } catch (exception) {
                this.notifyError(exception);
            } finally {
                this.isLoading = false;
                this.schedulePreview();
            }
        },

        fieldError(path) {
            return Builder.fieldMessage(this.errors, path);
        },

        onLabelChange(value) {
            this.state.label = value;
            if (!this.nameTouched && !this.isBuiltIn) {
                this.state.technicalName = Builder.slugify(value);
            }
        },

        onTechnicalNameChange(value) {
            this.nameTouched = true;
            this.state.technicalName = value;
            delete this.saveErrors.technicalName;
        },

        onAddFolder() {
            this.state.folders.push(Builder.emptyFolder());
        },

        onRemoveFolder(index) {
            this.state.folders.splice(index, 1);
        },

        schedulePreview() {
            clearTimeout(this.timer);
            this.saveErrors = {};
            this.timer = setTimeout(() => this.runPreview(), PREVIEW_DELAY_MS);
        },

        async runPreview() {
            if (this.sqliteBlocked) {
                this.previewSteps = [];
                this.previewFailed = true;
                this.serverErrors = {};

                return;
            }
            this.sequence += 1;
            const current = this.sequence;
            try {
                const result = await this.muwaAgentSetupApiService.validateBlueprint(this.blueprint);
                if (current !== this.sequence) {
                    return;
                }
                this.previewSteps = result.steps ?? [];
                this.previewFailed = false;
                this.serverErrors = {};
            } catch (exception) {
                if (current !== this.sequence) {
                    return;
                }
                this.previewSteps = [];
                this.previewFailed = true;
                this.serverErrors = this.mapErrors(exception);
            }
        },

        mapErrors(exception) {
            const errors = {};
            Object.entries(setupFieldErrors(this, exception)).forEach(([path, error]) => {
                errors[path.replace(/^blueprint\./, '')] = error;
            });

            return errors;
        },

        async onSave() {
            if (!this.canSave) {
                return;
            }
            this.isSaving = true;
            const payload = {
                technicalName: this.state.technicalName,
                label: this.state.label.trim(),
                description: this.state.description.trim(),
                blueprint: this.blueprint,
            };
            if (this.entry) {
                payload.id = this.entry.id;
            }
            try {
                const result = await this.muwaAgentSetupApiService.saveTemplate(payload);
                this.createNotificationSuccess({
                    title: this.$t('global.default.success'),
                    message: this.$t('muwa-agent.setup.builder.saveSuccess'),
                });
                this.leave(result?.id ?? this.entry?.id ?? null);
            } catch (exception) {
                this.saveErrors = this.mapErrors(exception);
                this.notifyError(exception);
            } finally {
                this.isSaving = false;
            }
        },

        leave(templateId) {
            if (this.returnTo === 'wizard' && templateId) {
                this.$router.push({ name: 'muwa.agent.setup.wizard', query: { templateId } });

                return;
            }
            this.$router.push({ name: 'muwa.agent.index.setups' });
        },

        notifyError(exception) {
            this.createNotificationError({
                title: this.$t('global.default.error'),
                message: setupErrorMessage(this, exception),
            });
        },
    },
};
