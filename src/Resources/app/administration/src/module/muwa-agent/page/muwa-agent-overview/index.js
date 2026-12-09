import template from './muwa-agent-overview.html.twig';
import './muwa-agent-overview.scss';

/**
 * Overview page of the "Mucki Agent" main menu block: explains the model and
 * every tab of the module and links into it.
 */
export default {
    template,

    compatConfig: Shopware.compatConfig,

    computed: {
        workflowSteps() {
            return ['provision', 'install', 'policy', 'action', 'hook', 'monitor'];
        },

        sections() {
            return [
                { key: 'hosts', items: ['provision', 'secret', 'status', 'rotate'] },
                { key: 'actions', items: ['what', 'definition', 'containerControl', 'idempotency', 'timeout'] },
                { key: 'hooks', items: ['what', 'phases', 'failOnError', 'legacy'] },
                { key: 'runs', items: ['runs', 'jobs', 'output'] },
                { key: 'setups', items: ['wizard', 'result', 'hooks', 'templates'] },
                { key: 'systemBackup', items: ['what', 'modes', 'switch', 'restore'] },
                { key: 'rollback', items: ['what', 'drain', 'stop'] },
            ].map((section) => ({
                ...section,
                route: { name: `muwa.agent.index.${section.key}` },
            }));
        },

        notes() {
            return ['facility', 'worker', 'acl', 'docs', 'menu'];
        },
    },

    metaInfo() {
        return {
            title: this.$createTitle(),
        };
    },
};
