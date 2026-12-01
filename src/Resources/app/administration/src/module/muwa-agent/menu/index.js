import { buildMainMenuNavigation } from '../helper/main-menu';

Shopware.Component.register('muwa-agent-overview', () => import('../page/muwa-agent-overview'));

/**
 * Main menu block "Mucki Agent" with its overview page.
 *
 * A separate module of type "core", because the module factory rejects
 * top-level navigation entries of "plugin" modules. The tab entries point at
 * the routes of the muwa-agent module. Hidden by the sw-admin-menu override
 * when switched off in the plugin configuration.
 */
Shopware.Module.register('muwa-agent-menu', {
    type: 'core',
    name: 'muwaAgentMenu',
    title: 'muwa-agent.general.mainMenuLabel',
    description: 'muwa-agent.general.description',
    color: '#c04d01',
    icon: 'regular-server',

    routes: {
        overview: {
            component: 'muwa-agent-overview',
            path: 'overview',
            meta: {
                privilege: 'muwa_agent.viewer',
            },
        },
    },

    navigation: buildMainMenuNavigation(),
});
