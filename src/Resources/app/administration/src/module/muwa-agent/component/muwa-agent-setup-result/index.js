import template from './muwa-agent-setup-result.html.twig';
import { lineDiff } from '../../helper/line-diff';

/**
 * Step 5 (Ergebnis): YAML preview (on reopen with a line diff of the policy
 * body against the stored state; the comment header holds the generation
 * time and is not compared), host commands per block with copy button,
 * install.sh vs. reload hint from `pathsChanged`, ordering warning on reopen,
 * the template notice, save and download.
 */
export default {
    template,

    compatConfig: Shopware.compatConfig,

    mixins: [Shopware.Mixin.getByName('notification')],

    emits: ['save', 'download'],

    props: {
        preview: { type: Object, required: true },
        storedYaml: { type: String, required: false, default: null },
        notice: { type: String, required: false, default: null },
        actionIds: { type: Object, required: false, default: () => ({}) },
        isExisting: { type: Boolean, required: false, default: false },
        isSaved: { type: Boolean, required: false, default: false },
        isSaving: { type: Boolean, required: false, default: false },
        canEdit: { type: Boolean, required: false, default: false },
    },

    computed: {
        yamlLines() {
            const current = this.splitYaml(this.preview.yaml);
            const header = current.header.map((text) => ({ type: 'same', text }));
            if (!this.storedYaml) {
                return [...header, ...current.body.map((text) => ({ type: 'same', text }))];
            }

            return [...header, ...lineDiff(this.splitYaml(this.storedYaml).body.join('\n'), current.body.join('\n'))];
        },

        changedLineCount() {
            return this.yamlLines.filter((line) => line.type !== 'same').length;
        },

        showDiff() {
            return this.isExisting && Boolean(this.storedYaml);
        },

        phases() {
            return Object.keys(this.preview.actions ?? {});
        },
    },

    methods: {
        /** Header = leading comment block up to the first blank line (see PolicyYamlRenderer). */
        splitYaml(yaml) {
            const lines = (yaml ?? '').replace(/\n$/, '').split('\n');
            const blank = lines.findIndex((line) => line === '');
            if (blank < 0 || !lines.slice(0, blank).every((line) => line.startsWith('#'))) {
                return { header: [], body: lines };
            }

            return { header: lines.slice(0, blank + 1), body: lines.slice(blank + 1) };
        },

        lineClass(line) {
            return `muwa-agent-setup-result__line muwa-agent-setup-result__line--${line.type}`;
        },

        linePrefix(line) {
            if (!this.showDiff) {
                return '';
            }

            return { added: '+ ', removed: '- ', same: '  ' }[line.type];
        },

        commandText(block) {
            return block.commands.join('\n');
        },

        async onCopy(block) {
            const text = this.commandText(block);
            try {
                await navigator.clipboard.writeText(text);
                this.createNotificationSuccess({
                    title: this.$t('global.default.success'),
                    message: this.$t('muwa-agent.setup.result.copied'),
                });
            } catch (error) {
                this.createNotificationError({
                    title: this.$t('global.default.error'),
                    message: this.$t('muwa-agent.setup.result.copyFailed'),
                });
            }
        },
    },
};
