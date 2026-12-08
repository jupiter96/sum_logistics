import OrderStatusTabs from '../components/order-status-tabs';

/**
 * Adds the status tabs (components/order-status-tabs) to Fleet-Ops' order table, through the
 * resource view registry its header buttons are merged from.
 */
export function initialize(appInstance) {
    const views = appInstance.lookup('service:universe/resource-view-service');

    views?.register('fleet-ops:order:table:actions', {
        id: 'summit-order-status-tabs',
        component: OrderStatusTabs,
        // The registry calls a button's `fn` with the view context first.
        fn: (context) => context.controller,
    });
}

export default {
    name: 'register-order-status-tabs',
    initialize,
};
