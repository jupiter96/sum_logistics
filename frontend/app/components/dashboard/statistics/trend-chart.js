import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { htmlSafe } from '@ember/template';
import { currencyDecimals, formatDay, formatMoney, formatMonth, formatNumber, majorUnits, niceScale, tickIndexes } from '@summit_logistics/console/utils/dashboard-statistics';

/**
 * A statistic per day (or per week or month) as lines or columns on one axis.
 *
 * Lines are SVG paths in a 1000 × 1000 box that stretches to the plot, with strokes that keep
 * their width; columns, markers, labels and the tooltip are HTML placed by percentage, so they
 * stay crisp at any size. Pointing at the plot, or moving along it with the arrow keys,
 * shows every series at that day. The table view lists the same numbers.
 *
 * @argument {string[]} labels       the first day ("Y-m-d") of each point
 * @argument {boolean}  weekly       points are weeks
 * @argument {?string}  unit         'month' when points are months
 * @argument {?number[]} days        how many days each point covers, when a week is short
 * @argument {Array}    series       [{ key, label, kind: 'line'|'column', color, values }]
 * @argument {string}   format       'number' or 'money' (values in minor units)
 * @argument {?string}  currency
 */
export default class DashboardStatisticsTrendChartComponent extends Component {
    @tracked hoverIndex = null;
    @tracked showTable = false;

    get labels() {
        return this.args.labels ?? [];
    }

    get count() {
        return this.labels.length;
    }

    get series() {
        return (this.args.series ?? []).map((series) => {
            const values = (series.values ?? []).map((value) => Number(value) || 0);

            return { ...series, values, totalLabel: this.valueLabel(values.reduce((sum, value) => sum + value, 0)) };
        });
    }

    get showLegend() {
        return this.series.length > 1;
    }

    get scale() {
        return niceScale(Math.max(0, ...this.series.flatMap((series) => series.values)));
    }

    get isEmpty() {
        return this.series.every((series) => series.values.every((value) => value === 0));
    }

    center(index) {
        return ((index + 0.5) / this.count) * 100;
    }

    height(value) {
        return (value / this.scale.max) * 100;
    }

    get yTicks() {
        return this.scale.ticks.map((tick, index) => ({
            label: this.axisLabel(tick),
            isBase: index === 0,
            style: htmlSafe(`bottom: ${this.height(tick)}%`),
        }));
    }

    /**
     * Day labels along the bottom. All but the first, middle and last are minor, and are hidden
     * on narrow screens where they would run into each other.
     */
    get xTicks() {
        // The names of months are short enough to show them all.
        const indexes = tickIndexes(this.count, this.isMonthly ? 12 : undefined);
        const major = new Set([indexes[0], indexes[Math.floor((indexes.length - 1) / 2)], indexes[indexes.length - 1]]);

        return indexes.map((index) => ({
            label: this.isMonthly ? formatMonth(this.labels[index], { short: true }) : formatDay(this.labels[index], { short: true }),
            edge: this.count > 1 && index === 0 ? 'start' : this.count > 1 && index === this.count - 1 ? 'end' : null,
            minor: !major.has(index),
            style: htmlSafe(`left: ${this.center(index)}%`),
        }));
    }

    /**
     * Each line as a path; the first also has a faint fill under it. Only the first: fills of
     * two hues laid over each other mix into a muddy third.
     */
    get lines() {
        return this.series
            .filter((series) => series.kind === 'line')
            .map((series, order) => {
                const points = series.values.map((value, index) => [this.center(index) * 10, 1000 - this.height(value) * 10]);
                const path = points.map(([x, y], index) => `${index ? 'L' : 'M'}${x.toFixed(1)} ${y.toFixed(1)}`).join(' ');
                const first = points[0]?.[0] ?? 0;
                const last = points[points.length - 1]?.[0] ?? 0;

                return { ...series, path, area: order === 0 && points.length ? `${path} L${last.toFixed(1)} 1000 L${first.toFixed(1)} 1000 Z` : null };
            });
    }

