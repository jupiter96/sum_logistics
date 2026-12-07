import { module, test } from 'qunit';
import { setupRenderingTest } from '@summit_logistics/console/tests/helpers';
import { click, fillIn, find, findAll, render, settled, waitUntil } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import Service from '@ember/service';
import DashboardStatisticsComponent, { PER_PAGE } from '@summit_logistics/console/components/dashboard/statistics';
import { captureComponent } from '@summit_logistics/console/tests/helpers/capture-component';
import { daysBetween, formatDate, formatDay, formatMoney, shiftDay } from '@summit_logistics/console/utils/dashboard-statistics';
import readerTimeZone from '@summit_logistics/console/utils/reader-time-zone';

const NOW = new Date(2026, 11, 7, 10, 0);
const TODAY = '2026-12-07';
// The reader zone the component sends; read once the app has booted and recorded it.
let ZONE;

const statuses = (pairs) => pairs.map(([key, label, count]) => ({ key, label, count }));

const SECTIONS = {
    orders: {
        total: 28,
        previous: 20,
        delta_pct: 40,
        statuses: statuses([
            ['pending', 'Pending', 3],
            ['active', 'In progress', 2],
            ['completed', 'Completed', 21],
            ['canceled', 'Canceled', 2],
        ]),
        series: { created: 1, completed: 0.5 },
    },
    payments: {
        currency: 'USD',
        collected: 1234550,
        previous: 1500000,
        delta_pct: -17.7,
        count: 42,
        other_currencies: [{ currency: 'EUR', amount: 5000 }],
        statuses: statuses([
            ['success', 'Successful', 40],
            ['pending', 'Pending', 1],
            ['failed', 'Failed', 1],
            ['reversed', 'Refunded or reversed', 0],
        ]),
        series: { collected: 4100 },
    },
    invoices: {
        currency: 'USD',
        invoiced: 900000,
        previous: 900000,
        delta_pct: 0,
        count: 12,
        paid: 400000,
        outstanding: 500000,
        overdue: { count: 2, amount: 150000 },
        other_currencies: [],
        statuses: statuses([
            ['draft', 'Draft', 1],
            ['open', 'Open', 6],
            ['overdue', 'Overdue', 2],
            ['paid', 'Paid', 3],
            ['void', 'Void', 0],
        ]),
        series: { invoiced: 30000 },
    },
    users: {
        total: 15,
        new: 3,
        previous: 0,
        delta_pct: null,
        signed_in: 9,
        statuses: statuses([
            ['active', 'Active', 12],
            ['pending', 'Pending', 2],
            ['inactive', 'Inactive', 1],
        ]),
        types: statuses([
            ['user', 'User', 12],
            ['admin', 'Admin', 3],
        ]),
        series: { joined: 0.1 },
    },
};

/**
 * The API's summary for a query: its days, and each section with a series a day long.
 */
function summaryFor(query, sections) {
    const days = daysBetween(query.start, query.end);
    const dates = Array.from({ length: days }, (_, index) => shiftDay(query.start, index));
    const built = {};

    for (const [key, section] of Object.entries(sections)) {
        const series = {};
        for (const [name, perDay] of Object.entries(section.series ?? {})) {
            series[name] = dates.map((_, index) => Math.round(perDay * (index % 4)));
        }
        built[key] = { ...section, series };
    }

    return { period: { start: query.start, end: query.end, days, timezone: query.timezone }, dates, sections: built };
}

const ROWS = {
    orders: [
        {
            id: 'order_1',
            customer: 'Acme Zone',
            place: 'Warehouse 4',
            address: '12 Harbour Rd',
            date: '2026-12-06T09:30:00+03:00',
            amount: 4550,
            currency: 'USD',
            status: 'Completed',
            status_key: 'completed',
        },
        { id: 'order_2', customer: null, place: null, address: '9 Quay St', date: null, amount: null, currency: null, status: 'Pending', status_key: 'pending' },
    ],
    payments: [
        {
            id: 'txn_1',
            description: 'Order payment',
            customer: 'Acme Zone',
            method: 'Visa •••• 4242',
            direction: 'credit',
            date: '2026-12-05T12:00:00+03:00',
            amount: 4550,
            currency: 'USD',
            status: 'Successful',
            status_key: 'success',
        },
    ],
    invoices: [
        {
            id: 'invoice_1',
            number: 'INV-0001',
            customer: 'Acme Zone',
            date: '2026-12-01',
            due_date: '2026-12-15',
            amount: 9000,
            balance: 9000,
            currency: 'USD',
            status: 'Open',
            status_key: 'open',
        },
    ],
    users: [
        {
            id: 'user_1',
            name: 'Nora Lee',
            email: 'nora@acme.test',
            phone: null,
            type: 'Admin',
            joined: '2026-12-02T08:00:00+03:00',
            last_login: null,
            status: 'Active',
            status_key: 'active',
        },
    ],
};

