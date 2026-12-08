import { module, test } from 'qunit';
import { ORDER_STATUS_TABS, activeTabId, statusList } from '@summit_logistics/console/utils/order-status-tabs';

module('Unit | Utility | order-status-tabs', function () {
    test('statusList reads strings, pipe lists and arrays the same way', function (assert) {
        assert.deepEqual(statusList('pending,created'), ['created', 'pending']);
        assert.deepEqual(statusList('Pending | created'), ['created', 'pending'], 'pipes, spaces and case');
        assert.deepEqual(statusList(['completed', 'delivered', 'completed']), ['completed', 'delivered'], 'arrays, without duplicates');
        assert.deepEqual(statusList('canceled,,'), ['canceled'], 'empty items are dropped');
    });

    test('statusList is empty when there is no filter', function (assert) {
        for (const value of [undefined, null, '', ' , ', [], 42]) {
            assert.deepEqual(statusList(value), [], String(value));
        }
    });

    test('activeTabId finds the tab whatever the order of the statuses', function (assert) {
        assert.strictEqual(activeTabId(undefined), 'all');
        assert.strictEqual(activeTabId(''), 'all');
        assert.strictEqual(activeTabId('pending,created'), 'pending');
        assert.strictEqual(activeTabId('active'), 'active');
        assert.strictEqual(activeTabId(['delivered', 'completed']), 'completed');
        assert.strictEqual(activeTabId('expired,failed,order_canceled,cancelled,canceled'), 'canceled');
    });

    test('activeTabId is null for a filter the tabs do not offer', function (assert) {
        assert.strictEqual(activeTabId('dispatched'), null);
        assert.strictEqual(activeTabId('completed'), null, 'a part of a tab is not that tab');
    });

    test('every tab has its own id and statuses, and only "all" has none', function (assert) {
        const ids = ORDER_STATUS_TABS.map((tab) => tab.id);
        const keys = ORDER_STATUS_TABS.map((tab) => statusList(tab.status).join(','));

        assert.strictEqual(new Set(ids).size, ids.length, 'ids are unique');
        assert.strictEqual(new Set(keys).size, keys.length, 'status lists are unique');
        assert.deepEqual(
            ORDER_STATUS_TABS.filter((tab) => !tab.status).map((tab) => tab.id),
            ['all']
        );
        ORDER_STATUS_TABS.forEach((tab) => assert.strictEqual(activeTabId(tab.status), tab.id, `${tab.id} selects itself`));
    });
});
