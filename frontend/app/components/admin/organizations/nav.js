import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { formatNumber } from '@summit_logistics/console/utils/dashboard-statistics';
import { STATUSES } from '@summit_logistics/console/utils/organization-admin';

const LIST = 'console.admin.organizations.index';

/** The list's filters that a tab stands for. The others (search, country, ...) are kept. */
const TAB_FILTERS = ['status', 'needs_attention', 'missing_owner', 'inactive_status', 'onboarding_completed'];

/**
 * The tabs above the organization pages: the overview, the list by status and the archive, each
 * with its count.
 */
export default class AdminOrganizationsNavComponent extends Component {
    @service router;
    @service organizationTotals;

    constructor() {
        super(...arguments);
        this.organizationTotals.load();
    }

    get filters() {
        const params = this.router.currentRoute?.queryParams ?? {};

        return Object.fromEntries(TAB_FILTERS.map((name) => [name, params[name]]).filter(([, value]) => value !== undefined && value !== null && value !== ''));
    }

    get tabs() {
        return [
            this.page('overview', 'Overview', 'console.admin.organizations.overview'),
            this.list('all', 'All organizations', {}, 'total'),
            ...STATUSES.map(({ value, label }) => this.list(value, label, { status: value }, value)),
            this.list('attention', 'Needs attention', { needs_attention: 1 }, 'needs_attention'),
            this.page('archived', 'Archived', 'console.admin.organizations.archived', 'archived'),
        ];
    }

    page(id, label, route, total = null) {
        return { id, label, route, query: {}, count: this.count(total), active: this.router.currentRouteName === route };
    }

    list(id, label, filters, total) {
        const query = { page: 1, ...Object.fromEntries(TAB_FILTERS.map((name) => [name, filters[name] ?? null])) };

        return { id, label, route: LIST, query, count: this.count(total), active: this.router.currentRouteName === LIST && this.isShowing(filters) };
    }

    /**
     * Whether the list is filtered by this and nothing else a tab stands for. A list filtered
     * some other way, by onboarding say, is under no tab.
     */
    isShowing(filters) {
        const current = this.filters;
        const names = Object.keys(filters);

        return names.length === Object.keys(current).length && names.every((name) => String(current[name]) === String(filters[name]));
    }

    count(total) {
        const value = this.organizationTotals.totals?.[total];

        return value === undefined || value === null ? null : formatNumber(value, { compact: true });
    }
}
