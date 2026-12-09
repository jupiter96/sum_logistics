import { module, test } from 'qunit';
import { setupRenderingTest } from '@summit_logistics/console/tests/helpers';
import { click, findAll, render } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import Service from '@ember/service';

const MONTHS = Array.from({ length: 12 }, (_, index) => `2026-${String(index + 1).padStart(2, '0')}-01`);

function summary() {
    return {
        totals: {
            total: 40,
            active: 35,
            inactive: 3,
            suspended: 1,
            other_status: 1,
            missing_owner: 2,
            onboarding: 4,
            needs_attention: 7,
            new: 6,
            new_previous: 4,
            trials: 5,
            trials_ending_soon: 1,
            trials_ended: 2,
            archived: 3,
            members: 210,
        },
        growth: { months: MONTHS, created: MONTHS.map((_, index) => index), total: MONTHS.map((_, index) => 10 + index) },
        countries: [
            { value: 'SG', count: 30 },
            { value: null, count: 4 },
            { value: null, count: 6, rest: true },
        ],
        plans: [{ value: 'starter', count: 12 }],
        largest: [
            { public_id: 'company_1', name: 'Acme Zone', members: 90 },
            { public_id: 'company_2', name: 'Solo', members: 1 },
        ],
        recent: [{ public_id: 'company_3', name: 'Newcomer', status: 'active', owner: null, created_at: '2026-12-07T01:00:00Z' }],
        attention: [{ public_id: 'company_4', name: 'Lost', status: 'suspended', reasons: ['missing_owner', 'status', 'unheard_of'] }],
    };
}

module('Integration | Component | admin/organizations/overview', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        const context = this;
        this.response = () => Promise.resolve(summary());
        class FetchStub extends Service {
            get(path, query) {
                context.request = { path, query };
                return context.response();
            }
        }
        this.owner.register('service:fetch', FetchStub);
    });

    const tile = (key) => `[data-test-overview-tile="${key}"]`;

    test('the tiles count the organizations', async function (assert) {
        await render(hbs`<Admin::Organizations::Overview />`);

        assert.strictEqual(this.request.path, 'admin/organizations/summary');
        assert.ok(this.request.query.timezone, 'months are those of the reader');
        assert.dom(`${tile('total')} [data-test-overview-tile-value]`).hasText('40');
        assert.dom(tile('total')).hasClass('is-selected').containsText('+50%').containsText('6 new in the last 30 days');
        assert.dom(`${tile('members')} [data-test-overview-tile-value]`).hasText('210');
        assert.dom(`${tile('attention')} [data-test-overview-tile-value]`).hasText('7');
        assert.dom(tile('attention')).containsText('2 without an owner · 4 onboarding');
        assert.dom(tile('trials')).hasTagName('div', 'there is no list of trials to open').containsText('1 ending within 7 days · 2 ended');
        assert.dom(`${tile('archived')} [data-test-overview-tile-value]`).hasText('3');
        assert.deepEqual(this.owner.lookup('service:organization-totals').totals, summary().totals, 'the tabs take the same counts');
    });

    test('the chart shows new organizations, or all of them', async function (assert) {
        await render(hbs`<Admin::Organizations::Overview />`);

        assert.dom('[data-test-trend-chart-column]').exists({ count: 12 });
        assert.dom('[data-test-trend-chart-subtitle]').hasText('66 created in the last 12 months');
        assert.dom('[data-test-growth-mode="created"]').hasAria('pressed', 'true');

        await click('[data-test-growth-mode="total"]');
        assert.dom('[data-test-trend-chart-column]').doesNotExist();
        assert.dom('[data-test-trend-chart-line]').exists({ count: 1 });
    });

    test('they are grouped by status, plan and country', async function (assert) {
        await render(hbs`<Admin::Organizations::Overview />`);

        const items = (name) => findAll(`[data-test-overview-${name}] [data-test-breakdown-item]`).map((item) => item.textContent.replace(/\s+/g, ' ').trim());
        assert.deepEqual(
            items('statuses').map((text) => text.match(/^\S+ [\d,]+/)?.[0]),
            ['Active 35', 'Inactive 3', 'Suspended 1', 'Other 1']
        );
        assert.deepEqual(
            items('plans').map((text) => text.match(/^\S+ [\d,]+/)?.[0]),
            ['Starter 12']
        );
        assert.deepEqual(
            items('countries')
                .slice(1)
                .map((text) => text.match(/^\D+ [\d,]+/)?.[0]),
            ['Not set 4', 'Others 6']
        );
    });

    test('its lists lead to the organizations', async function (assert) {
        await render(hbs`<Admin::Organizations::Overview />`);

        assert.dom('[data-test-overview-list="attention"] [data-test-overview-row="company_4"]').containsText('Lost').containsText('No owner · Not active · unheard_of');
        assert.dom('[data-test-overview-list="recent"] [data-test-overview-row="company_3"]').containsText('No owner');
        assert.dom('[data-test-overview-row="company_1"]').containsText('AZ').containsText('Acme Zone').containsText('90 members');
        assert.dom('[data-test-overview-row="company_2"]').containsText('1 member').doesNotContainText('1 members');
    });

    test('a platform without organizations has nothing to list', async function (assert) {
        this.response = () => Promise.resolve({ totals: {}, growth: { months: MONTHS, created: [], total: [] }, countries: [], plans: [], largest: [], recent: [], attention: [] });
        await render(hbs`<Admin::Organizations::Overview />`);

        assert.dom(`${tile('total')} [data-test-overview-tile-value]`).hasText('0');
        assert.dom(tile('total')).containsText('no earlier data');
        assert.dom('[data-test-overview-plans]').doesNotExist();
        assert.dom('[data-test-overview-list="attention"]').containsText('Every organization is in order.');
    });

    test('figures that do not load can be asked for again', async function (assert) {
        this.response = () => Promise.reject(new Error('Server Error'));
        await render(hbs`<Admin::Organizations::Overview />`);
        assert.dom('[data-test-overview-error]').containsText('Server Error');
        assert.dom('.sl-stats-tiles').doesNotExist();

        this.response = () => Promise.resolve(summary());
        await click('[data-test-overview-error] button');
        assert.dom('[data-test-overview-error]').doesNotExist();
        assert.dom(tile('total')).exists();
    });
});
