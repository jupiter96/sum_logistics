import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import {
    EMPTY,
    MAX_DAYS,
    PRESETS,
    SECTIONS,
    SECTION_ORDER,
    TONES,
    bucketSeries,
    daysBetween,
    formatDate,
    formatDay,
    formatDelta,
    formatMoney,
    formatNumber,
    initials,
    isoDay,
    shiftDay,
} from '@summit_logistics/console/utils/dashboard-statistics';
import readerTimeZone from '@summit_logistics/console/utils/reader-time-zone';

export const PER_PAGE = 8;

/**
 * The statistics at the top of the console dashboard: a tile per section (orders, payments,
 * invoices, members) for the chosen period, and for the selected tile its daily chart, its
 * status breakdown and its history.
 *
 * Sections the user may not list are not sent by the API and so not shown; a user who may see
 * none sees nothing here. A refetch keeps the current figures on screen, dimmed, until the new
 * ones arrive.
 */
export default class DashboardStatisticsComponent extends Component {
    @service fetch;
    @service router;

    @tracked preset = '30d';
    @tracked start;
    @tracked end;
    @tracked selected = null;
    @tracked status = null;
    @tracked page = 1;
    @tracked summary = null;
    @tracked records = null;
    @tracked summaryError = null;
    @tracked recordsError = null;

    timezone = readerTimeZone();

    constructor() {
        super(...arguments);
        this.usePreset('30d');
        this.loadSummary.perform();
    }

    get today() {
        return isoDay(this.args.now ?? new Date());
    }

    get query() {
        return { start: this.start, end: this.end, timezone: this.timezone };
    }

    /**
     * Hidden only once the API has said there is nothing this user may see.
     */
    get isVisible() {
        return !this.summary || this.tiles.length > 0;
    }

    get presets() {
        return PRESETS.map((preset) => ({ ...preset, active: preset.key === this.preset }));
    }

    get days() {
        return daysBetween(this.start, this.end);
    }

    get periodText() {
        return `${formatDay(this.start)} – ${formatDay(this.end)} · compared with the ${this.days} days before`;
    }

    get comparison() {
        return `vs previous ${this.days} ${this.days === 1 ? 'day' : 'days'}`;
    }

    get tiles() {
        const sections = this.summary?.sections ?? {};

        return SECTION_ORDER.filter((key) => sections[key]).map((key) => this.tile(key, sections[key]));
    }

    tile(key, data) {
        const config = SECTIONS[key];
        const delta = formatDelta(data.delta_pct);
        const direction = delta === null ? 'none' : data.delta_pct > 0 ? 'up' : data.delta_pct < 0 ? 'down' : 'flat';

        return {
            key,
            label: config.label,
            icon: config.icon,
            selected: key === this.selected,
            value: config.format === 'money' ? formatMoney(data[config.valueKey], data.currency, { compact: true }) : formatNumber(data[config.valueKey], { compact: true }),
            delta: delta ?? 'n/a',
            direction,
            deltaIcon: { up: 'arrow-trend-up', down: 'arrow-trend-down', flat: 'minus', none: 'minus' }[direction],
            deltaText: delta === null ? 'no earlier data' : this.comparison,
            footnote: this.footnote(key, data),
            // By week, like the chart, once a period is too long to read day by day.
            sparkline: bucketSeries(this.summary.dates ?? [], [data.series?.[config.series[0].key]]).series[0],
        };
    }

    footnote(key, data) {
        const count = (statusKey) => data.statuses?.find((status) => status.key === statusKey)?.count ?? 0;

        switch (key) {
            case 'orders':
                return `${formatNumber(count('completed'))} completed · ${formatNumber(count('active'))} in progress`;
            case 'payments':
                return `${formatNumber(data.count)} ${data.count === 1 ? 'transaction' : 'transactions'}${data.other_currencies?.length ? ` · +${data.other_currencies.length} other ${data.other_currencies.length === 1 ? 'currency' : 'currencies'}` : ''}`;
            case 'invoices':
                return `${formatMoney(data.outstanding, data.currency, { compact: true })} outstanding · ${formatNumber(data.overdue?.count ?? 0)} overdue`;
            default:
                return `${formatNumber(data.total)} members · ${formatNumber(data.signed_in)} signed in`;
        }
    }

    get config() {
        return this.selected ? SECTIONS[this.selected] : null;
    }

