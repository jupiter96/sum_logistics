import { module, test } from 'qunit';
import { setupRenderingTest } from '@summit_logistics/console/tests/helpers';
import { render } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';

module('Integration | Component | dashboard/statistics/sparkline', function (hooks) {
    setupRenderingTest(hooks);

    test('it draws the values as a line with a fill under it', async function (assert) {
        this.set('values', [0, 5, 10]);
        await render(hbs`<Dashboard::Statistics::Sparkline @values={{this.values}} class="extra" />`);

        assert.dom('[data-test-sparkline]').hasAttribute('viewBox', '0 0 100 32').hasAttribute('aria-hidden', 'true').hasClass('extra');
        assert.dom('.sl-spark-line').hasAttribute('d', 'M0.00 30.00 L50.00 16.00 L100.00 2.00', 'lowest at the bottom, highest at the top');
        assert.dom('.sl-spark-area').hasAttribute('d', 'M0.00 30.00 L50.00 16.00 L100.00 2.00 L100 32 L0 32 Z');
    });

    test('a flat series sits low in the box', async function (assert) {
        this.set('values', [3, 3, '3']);
        await render(hbs`<Dashboard::Statistics::Sparkline @values={{this.values}} />`);

        assert.dom('.sl-spark-line').hasAttribute('d', 'M0.00 24.00 L50.00 24.00 L100.00 24.00');
    });

    test('stray values count as zero', async function (assert) {
        this.set('values', [null, 'x', 4]);
        await render(hbs`<Dashboard::Statistics::Sparkline @values={{this.values}} />`);

        assert.dom('.sl-spark-line').hasAttribute('d', 'M0.00 30.00 L50.00 30.00 L100.00 2.00');
    });

    test('nothing is drawn for fewer than two values', async function (assert) {
        this.set('values', [7]);
        await render(hbs`<Dashboard::Statistics::Sparkline @values={{this.values}} />`);
        assert.dom('[data-test-sparkline]').doesNotExist();

        await render(hbs`<Dashboard::Statistics::Sparkline />`);
        assert.dom('[data-test-sparkline]').doesNotExist('no values at all');
    });
});
