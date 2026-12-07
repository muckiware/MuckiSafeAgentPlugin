/**
 * Main menu block "Mucki Agent": one top-level entry plus overview and one
 * link per tab of the module. The tab links point at the child routes of
 * muwa.agent.index, so each keeps the privilege of its route.
 */
export const MAIN_MENU_ID = 'muwa-agent-menu';

const COLOR = '#c04d01';
const PRIVILEGE = 'muwa_agent.viewer';

export const MAIN_MENU_TABS = ['hosts', 'actions', 'hooks', 'runs', 'setups', 'systemBackup', 'rollback'];

export function isMainMenuEntry(entry) {
    return entry?.id === MAIN_MENU_ID || entry?.parent === MAIN_MENU_ID;
}

export function buildMainMenuNavigation() {
    const children = [
        { key: 'overview', label: 'muwa-agent.navigation.overview', path: 'muwa.agent.menu.overview' },
        ...MAIN_MENU_TABS.map((tab) => ({
            key: tab,
            label: `muwa-agent.tabs.${tab}`,
            path: `muwa.agent.index.${tab}`,
        })),
    ];

    return [
        {
            id: MAIN_MENU_ID,
            label: 'muwa-agent.general.mainMenuLabel',
            color: COLOR,
            icon: 'regular-server',
            position: 11,
            privilege: PRIVILEGE,
        },
        ...children.map((child, index) => ({
            id: `${MAIN_MENU_ID}-${child.key}`,
            label: child.label,
            color: COLOR,
            path: child.path,
            parent: MAIN_MENU_ID,
            position: (index + 1) * 10,
            privilege: PRIVILEGE,
        })),
    ];
}
