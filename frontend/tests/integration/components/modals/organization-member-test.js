import { module, test } from 'qunit';
import { setupRenderingTest } from '@summit_logistics/console/tests/helpers';
import { click, fillIn, findAll, render } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import Service from '@ember/service';
import { MemberForm } from '@summit_logistics/console/utils/organization-admin';

module('Integration | Component | modals/organization-member', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        this.owner.lookup('service:intl').setLocale('en-us');
        class FetchStub extends Service {
            get(path) {
                return Promise.resolve(
                    path === 'admin/organizations/company_1/roles'
                        ? {
                              roles: [
                                  { id: 'r1', name: 'Dispatcher', custom: true },
                                  { id: 'r2', name: 'Administrator', custom: false },
                              ],
                          }
                        : {}
                );
            }
        }
        this.owner.register('service:fetch', FetchStub);
        this.form = new MemberForm();
        this.set('options', { title: 'Add to Acme', organization: { public_id: 'company_1', name: 'Acme' }, form: this.form });
    });

    const renderModal = () => render(hbs`<Modals::OrganizationMember @modalIsOpened={{true}} @options={{this.options}} />`);

    test('somebody with an account is picked and given a role', async function (assert) {
        await renderModal();

        assert.dom('[data-test-person-picker]').exists();
        assert.deepEqual(
            findAll('[data-test-role-select] option').map((option) => option.textContent.trim()),
            ['Select a role', 'Dispatcher (custom)', 'Administrator']
        );
        assert.dom('[data-test-member-help]').containsText('join at once');

        await fillIn('[data-test-role-select]', 'r2');
        assert.strictEqual(this.form.role, 'r2');

        await click('[data-test-member-invite]');
        assert.true(this.form.invite);
        assert.dom('[data-test-member-help]').containsText('once they accept');

        await click('[data-test-member-owner]');
        assert.true(this.form.owner);
        assert.dom('[data-test-member-invite]').doesNotExist('an owner joins at once');
    });

    test('somebody new is named', async function (assert) {
        await renderModal();
        await click('[data-test-member-mode="new"]');

        assert.dom('[data-test-person-picker]').doesNotExist();
        assert.dom('[data-test-member-invite]').doesNotExist();
        await fillIn('[data-test-member-name]', 'Ana');
        await fillIn('[data-test-member-email]', 'ana@acme.test');

        assert.strictEqual(this.form.name, 'Ana');
        assert.strictEqual(this.form.email, 'ana@acme.test');
        assert.dom('[data-test-member-help]').containsText('choose a password');
    });
});
