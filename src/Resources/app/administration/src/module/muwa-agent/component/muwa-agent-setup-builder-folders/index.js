import template from './muwa-agent-setup-builder-folders.html.twig';
import { fieldMessage } from '../../helper/setup-builder';

/**
 * Folder list of the template builder: key, label, recursive, "Lesbar machen",
 * required files, large tree. Edits the passed folder objects in place; add and
 * remove are events of the page. `errors` maps `folders.N.<field>` to `:error`
 * objects.
 */
export default {
    template,

    compatConfig: Shopware.compatConfig,

    emits: ['add', 'remove'],

    props: {
        folders: { type: Array, required: true },
        errors: { type: Object, required: false, default: () => ({}) },
        disabled: { type: Boolean, required: false, default: false },
    },

    methods: {
        error(index, field) {
            return fieldMessage(this.errors, `folders.${index}.${field}`);
        },

        setRequiredPaths(folder, value) {
            folder.requiredPaths = value;
        },
    },
};
