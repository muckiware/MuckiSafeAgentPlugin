/**
 * ACL roles of the MuckiSafe Agent module. The role keys (muwa_agent.viewer,
 * ...) are checked by the server-side admin routes; the privileges listed per
 * role are the generic DAL read privileges and the dedicated route privileges
 * the role bundles. Writes on agent entities are never granted through the
 * generic DAL; the server rejects them independently of these roles.
 *
 * The deleter role may delete finished backup runs (with their jobs) from the
 * "Runs & jobs" list through the dedicated run route.
 *
 * The permission grid only offers viewer/editor/creator/deleter columns, so
 * provisioner, executor and rollback are additional permissions of the same key.
 */
Shopware.Service('privileges').addPrivilegeMappingEntry({
    category: 'permissions',
    parent: 'settings',
    key: 'muwa_agent',
    roles: {
        viewer: {
            privileges: [
                'muwa_agent_host:read',
                'muwa_agent_action:read',
                'muwa_agent_repository_hook:read',
                'muwa_agent_backup_run:read',
                'muwa_agent_job:read',
                'muwa_agent_setup:read',
                'muwa_agent_setup_template:read',
                // Facility repositories are read through the Facility entity (name and legacy hook types).
                'muwa_backup_repository:read',
            ],
            dependencies: [],
        },
        editor: {
            privileges: [],
            dependencies: [
                'muwa_agent.viewer',
            ],
        },
        deleter: {
            privileges: [
                'muwa_agent.run_delete',
            ],
            dependencies: [
                'muwa_agent.viewer',
            ],
        },
    },
});

Shopware.Service('privileges').addPrivilegeMappingEntry({
    category: 'additional_permissions',
    parent: null,
    key: 'muwa_agent',
    roles: {
        provisioner: {
            privileges: [
                'muwa_agent.provision',
                'muwa_agent.rotate',
                'muwa_agent.revoke',
                'muwa_agent.master_key_reencrypt',
            ],
            dependencies: [
                'muwa_agent.viewer',
            ],
        },
        // Reads stdout/stderr failure tails through the dedicated output route and starts the
        // prepare job ("Leserechte jetzt setzen") that makes the host agent grant read ACLs.
        executor: {
            privileges: [],
            dependencies: [
                'muwa_agent.viewer',
            ],
        },
        // Sets up, switches and releases the host system backup. The Facility
        // privileges are bundled because the controller checks them on the repository.
        system_backup: {
            privileges: [
                'muwa_agent.system_backup',
                'muwa_backup_repository:create',
                'muwa_backup_repository:update',
            ],
            dependencies: [
                'muwa_agent.viewer',
            ],
        },
        // Starts and stops the controlled rollback (global switch plus job drain).
        rollback: {
            privileges: [
                'muwa_agent.rollback',
            ],
            dependencies: [
                'muwa_agent.viewer',
            ],
        },
    },
});