    get columns() {
        const series = this.series.find((candidate) => candidate.kind === 'column');
        if (!series) {
            return null;
        }

        return series.values.map((value, index) => ({
            color: series.color,
            hovered: index === this.hoverIndex,
            style: htmlSafe(`height: ${this.height(value)}%`),
        }));
    }

    get hover() {
        const index = this.hoverIndex;
        if (index === null || index >= this.count) {
            return null;
        }

        const left = this.center(index);
        const alignRight = left > 60;

        return {
            title: this.pointLabel(index),
            alignRight,
            lineStyle: htmlSafe(`left: ${left}%`),
            style: htmlSafe(alignRight ? `right: calc(${100 - left}% + 12px)` : `left: calc(${left}% + 12px)`),
            markers: this.lines.map((series) => ({ color: series.color, style: htmlSafe(`left: ${left}%; bottom: ${this.height(series.values[index])}%`) })),
            rows: this.series.map((series) => ({ label: series.label, kind: series.kind, color: series.color, value: this.valueLabel(series.values[index]) })),
        };
    }

    get tableRows() {
        return this.labels.map((label, index) => ({
            label: this.pointLabel(index),
            values: this.series.map((series) => this.valueLabel(series.values[index])),
        }));
    }

    get plotLabel() {
        return `${this.args.title ?? 'Chart'}. Use the left and right arrow keys to read each ${this.unitLabel.toLowerCase()}.`;
    }

    get isMonthly() {
        return this.args.unit === 'month';
    }

    get unitLabel() {
        if (this.isMonthly) {
            return 'Month';
        }

        return this.args.weekly ? 'Week' : 'Day';
    }

    pointLabel(index) {
        if (this.isMonthly) {
            return formatMonth(this.labels[index]);
        }

        const day = formatDay(this.labels[index]);
        if (!this.args.weekly) {
            return day;
        }

        const days = this.args.days?.[index] ?? 7;

        return days < 7 ? `Week of ${day} (${days} ${days === 1 ? 'day' : 'days'})` : `Week of ${day}`;
    }

    valueLabel(value) {
        return this.args.format === 'money' ? formatMoney(value, this.args.currency) : formatNumber(value);
    }

    /**
     * Axis steps in whole units where they are whole, else with the currency's cents: "$50",
     * "$2.50", "$25K", "250".
     */
    axisLabel(value) {
        if (this.args.format !== 'money') {
            return formatNumber(value, { compact: true });
        }

        const currency = this.args.currency;
        const major = majorUnits(value, currency);
        const digits = Number.isInteger(major) ? 0 : currencyDecimals(currency);
        const options = { notation: Math.abs(major) >= 10000 ? 'compact' : 'standard', minimumFractionDigits: digits, maximumFractionDigits: digits };

        try {
            return new Intl.NumberFormat(undefined, currency ? { ...options, style: 'currency', currency } : options).format(major);
        } catch {
            return formatNumber(major, { compact: true });
        }
    }

    @action toggleTable() {
        this.showTable = !this.showTable;
        this.hoverIndex = null;
    }

    @action track(event) {
        const rect = event.currentTarget.getBoundingClientRect();
        if (!rect.width || !this.count) {
            return;
        }

        const index = Math.floor(((event.clientX - rect.left) / rect.width) * this.count);
        this.hoverIndex = Math.min(this.count - 1, Math.max(0, index));
    }

    @action leave() {
        this.hoverIndex = null;
    }

    @action focus() {
        if (this.hoverIndex === null && this.count) {
            this.hoverIndex = this.count - 1;
        }
    }

    @action key(event) {
        if (!this.count) {
            return;
        }

        const current = this.hoverIndex ?? this.count - 1;
        const next = { ArrowLeft: current - 1, ArrowRight: current + 1, Home: 0, End: this.count - 1 }[event.key];
        if (next === undefined) {
            return;
        }

        event.preventDefault();
        this.hoverIndex = Math.min(this.count - 1, Math.max(0, next));
    }
}
