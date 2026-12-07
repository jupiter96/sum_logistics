import { module, test } from 'qunit';
import { setupRenderingTest } from '@summit_logistics/console/tests/helpers';
import { click, findAll, render } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';

const COLUMNS = [
    { key: 'id', label: 'ID', type: 'id' },
    { key: 'customer', label: 'Customer', type: 'person' },
    { key: 'amount', label: 'Price', type: 'money', align: 'right' },
    { key: 'status', label: 'Status', type: 'status' },
];

const row = (id, overrides = {}) => ({
    record: { id },
    label: `Open ${id}`,
    cells: [
        { key: 'id', type: 'id', align: 'left', label: 'ID', primary: id },
        { key: 'customer', type: 'person', align: 'left', label: 'Customer', primary: 'Acme Zone', secondary: 'ops@acme.test', initials: 'AZ' },
        { key: 'amount', type: 'money', align: 'right', label: 'Price', primary: '$45.50', secondary: null },
        { key: 'status', type: 'status', align: 'left', label: 'Status', primary: 'Completed', tone: 'good' },
    ],
    ...overrides,
});

const meta = (page, lastPage, total = lastPage * 8) => ({
    section: 'orders',
    total,
    page,
    per_page: 8,
    last_page: lastPage,
    from: total ? (page - 1) * 8 + 1 : null,
    to: total ? Math.min(total, page * 8) : null,
});

const FILTERS = [
    { key: null, label: 'All orders', count: 28, active: true },
    { key: 'pending', label: 'Pending', count: 3, tone: 'warning', active: false },
    { key: 'completed', label: 'Completed', count: 25, tone: 'good', active: false },
];

