import template from './muwa-agent-setup-wizard.html.twig';
import './muwa-agent-setup-wizard.scss';
import { resolveBlobError, setupErrorCode, setupErrorData, setupErrorMessage, setupFieldErrors } from '../../helper/setup-error';
import * as Draft from '../../helper/setup-draft';

const { Criteria } = Shopware.Data;
const GIB = 1024 ** 3;

/**
 * Setup wizard: Vorlage / Grunddaten / Host-Werte / Optionen / Ergebnis / Hooks.
 * "Weiter" runs POST /preview and only stops on field errors of the current
 * (or an earlier) step; later fields keep their errors for display. A new
 * setup sends templateId + the template blueprint (extended folders, health
 * check kept or removed); a reopened one sends its stored blueprint copy
 * (R12/R14). Step 5 saves without `hooks` (keeps the target, R13), step 6
 * sends `hooks: {...}` or `hooks: null`. A save that would switch a
 * `capability` setup back to `acl` and remove its /host sources answers 409
 * `read_mode_downgrade`; the wizard lists the sources and, once confirmed,
 * repeats the same save with `confirmDowngrade: true`.
 */
export default {
    template,

    compatConfig: Shopware.compatConfig,

    inject: ['repositoryFactory', 'acl', 'muwaAgentSetupApiService'],

    mixins: [Shopware.Mixin.getByName('notification')],

    props: {
        routeSetupId: { type: String, required: false, default: null },
        routeTemplateId: { type: String, required: false, default: null },
    },

    data() {
        return {
            templates: [],
            hosts: [],
            existingShortNames: [],
            template: null,
            setupId: null,
            baseBlueprint: null,
            folders: [],
            healthCheckSource: null,
            useHealthCheck: false,
            form: { name: '', shortName: '', agentHostId: null },
            values: {},
            options: {},
            stepIndex: Draft.STEP_TEMPLATE,
            fieldErrors: {},
            fieldErrorValues: {},
            preview: null,
            storedYaml: null,
            isSaved: false,
            actionIds: {},
            hookTarget: null,
            hooksError: null,
            readMode: null,
            widenInherited: false,
            downgrade: null,
            isLoading: false,
            isBusy: false,
        };
    },

    computed: {
        canEdit() {
            return this.acl.can('muwa_agent.editor');
        },

        isExisting() {
            return this.setupId !== null;
        },

        draftBlueprint() {
            const blueprint = { ...Draft.clone(this.baseBlueprint), folders: Draft.clone(this.folders) };
            delete blueprint.healthCheck;
            if (this.useHealthCheck && this.healthCheckSource) {
                blueprint.healthCheck = Draft.clone(this.healthCheckSource);
            }

            return blueprint;
        },

        /** Saved setup for "Leserechte jetzt setzen" (only once it has an id). */
        prepareSetup() {
            if (!this.isExisting) {
                return null;
            }

            return {
                id: this.setupId,
                name: this.form.name,
                agentHostId: this.form.agentHostId,
                blueprint: this.draftBlueprint,
                values: this.values,
                readMode: this.readMode,
            };
        },

        /** Folders with an acl.read step: the widenMode switches (mode acl only). */
        grantReadFolders() {
            return this.folders.filter((folder) => folder.grantRead === true);
        },

        showWidenMode() {
            return this.readMode === 'acl' && this.grantReadFolders.length > 0;
        },

        templateFolderKeys() {
            return (this.template?.blueprint?.folders ?? []).map((folder) => folder.key);
        },

        stepVariants() {
            return [0, 1, 2, 3, 4, 5].map((index) => {
                if (index === this.stepIndex) {
                    return 'info';
                }

                return index < this.stepIndex ? 'success' : 'disabled';
            });
        },

        canGoBack() {
            const first = this.isExisting ? Draft.STEP_BASICS : Draft.STEP_TEMPLATE;

            return this.stepIndex > first && this.stepIndex < Draft.STEP_HOOKS;
        },

        hostOptions() {
            return this.hosts
                .filter((host) => (host.enabled && !host.revokedAt) || host.id === this.form.agentHostId)
                .map((host) => ({ value: host.id, label: host.name }));
        },

        maximumGib: {
            get() {
                return Math.round((this.options.maximumBytes / GIB) * 100) / 100;
            },
            set(value) {
                this.options.maximumBytes = Number.isFinite(value) ? Math.round(value * GIB) : null;
            },
        },

        /** The walk limit applies to every recursive path, not only to folders marked as large. */
        recursiveFolders() {
            return this.folders.filter((folder) => folder.recursive);
        },

        /**
         * Server field errors stay visible only while the field still holds
         * the value they were reported for; editing the field clears them.
         */
        activeFieldErrors() {
            const active = {};
            Object.entries(this.fieldErrors).forEach(([field, error]) => {
                if (this.fieldSnapshot(field) === this.fieldErrorValues[field]) {
                    active[field] = error;
                }
            });

            return active;
        },
    },

    watch: {
        routeSetupId() {
            this.init();
        },
        routeTemplateId() {
            this.init();
        },
    },

    created() {
        this.init();
    },

    methods: {
        async init() {
            Object.assign(this.$data, this.$options.data.call(this));
            this.isLoading = true;
            try {
                await this.loadLists();
                if (this.routeSetupId) {
                    await this.loadSetup(this.routeSetupId);
                } else if (this.routeTemplateId) {
                    const entry = this.templates.find((item) => item.id === this.routeTemplateId);
                    if (entry) {
                        this.selectTemplate(entry);
                    }
                }
            } catch (exception) {
                this.notifyError(exception);
            } finally {
                this.isLoading = false;
            }
        },

        async loadLists() {
            const search = (entity, sortField) => {
                const criteria = new Criteria(1, 500);
                criteria.addSorting(Criteria.sort(sortField, 'ASC'));

                return this.repositoryFactory.create(entity).search(criteria, Shopware.Context.api);
            };
            const [templates, hosts, setups] = await Promise.all([
                search('muwa_agent_setup_template', 'label'),
                search('muwa_agent_host', 'name'),
                search('muwa_agent_setup', 'shortName'),
            ]);
            this.templates = Array.from(templates);
            this.hosts = Array.from(hosts);
            this.existingShortNames = Array.from(setups)
                .filter((setup) => setup.id !== this.routeSetupId)
                .map((setup) => setup.shortName);
        },

        async loadSetup(id) {
            const setup = await this.repositoryFactory.create('muwa_agent_setup').get(id, Shopware.Context.api);
            if (!setup) {
                this.notifyError({ response: { data: { error: 'setup_not_found' } } });
                return;
            }
            this.template = this.templates.find((item) => item.id === setup.templateId) ?? null;
            this.setupId = setup.id;
            this.baseBlueprint = Draft.clone(setup.blueprint);
            this.folders = Draft.clone(setup.blueprint.folders ?? []);
            this.healthCheckSource = setup.blueprint.healthCheck ?? this.template?.blueprint?.healthCheck ?? null;
            this.useHealthCheck = Boolean(setup.blueprint.healthCheck);
            this.form = { name: setup.name, shortName: setup.shortName, agentHostId: setup.agentHostId ?? null };
            this.values = Draft.initialValues(setup.blueprint, this.healthCheckSource, setup.values);
            this.options = Draft.initialOptions(setup.blueprint, setup.options ?? {});
            this.widenInherited = Draft.lacksWidenMode(setup.options ?? {});
            this.actionIds = { ...(setup.actionIds ?? {}) };
            this.readMode = setup.readMode ?? null;
            this.hookTarget = setup.facilityRepositoryId
                ? { facilityRepositoryId: setup.facilityRepositoryId, agentHostId: setup.agentHostId }
                : null;
            this.stepIndex = Draft.STEP_VALUES;
            this.storedYaml = await this.muwaAgentSetupApiService.preview(this.buildPayload())
                .then((result) => result.yaml)
                .catch(() => null);
        },

        selectTemplate(entry) {
            const blueprint = Draft.clone(entry.blueprint);
            this.template = entry;
            this.baseBlueprint = blueprint;
            this.folders = Draft.clone(blueprint.folders ?? []);
            this.healthCheckSource = blueprint.healthCheck ?? null;
            this.useHealthCheck = Boolean(blueprint.healthCheck);
            this.form.name = entry.label;
            this.form.shortName = entry.technicalName;
            this.values = Draft.initialValues(blueprint, this.healthCheckSource);
            this.options = Draft.initialOptions(blueprint);
            this.fieldErrors = {};
            this.preview = null;
            this.stepIndex = Draft.STEP_BASICS;
        },

        onCreateTemplate() {
            this.$router.push({ name: 'muwa.agent.setup.builder', query: { returnTo: 'wizard' } });
        },

        buildPayload() {
            const blueprint = this.draftBlueprint;
            const payload = {
                name: this.form.name.trim(),
                shortName: this.form.shortName.trim(),
                blueprint,
                values: Draft.draftValues(blueprint, this.values),
                options: Draft.draftOptions(blueprint, this.options),
            };
            if (this.isExisting) {
                payload.id = this.setupId;
            } else {
                payload.templateId = this.template.id;
            }

            return payload;
        },

        fieldError(field) {
            if (this.activeFieldErrors[field]) {
                return this.activeFieldErrors[field];
            }
            if (field !== 'shortName' || this.isExisting || this.form.shortName === '') {
                return null;
            }
            const shortName = this.form.shortName.trim();
            if (!Draft.isShortName(shortName)) {
                return { code: 'MUWA_AGENT_SETUP_FIELD', detail: this.$t('muwa-agent.setup.wizard.shortNameInvalid') };
            }
            const taken = this.existingShortNames.some((other) => Draft.shortNamesCollide(shortName, other));

            return taken ? { code: 'MUWA_AGENT_SETUP_FIELD', detail: this.$t('muwa-agent.errors.short_name_taken') } : null;
        },

        async onNext() {
            this.isBusy = true;
            try {
                this.preview = await this.muwaAgentSetupApiService.preview(this.buildPayload());
                this.readMode = this.preview.readMode ?? this.readMode;
                this.fieldErrors = {};
                this.stepIndex += 1;
            } catch (exception) {
                this.handleStepError(exception);
            } finally {
                this.isBusy = false;
            }
        },

        handleStepError(exception) {
            this.setFieldErrors(setupFieldErrors(this, exception));
            const fields = Object.keys(this.fieldErrors);
            const blocking = fields.filter((field) => (Draft.stepOfField(field) ?? this.stepIndex) <= this.stepIndex);
            if (fields.length > 0 && blocking.length === 0 && this.stepIndex < Draft.STEP_OPTIONS) {
                this.stepIndex += 1;
                return;
            }
            this.notifyError(exception);
        },

        setFieldErrors(errors) {
            this.fieldErrors = errors;
            this.fieldErrorValues = Object.fromEntries(
                Object.keys(errors).map((field) => [field, this.fieldSnapshot(field)]),
            );
        },

        /** Current value of a field path (`name`, `values.folders.x.path`, ...) as comparable string. */
        fieldSnapshot(field) {
            const root = { ...this.form, values: this.values, options: this.options };
            const value = field.split('.').reduce((node, key) => node?.[key], root);

            return JSON.stringify(value ?? null);
        },

        onBack() {
            this.fieldErrors = {};
            this.isSaved = false;
            this.stepIndex -= 1;
        },

        onToHooks() {
            this.stepIndex = Draft.STEP_HOOKS;
        },

        onSave() {
            return this.save({});
        },

        /** Step 5 save; `confirm` carries `confirmDowngrade` after the confirmation dialog. */
        async save(confirm) {
            this.isBusy = true;
            try {
                const result = await this.muwaAgentSetupApiService.save({ ...this.buildPayload(), ...confirm });
                this.setupId = result.id;
                this.actionIds = { ...result.actionIds };
                this.preview = { ...result.preview, pathsChanged: result.pathsChanged };
                this.applyReadMode(result);
                this.isSaved = true;
                this.fieldErrors = {};
                this.notifySuccess('muwa-agent.setup.wizard.saveSuccess');
            } catch (exception) {
                if (this.askDowngrade(exception, () => this.save({ confirmDowngrade: true }))) {
                    return;
                }
                this.setFieldErrors(setupFieldErrors(this, exception));
                this.notifyError(exception);
            } finally {
                this.isBusy = false;
            }
        },

        onDownload() {
            return this.muwaAgentSetupApiService.downloadPolicy(this.setupId)
                .catch(async (exception) => this.notifyError(await resolveBlobError(exception)));
        },

        onSaveHooks(target) {
            return this.saveHooks({ hooks: target }, 'muwa-agent.setup.hooks.saveSuccess');
        },

        onRemoveHooks() {
            return this.saveHooks({ hooks: null }, 'muwa-agent.setup.hooks.removeSuccess');
        },

        async saveHooks(hooksPart, successKey, confirm = {}) {
            this.isBusy = true;
            this.hooksError = null;
            try {
                const result = await this.muwaAgentSetupApiService.save({ ...this.buildPayload(), ...hooksPart, ...confirm });
                this.actionIds = { ...result.actionIds };
                this.applyReadMode(result);
                this.hookTarget = hooksPart.hooks;
                this.notifySuccess(successKey);
            } catch (exception) {
                if (this.askDowngrade(exception, () => this.saveHooks(hooksPart, successKey, { confirmDowngrade: true }))) {
                    return;
                }
                this.hooksError = exception;
                this.notifyError(exception);
            } finally {
                this.isBusy = false;
            }
        },

        /** 409 read_mode_downgrade: show the sources that would be removed; `retry` saves again confirmed. */
        askDowngrade(exception, retry) {
            if (setupErrorCode(exception) !== 'read_mode_downgrade') {
                return false;
            }
            const sources = setupErrorData(exception).sources;
            this.downgrade = { sources: Array.isArray(sources) ? sources : [], retry };

            return true;
        },

        onConfirmDowngrade() {
            const retry = this.downgrade?.retry;
            this.downgrade = null;

            return retry ? retry() : null;
        },

        /** A saved `capability` setup falls back to `acl` when its conditions no longer hold. */
        applyReadMode(result) {
            this.readMode = result.readMode ?? this.readMode;
            if (result.readModeDowngraded === true) {
                this.createNotificationWarning({
                    title: this.$t('global.default.warning'),
                    message: this.$t('muwa-agent.setup.readMode.downgraded'),
                });
            }
        },

        onFinish() {
            this.$router.push({ name: 'muwa.agent.index.setups' });
        },

        onAddFolder({ key, label, path }) {
            this.folders.push(Draft.addedFolder(key, label));
            this.values.folders[key] = { path };
            this.options.maxEntries[key] = Draft.DEFAULT_MAX_ENTRIES;
            this.options.widenMode[key] = false;
        },

        onRemoveFolder(key) {
            this.folders = this.folders.filter((folder) => folder.key !== key);
            delete this.values.folders[key];
            delete this.options.maxEntries[key];
            delete this.options.widenMode[key];
        },

        notifyError(exception) {
            this.createNotificationError({ title: this.$t('global.default.error'), message: setupErrorMessage(this, exception) });
        },

        notifySuccess(key) {
            this.createNotificationSuccess({ title: this.$t('global.default.success'), message: this.$t(key) });
        },
    },
};
