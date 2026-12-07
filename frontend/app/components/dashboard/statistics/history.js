import Component from '@glimmer/component';

/**
 * A page of a section's records, as rows that open the record, with status filters above and
 * page links below. The data and what happens on a click belong to Dashboard::Statistics.
 *
 * @argument {Object}   history  { columns, rows: [{ record, cells }], meta }
 * @argument {Array}    filters  [{ key, label, count, tone, active }]
 */
export default class DashboardStatisticsHistoryComponent extends Component {
    get meta() {
        return this.args.history?.meta ?? null;
    }

    get rows() {
        return this.args.history?.rows ?? [];
    }

    get section() {
        return this.meta?.section ?? 'orders';
    }

    get showing() {
        const meta = this.meta;
        if (!meta?.total) {
            return null;
        }

        const pad = (number) => String(number).padStart(2, '0');

        return `Showing ${pad(meta.from)}–${pad(meta.to)} of ${meta.total}`;
    }

    get hasPages() {
        return (this.meta?.last_page ?? 1) > 1;
    }

    get previousPage() {
        return this.meta && this.meta.page > 1 ? this.meta.page - 1 : null;
    }

    get nextPage() {
        return this.meta && this.meta.page < this.meta.last_page ? this.meta.page + 1 : null;
    }

    /**
     * Page links: all of up to seven pages, else the first, the last and the current with its
     * neighbours, with gaps between.
     */
    get pages() {
        const meta = this.meta;
        if (!meta) {
            return [];
        }

        const { page, last_page: last } = meta;
        let numbers;
        if (last <= 7) {
            numbers = Array.from({ length: last }, (_, index) => index + 1);
        } else {
            numbers = [...new Set([1, page - 1, page, page + 1, last])].filter((number) => number >= 1 && number <= last).sort((a, b) => a - b);
        }

        const pages = [];
        numbers.forEach((number, index) => {
            if (index && number - numbers[index - 1] > 1) {
                pages.push({ gap: true, key: `gap-${number}` });
            }
            pages.push({ number, key: `page-${number}`, current: number === page });
        });

        return pages;
    }
}
