/**
 * What the dashboard statistics show, and how their numbers are written.
 *
 * The figures come from the console API's `dashboard/statistics` endpoints
 * (backend/app/Http/Controllers/DashboardStatisticsController.php): counts, and money as
 * integers in the currency's minor units.
 */

export const SECTION_ORDER = ['orders', 'payments', 'invoices', 'users'];

export const PRESETS = [
    { key: '7d', label: '7D', days: 7, description: 'Last 7 days' },
    { key: '30d', label: '30D', days: 30, description: 'Last 30 days' },
    { key: '90d', label: '90D', days: 90, description: 'Last 90 days' },
    // 52 whole weeks rather than 365 days, so the weekly chart has no part week.
    { key: '12m', label: '12M', days: 364, description: 'Last 52 weeks' },
];

export const MAX_DAYS = 366;

/**
 * Periods longer than this are charted by week, so a bar is never thinner than a hairline.
 */
export const DAILY_LIMIT = 92;

/**
 * How each status group is coloured: one of the tones in app/styles/dashboard-statistics.css.
 */
export const TONES = {
    orders: { pending: 'warning', active: 'accent', completed: 'good', canceled: 'critical' },
    payments: { success: 'good', pending: 'warning', failed: 'critical', reversed: 'serious', other: 'neutral' },
    invoices: { draft: 'neutral', open: 'accent', overdue: 'critical', paid: 'good', void: 'muted' },
    users: { active: 'good', pending: 'warning', inactive: 'neutral' },
};

export const SECTIONS = {
    orders: {
        key: 'orders',
        label: 'Orders',
        icon: 'box',
        valueKey: 'total',
        format: 'number',
        chartTitle: 'Orders per day',
        breakdownTitle: 'Orders by status',
        historyTitle: 'Order history',
        allLabel: 'All orders',
        series: [
            { key: 'created', label: 'Orders created', kind: 'line', color: 'series-1' },
            { key: 'completed', label: 'Of which completed', kind: 'line', color: 'series-2' },
        ],
        columns: [
            { key: 'id', label: 'ID', type: 'id' },
            { key: 'customer', label: 'Customer', type: 'person' },
            { key: 'place', label: 'Destination', type: 'place' },
            { key: 'date', label: 'Date', type: 'date' },
            { key: 'amount', label: 'Price', type: 'money', align: 'right' },
            { key: 'status', label: 'Status', type: 'status' },
        ],
        route: { name: 'console.fleet-ops.operations.orders.index.details' },
    },
    payments: {
        key: 'payments',
        label: 'Payments collected',
        icon: 'credit-card',
        valueKey: 'collected',
        format: 'money',
        chartTitle: 'Collected per day',
        breakdownTitle: 'Payments by status',
        historyTitle: 'Payment history',
        allLabel: 'All payments',
        series: [{ key: 'collected', label: 'Collected', kind: 'column', color: 'series-1' }],
        columns: [
            { key: 'id', label: 'ID', type: 'id' },
            { key: 'customer', label: 'Customer', type: 'person' },
            { key: 'description', label: 'Details', type: 'details' },
            { key: 'date', label: 'Date', type: 'date' },
            { key: 'amount', label: 'Amount', type: 'money', align: 'right' },
            { key: 'status', label: 'Status', type: 'status' },
        ],
        route: { name: 'console.ledger.payments.transactions.index.details' },
    },
    invoices: {
        key: 'invoices',
        label: 'Invoiced',
        icon: 'file-invoice-dollar',
        valueKey: 'invoiced',
        format: 'money',
        chartTitle: 'Invoiced per day',
        breakdownTitle: 'Invoices by status',
        historyTitle: 'Invoice history',
        allLabel: 'All invoices',
        series: [{ key: 'invoiced', label: 'Invoiced', kind: 'column', color: 'series-1' }],
        columns: [
            { key: 'number', label: 'Invoice', type: 'id' },
            { key: 'customer', label: 'Customer', type: 'person' },
            { key: 'due_date', label: 'Due', type: 'day' },
            { key: 'date', label: 'Date', type: 'day' },
            { key: 'amount', label: 'Total', type: 'money', align: 'right' },
            { key: 'status', label: 'Status', type: 'status' },
        ],
        route: { name: 'console.ledger.billing.invoices.index.details' },
    },
    users: {
        key: 'users',
        label: 'New members',
        icon: 'user-plus',
        valueKey: 'new',
        format: 'number',
        chartTitle: 'Members joined per day',
        breakdownTitle: 'Members by status',
        historyTitle: 'Members',
        allLabel: 'All members',
        series: [{ key: 'joined', label: 'Joined', kind: 'column', color: 'series-1' }],
        columns: [
            { key: 'name', label: 'Name', type: 'person' },
            { key: 'type', label: 'Type', type: 'text' },
            { key: 'joined', label: 'Joined', type: 'date' },
            { key: 'last_login', label: 'Last sign-in', type: 'date', empty: 'Never' },
            { key: 'status', label: 'Status', type: 'status' },
        ],
        route: { name: 'console.iam.users.index', queryParam: 'view_user' },
    },
};

