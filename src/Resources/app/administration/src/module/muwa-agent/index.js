import './acl';
import './extension/sw-admin-menu';
import './menu';
import MuwaAgentApiService from './service/muwa-agent-api.service';
import MuwaAgentSystemBackupApiService from './service/muwa-agent-system-backup.api.service';
import MuwaAgentSetupApiService from './service/muwa-agent-setup-api.service';

import deDE from './snippet/de-DE.json';
import enGB from './snippet/en-GB.json';

Shopware.Service().register('muwaAgentApiService', (container) => {
    const initContainer = Shopware.Application.getContainer('init');

    return new MuwaAgentApiService(initContainer.httpClient, container.loginService);
});

Shopware.Service().register('muwaAgentSystemBackupApiService', (container) => {
    const initContainer = Shopware.Application.getContainer('init');

    return new MuwaAgentSystemBackupApiService(initContainer.httpClient, container.loginService);
});

Shopware.Service().register('muwaAgentSetupApiService', (container) => {
    const initContainer = Shopware.Application.getContainer('init');

    return new MuwaAgentSetupApiService(initContainer.httpClient, container.loginService);
});

Shopware.Component.register('muwa-agent-index', () => import('./page/muwa-agent-index'));
Shopware.Component.register('muwa-agent-host-list', () => import('./page/muwa-agent-host-list'));
Shopware.Component.register('muwa-agent-action-list', () => import('./page/muwa-agent-action-list'));
Shopware.Component.register('muwa-agent-action-detail', () => import('./page/muwa-agent-action-detail'));
Shopware.Component.register('muwa-agent-action-read-access-modal', () => import('./component/muwa-agent-action-read-access-modal'));
Shopware.Component.register('muwa-agent-hook-list', () => import('./page/muwa-agent-hook-list'));
Shopware.Component.register('muwa-agent-hook-modal', () => import('./component/muwa-agent-hook-modal'));
Shopware.Component.register('muwa-agent-run-list', () => import('./page/muwa-agent-run-list'));
Shopware.Component.register('muwa-agent-run-modal', () => import('./component/muwa-agent-run-modal'));
Shopware.Component.register('muwa-agent-rollback', () => import('./page/muwa-agent-rollback'));
Shopware.Component.register('muwa-agent-setup-list', () => import('./page/muwa-agent-setup-list'));
Shopware.Component.register('muwa-agent-setup-wizard', () => import('./page/muwa-agent-setup-wizard'));
Shopware.Component.register('muwa-agent-setup-builder', () => import('./page/muwa-agent-setup-builder'));
Shopware.Component.register('muwa-agent-setup-builder-folders', () => import('./component/muwa-agent-setup-builder-folders'));
Shopware.Component.register('muwa-agent-setup-values', () => import('./component/muwa-agent-setup-values'));
Shopware.Component.register('muwa-agent-setup-result', () => import('./component/muwa-agent-setup-result'));
Shopware.Component.register('muwa-agent-setup-hooks', () => import('./component/muwa-agent-setup-hooks'));
Shopware.Component.register('muwa-agent-setup-prepare-modal', () => import('./component/muwa-agent-setup-prepare-modal'));
Shopware.Component.register('muwa-agent-setup-step-reports', () => import('./component/muwa-agent-setup-step-reports'));
Shopware.Component.register('muwa-agent-setup-conversion-modal', () => import('./component/muwa-agent-setup-conversion-modal'));
Shopware.Component.register('muwa-agent-system-backup', () => import('./page/muwa-agent-system-backup'));
Shopware.Component.register('muwa-agent-system-backup-set', () => import('./component/muwa-agent-system-backup-set'));
Shopware.Component.extend('muwa-agent-path-field', 'muwa-backup-repository-path-field', () => import('./component/muwa-agent-path-field'));
Shopware.Component.extend('muwa-agent-host-path-field', 'muwa-backup-repository-path-field', () => import('./component/muwa-agent-host-path-field'));
Shopware.Component.register('muwa-agent-provision-modal', () => import('./component/muwa-agent-provision-modal'));
Shopware.Component.register('muwa-agent-secret-modal', () => import('./component/muwa-agent-secret-modal'));

