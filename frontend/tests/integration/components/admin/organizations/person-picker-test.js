import { module, test } from 'qunit';
import { setupRenderingTest } from '@summit_logistics/console/tests/helpers';
import { click, fillIn, findAll, render } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import Service from '@ember/service';

module('Integration | Component | admin/organizations/person-picker', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        const context = this;
        this.requests = [];
        this.response = () =>
            Promise.resolve({
                people: [
                    { uuid: 'u1', name: 'Ana', email: 'ana@acme.test', phone: null, is_member: false, is_admin: true },
                    { uuid: 'u2', name: 'Bo', email: null, phone: '+6591234567', is_member: true, is_admin: false },
                ],
            });
        class FetchStub extends Service {
            get(path, query) {
                context.requests.push({ path, query });
                return context.response();
            }
        }
        class NotificationsStub extends Service {
            serverError(error) {
                context.error = error.message;
            }
        }
        this.owner.register('service:fetch', FetchStub);
        this.owner.register('service:notifications', NotificationsStub);
        this.set('pick', (person) => this.set('person', person));
        this.search = async (term) => {
            await click('[data-test-person-picker] .ember-power-select-trigger');
            await fillIn('.ember-power-select-search-input', term);
        };
    });

    test('people are found by what is typed, and members cannot be picked again', async function (assert) {
        await render(hbs`<Admin::Organizations::PersonPicker @organization="company_1" @selected={{this.person}} @onSelect={{this.pick}} />`);
        await this.search(' an ');

        assert.deepEqual(this.requests, [{ path: 'admin/organizations/people', query: { query: 'an', organization: 'company_1' } }]);
        const options = findAll('.ember-power-select-option');
        assert.dom(options[0]).containsText('Ana').containsText('ana@acme.test · system admin');
        assert.dom(options[1]).containsText('+6591234567 · already a member').hasAria('disabled', 'true');

        await click(options[0]);
        assert.strictEqual(this.person.uuid, 'u1');
        assert.dom('[data-test-person-picker] .ember-power-select-trigger').containsText('Ana');
    });

    test('a search that fails finds nobody', async function (assert) {
        this.response = () => Promise.reject(new Error('Server Error'));
        await render(hbs`<Admin::Organizations::PersonPicker @selected={{this.person}} @onSelect={{this.pick}} />`);
        await this.search('an');

        assert.deepEqual(this.requests[0].query, { query: 'an' });
        assert.strictEqual(this.error, 'Server Error');
        assert.dom('.ember-power-select-options').containsText('Nobody found');
    });
});
