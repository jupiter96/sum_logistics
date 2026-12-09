import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { restartableTask } from 'ember-concurrency';
import { EMPTY, formatDate, formatDelta, formatNumber, initials } from '@summit_logistics/console/utils/dashboard-statistics';
import { ATTENTION_REASONS, countryName, humanizeStatus, STATUSES, statusTone } from '@summit_logistics/console/utils/organization-admin';
import readerTimeZone from '@summit_logistics/console/utils/reader-time-zone';

const LIST = 'console.admin.organizations.index';

const ALL = { status: null, needs_attention: null, missing_owner: null, inactive_status: null, onboarding_completed: null, page: 1 };

/** What the chart can show. */
const GROWTH_MODES = {
    created: { key: 'created', label: 'New', title: 'New organizations per month', series: { key: 'created', label: 'New organizations', kind: 'column', color: 'series-1' } },
    total: { key: 'total', label: 'Total', title: 'Organizations at the end of each month', series: { key: 'total', label: 'Organizations', kind: 'line', color: 'series-1' } },
};

/**
 * The figures on the platform's organizations: how many there are and how they grow, what they
 * have in common, and which need an admin. A refresh keeps the figures on screen, dimmed, until
 * the new ones arrive.
 */
export default class AdminOrganizationsOverviewComponent extends Component {
    @service fetch;
    @service organizationTotals;

    @tracked summary = null;
    @tracked error = null;
    @tracked growthMode = 'created';

    placeholders = [1, 2, 3, 4, 5];

    constructor() {
        super(...arguments);
        this.load.perform();
    }

    @restartableTask *load() {
        try {
            this.summary = yield this.fetch.get('admin/organizations/summary', { timezone: readerTimeZone() });
            this.error = null;
            this.organizationTotals.update(this.summary);
        } catch (error) {
            this.error = error?.message ?? 'The figures could not be loaded.';
        }
    }

    @action refresh() {
        this.load.perform();
    }

    @action showGrowth(mode) {
        this.growthMode = mode;
    }

    get totals() {
        return this.summary?.totals ?? {};
    }

    get tiles() {
        const { totals } = this;
        const number = (key) => formatNumber(totals[key] ?? 0);

        return [
            {
                key: 'total',
                label: 'Organizations',
                icon: 'building',
                value: number('total'),
                selected: true,
                ...this.newDelta(),
                foot: `${number('new')} new in the last 30 days`,
                route: LIST,
                query: ALL,
            },
            { key: 'members', label: 'Members', icon: 'users', value: number('members'), foot: 'People in an organization', route: LIST, query: { ...ALL, sort: '-users_count' } },
            {
                key: 'attention',
                label: 'Needs attention',
                icon: 'triangle-exclamation',
                value: number('needs_attention'),
                foot: `${number('missing_owner')} without an owner · ${number('onboarding')} onboarding`,
                route: LIST,
                query: { ...ALL, needs_attention: 1 },
            },
            {
                key: 'trials',
                label: 'On trial',
                icon: 'hourglass-half',
                value: number('trials'),
                foot: `${number('trials_ending_soon')} ending within 7 days · ${number('trials_ended')} ended`,
            },
            {
                key: 'archived',
                label: 'Archived',
                icon: 'box-archive',
                value: number('archived'),
                foot: 'Closed, and can be restored',
                route: 'console.admin.organizations.archived',
                query: {},
            },
        ];
    }

    /**
     * How the last 30 days compare with the 30 before.
     */
    newDelta() {
        const { new: current = 0, new_previous: previous = 0 } = this.totals;
        const pct = previous ? Math.round(((current - previous) / previous) * 1000) / 10 : null;

        return {
            delta: formatDelta(pct) ?? 'n/a',
            deltaText: pct === null ? 'no earlier data' : 'vs previous 30 days',
            deltaIcon: pct > 0 ? 'arrow-trend-up' : pct < 0 ? 'arrow-trend-down' : 'minus',
            direction: pct > 0 ? 'up' : pct < 0 ? 'down' : 'flat',
        };
    }

    get growthModes() {
        return Object.values(GROWTH_MODES).map(({ key, label }) => ({ key, label, active: key === this.growthMode }));
    }

    get growth() {
        const growth = this.summary?.growth ?? {};
        const { title, series } = GROWTH_MODES[this.growthMode];
        const created = (growth.created ?? []).reduce((sum, count) => sum + count, 0);

        return {
            title,
            subtitle: `${formatNumber(created)} created in the last 12 months`,
            labels: growth.months ?? [],
            series: [{ ...series, values: growth[series.key] ?? [] }],
        };
    }

    get statuses() {
        const other = this.totals.other_status ?? 0;

        return [
            ...STATUSES.map(({ value, label, tone }) => ({ key: value, label, tone, count: this.totals[value] ?? 0 })),
            ...(other ? [{ key: 'other', label: 'Other', tone: 'muted', count: other }] : []),
        ];
    }

    get countries() {
        return this.groups(this.summary?.countries, countryName);
    }

    get plans() {
        return this.groups(this.summary?.plans, humanizeStatus);
    }

    groups(groups, label) {
        return (groups ?? []).map(({ value, count, rest }) => ({
            key: rest ? 'rest' : (value ?? 'none'),
            label: rest ? 'Others' : value ? label(value) : 'Not set',
            count,
            tone: value ? 'accent' : 'muted',
        }));
    }

    get lists() {
        const { attention = [], recent = [], largest = [] } = this.summary ?? {};

        return [
            {
                key: 'attention',
                title: 'Needs attention',
                empty: 'Every organization is in order.',
                rows: attention.map((organization) =>
                    this.row(organization, {
                        detail: organization.reasons.map((reason) => ATTENTION_REASONS[reason]?.label ?? reason).join(' · '),
                        tone: ATTENTION_REASONS[organization.reasons[0]]?.tone ?? 'warning',
                    })
                ),
            },
            {
                key: 'recent',
                title: 'Recently added',
                empty: 'No organizations yet.',
                rows: recent.map((organization) =>
                    this.row(organization, { detail: organization.owner ?? 'No owner', value: formatDate(organization.created_at) ?? EMPTY, tone: statusTone(organization.status) })
                ),
            },
            {
                key: 'largest',
                title: 'Most members',
                empty: 'No members yet.',
                rows: largest.map((organization) => this.row(organization, { value: `${formatNumber(organization.members)} ${organization.members === 1 ? 'member' : 'members'}` })),
            },
        ];
    }

    row({ public_id, name }, extra) {
        return { public_id, name, initials: initials(name), ...extra };
    }
}
