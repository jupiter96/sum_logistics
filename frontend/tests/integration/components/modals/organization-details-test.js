import { module, test } from 'qunit';
import { setupRenderingTest } from '@summit_logistics/console/tests/helpers';
import { click, fillIn, findAll, render } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import Service from '@ember/service';
import { OrganizationDraft } from '@summit_logistics/console/utils/organization-admin';

module('Integration | Component | modals/organization-details', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(async function () {
        this.owner.lookup('service:intl').setLocale('en-us');
        class FetchStub extends Service {
            get(path) {
                return Promise.resolve(path === 'lookup/timezones' ? ['Asia/Seoul', 'Asia/Singapore'] : [{ cca2: 'SG', name: 'Singapore', emoji: '' }]);
            }
        }
        this.owner.register('service:fetch', FetchStub);
        this.draft = new OrganizationDraft({
            name: 'Acme',
            description: 'Movers',
            currency: 'SGD',
            country: 'SG',
            timezone: 'Asia/Singapore',
            trial_ends_at: new Date('2027-01-31T12:00:00Z'),
        });
        this.set('options', { title: 'Edit Organization', draft: this.draft });
        await render(hbs`<Modals::OrganizationDetails @modalIsOpened={{true}} @options={{this.options}} />`);
    });

    test('it shows what the organization has', function (assert) {
        assert.dom('[data-test-organization-name]').hasValue('Acme');
        assert.dom('[data-test-organization-description]').hasValue('Movers');
        assert.dom('[data-test-organization-trial]').hasValue('2027-01-31');
        const selected = findAll('.ember-power-select-selected-item').map((item) => item.textContent.trim());
        assert.ok(selected.some((text) => text.includes('SGD')));
        assert.ok(selected.includes('Asia/Singapore'));
        assert.deepEqual(this.draft.changes, {}, 'showing it changes nothing');
    });

    test('its fields edit the draft', async function (assert) {
        await fillIn('[data-test-organization-name]', 'Acme Asia');
        await fillIn('[data-test-organization-description]', '');
        await fillIn('[data-test-organization-website]', 'https://acme.test');
        await fillIn('[data-test-organization-trial]', '2027-02-28');

        await click(findAll('.ember-power-select-trigger').find((element) => element.textContent.includes('Asia/Singapore')));
        await click(findAll('.ember-power-select-option').find((option) => option.textContent.includes('Seoul')));

        assert.deepEqual(this.draft.changes, {
            name: 'Acme Asia',
            description: null,
            website_url: 'https://acme.test',
            timezone: 'Asia/Seoul',
            trial_ends_at: '2027-02-28',
        });
    });
});
