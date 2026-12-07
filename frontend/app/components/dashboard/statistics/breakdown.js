import Component from '@glimmer/component';
import { htmlSafe } from '@ember/template';
import { formatNumber } from '@summit_logistics/console/utils/dashboard-statistics';

/**
 * How a section's records split: a thin segmented bar with a legend that carries each part's
 * count and share (kind "segments", for status groups), or ranked bars (kind "bars", for
 * types). With @onSelect, a legend row filters the history by that status.
 *
 * @argument {Array} items  [{ key, label, count, tone }]
 */
export default class DashboardStatisticsBreakdownComponent extends Component {
    get kind() {
        return this.args.kind ?? 'segments';
    }

    get total() {
        return (this.args.items ?? []).reduce((sum, item) => sum + (item.count || 0), 0);
    }

    get items() {
        const total = this.total;
        const largest = Math.max(1, ...(this.args.items ?? []).map((item) => item.count || 0));

        return (this.args.items ?? []).map((item) => ({
            ...item,
            countLabel: formatNumber(item.count),
            share: this.share(item.count, total),
            selected: this.args.selected === item.key,
            barStyle: htmlSafe(`width: ${((item.count || 0) / largest) * 100}%`),
        }));
    }

    get segments() {
        const total = this.total;
        if (!total) {
            return [];
        }

        return this.items
            .filter((item) => item.count > 0)
            .map((item) => ({ ...item, style: htmlSafe(`flex-grow: ${item.count}`), title: `${item.label}: ${item.countLabel} (${item.share})` }));
    }

    get summaryLabel() {
        return this.items.map((item) => `${item.label} ${item.countLabel} (${item.share})`).join(', ');
    }

    share(count, total) {
        if (!total || !count) {
            return '0%';
        }

        const percent = (count / total) * 100;

        return percent < 1 ? '<1%' : `${Math.round(percent)}%`;
    }
}
