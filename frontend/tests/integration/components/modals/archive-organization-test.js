import { module, test } from 'qunit';
import { setupRenderingTest } from '@summit_logistics/console/tests/helpers';
import { fillIn, render } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';

module('Integration | Component | modals/archive-organization', function (hooks) {
    setupRenderingTest(hooks);

    test('the button waits for the phrase, and the reason is kept', async function (assert) {
        const set = {};
        Object.defineProperty(this.owner.lookup('service:modals-manager'), 'setOption', { value: (key, value) => (set[key] = value) });
        this.set('options', { title: 'Archive Organization', subject: 'Acme', phrase: 'Acme' });
        await render(hbs`<Modals::ArchiveOrganization @modalIsOpened={{true}} @options={{this.options}} />`);

        assert.dom('[data-test-archive-subject]').containsText('Acme').containsText('Nothing is deleted');

        await fillIn('[data-test-archive-phrase]', 'acme');
        assert.true(set.acceptButtonDisabled);

        await fillIn('[data-test-archive-phrase]', ' Acme ');
        assert.false(set.acceptButtonDisabled);

        await fillIn('[data-test-archive-reason]', 'Merged');
        assert.strictEqual(set.reason, 'Merged');
    });
});
