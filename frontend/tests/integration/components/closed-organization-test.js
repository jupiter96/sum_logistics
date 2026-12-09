import { module, test } from 'qunit';
import { setupRenderingTest } from '@summit_logistics/console/tests/helpers';
import { click, findAll, render } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import Service from '@ember/service';

const ACME = { uuid: 'acme', name: 'Acme', status: 'suspended' };
const BETA = { uuid: 'beta', name: 'Beta', status: null };
const GONE = { uuid: 'gone', name: 'Gone', status: 'suspended' };

module('Integration | Component | closed-organization', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(function () {
        const context = this;
        this.requests = [];
        this.access = () => Promise.resolve({ open: false, message: 'This organization is suspended.' });

        class FetchStub extends Service {
            get(path) {
                context.requests.push(path);
                return context.access();
            }
        }
        class SessionStub extends Service {
            invalidateWithLoader() {
                context.signedOut = true;
            }
        }
        this.owner.register('service:fetch', FetchStub);
        this.owner.register('service:session', SessionStub);
        this.renderAs = (user = {}) => {
            class CurrentUserStub extends Service {
                companyId = user.companyId ?? 'acme';
                isAdmin = user.isAdmin ?? false;
                organizations = user.organizations ?? [ACME, BETA, GONE];
            }
            this.owner.register('service:current-user', CurrentUserStub);
            this.set('onSwitch', (organization) => (this.switched = organization));

            return render(hbs`<ClosedOrganization @onSwitch={{this.onSwitch}}><p data-test-page></p></ClosedOrganization>`);
        };
    });

    test('a suspended organization says so in place of its pages', async function (assert) {
        await this.renderAs();

        assert.deepEqual(this.requests, ['auth/organization-access']);
        assert.dom('[data-test-page]').doesNotExist();
        assert.dom('[data-test-closed-message]').hasText('This organization is suspended.');

        assert.deepEqual(
            findAll('[data-test-switch-organization]').map((button) => button.dataset.testSwitchOrganization),
            ['beta'],
            'only those that are open are offered'
        );
        await click('[data-test-switch-organization="beta"]');
        assert.strictEqual(this.switched, BETA);

        await click('[data-test-closed-sign-out]');
        assert.true(this.signedOut);
    });

    test("an archived organization is not among the user's", async function (assert) {
        await this.renderAs({ organizations: [] });

        assert.dom('[data-test-closed-organization]').exists();
        assert.dom('[data-test-switch-organization]').doesNotExist();
    });

    test('the API has the last word', async function (assert) {
        this.access = () => Promise.resolve({ open: true, message: null });
        await this.renderAs({ organizations: [{ ...ACME, status: 'inactive' }] });

        assert.strictEqual(this.requests.length, 1);
        assert.dom('[data-test-page]').exists('inactive is only a label');
    });

    test('without an answer the pages show', async function (assert) {
        this.access = () => Promise.reject(new Error('offline'));
        await this.renderAs();

        assert.dom('[data-test-page]').exists();
    });

    test('nothing is asked for an open organization', async function (assert) {
        await this.renderAs({ companyId: 'beta' });

        assert.dom('[data-test-page]').exists();
        assert.deepEqual(this.requests, []);
    });

    test('nothing is asked of an admin', async function (assert) {
        await this.renderAs({ isAdmin: true });

        assert.dom('[data-test-page]').exists();
        assert.deepEqual(this.requests, []);
    });
});
