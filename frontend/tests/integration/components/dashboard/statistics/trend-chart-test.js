import { module, test } from 'qunit';
import { setupRenderingTest } from '@summit_logistics/console/tests/helpers';
import { click, find, findAll, focus, blur, render, triggerEvent, triggerKeyEvent } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import DashboardStatisticsTrendChartComponent from '@summit_logistics/console/components/dashboard/statistics/trend-chart';
import { captureComponent } from '@summit_logistics/console/tests/helpers/capture-component';
import { formatDay, formatMonth } from '@summit_logistics/console/utils/dashboard-statistics';

const LABELS = ['2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04', '2026-12-05', '2026-12-06', '2026-12-07'];
const LINES = [
    { key: 'created', label: 'Orders created', kind: 'line', color: 'series-1', values: [4, 8, 2, 0, 6, 10, 9] },
    { key: 'completed', label: 'Of which completed', kind: 'line', color: 'series-2', values: [3, 5, 2, 0, 4, 7, 8] },
];
const COLUMN = [{ key: 'collected', label: 'Collected', kind: 'column', color: 'series-1', values: [4550, 0, 1200, 0, 0, 900, 300] }];

const money = (major, digits) => new Intl.NumberFormat(undefined, { style: 'currency', currency: 'USD', minimumFractionDigits: digits, maximumFractionDigits: digits }).format(major);

