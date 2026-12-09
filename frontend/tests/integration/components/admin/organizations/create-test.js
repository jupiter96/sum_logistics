import { module, test } from 'qunit';
import { setupRenderingTest } from '@summit_logistics/console/tests/helpers';
import { click, fillIn, render, triggerEvent } from '@ember/test-helpers';
import { hbs } from 'ember-cli-htmlbars';
import Service from '@ember/service';
import AdminOrganizationsCreateComponent from '@summit_logistics/console/components/admin/organizations/create';
import { captureComponent } from '@summit_logistics/console/tests/helpers/capture-component';
import readerTimeZone from '@summit_logistics/console/utils/reader-time-zone';

module('Integration | Component | admin/organizations/create', function (hooks) {
    setupRenderingTest(hooks);

    hooks.beforeEach(async function () {
        this.owner.lookup('service:intl').setLocale('en-us');
        const context = this;
        this.posted = [];
        this.created = { company: { public_id: 'company_1', name: 'Acme' }, invited: true, invitation_sent: true };
        this.failure = null;

        class FetchStub extends Service {
            get(path) {
                return Promise.resolve(path === 'lookup/timezones' ? ['Asia/Singapore', 'UTC'] : []);
            }
            post(path, data) {
                context.posted.push({ path, data });
                return context.failure ? Promise.reject(context.failure) : Promise.resolve(context.created);
            }
        }
        class NotificationsStub extends Service {
            all = [];
            success = (message) => this.all.push(['success', message]);
            warning = (message) => this.all.push(['warning', message]);
            serverError = (error) => this.all.push(['error', error.message]);
        }
        this.owner.register('service:fetch', FetchStub);
        this.owner.register('service:notifications', NotificationsStub);
        this.notifications = this.owner.lookup('service:notifications').all;

        this.transitions = [];
        Object.defineProperty(this.owner.lookup('service:router'), 'transitionTo', { configurable: true, value: (...args) => this.transitions.push(args) });

        this.captured = captureComponent(this.owner, 'admin/organizations/create', AdminOrganizationsCreateComponent);
        await render(hbs`<Admin::Organizations::Create />`);
        // Past the browser's own checks, to reach the component's.
        this.submit = () => triggerEvent('[data-test-organization-create]', 'submit');
    });

    test('it creates an organization with a new owner', async function (assert) {
        await fillIn('[data-test-organization-name]', ' Acme ');
        await fillIn('[data-test-organization-description]', 'Movers');
        await fillIn('[data-test-owner-name]', 'Olga');
        await fillIn('[data-test-owner-email]', 'olga@acme.test');
        await this.submit();

        assert.deepEqual(this.posted, [
            {
                path: 'admin/organizations',
                data: {
                    name: 'Acme',
                    description: 'Movers',
                    timezone: readerTimeZone(),
                    status: 'active',
                    onboarding_completed: true,
                    owner: { name: 'Olga', email: 'olga@acme.test', phone: null },
                },
            },
        ]);
        assert.deepEqual(this.notifications, [['success', 'Acme was created and its owner was invited.']]);
        assert.deepEqual(this.transitions, [['console.admin.organizations.details', 'company_1']]);
    });

    test('it says what is missing', async function (assert) {
        const warned = () => this.notifications.pop()?.[1];

        await this.submit();
        assert.strictEqual(warned(), 'An organization needs a name.');

        await fillIn('[data-test-organization-name]', 'Acme');
        await this.submit();
        assert.strictEqual(warned(), "Enter the owner's name and email.");

        await click('[data-test-owner-mode="existing"]');
        await this.submit();
        assert.strictEqual(warned(), 'Select the person who owns the organization.');
        assert.deepEqual(this.posted, []);
    });

    test('the owner can be somebody with an account, or nobody yet', async function (assert) {
        this.created = { company: { public_id: 'company_1', name: 'Acme' }, invited: false, invitation_sent: false };
        await fillIn('[data-test-organization-name]', 'Acme');

        await click('[data-test-owner-mode="existing"]');
        assert.dom('[data-test-person-picker]').exists();
        this.captured.instance.selectOwner({ uuid: 'user_1', name: 'Olga' });
        await this.submit();
        assert.deepEqual(this.posted.pop().data.owner, { user: 'user_1' });
        assert.deepEqual(this.notifications.pop(), ['success', 'Acme was created.']);

        await click('[data-test-owner-mode="none"]');
        assert.dom('[data-test-owner-help]').containsText('later');
        assert.dom('[data-test-person-picker]').doesNotExist();
        await this.submit();
        assert.strictEqual(this.posted.pop().data.owner, null);
    });

    test('its status and onboarding can be set', async function (assert) {
        await fillIn('[data-test-organization-name]', 'Acme');
        await click('[data-test-owner-mode="none"]');
        await fillIn('[data-test-organization-status]', 'inactive');
        await click('[data-test-organization-onboarded]');
        await this.submit();

        const { data } = this.posted[0];
        assert.strictEqual(data.status, 'inactive');
        assert.false(data.onboarding_completed);
    });

    test('an invitation that was not sent, and a refusal, are told', async function (assert) {
        await fillIn('[data-test-organization-name]', 'Acme');
        await click('[data-test-owner-mode="none"]');

        this.created.invitation_sent = false;
        await this.submit();
        assert.strictEqual(this.notifications.pop()[0], 'warning');

        this.transitions.length = 0;
        this.failure = new Error('The website must be a valid URL.');
        await this.submit();
        assert.deepEqual(this.notifications.pop(), ['error', 'The website must be a valid URL.']);
        assert.deepEqual(this.transitions, [], 'what was typed is kept');
    });

    test('it can be left', async function (assert) {
        this.captured.instance.cancel();

        assert.deepEqual(this.transitions, [['console.admin.organizations.index']]);
    });
});
