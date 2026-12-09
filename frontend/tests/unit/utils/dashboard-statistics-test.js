import { module, test } from 'qunit';
import {
    DAILY_LIMIT,
    EMPTY,
    MAX_DAYS,
    PRESETS,
    SECTIONS,
    SECTION_ORDER,
    TONES,
    bucketSeries,
    currencyDecimals,
    daysBetween,
    formatDate,
    formatDay,
    formatDelta,
    formatMoney,
    formatMonth,
    formatNumber,
    initials,
    isoDay,
    majorUnits,
    niceScale,
    shiftDay,
    tickIndexes,
} from '@summit_logistics/console/utils/dashboard-statistics';

const number = (value, options) => new Intl.NumberFormat(undefined, options).format(value);
const DAY = { day: 'numeric', month: 'short', year: 'numeric' };

module('Unit | Utility | dashboard-statistics', function () {
    module('configuration', function () {
        test('every section in the order has its settings and its tones', function (assert) {
            assert.deepEqual(SECTION_ORDER, ['orders', 'payments', 'invoices', 'users']);

            for (const key of SECTION_ORDER) {
                const section = SECTIONS[key];
                assert.strictEqual(section.key, key, `${key} is keyed by its own name`);
                assert.ok(section.series.length >= 1, `${key} charts at least one series`);
                assert.ok(
                    section.columns.some((column) => column.type === 'status'),
                    `${key} history shows a status`
                );
                assert.ok(section.route.name, `${key} rows open somewhere`);
                assert.ok(TONES[key], `${key} statuses have tones`);
            }
        });

        test('the presets fit within the longest period the API accepts', function (assert) {
            assert.ok(PRESETS.every((preset) => preset.days <= MAX_DAYS));
            assert.ok(
                PRESETS.some((preset) => preset.days > DAILY_LIMIT),
                'at least one preset is charted by week'
            );
            assert.true(
                PRESETS.filter((preset) => preset.days > DAILY_LIMIT).every((preset) => preset.days % 7 === 0),
                'and it is whole weeks'
            );
        });
    });

    module('money and numbers', function () {
        test('currencyDecimals follows the currency', function (assert) {
            assert.strictEqual(currencyDecimals('USD'), 2);
            assert.strictEqual(currencyDecimals('JPY'), 0);
            assert.strictEqual(currencyDecimals('KWD'), 3);
            assert.strictEqual(currencyDecimals(null), 2, 'no currency');
            assert.strictEqual(currencyDecimals('not-a-code'), 2, 'an invalid code');
        });

        test('majorUnits divides by the currency minor unit', function (assert) {
            assert.strictEqual(majorUnits(1999, 'USD'), 19.99);
            assert.strictEqual(majorUnits(500, 'JPY'), 500);
            assert.strictEqual(majorUnits(1234, 'KWD'), 1.234);
        });

        test('formatNumber writes counts, compactly from ten thousand', function (assert) {
            assert.strictEqual(formatNumber(1284), number(1284, { maximumFractionDigits: 2 }));
            assert.strictEqual(formatNumber(1284, { locale: 'en-US' }), '1,284');
            assert.strictEqual(formatNumber(9999, { compact: true, locale: 'en-US' }), '9,999', 'below ten thousand stays whole');
            assert.strictEqual(formatNumber(12900, { compact: true, locale: 'en-US' }), '12.9K');
            assert.strictEqual(formatNumber(-12900, { compact: true, locale: 'en-US' }), '-12.9K');
            assert.strictEqual(formatNumber(0), number(0));
        });

        test('formatNumber shows a dash for nothing', function (assert) {
            assert.strictEqual(formatNumber(null), EMPTY);
            assert.strictEqual(formatNumber(undefined), EMPTY);
            assert.strictEqual(formatNumber('abc'), EMPTY);
        });

        test('formatMoney writes minor units in the currency', function (assert) {
            assert.strictEqual(formatMoney(123450, 'USD', { locale: 'en-US' }), '$1,234.50');
            assert.strictEqual(formatMoney(0, 'USD', { locale: 'en-US' }), '$0.00');
            assert.strictEqual(formatMoney(500, 'JPY', { locale: 'en-US' }), '¥500');
            assert.strictEqual(formatMoney(1290000, 'USD', { compact: true, locale: 'en-US' }), '$12.9K');
            assert.strictEqual(formatMoney(999999, 'USD', { compact: true, locale: 'en-US' }), '$9,999.99', 'below ten thousand stays exact');
            assert.strictEqual(formatMoney('4550', 'USD', { locale: 'en-US' }), '$45.50', 'a numeric string');
        });

        test('formatMoney without a usable currency', function (assert) {
            assert.strictEqual(formatMoney(1999, null, { locale: 'en-US' }), '19.99', 'no currency: a plain number');
            assert.strictEqual(formatMoney(1999, 'not-a-code'), 'not-a-code 19.99', 'an invalid code is written before the amount');
            assert.strictEqual(formatMoney(null, 'USD'), EMPTY);
            assert.strictEqual(formatMoney('abc', 'USD'), EMPTY);
        });

        test('formatDelta signs the change', function (assert) {
            assert.strictEqual(formatDelta(12.5), `+${number(12.5)}%`);
            assert.strictEqual(formatDelta(-4), '−4%', 'a true minus sign');
            assert.strictEqual(formatDelta(0), '0%');
            assert.strictEqual(formatDelta(1234.5), `+${number(1234.5, { maximumFractionDigits: 1 })}%`);
            assert.strictEqual(formatDelta(null), null, 'nothing to compare with');
            assert.strictEqual(formatDelta(undefined), null);
        });
    });

    module('dates', function () {
        test('formatDate shows the day the API wrote, without converting it', function (assert) {
            assert.strictEqual(formatDate('2026-12-07T01:30:00+03:00'), formatDay('2026-12-07'), 'Dec 7 where it happened, though still Dec 6 in UTC');
            assert.strictEqual(formatDate('2026-12-06T21:30:00-05:00'), formatDay('2026-12-06'), 'Dec 6 where it happened, though already Dec 7 in UTC');
            assert.strictEqual(formatDate('2026-12-07T09:05:00Z'), formatDay('2026-12-07'));
            assert.strictEqual(formatDate('2026-12-07 09:05:00'), formatDay('2026-12-07'), 'a database time');
            assert.strictEqual(formatDate('2026-12-07'), formatDay('2026-12-07'), 'a bare day');
        });

        test('formatDate returns null for nothing', function (assert) {
            assert.strictEqual(formatDate(null), null);
            assert.strictEqual(formatDate(undefined), null);
            assert.strictEqual(formatDate(''), null);
            assert.strictEqual(formatDate('not a date'), null);
            assert.strictEqual(formatDate('2026-12-0712:00'), null, 'digits run on');
            assert.strictEqual(formatDate('2026-13-45T00:00:00Z'), null, 'no such day');
        });

        test('formatMonth writes the month of a calendar day whatever the browser zone', function (assert) {
            const month = (options) => new Intl.DateTimeFormat(undefined, { ...options, timeZone: 'UTC' }).format(new Date('2026-12-01T00:00:00Z'));

            assert.strictEqual(formatMonth('2026-12-01'), month({ month: 'long', year: 'numeric' }));
            assert.strictEqual(formatMonth('2026-12-01', { short: true }), month({ month: 'short' }));
            assert.strictEqual(formatMonth(null), null);
            assert.strictEqual(formatMonth('someday'), null);
        });

        test('formatDay writes a calendar day whatever the browser zone', function (assert) {
            const utc = (day) => new Date(`${day}T00:00:00Z`);

            assert.strictEqual(formatDay('2026-12-07'), new Intl.DateTimeFormat(undefined, { ...DAY, timeZone: 'UTC' }).format(utc('2026-12-07')));
            assert.strictEqual(formatDay('2026-12-07', { short: true }), new Intl.DateTimeFormat(undefined, { day: 'numeric', month: 'short', timeZone: 'UTC' }).format(utc('2026-12-07')));
            assert.strictEqual(formatDay('2026-12-07 23:59:59'), formatDay('2026-12-07'), 'a time after the day is ignored');
            assert.strictEqual(formatDay(null), null);
            assert.strictEqual(formatDay('someday'), null);
        });

        test('isoDay is the local calendar day', function (assert) {
            assert.strictEqual(isoDay(new Date(2026, 0, 5, 23, 59)), '2026-01-05');
            assert.strictEqual(isoDay(new Date(2026, 11, 31, 0, 0)), '2026-12-31');
        });

        test('shiftDay moves across months, years and leap days', function (assert) {
            assert.strictEqual(shiftDay('2026-03-01', -1), '2026-02-28');
            assert.strictEqual(shiftDay('2028-02-28', 1), '2028-02-29');
            assert.strictEqual(shiftDay('2026-12-31', 1), '2027-01-01');
            assert.strictEqual(shiftDay('2026-12-07', -29), '2026-11-08');
        });

        test('daysBetween counts both ends', function (assert) {
            assert.strictEqual(daysBetween('2026-12-01', '2026-12-07'), 7);
            assert.strictEqual(daysBetween('2026-12-07', '2026-12-07'), 1);
            assert.strictEqual(daysBetween('2026-03-01', '2026-03-31'), 31, 'a month with a clock change');
            assert.strictEqual(daysBetween('2028-01-01', '2028-12-31'), 366, 'a leap year');
        });
    });

    module('initials', function () {
        test('first and last word, or the first two letters', function (assert) {
            assert.strictEqual(initials('Acme Zone'), 'AZ');
            assert.strictEqual(initials('Mary Jane Watson'), 'MW');
            assert.strictEqual(initials('Nora'), 'NO');
            assert.strictEqual(initials('jean-luc picard'), 'JP', 'punctuation separates words');
            assert.strictEqual(initials('김철수'), '김철', 'any script');
        });

        test('a question mark without a name', function (assert) {
            assert.strictEqual(initials(''), '?');
            assert.strictEqual(initials(null), '?');
            assert.strictEqual(initials(' -- '), '?');
        });
    });

    module('charting', function () {
        test('bucketSeries keeps days up to the daily limit', function (assert) {
            const dates = ['2026-12-01', '2026-12-02', '2026-12-03'];
            const result = bucketSeries(dates, [[1, 2, 3], null, ['4', 'x', 5]]);

            assert.false(result.weekly);
            assert.deepEqual(result.labels, dates);
            assert.deepEqual(result.days, [1, 1, 1]);
            assert.deepEqual(
                result.series,
                [
                    [1, 2, 3],
                    [0, 0, 0],
                    [4, 0, 5],
                ],
                'missing series and stray values count as zero'
            );
        });

        test('bucketSeries sums longer periods into weeks counted back from the last day', function (assert) {
            const dates = Array.from({ length: DAILY_LIMIT + 8 }, (_, index) => shiftDay('2026-01-01', index));
            const ones = dates.map(() => 1);
            const result = bucketSeries(dates, [ones]);

            assert.true(result.weekly);
            assert.strictEqual(result.labels.length, Math.ceil(dates.length / 7));
            assert.strictEqual(dates.length % 7, 2, 'two days over whole weeks');
            assert.deepEqual(result.buckets[0], ['2026-01-01', '2026-01-02'], 'the part week comes first');
            assert.strictEqual(result.labels[1], '2026-01-03', 'then whole weeks');
            assert.deepEqual(result.days, [2, ...Array(14).fill(7)]);
            assert.strictEqual(result.series[0][0], 2);
            assert.strictEqual(result.series[0].at(-1), 7, 'the latest point is a whole week');
            assert.strictEqual(result.buckets.at(-1).at(-1), dates.at(-1), 'and ends on the last day');
            assert.strictEqual(
                result.series[0].reduce((sum, value) => sum + value, 0),
                dates.length,
                'nothing is lost'
            );
        });

        test('bucketSeries of whole weeks has no part week', function (assert) {
            const dates = Array.from({ length: 364 }, (_, index) => shiftDay('2025-12-09', index));
            const result = bucketSeries(dates, [dates.map((_, index) => index)]);

            assert.strictEqual(result.labels.length, 52);
            assert.true(result.days.every((days) => days === 7));
            assert.strictEqual(result.series[0][0], 0 + 1 + 2 + 3 + 4 + 5 + 6);
        });

        test('bucketSeries with no days', function (assert) {
            assert.deepEqual(bucketSeries([], [[]]), { weekly: false, buckets: [], days: [], labels: [], series: [[]] });
        });

        test('niceScale rounds the top up to a readable step', function (assert) {
            assert.deepEqual(niceScale(87), { max: 100, ticks: [0, 25, 50, 75, 100] });
            assert.deepEqual(niceScale(4), { max: 4, ticks: [0, 1, 2, 3, 4] });
            assert.deepEqual(niceScale(4550), { max: 8000, ticks: [0, 2000, 4000, 6000, 8000] });
            assert.deepEqual(niceScale(100), { max: 100, ticks: [0, 25, 50, 75, 100] }, 'an exact fit');
        });

        test('niceScale of nothing still has an axis', function (assert) {
            assert.deepEqual(niceScale(0), { max: 4, ticks: [0, 1, 2, 3, 4] });
            assert.deepEqual(niceScale(-5), { max: 4, ticks: [0, 1, 2, 3, 4] });
            assert.deepEqual(niceScale(Number.NaN), { max: 4, ticks: [0, 1, 2, 3, 4] });
        });

        test('tickIndexes labels a few points, else about six', function (assert) {
            assert.deepEqual(tickIndexes(0), []);
            assert.deepEqual(tickIndexes(5), [0, 1, 2, 3, 4]);
            assert.deepEqual(tickIndexes(8), [0, 1, 2, 3, 4, 5, 6, 7]);
            assert.deepEqual(tickIndexes(30), [0, 6, 12, 17, 23, 29]);

            const many = tickIndexes(366);
            assert.strictEqual(many.length, 6);
            assert.strictEqual(many[0], 0);
            assert.strictEqual(many.at(-1), 365);
        });
    });
});
