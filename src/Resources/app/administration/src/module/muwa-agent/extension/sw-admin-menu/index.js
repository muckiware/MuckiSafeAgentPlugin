import { isMainMenuEntry } from '../../helper/main-menu';

const CONFIG_KEY = 'MuckiSafeAgentPlugin.config.showMainMenu';

/**
 * Hides the "Mucki Agent" main menu block when it is switched off in the
 * plugin configuration (MuckiSafeAgentPlugin.config.showMainMenu).
 *
 * The block stays hidden until the setting is loaded, so a disabled menu never
 * flashes up. A missing value counts as enabled (config.xml default), a failed
 * request as well: the menu is only a shortcut, every target route keeps its
 * own ACL privilege.
 */
Shopware.Component.override('sw-admin-menu', {
    inject: ['systemConfigApiService'],

    data() {
        return {
            muwaAgentMainMenuEnabled: false,
        };
    },

    computed: {
        navigationEntries() {
            const entries = this.$super('navigationEntries');

            if (this.muwaAgentMainMenuEnabled) {
                return entries;
            }

            return entries.filter((entry) => !isMainMenuEntry(entry));
        },
    },

    watch: {
        // Re-read the switch when leaving the plugin configuration, so a change applies without reload.
        $route(to, from) {
            if (from?.name === 'sw.extension.config' && to?.name !== 'sw.extension.config') {
                this.muwaAgentLoadMainMenuSetting();
            }
        },
    },

    created() {
        this.muwaAgentLoadMainMenuSetting();
    },

    methods: {
        async muwaAgentLoadMainMenuSetting() {
            try {
                const values = await this.systemConfigApiService.getValues('MuckiSafeAgentPlugin.config');
                this.muwaAgentMainMenuEnabled = values?.[CONFIG_KEY] !== false;
            } catch {
                this.muwaAgentMainMenuEnabled = true;
            }
        },
    },
});
