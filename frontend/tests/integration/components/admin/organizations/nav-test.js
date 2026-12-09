import { module, test } from 'qunit';
import { setupRenderingTest } from '@summit_logistics/console/tests/helpers';
import { findAll, render, settled } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import Service from '@ember/service';
import { tracked } from '@glimmer/tracking';

const LIST = 'console.admin.organizations.index';

class Page {
    @tracked name = LIST;
    @tracked queryParams = {};
}

module('Integration | Component | admin/organizations/nav', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        const context = this;
        this.totals = { total: 12345, active: 9, inactive: 0, suspended: 2, needs_attention: 3, archived: 1 };
        class FetchStub extends Service {
            get() {
                return context.totals ? Promise.resolve({ totals: context.totals }) : Promise.reject(new Error('offline'));
            }
        }
        this.owner.register('service:fetch', FetchStub);
        const page = new Page();
        Object.defineProperties(this.owner.lookup('service:router'), {
            currentRouteName: { configurable: true, get: () => page.name },
            currentRoute: { configurable: true, get: () => ({ queryParams: page.queryParams }) },
        });
        this.active = () => findAll('[data-test-organizations-tab].is-active').map((tab) => tab.dataset.testOrganizationsTab);
        this.visit = (name, queryParams = {}) => {
            page.name = name;
            page.queryParams = queryParams;
            return settled();
        };
    });

    test('each tab carries its count', async function (assert) {
        await render(hbs`<Admin::Organizations::Nav />`);

        assert.deepEqual(
            findAll('[data-test-organizations-tab]').map((tab) => tab.dataset.testOrganizationsTab),
            ['overview', 'all', 'active', 'inactive', 'suspended', 'attention', 'archived']
        );
        const compact = new Intl.NumberFormat(undefined, { notation: 'compact', maximumFractionDigits: 1 });
        assert.dom('[data-test-organizations-tab="all"] .sl-tab-count').hasText(compact.format(12345));
        assert.dom('[data-test-organizations-tab="suspended"] .sl-tab-count').hasText('2');
        assert.dom('[data-test-organizations-tab="inactive"] .sl-tab-count').hasText('0');
        assert.dom('[data-test-organizations-tab="overview"] .sl-tab-count').doesNotExist();
    });

    test('without counts it still leads everywhere', async function (assert) {
        this.totals = null;
        await render(hbs`<Admin::Organizations::Nav />`);

        assert.dom('[data-test-organizations-tab]').exists({ count: 7 });
        assert.dom('.sl-tab-count').doesNotExist();
    });

    test('the tab of the page and its filter is lit', async function (assert) {
        await render(hbs`<Admin::Organizations::Nav />`);
        assert.deepEqual(this.active(), ['all']);
        assert.dom('[data-test-organizations-tab="all"]').hasAria('current', 'page');

        await this.visit(LIST, { status: 'suspended' });
        assert.deepEqual(this.active(), ['suspended']);

        await this.visit(LIST, { needs_attention: '1', query: 'acme', status: '' });
        assert.deepEqual(this.active(), ['attention'], 'a search is not a tab');

        await this.visit(LIST, { onboarding_completed: 'false' });
        assert.deepEqual(this.active(), [], 'a filter no tab stands for');

        await this.visit('console.admin.organizations.archived');
        assert.deepEqual(this.active(), ['archived']);
    });
});