module('Integration | Component | dashboard/statistics/history', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        this.calls = [];
        this.set('filters', FILTERS);
        this.set('history', { columns: COLUMNS, rows: [row('order_1'), row('order_2')], meta: meta(2, 4, 28) });
        this.set('isLoading', false);
        this.set('error', null);
        this.set('onFilter', (key) => this.calls.push(['filter', key]));
        this.set('onPage', (page) => this.calls.push(['page', page]));
        this.set('onOpen', (record) => this.calls.push(['open', record.id]));
        this.set('onRetry', () => this.calls.push(['retry']));
    });

    const renderHistory = () =>
        render(
            hbs`<Dashboard::Statistics::History @title="Order history" @filters={{this.filters}} @history={{this.history}} @isLoading={{this.isLoading}} @error={{this.error}} @onFilter={{this.onFilter}} @onPage={{this.onPage}} @onOpen={{this.onOpen}} @onRetry={{this.onRetry}} />`
        );

    test('a row per record, with headings for its columns', async function (assert) {
        await renderHistory();

        assert.dom('.sl-card-title').hasText('Order history');
        assert.dom('.sl-rows').hasClass('sl-rows-orders').doesNotHaveClass('is-refreshing');
        assert.deepEqual(
            findAll('.sl-row-head .sl-cell').map((cell) => cell.textContent.trim()),
            ['ID', 'Customer', 'Price', 'Status', '']
        );
        assert.dom('.sl-row-head .align-right').hasText('Price');
        assert.dom('[data-test-history-row]').exists({ count: 2 });

        const first = '[data-test-history-row="order_1"]';
        assert.dom(`${first} .sl-avatar`).hasText('AZ').hasAttribute('aria-hidden', 'true');
        assert.dom(`${first} .sl-cell-person .sl-primary`).hasText('Acme Zone');
        assert.dom(`${first} .sl-cell-person .sl-secondary`).hasText('ops@acme.test');
        assert.dom(`${first} .sl-cell-person`).hasAttribute('data-label', 'Customer', 'narrow screens label each cell');
        assert.dom(`${first} .sl-cell-money`).hasClass('align-right');
        assert.dom(`${first} .sl-cell-money .sl-secondary`).doesNotExist();
        assert.dom(`${first} .sl-status`).hasText('Completed');
        assert.dom(`${first} .sl-status .sl-dot`).hasClass('sl-tone-good');
    });

    test('clicking a row opens its record', async function (assert) {
        await renderHistory();
        await click('[data-test-history-row="order_2"]');

        assert.deepEqual(this.calls, [['open', 'order_2']]);
    });

    test('the status filters', async function (assert) {
        await renderHistory();

        assert.dom('[data-test-history-filter]').exists({ count: 3 });
        assert.dom('[data-test-history-filter="all"]').hasAttribute('aria-pressed', 'true').hasClass('is-active').containsText('All orders').containsText('28');
        assert.dom('[data-test-history-filter="all"] .sl-dot').doesNotExist('"all" has no colour');
        assert.dom('[data-test-history-filter="pending"]').hasAttribute('aria-pressed', 'false');
        assert.dom('[data-test-history-filter="pending"] .sl-dot').hasClass('sl-tone-warning');

        await click('[data-test-history-filter="completed"]');
        await click('[data-test-history-filter="all"]');
        assert.deepEqual(this.calls, [
            ['filter', 'completed'],
            ['filter', null],
        ]);
    });

    test('a few pages are all linked', async function (assert) {
        await renderHistory();

        assert.dom('[data-test-history-showing]').hasText('Showing 09–16 of 28');
        assert.deepEqual(
            findAll('[data-test-history-page]').map((page) => page.textContent.trim()),
            ['1', '2', '3', '4']
        );
        assert.dom('[data-test-history-page="2"]').hasClass('is-current').hasAttribute('aria-current', 'page');
        assert.dom('[data-test-history-page="1"]').doesNotHaveAttribute('aria-current');
        assert.dom('.sl-page-gap').doesNotExist();

        await click('[data-test-history-previous]');
        await click('[data-test-history-next]');
        await click('[data-test-history-page="4"]');
        assert.deepEqual(this.calls, [
            ['page', 1],
            ['page', 3],
            ['page', 4],
        ]);
    });

    test('many pages: the ends and the neighbours, with gaps', async function (assert) {
        this.set('history', { columns: COLUMNS, rows: [row('order_1')], meta: meta(6, 12) });
        await renderHistory();

        assert.deepEqual(
            findAll('.sl-pages > *').map((item) => item.textContent.trim() || item.getAttribute('aria-label')),
            ['Previous page', '1', '…', '5', '6', '7', '…', '12', 'Next page']
        );
    });

    test('the first and last pages disable their way out', async function (assert) {
        this.set('history', { columns: COLUMNS, rows: [row('order_1')], meta: meta(1, 12) });
        await renderHistory();

        assert.dom('[data-test-history-previous]').isDisabled();
        assert.dom('[data-test-history-next]').isNotDisabled();
        assert.deepEqual(
            findAll('[data-test-history-page]').map((page) => page.textContent.trim()),
            ['1', '2', '12']
        );

        this.set('history', { columns: COLUMNS, rows: [row('order_1')], meta: meta(12, 12) });
        assert.dom('[data-test-history-previous]').isNotDisabled();
        assert.dom('[data-test-history-next]').isDisabled();
        assert.deepEqual(
            findAll('[data-test-history-page]').map((page) => page.textContent.trim()),
            ['1', '11', '12']
        );
    });

    test('one page has no page links', async function (assert) {
        this.set('history', { columns: COLUMNS, rows: [row('order_1')], meta: { ...meta(1, 1, 1), section: 'users' } });
        await renderHistory();

        assert.dom('[data-test-history-showing]').hasText('Showing 01–01 of 1');
        assert.dom('.sl-pages').doesNotExist();
        assert.dom('.sl-rows').hasClass('sl-rows-users');
    });

    test('rows without paging details', async function (assert) {
        this.set('history', { columns: COLUMNS, rows: [row('order_1')], meta: null });
        await renderHistory();

        assert.dom('.sl-rows').hasClass('sl-rows-orders', 'orders layout by default');
        assert.dom('[data-test-history-showing]').hasText('');
        assert.dom('.sl-pages').doesNotExist();
    });

    test('a refresh keeps the rows, dimmed, with a spinner', async function (assert) {
        this.set('isLoading', true);
        await renderHistory();

        assert.dom('.sl-rows').hasClass('is-refreshing');
        assert.dom('[data-test-history-row]').exists({ count: 2 });
    });

    test('loading the first page', async function (assert) {
        this.set('history', { columns: COLUMNS, rows: [], meta: null });
        this.set('isLoading', true);
        await renderHistory();

        assert.dom('.sl-history-message[aria-busy="true"]').exists();
        assert.dom('[data-test-history-empty]').doesNotExist();
    });

    test('nothing in the period', async function (assert) {
        this.set('history', { columns: COLUMNS, rows: [], meta: meta(1, 1, 0) });
        await renderHistory();

        assert.dom('[data-test-history-empty]').hasText('Nothing to show for this period.');
        assert.dom('.sl-pagination').doesNotExist();
    });

    test('no history at all', async function (assert) {
        this.set('history', null);
        await renderHistory();

        assert.dom('[data-test-history-empty]').exists();
    });

    test('an error replaces the rows and offers a retry', async function (assert) {
        this.set('error', 'Unable to load the records.');
        await renderHistory();

        assert.dom('[data-test-history-error]').hasAttribute('role', 'alert').containsText('Unable to load the records.');
        assert.dom('[data-test-history-row]').doesNotExist();

        await click('[data-test-history-error] button');
        assert.deepEqual(this.calls, [['retry']]);
    });
});
