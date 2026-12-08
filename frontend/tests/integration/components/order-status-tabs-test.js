import { module, test } from 'qunit';
import { setupRenderingTest } from '@summit_logistics/console/tests/helpers';
import { click, find, findAll, render, settled } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import { tracked } from '@glimmer/tracking';
import { A } from '@ember/array';
import { initialize } from '@summit_logistics/console/instance-initializers/register-order-status-tabs';

class FakeOrdersController {
    @tracked status;
    @tracked page = 3;

    constructor(status) {
        this.status = status;
    }
}

const tabTexts = () => findAll('.sl-page-tabs .sl-tab').map((tab) => tab.textContent.trim());
const activeTabs = () => findAll('.sl-page-tabs .sl-tab.is-active').map((tab) => tab.textContent.trim());

module('Integration | Component | order-status-tabs', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        this.controller = new FakeOrdersController();
        this.fn = () => this.controller;
        this.show = true;
    });

    const page = hbs`
        <div class="next-view-section-container">
            <div class="next-view-section-subheader" data-test-header>
                <div class="next-view-section-subheader-actions">
                    {{#if this.show}}
                        <OrderStatusTabs @fn={{this.fn}} />
                    {{/if}}
                </div>
            </div>
            <div class="next-view-section-body" data-test-body></div>
        </div>
    `;

    test('it puts the tabs in a strip between the page header and the list', async function (assert) {
        await render(page);

        const strip = find('[data-test-header]').nextElementSibling;
        assert.dom(strip).hasClass('sl-page-tabs-row');
        assert.strictEqual(strip.nextElementSibling, find('[data-test-body]'), 'the list follows the strip');
        assert.dom('[data-test-header] .sl-tab').doesNotExist('nothing shows among the header buttons');
        assert.deepEqual(tabTexts(), ['All', 'Pending', 'In progress', 'Completed', 'Canceled']);
        assert.deepEqual(activeTabs(), ['All'], 'no status filter is "All"');
        assert.dom('[data-test-order-status-tab="all"]').hasAttribute('aria-pressed', 'true');
        assert.dom('[data-test-order-status-tab="pending"]').hasAttribute('aria-pressed', 'false');
    });

    test('a tab filters the orders by its statuses and goes back to the first page', async function (assert) {
        await render(page);

        await click('[data-test-order-status-tab="completed"]');
        assert.strictEqual(this.controller.status, 'completed,delivered');
        assert.strictEqual(this.controller.page, 1);
        assert.deepEqual(activeTabs(), ['Completed']);

        await click('[data-test-order-status-tab="active"]');
        assert.strictEqual(this.controller.status, 'active');
        assert.deepEqual(activeTabs(), ['In progress']);

        await click('[data-test-order-status-tab="all"]');
        assert.strictEqual(this.controller.status, undefined, '"All" drops the filter');
        assert.deepEqual(activeTabs(), ['All']);
    });

    test('clicking the active tab leaves the page as it is', async function (assert) {
        this.controller = new FakeOrdersController('pending,created');
        await render(page);

        assert.deepEqual(activeTabs(), ['Pending'], 'the order of the statuses does not matter');
        await click('[data-test-order-status-tab="pending"]');
        assert.strictEqual(this.controller.status, 'pending,created');
        assert.strictEqual(this.controller.page, 3);
    });

    test('no tab is active for a status filter set elsewhere', async function (assert) {
        this.controller = new FakeOrdersController(['dispatched']);
        await render(page);

        assert.deepEqual(activeTabs(), []);

        this.controller.status = undefined;
        await settled();
        assert.deepEqual(activeTabs(), ['All'], 'the tabs follow the filter');
    });

    test('the strip goes when the tabs do', async function (assert) {
        await render(page);
        assert.dom('.sl-page-tabs-row').exists();

        this.set('show', false);
        await settled();
        assert.dom('.sl-page-tabs-row').doesNotExist();
        assert.strictEqual(find('[data-test-header]').nextElementSibling, find('[data-test-body]'));
    });

    test('without a page header it shows nothing', async function (assert) {
        await render(hbs`<OrderStatusTabs @fn={{this.fn}} />`);

        assert.dom('.sl-page-tabs-row').doesNotExist();
        assert.dom('.sl-tab').doesNotExist();
    });

    test('registered, it appears on the order table and drives its controller', async function (assert) {
        initialize(this.owner);
        this.orders = A([{ id: '1', public_id: 'order_1' }]);
        this.orders.meta = { total: 1, current_page: 1, last_page: 1, per_page: 25 };
        this.columns = [{ id: 'public-id', label: 'ID', valuePath: 'public_id' }];

        await render(hbs`
            <div class="next-view-section-container">
                <Layout::Resource::Tabular
                    @registry="fleet-ops:order:table"
                    @resource="order"
                    @title="Orders"
                    @data={{this.orders}}
                    @columns={{this.columns}}
                    @controller={{this.controller}}
                />
            </div>
        `);

        const strip = find('.next-view-section-subheader').nextElementSibling;
        assert.dom(strip).hasClass('sl-page-tabs-row', 'the strip sits right below the header');
        assert.deepEqual(activeTabs(), ['All']);

        await click('[data-test-order-status-tab="canceled"]');
        assert.strictEqual(this.controller.status, 'canceled,cancelled,order_canceled,failed,expired');
        assert.strictEqual(this.controller.page, 1);
        assert.deepEqual(activeTabs(), ['Canceled']);
    });
});