    get current() {
        return this.selected ? this.summary?.sections?.[this.selected] : null;
    }

    get chart() {
        const { config, current } = this;
        const bucketed = bucketSeries(
            this.summary.dates ?? [],
            config.series.map((series) => current.series?.[series.key])
        );
        const money = config.format === 'money';
        const notes = [];

        if (money && current.currency) {
            notes.push(`In ${current.currency}`);
        }
        if (money && current.other_currencies?.length) {
            notes.push('other currencies are not included');
        }
        if (bucketed.weekly) {
            notes.push('by week');
        }

        return {
            title: bucketed.weekly ? config.chartTitle.replace('per day', 'per week') : config.chartTitle,
            subtitle: notes.join(' · ') || null,
            labels: bucketed.labels,
            days: bucketed.days,
            weekly: bucketed.weekly,
            format: config.format,
            currency: current.currency ?? null,
            series: config.series.map((series, index) => ({ ...series, values: bucketed.series[index] })),
        };
    }

    get breakdown() {
        const tones = TONES[this.selected];
        const statuses = this.current.statuses ?? [];

        return statuses.map((status) => ({ ...status, tone: tones[status.key] ?? 'neutral' }));
    }

    get types() {
        if (this.selected !== 'users') {
            return null;
        }

        return (this.current.types ?? []).map((type) => ({ ...type, tone: 'accent' }));
    }

    /**
     * The key figures beside the breakdown.
     */
    get facts() {
        const data = this.current;
        const money = (amount) => formatMoney(amount, data.currency);
        const others = (data.other_currencies ?? []).map((other) => formatMoney(other.amount, other.currency)).join(', ');
        const count = (statusKey) => data.statuses?.find((status) => status.key === statusKey)?.count ?? 0;

        switch (this.selected) {
            case 'orders':
                return [
                    { label: 'Completion rate', value: data.total ? `${Math.round((count('completed') / data.total) * 100)}%` : EMPTY },
                    { label: 'Canceled', value: formatNumber(count('canceled')) },
                    { label: 'Previous period', value: formatNumber(data.previous) },
                ];
            case 'payments':
                return [
                    { label: 'Transactions', value: formatNumber(data.count) },
                    { label: 'Previous period', value: money(data.previous) },
                    ...(others ? [{ label: 'Other currencies', value: others }] : []),
                ];
            case 'invoices':
                return [
                    { label: 'Paid', value: money(data.paid) },
                    { label: 'Outstanding', value: money(data.outstanding) },
                    { label: 'Overdue', value: `${money(data.overdue?.amount ?? 0)} · ${formatNumber(data.overdue?.count ?? 0)}`, tone: data.overdue?.count ? 'critical' : null },
                    ...(others ? [{ label: 'Other currencies', value: others }] : []),
                ];
            default:
                return [
                    { label: 'All members', value: formatNumber(data.total) },
                    { label: 'Signed in this period', value: formatNumber(data.signed_in) },
                    { label: 'Joined in previous period', value: formatNumber(data.previous) },
                ];
        }
    }

    get statusFilters() {
        const tones = TONES[this.selected];
        const statuses = this.current?.statuses ?? [];
        const total = statuses.reduce((sum, status) => sum + status.count, 0);

        return [
            { key: null, label: this.config.allLabel, count: total, active: this.status === null },
            ...statuses.map((status) => ({ key: status.key, label: status.label, count: status.count, tone: tones[status.key] ?? 'neutral', active: this.status === status.key })),
        ];
    }

    /**
     * The history page, as cells ready to show. Empty while the selected section's first page
     * has not arrived.
     */
    get history() {
        const records = this.records?.section === this.selected ? this.records : null;
        const tones = TONES[this.selected];
        const columns = this.config.columns;

        return {
            columns,
            meta: records?.meta ?? null,
            rows: (records?.data ?? []).map((row) => ({
                record: row,
                label: `Open ${row.number ?? row.id}`,
                cells: columns.map((column) => this.cell(column, row, tones)),
            })),
        };
    }