Shopware.Module.register('muwa-agent', {
    type: 'plugin',
    name: 'muwaAgent',
    title: 'muwa-agent.general.mainMenuLabel',
    description: 'muwa-agent.general.description',
    color: '#c04d01',
    icon: 'regular-server',

    snippets: {
        'de-DE': deDE,
        'en-GB': enGB,
    },

    routes: {
        index: {
            component: 'muwa-agent-index',
            path: 'index',
            redirect: {
                name: 'muwa.agent.index.hosts',
            },
            meta: {
                parentPath: 'sw.settings.index.plugins',
                privilege: 'muwa_agent.viewer',
            },
            children: {
                hosts: {
                    component: 'muwa-agent-host-list',
                    path: 'hosts',
                    meta: {
                        parentPath: 'sw.settings.index.plugins',
                        privilege: 'muwa_agent.viewer',
                    },
                },
                actions: {
                    component: 'muwa-agent-action-list',
                    path: 'actions',
                    meta: {
                        parentPath: 'sw.settings.index.plugins',
                        privilege: 'muwa_agent.viewer',
                    },
                },
                hooks: {
                    component: 'muwa-agent-hook-list',
                    path: 'hooks',
                    meta: {
                        parentPath: 'sw.settings.index.plugins',
                        privilege: 'muwa_agent.viewer',
                    },
                },
                runs: {
                    component: 'muwa-agent-run-list',
                    path: 'runs',
                    meta: {
                        parentPath: 'sw.settings.index.plugins',
                        privilege: 'muwa_agent.viewer',
                    },
                },
                setups: {
                    component: 'muwa-agent-setup-list',
                    path: 'setups',
                    meta: {
                        parentPath: 'sw.settings.index.plugins',
                        privilege: 'muwa_agent.viewer',
                    },
                },
                systemBackup: {
                    component: 'muwa-agent-system-backup',
                    path: 'system-backup',
                    meta: {
                        parentPath: 'sw.settings.index.plugins',
                        privilege: 'muwa_agent.viewer',
                    },
                },
                rollback: {
                    component: 'muwa-agent-rollback',
                    path: 'rollback',
                    meta: {
                        parentPath: 'sw.settings.index.plugins',
                        privilege: 'muwa_agent.viewer',
                    },
                },
            },
        },
        actionCreate: {
            component: 'muwa-agent-action-detail',
            path: 'action/create',
            meta: {
                parentPath: 'muwa.agent.index.actions',
                privilege: 'muwa_agent.editor',
            },
        },
        actionDetail: {
            component: 'muwa-agent-action-detail',
            path: 'action/detail/:id',
            props: {
                default(route) {
                    return { actionId: route.params.id };
                },
            },
            meta: {
                parentPath: 'muwa.agent.index.actions',
                privilege: 'muwa_agent.viewer',
            },
        },
        // Wizard: new setup (optional ?templateId=) or reopen (/:id). Every step
        // calls the preview route, which needs the editor privilege.
        'setup.wizard': {
            component: 'muwa-agent-setup-wizard',
            path: 'setup/wizard/:id?',
            props: {
                default(route) {
                    return {
                        routeSetupId: route.params.id || null,
                        routeTemplateId: route.query.templateId || null,
                    };
                },
            },
            meta: {
                parentPath: 'muwa.agent.index.setups',
                privilege: 'muwa_agent.editor',
            },
        },
        // Builder: new template or edit an own one (/:id); built-in ids open read-only.
        'setup.builder': {
            component: 'muwa-agent-setup-builder',
            path: 'setup/builder/:id?',
            props: {
                default(route) {
                    return {
                        routeTemplateId: route.params.id || null,
                        returnTo: route.query.returnTo || null,
                    };
                },
            },
            meta: {
                parentPath: 'muwa.agent.index.setups',
                privilege: 'muwa_agent.editor',
            },
        },
    },

    settingsItem: [
        {
            name: 'muwa-agent-index',
            to: 'muwa.agent.index',
            group: 'plugins',
            icon: 'regular-server',
            backgroundEnabled: true,
            privilege: 'muwa_agent.viewer',
            label: 'muwa-agent.general.mainMenuLabel',
        },
    ],
});