module('Integration | Component | dashboard/statistics/trend-chart', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        this.set('labels', LABELS);
        this.set('series', LINES);
        this.set('format', 'number');
        this.set('currency', null);
        this.set('weekly', false);
        this.set('subtitle', null);
    });

    const renderChart = () =>
        render(
            hbs`<Dashboard::Statistics::TrendChart @title="Orders per day" @subtitle={{this.subtitle}} @labels={{this.labels}} @days={{this.days}} @weekly={{this.weekly}} @series={{this.series}} @format={{this.format}} @currency={{this.currency}} />`
        );

    test('two series are lines with a legend carrying their totals', async function (assert) {
        await renderChart();

        assert.dom('.sl-card-title').hasText('Orders per day');
        assert.dom('[data-test-trend-chart-subtitle]').doesNotExist();
        assert.dom('[data-test-trend-chart-line]').exists({ count: 2 });
        assert.dom('svg.is-glowing.sl-c-series-2').exists('each line glows in its own svg');
        assert.dom('.sl-chart-area').exists({ count: 1 }, 'only the first line is filled, so fills never mix');
        assert.dom('.sl-chart-area').hasClass('sl-c-series-1');
        assert.dom('[data-test-trend-chart-column]').doesNotExist();
        assert.dom('[data-test-trend-chart-legend] li').exists({ count: 2 });
        assert.dom('[data-test-trend-chart-legend] li:first-child').containsText('Orders created').containsText('39');
        assert.dom('[data-test-trend-chart-legend] li:last-child').containsText('29');
    });

    test('by month, with a control of the page beside the table button', async function (assert) {
        this.set('labels', ['2026-10-01', '2026-11-01', '2026-12-01']);
        this.set('series', [{ key: 'created', label: 'New', kind: 'column', color: 'series-1', values: [1, 0, 2] }]);
        await render(
            hbs`<Dashboard::Statistics::TrendChart @title="New per month" @unit="month" @labels={{this.labels}} @series={{this.series}} @format="number"><b data-test-control></b></Dashboard::Statistics::TrendChart>`
        );

        assert.dom('.sl-chart-tools [data-test-control]').exists();
        assert.deepEqual(
            findAll('.sl-chart-x span').map((tick) => tick.textContent.trim()),
            ['2026-10-01', '2026-11-01', '2026-12-01'].map((day) => formatMonth(day, { short: true }))
        );
        assert.dom('[data-test-trend-chart-plot]').hasAttribute('aria-label', /read each month\.$/);

        await triggerKeyEvent('[data-test-trend-chart-plot]', 'keydown', 'End');
        assert.dom('[data-test-trend-chart-tooltip]').containsText(formatMonth('2026-12-01')).containsText('2');

        await click('[data-test-trend-chart-toggle]');
        assert.dom('[data-test-trend-chart-table] thead th').hasText('Month');
        assert.dom('[data-test-trend-chart-table] tbody th').hasText(formatMonth('2026-10-01'));
    });

    test('the axes: a rounded scale and a few day labels', async function (assert) {
        await renderChart();

        assert.deepEqual(
            findAll('.sl-chart-y span').map((tick) => tick.textContent.trim()),
            ['0', '2.5', '5', '7.5', '10'].map((label) => new Intl.NumberFormat().format(Number(label))),
            'a top of 10 in quarters'
        );
        assert.dom('.sl-chart-grid.is-base').exists({ count: 1 });
        assert.dom('.sl-chart-y span:last-child').hasAttribute('style', 'bottom: 100%');

        const xTicks = findAll('.sl-chart-x span');
        assert.strictEqual(xTicks.length, 7, 'every day of a week is labelled');
        assert
            .dom(xTicks[0])
            .hasClass('is-start')
            .hasText(formatDay('2026-12-01', { short: true }));
        assert.dom(xTicks[6]).hasClass('is-end');
        assert.dom(xTicks[3]).doesNotHaveClass('is-start').doesNotHaveClass('is-end');
        assert.deepEqual(
            xTicks.map((tick) => tick.classList.contains('is-minor')),
            [false, true, true, false, true, true, false],
            'the first, middle and last stay on narrow screens'
        );
    });

    test('the first line is drawn through the middle of each day', async function (assert) {
        await renderChart();

        const path = find('[data-test-trend-chart-line]').getAttribute('d');
        assert.true(path.startsWith('M71.4 600.0 L214.3 200.0'), path);
        assert.true(path.endsWith('L928.6 100.0'), path);
        assert.true(find('.sl-chart-area').getAttribute('d').endsWith('L928.6 1000 L71.4 1000 Z'), 'the fill closes along the base');
    });

    test('a money column series', async function (assert) {
        this.set('series', COLUMN);
        this.set('format', 'money');
        this.set('currency', 'USD');
        this.set('subtitle', 'In USD');
        await renderChart();

        assert.dom('[data-test-trend-chart-subtitle]').hasText('In USD');
        assert.dom('[data-test-trend-chart-column]').exists({ count: 7 });
        assert.dom('[data-test-trend-chart-line]').doesNotExist();
        assert.dom('[data-test-trend-chart-legend]').doesNotExist('a single series is named by the title');
        assert.dom('[data-test-trend-chart-column]').hasAttribute('style', `height: ${(4550 / 8000) * 100}%`);
        assert.deepEqual(
            findAll('.sl-chart-y span').map((tick) => tick.textContent.trim()),
            [0, 20, 40, 60, 80].map((major) => money(major, 0)),
            'whole dollars on the axis'
        );
    });

    test('axis steps keep their cents when they have them', async function (assert) {
        this.set('series', [{ ...COLUMN[0], values: [900, 0, 0, 0, 0, 0, 0] }]);
        this.set('format', 'money');
        this.set('currency', 'USD');
        await renderChart();

        assert.deepEqual(
            findAll('.sl-chart-y span').map((tick) => tick.textContent.trim()),
            [money(0, 0), money(2.5, 2), money(5, 0), money(7.5, 2), money(10, 0)],
            '$2.50, not $2.5'
        );
    });

    test('large, currency-less and unknown-currency money axes', async function (assert) {
        const captured = captureComponent(this.owner, 'dashboard/statistics/trend-chart', DashboardStatisticsTrendChartComponent);
        this.set('format', 'money');
        this.set('currency', 'USD');
        await renderChart();
        const chart = captured.instance;

        assert.strictEqual(
            chart.axisLabel(2500000),
            new Intl.NumberFormat(undefined, { style: 'currency', currency: 'USD', notation: 'compact', minimumFractionDigits: 0, maximumFractionDigits: 0 }).format(25000)
        );

        this.set('currency', null);
        assert.strictEqual(chart.axisLabel(250), new Intl.NumberFormat(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(2.5), 'no currency: a number');

        this.set('currency', 'not-a-code');
        assert.strictEqual(chart.axisLabel(250), new Intl.NumberFormat().format(2.5), 'an invalid code falls back to a number');
    });

    test('nothing in the period', async function (assert) {
        this.set('series', [{ ...COLUMN[0], values: [0, 0, 0, 0, 0, 0, 0] }]);
        await renderChart();

        assert.dom('.sl-chart-empty').hasText('Nothing in this period');
        assert.deepEqual(
            findAll('.sl-chart-y span').map((tick) => tick.textContent.trim()),
            ['0', '1', '2', '3', '4'],
            'an axis all the same'
        );
    });

    test('no series at all', async function (assert) {
        this.set('series', null);
        this.set('labels', null);
        await renderChart();

        assert.dom('.sl-chart-empty').exists();
        assert.dom('[data-test-trend-chart-line]').doesNotExist();
        assert.dom('[data-test-trend-chart-column]').doesNotExist();
        assert.dom('.sl-chart-x span').doesNotExist();

        await focus('[data-test-trend-chart-plot]');
        await triggerKeyEvent('[data-test-trend-chart-plot]', 'keydown', 'ArrowLeft');
        await triggerEvent('[data-test-trend-chart-plot]', 'pointermove', { clientX: 10 });
        assert.dom('[data-test-trend-chart-tooltip]').doesNotExist('there is no day to read');
    });

    test('focusing the plot reads the last day, and the arrow keys move along it', async function (assert) {
        await renderChart();
        const plot = '[data-test-trend-chart-plot]';

        assert.dom(plot).hasAttribute('tabindex', '0').hasAttribute('aria-label', 'Orders per day. Use the left and right arrow keys to read each day.');

        await focus(plot);
        assert.dom('[data-test-trend-chart-tooltip]').hasAttribute('role', 'status').containsText(formatDay('2026-12-07'));
        assert.dom('[data-test-trend-chart-tooltip]').hasClass('is-right', 'near the right edge the tooltip opens leftwards');
        assert.dom('.sl-chart-tooltip-row').exists({ count: 2 });
        assert.dom('.sl-chart-tooltip-row strong').hasText('9', 'the first series at the last day');
        assert.dom('.sl-chart-marker').exists({ count: 2 });
        assert.dom('.sl-chart-crosshair').exists();

        await triggerKeyEvent(plot, 'keydown', 'ArrowLeft');
        assert.dom('[data-test-trend-chart-tooltip]').containsText(formatDay('2026-12-06'));

        await triggerKeyEvent(plot, 'keydown', 'Home');
        assert.dom('[data-test-trend-chart-tooltip]').containsText(formatDay('2026-12-01')).doesNotHaveClass('is-right');

        await triggerKeyEvent(plot, 'keydown', 'ArrowLeft');
        assert.dom('[data-test-trend-chart-tooltip]').containsText(formatDay('2026-12-01'), 'it stops at the first day');

        await triggerKeyEvent(plot, 'keydown', 'ArrowRight');
        assert.dom('[data-test-trend-chart-tooltip]').containsText(formatDay('2026-12-02'));

        await triggerKeyEvent(plot, 'keydown', 'End');
        assert.dom('[data-test-trend-chart-tooltip]').containsText(formatDay('2026-12-07'));

        await triggerKeyEvent(plot, 'keydown', 'Enter');
        assert.dom('[data-test-trend-chart-tooltip]').containsText(formatDay('2026-12-07'), 'other keys are ignored');

        await blur(plot);
        assert.dom('[data-test-trend-chart-tooltip]').doesNotExist();
    });

    test('pointing at the plot reads the day under the pointer', async function (assert) {
        this.set('series', COLUMN);
        this.set('format', 'money');
        this.set('currency', 'USD');
        await renderChart();
        const plot = find('[data-test-trend-chart-plot]');
        const rect = plot.getBoundingClientRect();

        await triggerEvent(plot, 'pointermove', { clientX: rect.left + rect.width * 0.05 });
        assert
            .dom('[data-test-trend-chart-tooltip]')
            .containsText(formatDay('2026-12-01'))
            .containsText(new Intl.NumberFormat(undefined, { style: 'currency', currency: 'USD' }).format(45.5));
        assert.dom('[data-test-trend-chart-column].is-hovered').exists({ count: 1 });
        assert.dom('.sl-chart-marker').doesNotExist('columns need no marker');

        await triggerEvent(plot, 'pointermove', { clientX: rect.right + 50 });
        assert.dom('[data-test-trend-chart-tooltip]').containsText(formatDay('2026-12-07'), 'past the edge is the last day');

        await triggerEvent(plot, 'pointermove', { clientX: rect.left - 50 });
        assert.dom('[data-test-trend-chart-tooltip]').containsText(formatDay('2026-12-01'), 'before the edge is the first day');

        await triggerEvent(plot, 'pointerleave');
        assert.dom('[data-test-trend-chart-tooltip]').doesNotExist();
    });

    test('a plot with no width ignores the pointer', async function (assert) {
        const captured = captureComponent(this.owner, 'dashboard/statistics/trend-chart', DashboardStatisticsTrendChartComponent);
        await renderChart();

        captured.instance.track({ clientX: 5, currentTarget: { getBoundingClientRect: () => ({ left: 0, width: 0 }) } });
        assert.strictEqual(captured.instance.hoverIndex, null);
    });

    test('the table view lists the same numbers', async function (assert) {
        await renderChart();

        await click('[data-test-trend-chart-toggle]');
        assert.dom('[data-test-trend-chart-toggle]').hasAttribute('aria-pressed', 'true').hasText('Chart');
        assert.dom('[data-test-trend-chart-plot]').doesNotExist();
        assert.dom('[data-test-trend-chart-table] thead th').exists({ count: 3 });
        assert.dom('[data-test-trend-chart-table] thead th:first-child').hasText('Day');
        assert.dom('[data-test-trend-chart-table] tbody tr').exists({ count: 7 });
        assert.dom('[data-test-trend-chart-table] tbody tr:last-child th').hasText(formatDay('2026-12-07'));
        assert.dom('[data-test-trend-chart-table] tbody tr:last-child td:last-child').hasText('8');

        await click('[data-test-trend-chart-toggle]');
        assert.dom('[data-test-trend-chart-toggle]').hasAttribute('aria-pressed', 'false').hasText('Table');
        assert.dom('[data-test-trend-chart-plot]').exists();
    });

    test('weekly points are read as weeks', async function (assert) {
        this.set('weekly', true);
        await renderChart();

        assert.dom('[data-test-trend-chart-plot]').hasAttribute('aria-label', 'Orders per day. Use the left and right arrow keys to read each week.');
        await focus('[data-test-trend-chart-plot]');
        assert.dom('.sl-chart-tooltip-title').hasText(`Week of ${formatDay('2026-12-07')}`);

        await click('[data-test-trend-chart-toggle]');
        assert.dom('[data-test-trend-chart-table] thead th:first-child').hasText('Week');
    });

    test('a short first week says how short', async function (assert) {
        this.set('weekly', true);
        this.set('days', [3, 7, 7, 7, 7, 7, 7]);
        await renderChart();

        await focus('[data-test-trend-chart-plot]');
        await triggerKeyEvent('[data-test-trend-chart-plot]', 'keydown', 'Home');
        assert.dom('.sl-chart-tooltip-title').hasText(`Week of ${formatDay('2026-12-01')} (3 days)`);
        await triggerKeyEvent('[data-test-trend-chart-plot]', 'keydown', 'ArrowRight');
        assert.dom('.sl-chart-tooltip-title').hasText(`Week of ${formatDay('2026-12-02')}`, 'whole weeks need no note');

        this.set('days', [1, 7, 7, 7, 7, 7, 7]);
        await click('[data-test-trend-chart-toggle]');
        assert.dom('[data-test-trend-chart-table] tbody tr:first-child th').hasText(`Week of ${formatDay('2026-12-01')} (1 day)`);
    });

    test('a single day has no start or end edge', async function (assert) {
        this.set('labels', ['2026-12-07']);
        this.set('series', [{ ...COLUMN[0], values: [10] }]);
        await renderChart();

        assert.dom('.sl-chart-x span').exists({ count: 1 }).doesNotHaveClass('is-start').doesNotHaveClass('is-end').hasAttribute('style', 'left: 50%');
    });
});