export const EMPTY = '—';

/**
 * Digits after the decimal point in a currency: 2 for USD, 0 for JPY, 3 for KWD.
 */
export function currencyDecimals(currency) {
    if (!currency) {
        return 2;
    }

    try {
        return new Intl.NumberFormat('en', { style: 'currency', currency }).resolvedOptions().maximumFractionDigits;
    } catch {
        return 2;
    }
}

/**
 * An amount in minor units in its major unit: 1999 USD -> 19.99.
 */
export function majorUnits(minor, currency) {
    return minor / 10 ** currencyDecimals(currency);
}

/**
 * "1,284", or "12.9K" when compact and at least ten thousand.
 */
export function formatNumber(value, { compact = false, locale } = {}) {
    if (value === null || value === undefined || Number.isNaN(Number(value))) {
        return EMPTY;
    }

    const useCompact = compact && Math.abs(value) >= 10000;

    return new Intl.NumberFormat(locale, useCompact ? { notation: 'compact', maximumFractionDigits: 1 } : { maximumFractionDigits: 2 }).format(value);
}

/**
 * An amount in minor units: "$1,234.50", or "$12.9K" when compact and at least ten thousand.
 */
export function formatMoney(minor, currency, { compact = false, locale } = {}) {
    if (minor === null || minor === undefined || Number.isNaN(Number(minor))) {
        return EMPTY;
    }

    const value = majorUnits(Number(minor), currency);
    if (!currency) {
        return formatNumber(value, { compact, locale });
    }

    const decimals = currencyDecimals(currency);
    const useCompact = compact && Math.abs(value) >= 10000;
    const options = useCompact
        ? { style: 'currency', currency, notation: 'compact', maximumFractionDigits: 1 }
        : { style: 'currency', currency, minimumFractionDigits: decimals, maximumFractionDigits: decimals };

    try {
        return new Intl.NumberFormat(locale, options).format(value);
    } catch {
        return `${currency} ${value.toFixed(decimals)}`;
    }
}

/**
 * "+12.5%", "−4%", "0%", or null when there is nothing to compare with.
 */
export function formatDelta(pct) {
    if (pct === null || pct === undefined) {
        return null;
    }

    if (pct === 0) {
        return '0%';
    }

    const value = new Intl.NumberFormat(undefined, { maximumFractionDigits: 1 }).format(Math.abs(pct));

    return `${pct > 0 ? '+' : '−'}${value}%`;
}

/**
 * A time from the API as the day it shows: "2026-12-06T23:30:00+03:00" is Dec 6, whatever zone the
 * browser is in. The API writes its times in the reader's zone, which every request sends, so
 * nothing is converted here; the console's Intl polyfill could not convert it anyway, having no
 * zone data.
 */
export function formatDate(iso) {
    const match = /^(\d{4}-\d{2}-\d{2})(?:$|[T ])/.exec(String(iso ?? ''));

    return match ? formatDay(match[1]) : null;
}

/**
 * A calendar day ("2026-12-07") in the reader's locale: "Dec 7, 2026", or "Dec 7" when short.
 */
