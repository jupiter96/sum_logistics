import Service, { inject as service } from '@ember/service';
import { tracked } from '@glimmer/tracking';
import readerTimeZone from '@summit_logistics/console/utils/reader-time-zone';

/**
 * How many organizations there are, for the tabs of the admin's organization pages. Kept between
 * pages so the tabs do not lose their counts while they reload.
 */
export default class OrganizationTotalsService extends Service {
    @service fetch;
    @tracked totals = null;

    /**
     * Reloads the counts. When that fails the tabs do without; the page says what went wrong.
     */
    async load() {
        try {
            this.update(await this.fetch.get('admin/organizations/summary', { timezone: readerTimeZone() }));
        } catch {
            // Keep what is known.
        }
    }

    /**
     * Takes the counts from a summary somebody else loaded.
     */
    update(summary) {
        if (summary?.totals && !this.isDestroying) {
            this.totals = summary.totals;
        }
    }
}