    cell(column, row, tones) {
        const value = row[column.key];
        const cell = { key: column.key, type: column.type, align: column.align ?? 'left', label: column.label };

        switch (column.type) {
            case 'person':
                return { ...cell, primary: value ?? EMPTY, secondary: row.email ?? null, initials: value ? initials(value) : null };
            case 'place':
                return { ...cell, primary: row.place ?? row.address ?? EMPTY, secondary: row.place ? row.address : null };
            case 'details':
                return { ...cell, primary: value ?? EMPTY, secondary: row.method ?? null };
            case 'date':
                return { ...cell, primary: formatDate(value) ?? column.empty ?? EMPTY };
            case 'day':
                return { ...cell, primary: formatDay(value) ?? EMPTY };
            case 'money':
                return { ...cell, primary: formatMoney(value, row.currency), secondary: row.balance ? `${formatMoney(row.balance, row.currency)} due` : null };
            case 'status':
                return { ...cell, primary: value ?? EMPTY, tone: tones[row.status_key] ?? 'neutral' };
            case 'id':
                return { ...cell, primary: value ?? row.id ?? EMPTY };
            default:
                return { ...cell, primary: value ?? EMPTY };
        }
    }

    usePreset(key) {
        const preset = PRESETS.find((candidate) => candidate.key === key);
        this.preset = preset.key;
        this.end = this.today;
        this.start = shiftDay(this.end, -(preset.days - 1));
    }

    @action selectPreset(key) {
        this.usePreset(key);
        this.loadSummary.perform();
    }

    @action changeStart(event) {
        if (!this.useDates(event.target.value, this.end)) {
            event.target.value = this.start;
        }
    }

    @action changeEnd(event) {
        if (!this.useDates(this.start, event.target.value)) {
            event.target.value = this.end;
        }
    }

    /**
     * A custom period: days in order, not after today, and at most MAX_DAYS long (the start
     * moves to fit). False, changing nothing, when either day is not a day.
     */
    useDates(start, end) {
        if (!/^\d{4}-\d{2}-\d{2}$/.test(start ?? '') || !/^\d{4}-\d{2}-\d{2}$/.test(end ?? '')) {
            return false;
        }

        if (start > end) {
            [start, end] = [end, start];
        }
        if (end > this.today) {
            end = this.today;
        }
        if (start > end) {
            start = end;
        }
        if (daysBetween(start, end) > MAX_DAYS) {
            start = shiftDay(end, -(MAX_DAYS - 1));
        }

        this.preset = null;
        this.start = start;
        this.end = end;
        this.loadSummary.perform();

        return true;
    }

    @action refresh() {
        this.loadSummary.perform();
    }

    @action selectSection(key) {
        if (key === this.selected) {
            return;
        }

        this.selected = key;
        this.status = null;
        this.page = 1;
        this.loadRecords.perform();
    }

    @action selectStatus(key) {
        this.status = key === this.status ? null : key;
        this.page = 1;
        this.loadRecords.perform();
    }

    @action goToPage(page) {
        this.page = page;
        this.loadRecords.perform();
    }

    @action reloadRecords() {
        this.loadRecords.perform();
    }

    /**
     * Opens a record where its extension shows it. Nothing happens when that extension is not
     * installed.
     */
    @action openRecord(record) {
        const route = this.config.route;

        try {
            if (route.queryParam) {
                this.router.transitionTo(route.name, { queryParams: { [route.queryParam]: record.id } });
            } else {
                this.router.transitionTo(route.name, record.id);
            }
        } catch {
            // The route belongs to an extension this console does not have.
        }
    }

    @task({ restartable: true }) *loadSummary() {
        try {
            const summary = yield this.fetch.get('dashboard/statistics', this.query);
            this.summary = summary;
            this.summaryError = null;
        } catch (error) {
            this.summaryError = error?.message ?? 'Unable to load the statistics.';
            return;
        }

        const available = SECTION_ORDER.filter((key) => this.summary?.sections?.[key]);
        if (!available.includes(this.selected)) {
            this.selected = available[0] ?? null;
            this.status = null;
        }

        this.page = 1;
        if (this.selected) {
            yield this.loadRecords.perform();
        }
    }

    @task({ restartable: true }) *loadRecords() {
        const section = this.selected;
        const query = { ...this.query, page: this.page, per_page: PER_PAGE };
        if (this.status) {
            query.status = this.status;
        }

        try {
            const records = yield this.fetch.get(`dashboard/statistics/${section}`, query);
            this.records = { section, ...records };
            this.recordsError = null;
        } catch (error) {
            this.recordsError = error?.message ?? 'Unable to load the records.';
        }
    }
}