function recordsFor(section, query) {
    const total = section === 'orders' ? 28 : ROWS[section].length;
    const lastPage = Math.max(1, Math.ceil(total / PER_PAGE));

    return {
        data: ROWS[section],
        meta: {
            total,
            page: query.page,
            per_page: PER_PAGE,
            last_page: lastPage,
            from: (query.page - 1) * PER_PAGE + 1,
            to: Math.min(total, query.page * PER_PAGE),
            section,
            status: query.status ?? null,
            timezone: 'Asia/Riyadh',
        },
    };
}

function deferred() {
    let resolve, reject;
    const promise = new Promise((yes, no) => {
        resolve = yes;
        reject = no;
    });

    return { promise, resolve, reject };
}

module('Integration | Component | dashboard/statistics', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        const self = this;
        this.calls = [];
        this.transitions = [];
        this.sections = SECTIONS;
        this.summary = (query) => Promise.resolve(summaryFor(query, self.sections));
        this.records = (section, query) => Promise.resolve(recordsFor(section, query));
        this.routeMissing = false;

        class FetchStub extends Service {
            get(path, query) {
                self.calls.push([path, { ...query }]);
                if (path === 'dashboard/statistics') {
                    return self.summary(query);
                }

                return self.records(path.split('/')[2], query);
            }
        }
        this.owner.register('service:fetch', FetchStub);

        // The router service already exists by now, so stub its method rather than the service.
        Object.defineProperty(this.owner.lookup('service:router'), 'transitionTo', {
            configurable: true,
            value: (...args) => {
                self.transitions.push(args);
                if (self.routeMissing) {
                    throw new Error('There is no route named ' + args[0]);
                }
            },
        });

        const captured = captureComponent(this.owner, 'dashboard/statistics', DashboardStatisticsComponent);
        this.component = () => captured.instance;
        this.idle = async () => {
            await waitUntil(() => captured.instance && captured.instance.loadSummary.isIdle && captured.instance.loadRecords.isIdle);
            await settled();
        };
        this.set('now', NOW);
        this.renderStatistics = async () => {
            await render(hbs`<Dashboard::Statistics @now={{this.now}} />`);
            await this.idle();
        };
        this.lastCall = () => this.calls[this.calls.length - 1];
        ZONE = readerTimeZone();
    });

    const text = (selector) => findAll(selector).map((element) => element.textContent.trim().replace(/\s+/g, ' '));

    test('it loads the last 30 days, then the first section history', async function (assert) {
        await this.renderStatistics();

        assert.deepEqual(this.calls, [
            ['dashboard/statistics', { start: '2026-11-08', end: TODAY, timezone: ZONE }],
            ['dashboard/statistics/orders', { start: '2026-11-08', end: TODAY, timezone: ZONE, page: 1, per_page: PER_PAGE }],
        ]);
        assert.dom('[data-test-statistics-period]').hasText(`${formatDay('2026-11-08')} – ${formatDay(TODAY)} · compared with the 30 days before`);
        assert.dom('[data-test-statistics-preset="30d"]').hasAttribute('aria-pressed', 'true').hasClass('is-active');
        assert.dom('[data-test-statistics-preset="7d"]').hasAttribute('aria-pressed', 'false');
        assert.dom('[data-test-statistics-start]').hasValue('2026-11-08').hasAttribute('max', TODAY);
        assert.dom('[data-test-statistics-end]').hasValue(TODAY).hasAttribute('min', '2026-11-08').hasAttribute('max', TODAY);
    });

    test('a tile per section, in order, the first selected', async function (assert) {
        await this.renderStatistics();

        assert.deepEqual(
            findAll('[data-test-statistics-tile]').map((tile) => tile.dataset.testStatisticsTile),
            ['orders', 'payments', 'invoices', 'users']
        );
        assert.dom('[data-test-statistics-tile="orders"]').hasAttribute('aria-pressed', 'true').hasClass('is-selected').hasAttribute('aria-controls', 'sl-stats-panel');
        assert.dom('[data-test-statistics-tile="payments"]').hasAttribute('aria-pressed', 'false');
        assert.dom('[data-test-statistics-tile] [data-test-sparkline]').exists({ count: 4 });
        assert.strictEqual(find('[data-test-statistics-tile="orders"] .sl-spark-line').getAttribute('d').split('L').length, 30, 'a point a day');
    });

    test('each tile: its figure, the change, and a footnote', async function (assert) {
        await this.renderStatistics();
        const tile = (key) => `[data-test-statistics-tile="${key}"]`;

        assert.dom(`${tile('orders')} .sl-stats-tile-label`).hasText('Orders');
        assert.dom(`${tile('orders')} [data-test-statistics-tile-value]`).hasText('28');
        assert
            .dom(`${tile('orders')} [data-test-statistics-tile-delta]`)
            .hasClass('is-up')
            .hasText('+40% vs previous 30 days');
        assert.dom(`${tile('orders')} [data-test-statistics-tile-foot]`).hasText('21 completed · 2 in progress');

        assert.dom(`${tile('payments')} [data-test-statistics-tile-value]`).hasText(formatMoney(1234550, 'USD', { compact: true }));
        assert
            .dom(`${tile('payments')} [data-test-statistics-tile-delta]`)
            .hasClass('is-down')
            .containsText('−17.7%');
        assert.dom(`${tile('payments')} [data-test-statistics-tile-foot]`).hasText('42 transactions · +1 other currency');

        assert.dom(`${tile('invoices')} [data-test-statistics-tile-value]`).hasText(formatMoney(900000, 'USD', { compact: true }));
        assert
            .dom(`${tile('invoices')} [data-test-statistics-tile-delta]`)
            .hasClass('is-flat')
            .containsText('0%');
        assert.dom(`${tile('invoices')} [data-test-statistics-tile-foot]`).hasText(`${formatMoney(500000, 'USD', { compact: true })} outstanding · 2 overdue`);

        assert.dom(`${tile('users')} .sl-stats-tile-label`).hasText('New members');
        assert.dom(`${tile('users')} [data-test-statistics-tile-value]`).hasText('3');
        assert
            .dom(`${tile('users')} [data-test-statistics-tile-delta]`)
            .hasClass('is-none')
            .hasText('n/a no earlier data', 'nothing joined before');
        assert.dom(`${tile('users')} [data-test-statistics-tile-foot]`).hasText('15 members · 9 signed in');
    });

    test('footnotes in the singular and without other currencies', async function (assert) {
        this.sections = {
            payments: { ...SECTIONS.payments, count: 1, other_currencies: [] },
            invoices: { ...SECTIONS.invoices, overdue: null },
        };
        await this.renderStatistics();

        assert.dom('[data-test-statistics-tile="payments"] [data-test-statistics-tile-foot]').hasText('1 transaction');
        assert.dom('[data-test-statistics-tile="invoices"] [data-test-statistics-tile-foot]').hasText(`${formatMoney(500000, 'USD', { compact: true })} outstanding · 0 overdue`);

        this.sections = {
            payments: {
                ...SECTIONS.payments,
                other_currencies: [
                    { currency: 'EUR', amount: 1 },
                    { currency: 'GBP', amount: 2 },
                ],
            },
        };
        await click('[data-test-statistics-refresh]');
        await this.idle();
        assert.dom('[data-test-statistics-tile="payments"] [data-test-statistics-tile-foot]').hasText('42 transactions · +2 other currencies');
    });

    test('orders: the chart, the breakdown, the figures and the history', async function (assert) {
        await this.renderStatistics();

        assert.dom('[data-test-statistics-panel="orders"]').hasAttribute('role', 'region').hasAttribute('aria-label', 'Orders').hasAttribute('id', 'sl-stats-panel');
        assert.dom('[data-test-trend-chart] .sl-card-title').hasText('Orders per day');
        assert.dom('[data-test-trend-chart-subtitle]').doesNotExist();
        assert.dom('[data-test-trend-chart-line]').exists({ count: 2 });
        assert.dom('[data-test-trend-chart-legend]').containsText('Orders created').containsText('Of which completed');

        assert.dom('[data-test-breakdown="segments"] .sl-card-title').hasText('Orders by status');
        assert.dom('[data-test-breakdown-item="completed"] .sl-dot').hasClass('sl-tone-good');
        assert.dom('[data-test-breakdown-item="canceled"] .sl-dot').hasClass('sl-tone-critical');
        assert.dom('[data-test-breakdown="bars"]').doesNotExist('member types are for members only');

        assert.deepEqual(text('[data-test-statistics-facts] .sl-stats-fact'), ['Completion rate 75%', 'Canceled 2', 'Previous period 20']);

        assert.dom('[data-test-history] .sl-card-title').hasText('Order history');
        assert.deepEqual(text('[data-test-history-filter]'), ['All orders 28', 'Pending 3', 'In progress 2', 'Completed 21', 'Canceled 2']);
        assert.dom('[data-test-history-filter="all"]').hasAttribute('aria-pressed', 'true');

        const first = '[data-test-history-row="order_1"]';
        assert.dom(`${first} .sl-cell-id`).hasText('order_1');
        assert.dom(`${first} .sl-cell-person`).hasText('AZ Acme Zone');
        assert.dom(`${first} .sl-cell-place .sl-primary`).hasText('Warehouse 4');
        assert.dom(`${first} .sl-cell-place .sl-secondary`).hasText('12 Harbour Rd');
        assert.dom(`${first} .sl-cell-date`).hasText(formatDate('2026-12-06T09:30:00+03:00'), 'the day the API wrote');
        assert.dom(`${first} .sl-cell-money`).hasText(formatMoney(4550, 'USD'));
        assert.dom(`${first} .sl-status`).hasText('Completed');

        const second = '[data-test-history-row="order_2"]';
        assert.dom(`${second} .sl-cell-person`).hasText('—', 'no customer');
        assert.dom(`${second} .sl-avatar`).doesNotExist();
        assert.dom(`${second} .sl-cell-place .sl-primary`).hasText('9 Quay St', 'the address when there is no place');
        assert.dom(`${second} .sl-cell-place .sl-secondary`).doesNotExist();
        assert.dom(`${second} .sl-cell-date`).hasText('—');
        assert.dom(`${second} .sl-cell-money`).hasText('—');
        assert.dom(`${second} .sl-status .sl-dot`).hasClass('sl-tone-warning');

        assert.dom('[data-test-history-showing]').hasText('Showing 01–08 of 28');
    });

    test('payments: money by day in one currency', async function (assert) {
        await this.renderStatistics();
        await click('[data-test-statistics-tile="payments"]');
        await this.idle();

        assert.deepEqual(this.lastCall(), ['dashboard/statistics/payments', { start: '2026-11-08', end: TODAY, timezone: ZONE, page: 1, per_page: PER_PAGE }]);
        assert.dom('[data-test-statistics-tile="payments"]').hasAttribute('aria-pressed', 'true');
        assert.dom('[data-test-statistics-tile="orders"]').hasAttribute('aria-pressed', 'false');
        assert.dom('[data-test-statistics-panel="payments"]').hasAttribute('aria-label', 'Payments collected');
        assert.dom('[data-test-trend-chart] .sl-card-title').hasText('Collected per day');
        assert.dom('[data-test-trend-chart-subtitle]').hasText('In USD · other currencies are not included');
        assert.dom('[data-test-trend-chart-column]').exists({ count: 30 });
        assert.dom('[data-test-breakdown-item="reversed"] .sl-dot').hasClass('sl-tone-serious');

        assert.deepEqual(text('[data-test-statistics-facts] .sl-stats-fact'), [
            'Transactions 42',
            `Previous period ${formatMoney(1500000, 'USD')}`,
            `Other currencies ${formatMoney(5000, 'EUR')}`,
        ]);

        const row = '[data-test-history-row="txn_1"]';
        assert.dom(`${row} .sl-cell-details .sl-primary`).hasText('Order payment');
        assert.dom(`${row} .sl-cell-details .sl-secondary`).hasText('Visa •••• 4242');
        assert.dom(`${row} .sl-status .sl-dot`).hasClass('sl-tone-good');

        const calls = this.calls.length;
        await click('[data-test-statistics-tile="payments"]');
        await this.idle();
        assert.strictEqual(this.calls.length, calls, 'the selected tile does not reload');
    });

    test('invoices: what is paid, outstanding and overdue', async function (assert) {
        await this.renderStatistics();
        await click('[data-test-statistics-tile="invoices"]');
        await this.idle();

        assert.dom('[data-test-trend-chart] .sl-card-title').hasText('Invoiced per day');
        assert.dom('[data-test-trend-chart-subtitle]').hasText('In USD', 'no other currencies to mention');
        assert.deepEqual(text('[data-test-statistics-facts] .sl-stats-fact'), [
            `Paid ${formatMoney(400000, 'USD')}`,
            `Outstanding ${formatMoney(500000, 'USD')}`,
            `Overdue ${formatMoney(150000, 'USD')} · 2`,
        ]);
        assert.dom('[data-test-statistics-facts] .sl-stats-fact:last-child').hasClass('sl-tone-critical');

        const row = '[data-test-history-row="invoice_1"]';
        assert.dom(`${row} .sl-cell-id`).hasText('INV-0001', 'invoices go by their number');
        assert.dom(`${row} .sl-cell-day`).exists({ count: 2 });
        assert.dom(`${row} .sl-cell-day`).hasText(formatDay('2026-12-15'), 'due first');
        assert.dom(`${row} .sl-cell-money .sl-secondary`).hasText(`${formatMoney(9000, 'USD')} due`);
        assert.dom(`${row} .sl-status .sl-dot`).hasClass('sl-tone-accent');
    });

    test('invoices with nothing overdue and other currencies', async function (assert) {
        this.sections = { invoices: { ...SECTIONS.invoices, overdue: null, other_currencies: [{ currency: 'EUR', amount: 1000 }] } };
        await this.renderStatistics();

        const facts = text('[data-test-statistics-facts] .sl-stats-fact');
        assert.strictEqual(facts[2], `Overdue ${formatMoney(0, 'USD')} · 0`);
        assert.strictEqual(facts[3], `Other currencies ${formatMoney(1000, 'EUR')}`);
        assert.dom('[data-test-statistics-facts] .sl-tone-critical').doesNotExist();
    });

    test('members: by status and by type', async function (assert) {
        await this.renderStatistics();
        await click('[data-test-statistics-tile="users"]');
        await this.idle();

        assert.dom('[data-test-trend-chart] .sl-card-title').hasText('Members joined per day');
        assert.dom('[data-test-breakdown="bars"] .sl-card-title').hasText('Members by type');
        assert.deepEqual(text('[data-test-breakdown="bars"] [data-test-breakdown-item]'), ['User 12', 'Admin 3']);
        assert.deepEqual(text('[data-test-statistics-facts] .sl-stats-fact'), ['All members 15', 'Signed in this period 9', 'Joined in previous period 0']);

        const row = '[data-test-history-row="user_1"]';
        assert.dom(`${row} .sl-avatar`).hasText('NL');
        assert.dom(`${row} .sl-cell-person .sl-secondary`).hasText('nora@acme.test');
        assert.dom(`${row} .sl-cell-text`).hasText('Admin', 'a plain text column');
        assert.deepEqual(
            findAll(`${row} .sl-cell-date`).map((cell) => cell.textContent.trim()),
            [formatDate('2026-12-02T08:00:00+03:00'), 'Never']
        );
    });

    test('members with no types and no statuses', async function (assert) {
        this.sections = { users: { ...SECTIONS.users, types: undefined, statuses: undefined } };
        await this.renderStatistics();

        assert.dom('[data-test-breakdown="bars"]').doesNotExist();
        assert.dom('[data-test-breakdown-item]').doesNotExist();
        assert.deepEqual(text('[data-test-history-filter]'), ['All members 0']);
    });

    test('orders with none in the period', async function (assert) {
        this.sections = { orders: { ...SECTIONS.orders, total: 0, statuses: [] } };
        await this.renderStatistics();

        assert.strictEqual(text('[data-test-statistics-facts] .sl-stats-fact')[0], 'Completion rate —');
    });

    test('a status in the breakdown or the tabs filters the history', async function (assert) {
        await this.renderStatistics();

        await click('[data-test-breakdown-item="completed"] button');
        await this.idle();
        assert.deepEqual(this.lastCall(), ['dashboard/statistics/orders', { start: '2026-11-08', end: TODAY, timezone: ZONE, page: 1, per_page: PER_PAGE, status: 'completed' }]);
        assert.dom('[data-test-breakdown-item="completed"] button').hasAttribute('aria-pressed', 'true');
        assert.dom('[data-test-history-filter="completed"]').hasAttribute('aria-pressed', 'true');
        assert.dom('[data-test-history-filter="all"]').hasAttribute('aria-pressed', 'false');

        await click('[data-test-breakdown-item="completed"] button');
        await this.idle();
        assert.false('status' in this.lastCall()[1], 'picking it again shows everything');

        await click('[data-test-history-filter="pending"]');
        await this.idle();
        assert.strictEqual(this.lastCall()[1].status, 'pending');

        await click('[data-test-history-filter="all"]');
        await this.idle();
        assert.false('status' in this.lastCall()[1]);
    });

    test('paging, and a new filter starts again from the first page', async function (assert) {
        await this.renderStatistics();

        await click('[data-test-history-page="3"]');
        await this.idle();
        assert.strictEqual(this.lastCall()[1].page, 3);
        assert.dom('[data-test-history-showing]').hasText('Showing 17–24 of 28');

        await click('[data-test-history-next]');
        await this.idle();
        assert.strictEqual(this.lastCall()[1].page, 4);

        await click('[data-test-history-filter="pending"]');
        await this.idle();
        assert.strictEqual(this.lastCall()[1].page, 1);
    });

    test('a status filter is dropped with its section', async function (assert) {
        await this.renderStatistics();
        await click('[data-test-history-filter="pending"]');
        await this.idle();

        await click('[data-test-statistics-tile="payments"]');
        await this.idle();
        assert.false('status' in this.lastCall()[1]);
        assert.dom('[data-test-history-filter="all"]').hasAttribute('aria-pressed', 'true');
    });

    test('a row opens its record', async function (assert) {
        await this.renderStatistics();
        await click('[data-test-history-row="order_1"]');
        assert.deepEqual(this.transitions, [['console.fleet-ops.operations.orders.index.details', 'order_1']]);

        await click('[data-test-statistics-tile="users"]');
        await this.idle();
        await click('[data-test-history-row="user_1"]');
        assert.deepEqual(this.transitions[1], ['console.iam.users.index', { queryParams: { view_user: 'user_1' } }], 'members open in the users list');
    });

    test('a row whose extension is not installed does nothing', async function (assert) {
        this.routeMissing = true;
        await this.renderStatistics();

        await click('[data-test-history-row="order_1"]');
        assert.strictEqual(this.transitions.length, 1, 'tried');
        assert.dom('[data-test-dashboard-statistics]').exists('and carried on');
    });

    test('presets change the period', async function (assert) {
        await this.renderStatistics();

        await click('[data-test-statistics-preset="7d"]');
        await this.idle();
        assert.deepEqual(this.calls.find(([path, query]) => path === 'dashboard/statistics' && query.start === '2026-12-01')?.[1], { start: '2026-12-01', end: TODAY, timezone: ZONE });
        assert.dom('[data-test-statistics-preset="7d"]').hasAttribute('aria-pressed', 'true');
        assert.dom('[data-test-statistics-preset="30d"]').hasAttribute('aria-pressed', 'false');
        assert.dom('[data-test-statistics-period]').containsText('compared with the 7 days before');
        assert.dom('[data-test-statistics-tile="orders"] [data-test-statistics-tile-delta]').containsText('vs previous 7 days');
        assert.strictEqual(this.lastCall()[0], 'dashboard/statistics/orders', 'the history follows');
        assert.strictEqual(this.lastCall()[1].start, '2026-12-01');
    });

    test('a year is charted by week', async function (assert) {
        await this.renderStatistics();
        await click('[data-test-statistics-preset="12m"]');
        await this.idle();

        assert.dom('[data-test-statistics-start]').hasValue(shiftDay(TODAY, -363), '52 whole weeks');
        assert.dom('[data-test-trend-chart] .sl-card-title').hasText('Orders per week');
        assert.strictEqual(find('[data-test-statistics-tile="orders"] .sl-spark-line').getAttribute('d').split('L').length, 52, 'the tile trend is by week too');
        assert.dom('[data-test-trend-chart-subtitle]').hasText('by week');

        await click('[data-test-statistics-tile="payments"]');
        await this.idle();
        assert.dom('[data-test-trend-chart] .sl-card-title').hasText('Collected per week');
        assert.dom('[data-test-trend-chart-subtitle]').hasText('In USD · other currencies are not included · by week');
        assert.dom('[data-test-trend-chart-column]').exists({ count: 52 });
    });

    test('custom dates', async function (assert) {
        await this.renderStatistics();

        await fillIn('[data-test-statistics-start]', '2026-12-01');
        await this.idle();
        assert.deepEqual(this.calls.findLast(([path]) => path === 'dashboard/statistics')[1], { start: '2026-12-01', end: TODAY, timezone: ZONE });
        assert.dom('[data-test-statistics-preset].is-active').doesNotExist('no preset matches a custom period');
        assert.dom('[data-test-statistics-period]').containsText('compared with the 7 days before');

        await fillIn('[data-test-statistics-end]', '2026-11-20');
        await this.idle();
        assert.dom('[data-test-statistics-start]').hasValue('2026-11-20', 'days the wrong way round are swapped');
        assert.dom('[data-test-statistics-end]').hasValue('2026-12-01');

        await fillIn('[data-test-statistics-end]', '2027-01-15');
        await this.idle();
        assert.dom('[data-test-statistics-end]').hasValue(TODAY, 'not after today');

        await fillIn('[data-test-statistics-start]', '2024-01-01');
        await this.idle();
        assert.dom('[data-test-statistics-start]').hasValue(shiftDay(TODAY, -365), 'at most 366 days');

        await fillIn('[data-test-statistics-end]', TODAY);
        await fillIn('[data-test-statistics-start]', TODAY);
        await this.idle();
        assert.dom('[data-test-statistics-tile="orders"] [data-test-statistics-tile-delta]').containsText('vs previous 1 day');
    });

    test('a cleared date puts the period back', async function (assert) {
        await this.renderStatistics();
        const calls = this.calls.length;

        await fillIn('[data-test-statistics-start]', '');
        assert.dom('[data-test-statistics-start]').hasValue('2026-11-08');
        await fillIn('[data-test-statistics-end]', '');
        assert.dom('[data-test-statistics-end]').hasValue(TODAY);
        assert.strictEqual(this.calls.length, calls, 'nothing is fetched');
    });

    test('a period wholly in the future becomes today', async function (assert) {
        await this.renderStatistics();

        assert.true(this.component().useDates('2027-01-10', '2027-01-05'));
        await this.idle();
        assert.dom('[data-test-statistics-start]').hasValue(TODAY);
        assert.dom('[data-test-statistics-end]').hasValue(TODAY);
        assert.false(this.component().useDates(null, TODAY), 'not a day');
    });

    test('today is the real day without @now', async function (assert) {
        this.set('now', undefined);
        await this.renderStatistics();

        const today = new Date();
        const pad = (number) => String(number).padStart(2, '0');
        assert.strictEqual(this.calls[0][1].end, `${today.getFullYear()}-${pad(today.getMonth() + 1)}-${pad(today.getDate())}`);
    });

    test('placeholders until the first figures arrive', async function (assert) {
        const pending = deferred();
        this.summary = () => pending.promise;
        await render(hbs`<Dashboard::Statistics @now={{this.now}} />`);

        assert.dom('[data-test-statistics-loading]').hasAttribute('aria-busy', 'true');
        assert.dom('[data-test-statistics-loading] .is-placeholder').exists({ count: 4 });
        assert.dom('[data-test-statistics-tile]').doesNotExist();

        pending.resolve(summaryFor({ start: '2026-11-08', end: TODAY, timezone: ZONE }, SECTIONS));
        await this.idle();
        assert.dom('[data-test-statistics-loading]').doesNotExist();
        assert.dom('[data-test-statistics-tile]').exists({ count: 4 });
    });

    test('a refresh keeps the figures on screen, dimmed, and the selection', async function (assert) {
        await this.renderStatistics();
        await click('[data-test-statistics-tile="invoices"]');
        await this.idle();

        const pending = deferred();
        this.summary = () => pending.promise;
        click('[data-test-statistics-refresh]');
        await waitUntil(() => find('.sl-stats.is-refreshing'));
        assert.dom('[data-test-statistics-tile]').exists({ count: 4 }, 'still shown');
        assert.dom('[data-test-statistics-refresh] svg').hasClass('fa-spin');

        pending.resolve(summaryFor({ start: '2026-11-08', end: TODAY, timezone: ZONE }, SECTIONS));
        await this.idle();
        assert.dom('.sl-stats').doesNotHaveClass('is-refreshing');
        assert.dom('[data-test-statistics-tile="invoices"]').hasAttribute('aria-pressed', 'true', 'the same section stays selected');
        assert.strictEqual(this.lastCall()[0], 'dashboard/statistics/invoices');
    });

    test('a section that is no longer sent gives way to the first one left', async function (assert) {
        await this.renderStatistics();
        await click('[data-test-statistics-tile="payments"]');
        await click('[data-test-history-filter="success"]');
        await this.idle();

        this.sections = { invoices: SECTIONS.invoices, users: SECTIONS.users };
        await click('[data-test-statistics-refresh]');
        await this.idle();

        assert.deepEqual(
            findAll('[data-test-statistics-tile]').map((tile) => tile.dataset.testStatisticsTile),
            ['invoices', 'users']
        );
        assert.dom('[data-test-statistics-tile="invoices"]').hasAttribute('aria-pressed', 'true');
        assert.deepEqual(this.lastCall(), ['dashboard/statistics/invoices', { start: '2026-11-08', end: TODAY, timezone: ZONE, page: 1, per_page: PER_PAGE }], 'and its filter is dropped');
    });

    test('only the sections the user may see', async function (assert) {
        this.sections = { users: SECTIONS.users };
        await this.renderStatistics();

        assert.dom('[data-test-statistics-tile]').exists({ count: 1 });
        assert.dom('[data-test-statistics-panel="users"]').exists();
        assert.strictEqual(this.lastCall()[0], 'dashboard/statistics/users');
    });

    test('nothing at all for a user who may see no section', async function (assert) {
        this.sections = {};
        await this.renderStatistics();

        assert.dom('[data-test-dashboard-statistics]').doesNotExist();
        assert.strictEqual(this.calls.length, 1, 'no history is asked for');
    });

    test('a summary that fails says so and can be tried again', async function (assert) {
        this.summary = () => Promise.reject(new Error('The statistics service is unavailable.'));
        await this.renderStatistics();

        assert.dom('[data-test-statistics-error]').hasAttribute('role', 'alert').containsText('The statistics service is unavailable.');
        assert.dom('[data-test-statistics-tile]').doesNotExist();
        assert.strictEqual(this.calls.length, 1);

        this.summary = (query) => Promise.resolve(summaryFor(query, SECTIONS));
        await click('[data-test-statistics-error] button');
        await this.idle();
        assert.dom('[data-test-statistics-error]').doesNotExist();
        assert.dom('[data-test-statistics-tile]').exists({ count: 4 });
    });

    test('a failure without a message, after figures were shown', async function (assert) {
        await this.renderStatistics();

        this.summary = () => Promise.reject({});
        await click('[data-test-statistics-refresh]');
        await this.idle();

        assert.dom('[data-test-statistics-error]').containsText('Unable to load the statistics.');
        assert.dom('[data-test-statistics-tile]').exists({ count: 4 }, 'the earlier figures stay');
    });

    test('a history that fails says so and can be tried again', async function (assert) {
        this.records = () => Promise.reject(new Error('Records are unavailable.'));
        await this.renderStatistics();

        assert.dom('[data-test-history-error]').containsText('Records are unavailable.');
        assert.dom('[data-test-statistics-tile]').exists({ count: 4 }, 'the figures are still shown');

        this.records = () => Promise.reject(null);
        await click('[data-test-history-error] button');
        await this.idle();
        assert.dom('[data-test-history-error]').containsText('Unable to load the records.');

        this.records = (section, query) => Promise.resolve(recordsFor(section, query));
        await click('[data-test-history-error] button');
        await this.idle();
        assert.dom('[data-test-history-error]').doesNotExist();
        assert.dom('[data-test-history-row]').exists({ count: 2 });
    });

    test('the history of the previous section is not shown under the next', async function (assert) {
        await this.renderStatistics();

        const pending = deferred();
        this.records = () => pending.promise;
        await click('[data-test-statistics-tile="payments"]');

        assert.dom('[data-test-history-row="order_1"]').doesNotExist('the order rows are gone at once');
        assert.dom('[data-test-history] .sl-history-message[aria-busy="true"]').exists();

        pending.resolve(recordsFor('payments', { page: 1 }));
        await this.idle();
        assert.dom('[data-test-history-row="txn_1"]').exists();
    });
});
