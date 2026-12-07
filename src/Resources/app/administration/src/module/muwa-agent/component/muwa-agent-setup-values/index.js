import template from './muwa-agent-setup-values.html.twig';
import { isFolderKey, neededValueKeys, suggestIpRanges } from '../../helper/setup-draft';

const TEXT_FIELDS = {
    appContainer: { label: 'muwa-agent.setup.values.appContainerLabel', hint: 'muwa-agent.setup.values.containerHint', docker: true },
    dbContainer: { label: 'muwa-agent.setup.values.dbContainerLabel', hint: 'muwa-agent.setup.values.containerHint', docker: true },
    database: { label: 'muwa-agent.setup.values.databaseLabel', hint: null },
    dbUser: { label: 'muwa-agent.setup.values.dbUserLabel', hint: 'muwa-agent.setup.values.dbUserHint' },
    unit: { label: 'muwa-agent.setup.values.unitLabel', hint: 'muwa-agent.setup.values.unitHint' },
};

/**
 * Step 3 (Host-Werte): only the values the blueprint needs. Paths get the
 * folder browser of the MuckiSafe host only after the explicit "same host"
 * confirmation (values.sameHost) and with the system backup privilege;
 * otherwise a plain text field. Edits the page's `values` object in place;
 * folder changes go through events because they also change the blueprint.
 */
export default {
    template,

    compatConfig: Shopware.compatConfig,

    inject: ['acl'],

    emits: ['update:useHealthCheck', 'add-folder', 'remove-folder'],

    props: {
        blueprint: { type: Object, required: true },
        values: { type: Object, required: true },
        errors: { type: Object, required: false, default: () => ({}) },
        templateFolderKeys: { type: Array, required: false, default: () => [] },
        useHealthCheck: { type: Boolean, required: false, default: false },
        healthCheckAvailable: { type: Boolean, required: false, default: false },
        showHealthCheckSwitch: { type: Boolean, required: false, default: false },
        disabled: { type: Boolean, required: false, default: false },
    },

    data() {
        return {
            newFolder: { key: '', label: '', path: '' },
            newFolderError: null,
        };
    },

    computed: {
        useHostBrowser() {
            return this.values.sameHost === true && this.acl.can('muwa_agent.system_backup');
        },

        missingBrowserPrivilege() {
            return this.values.sameHost === true && !this.acl.can('muwa_agent.system_backup');
        },

        textFields() {
            const needed = neededValueKeys(this.blueprint);

            return Object.keys(TEXT_FIELDS)
                .filter((key) => needed.includes(key))
                .map((key) => ({ key, ...TEXT_FIELDS[key] }));
        },

        pathFields() {
            const fields = [];
            if (neededValueKeys(this.blueprint).includes('dumpPath')) {
                fields.push({
                    field: 'values.dumpPath',
                    label: this.$t('muwa-agent.setup.values.dumpPathLabel'),
                    target: this.values,
                    prop: 'dumpPath',
                    removable: false,
                });
            }
            this.blueprint.folders.forEach((folder) => {
                fields.push({
                    field: `values.folders.${folder.key}.path`,
                    label: this.$t('muwa-agent.setup.values.folderLabel', { label: folder.label, key: folder.key }),
                    target: this.values.folders[folder.key],
                    prop: 'path',
                    folderKey: folder.key,
                    removable: this.blueprint.foldersExtendable && !this.templateFolderKeys.includes(folder.key),
                });
            });

            return fields.filter((entry) => entry.target);
        },

        ipRangesText: {
            get() {
                return (this.values.allowedIpRanges ?? []).join(', ');
            },
            set(text) {
                this.values.allowedIpRanges = (text ?? '').split(/[\s,]+/).filter((range) => range !== '');
            },
        },

        ipSuggestion() {
            return suggestIpRanges(this.values.healthUrl);
        },

        dockerCommand() {
            return "docker ps --format '{{.Names}}'";
        },
    },

    watch: {
        'values.healthUrl'(url, previous) {
            const current = (this.values.allowedIpRanges ?? []).join(',');
            if (current === '' || current === suggestIpRanges(previous).join(',')) {
                this.values.allowedIpRanges = suggestIpRanges(url);
            }
        },
    },

    methods: {
        errorFor(field) {
            return this.errors[field] ?? null;
        },

        onAddFolder() {
            const key = this.newFolder.key.trim();
            const label = this.newFolder.label.trim();
            if (!isFolderKey(key) || this.blueprint.folders.some((folder) => folder.key === key)) {
                this.newFolderError = this.$t('muwa-agent.setup.values.folderKeyInvalid');
                return;
            }
            if (label === '') {
                this.newFolderError = this.$t('muwa-agent.setup.values.folderLabelMissing');
                return;
            }
            this.$emit('add-folder', { key, label, path: this.newFolder.path.trim() });
            this.newFolder = { key: '', label: '', path: '' };
            this.newFolderError = null;
        },
    },
};
