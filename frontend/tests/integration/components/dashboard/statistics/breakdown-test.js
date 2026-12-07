import { module, test } from 'qunit';
import { setupRenderingTest } from '@summit_logistics/console/tests/helpers';
import { click, render } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';

const STATUSES = [
    { key: 'pending', label: 'Pending', count: 3, tone: 'warning' },
    { key: 'active', label: 'In progress', count: 0, tone: 'accent' },
    { key: 'completed', label: 'Completed', count: 296, tone: 'good' },
    { key: 'canceled', label: 'Canceled', count: 1, tone: 'critical' },
];

module('Integration | Component | dashboard/statistics/breakdown', function (hooks) {
    setupRenderingTest(hooks);

    test('a segment per non-empty part, sized by its count', async function (assert) {
        this.set('items', STATUSES);
        await render(hbs`<Dashboard::Statistics::Breakdown @title="Orders by status" @items={{this.items}} />`);

        assert.dom('[data-test-breakdown="segments"] .sl-card-title').hasText('Orders by status');
        assert.dom('.sl-segment').exists({ count: 3 }, 'the empty part has no segment');
        assert.dom('.sl-segment.sl-tone-good').hasAttribute('style', 'flex-grow: 296').hasAttribute('title', 'Completed: 296 (99%)');
        assert
            .dom('[data-test-breakdown-segments]')
            .doesNotHaveClass('is-empty')
            .hasAttribute('role', 'img')
            .hasAttribute('aria-label', 'Pending 3 (1%), In progress 0 (0%), Completed 296 (99%), Canceled 1 (<1%)');
    });

    test('the legend lists every part with its count and share', async function (assert) {
        this.set('items', STATUSES);
        await render(hbs`<Dashboard::Statistics::Breakdown @title="Orders" @items={{this.items}} />`);

        assert.dom('[data-test-breakdown-item]').exists({ count: 4 });
        assert.dom('[data-test-breakdown-item="active"] .sl-legend-count').hasText('0');
        assert.dom('[data-test-breakdown-item="active"] .sl-legend-share').hasText('0%');
        assert.dom('[data-test-breakdown-item="canceled"] .sl-legend-share').hasText('<1%', 'a sliver is not rounded to nothing');
        assert.dom('[data-test-breakdown-item="completed"] .sl-dot').hasClass('sl-tone-good');
        assert.dom('[data-test-breakdown-item] button').doesNotExist('rows are not buttons without @onSelect');
    });

    test('with @onSelect a legend row picks its status', async function (assert) {
        const picked = [];
        this.set('items', STATUSES);
        this.set('selected', 'completed');
        this.set('onSelect', (key) => picked.push(key));
        await render(hbs`<Dashboard::Statistics::Breakdown @title="Orders" @items={{this.items}} @selected={{this.selected}} @onSelect={{this.onSelect}} />`);

        assert.dom('[data-test-breakdown-item="completed"] button').hasAttribute('aria-pressed', 'true').hasClass('is-selected');
        assert.dom('[data-test-breakdown-item="pending"] button').hasAttribute('aria-pressed', 'false');

        await click('[data-test-breakdown-item="pending"] button');
        assert.deepEqual(picked, ['pending']);
    });

    test('nothing counted is an empty bar', async function (assert) {
        this.set('items', [
            { key: 'active', label: 'Active', count: 0, tone: 'good' },
            { key: 'inactive', label: 'Inactive', count: 0, tone: 'neutral' },
        ]);
        await render(hbs`<Dashboard::Statistics::Breakdown @title="Members" @items={{this.items}} />`);

        assert.dom('[data-test-breakdown-segments]').hasClass('is-empty');
        assert.dom('.sl-segment').doesNotExist();
        assert.dom('.sl-legend-share').hasText('0%');
    });

    test('kind "bars" ranks the parts against the largest', async function (assert) {
        this.set('items', [
            { key: 'user', label: 'User', count: 8, tone: 'accent' },
            { key: 'admin', label: 'Admin', count: 2, tone: 'accent' },
        ]);
        await render(hbs`<Dashboard::Statistics::Breakdown @title="Members by type" @kind="bars" @items={{this.items}} />`);

        assert.dom('[data-test-breakdown="bars"]').exists();
        assert.dom('[data-test-breakdown-segments]').doesNotExist();
        assert.dom('[data-test-breakdown-item="user"] .sl-bars-fill').hasAttribute('style', 'width: 100%');
        assert.dom('[data-test-breakdown-item="admin"] .sl-bars-fill').hasAttribute('style', 'width: 25%');
        assert.dom('[data-test-breakdown-item="admin"] .sl-bars-value').hasText('2');
    });

    test('no items at all', async function (assert) {
        await render(hbs`<Dashboard::Statistics::Breakdown @title="Nothing" />`);

        assert.dom('[data-test-breakdown-segments]').hasClass('is-empty');
        assert.dom('[data-test-breakdown-item]').doesNotExist();
    });
});
