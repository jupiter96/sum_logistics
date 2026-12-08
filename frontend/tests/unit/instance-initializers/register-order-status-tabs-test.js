import { module, test } from 'qunit';
import { initialize } from '@summit_logistics/console/instance-initializers/register-order-status-tabs';
import OrderStatusTabs from '@summit_logistics/console/components/order-status-tabs';

module('Unit | Instance Initializer | register-order-status-tabs', function () {
    test('it adds the tabs to the header buttons of the order table', function (assert) {
        const registered = [];
        const appInstance = {
            lookup(name) {
                assert.strictEqual(name, 'service:universe/resource-view-service');
                return { register: (registryName, item) => registered.push({ registryName, item }) };
            },
        };

        initialize(appInstance);

        assert.strictEqual(registered.length, 1);
        const [{ registryName, item }] = registered;
        assert.strictEqual(registryName, 'fleet-ops:order:table:actions');
        assert.strictEqual(item.id, 'summit-order-status-tabs');
        assert.strictEqual(item.component, OrderStatusTabs);

        const controller = {};
        assert.strictEqual(item.fn({ controller }), controller, '`fn` hands the tabs the page controller');
    });

    test('it does nothing without the resource view registry', function (assert) {
        initialize({ lookup: () => undefined });
        assert.ok(true, 'no error');
    });
});