export function formatDay(day, { short = false } = {}) {
    if (!day) {
        return null;
    }

    const date = new Date(`${String(day).slice(0, 10)}T00:00:00Z`);
    if (Number.isNaN(date.getTime())) {
        return null;
    }

    const options = short ? { day: 'numeric', month: 'short', timeZone: 'UTC' } : { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' };

    return new Intl.DateTimeFormat(undefined, options).format(date);
}

/**
 * The month of a calendar day ("2026-12-07"): "December 2026", or "Dec" when short.
 */
export function formatMonth(day, { short = false } = {}) {
    const date = new Date(`${String(day ?? '').slice(0, 10)}T00:00:00Z`);
    if (Number.isNaN(date.getTime())) {
        return null;
    }

    return new Intl.DateTimeFormat(undefined, short ? { month: 'short', timeZone: 'UTC' } : { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(date);
}

/**
 * "AZ" for "Acme Zone", "N" for "Nora": the letters of an avatar without a picture.
 */
export function initials(name) {
    const words = String(name ?? '')
        .replace(/[^\p{L}\p{N}\s]/gu, ' ')
        .trim()
        .split(/\s+/)
        .filter(Boolean);

    if (!words.length) {
        return '?';
    }

    return (words.length > 1 ? words[0][0] + words[words.length - 1][0] : words[0].slice(0, 2)).toUpperCase();
}

/**
 * A local calendar day as "Y-m-d".
 */
export function isoDay(date) {
    const pad = (number) => String(number).padStart(2, '0');

    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
}

/**
 * The "Y-m-d" day `days` days after (or before) another.
 */
export function shiftDay(day, days) {
    const date = new Date(`${day}T00:00:00Z`);
    date.setUTCDate(date.getUTCDate() + days);

    return date.toISOString().slice(0, 10);
}

/**
 * Days from `start` to `end`, both included.
 */
export function daysBetween(start, end) {
    return Math.round((Date.parse(`${end}T00:00:00Z`) - Date.parse(`${start}T00:00:00Z`)) / 86400000) + 1;
}

/**
 * Daily values summed into weeks when the period is long. Weeks are counted back from the last
 * day, so the latest point is always a whole week; when the days do not divide into weeks, the
 * part week is the first, and `days` says how short it is.
 *
 * @return {{ labels: string[], buckets: string[][], days: number[], series: number[][], weekly: boolean }}
 */
export function bucketSeries(dates, seriesValues) {
    const weekly = dates.length > DAILY_LIMIT;
    const starts = [];

    if (weekly) {
        const part = dates.length % 7;
        if (part) {
            starts.push(0);
        }
        for (let index = part; index < dates.length; index += 7) {
            starts.push(index);
        }
    } else {
        dates.forEach((_, index) => starts.push(index));
    }

    const ends = starts.map((start, position) => starts[position + 1] ?? dates.length);
    const buckets = starts.map((start, position) => dates.slice(start, ends[position]));
    const sum = (values, start, end) => (values ?? []).slice(start, end).reduce((total, value) => total + (Number(value) || 0), 0);

    return {
        weekly,
        buckets,
        days: buckets.map((bucket) => bucket.length),
        labels: buckets.map((bucket) => bucket[0]),
        series: seriesValues.map((values) => starts.map((start, position) => sum(values, start, ends[position]))),
    };
}

/**
 * A round top for an axis, and its four steps: 0, 25, 50, 75, 100 for a highest value of 87.
 */
export function niceScale(max, steps = 4) {
    if (!(max > 0)) {
        return { max: steps, ticks: Array.from({ length: steps + 1 }, (_, index) => index) };
    }

    const rough = max / steps;
    const magnitude = 10 ** Math.floor(Math.log10(rough));
    const step = [1, 2, 2.5, 5, 10].map((factor) => factor * magnitude).find((candidate) => candidate >= rough);
    const top = step * steps;

    return { max: top, ticks: Array.from({ length: steps + 1 }, (_, index) => index * step) };
}

/**
 * Which of `count` x positions get a label: all of a few, else about six spread evenly with
 * the first and last always among them.
 */
export function tickIndexes(count, target = 6) {
    if (count <= target + 2) {
        return Array.from({ length: count }, (_, index) => index);
    }

    const step = (count - 1) / (target - 1);
    const indexes = new Set();
    for (let tick = 0; tick < target; tick++) {
        indexes.add(Math.round(tick * step));
    }

    return [...indexes].sort((a, b) => a - b);
}
