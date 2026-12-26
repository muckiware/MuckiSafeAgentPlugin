/**
 * Whether the setup owns the action: a phase action (actionIds: phase => action id),
 * the prepare action or a maintenance action (maintenanceActionIds: purpose => action id).
 * The maps are JSON fields; DAL filters cannot look into them, so callers load the few setups.
 */
export function managesAction(setup, actionId) {
    return Object.values(setup?.actionIds || {}).includes(actionId)
        || setup?.prepareActionId === actionId
        || Object.values(setup?.maintenanceActionIds || {}).includes(actionId);
}
