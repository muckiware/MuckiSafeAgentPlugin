import template from './muwa-agent-setup-conversion-modal.html.twig';
import { readModeReasons, setupErrorMessage } from '../../helper/setup-error';

/**
 * "Auf Capability umstellen" (spec 5.9): loads the conversion preview (unmet
 * conditions, foreign backup paths of the bound repository), lets the user
 * pick the paths to replace by the /host sources (paths equal to a source
 * folder are preselected) and converts. Afterwards it offers "Leserechte
 * zurücknehmen" to executors (emits `revoke`); the list opens the revoke flow.
 */
export default {
    template,

    compatConfig: Shopware.compatConfig,

    inject: ['acl', 'muwaAgentSetupApiService'],

    emits: ['close', 'converted', 'revoke'],

    props: {
        setup: {
            type: Object,
            required: true,
        },
    },

    data() {
        return {
            isLoading: false,
            preview: null,
            loadError: null,
            selected: {},
            isConverting: false,
            convertError: null,
            converted: false,
        };
    },

    computed: {
        reasons() {
            return readModeReasons(this, this.preview?.reasons ?? []);
        },

        repositoryPaths() {
            return this.preview?.repositoryPaths ?? [];
        },

        sources() {
            return this.preview?.sources ?? [];
        },

        /** The revoke job needs the executor privilege (server: same ACL). */
        canRevoke() {
            return this.acl.can('muwa_agent.executor');
        },

        canConvert() {
            return this.preview?.possible === true && !this.isConverting && !this.converted;
        },

        selectedIds() {
            return this.repositoryPaths.filter((entry) => this.selected[entry.id] === true).map((entry) => entry.id);
        },

        loadErrorText() {
            return this.loadError ? setupErrorMessage(this, this.loadError) : '';
        },

        convertErrorText() {
            return this.convertError ? setupErrorMessage(this, this.convertError) : '';
        },
    },

    created() {
        this.load();
    },

    methods: {
        async load() {
            this.isLoading = true;
            this.loadError = null;
            try {
                this.preview = await this.muwaAgentSetupApiService.conversionPreview(this.setup.id);
                this.selected = Object.fromEntries(
                    this.repositoryPaths.map((entry) => [entry.id, entry.preselected === true]),
                );
            } catch (exception) {
                this.loadError = exception;
            } finally {
                this.isLoading = false;
            }
        },

        async onConvert() {
            this.isConverting = true;
            this.convertError = null;
            try {
                await this.muwaAgentSetupApiService.convert(this.setup.id, this.selectedIds);
                this.converted = true;
                this.$emit('converted');
            } catch (exception) {
                this.convertError = exception;
            } finally {
                this.isConverting = false;
            }
        },

        onRevoke() {
            if (!this.canRevoke) {
                return;
            }
            this.$emit('revoke', 'revokePreview');
        },
    },
};
