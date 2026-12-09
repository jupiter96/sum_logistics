import { module, test } from 'qunit';
import { setupTest } from '@summit_logistics/console/tests/helpers';
import Service from '@ember/service';

const INVITATION = { uuid: 'invite_1', email: 'ana@acme.test' };

module('Unit | Controller | console/admin/organizations/details/invitations', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        const context = this;
        this.requests = [];
        this.response = { sent: true };
        this.failure = null;
        const request = (method) => (path) => {
            context.requests.push(`${method} ${path}`);
            return context.failure ? Promise.reject(context.failure) : Promise.resolve(context.response);
        };

        class FetchStub extends Service {
            post = request('POST');
            delete = request('DELETE');
        }
        class NotificationsStub extends Service {
            all = [];
            success = (message) => this.all.push(['success', message]);
            warning = (message) => this.all.push(['warning', message]);
            serverError = (error) => this.all.push(['error', error.message]);
        }
        class ModalsManagerStub extends Service {
            confirm(options) {
                context.prompt = options;
            }
        }
        this.owner.register('service:fetch', FetchStub);
        this.owner.register('service:notifications', NotificationsStub);
        this.owner.register('service:modals-manager', ModalsManagerStub);

        this.controller = this.owner.lookup('controller:console/admin/organizations/details/invitations');
        this.controller.model = { organization: { public_id: 'company_1' }, invitations: [] };
        this.notifications = this.owner.lookup('service:notifications').all;
        this.refreshed = 0;
        Object.defineProperty(this.controller.router, 'refresh', { configurable: true, value: () => this.refreshed++ });
        this.act = (label) =>
            this.controller.columns
                .at(-1)
                .actions.find((action) => action.label === label)
                .fn(INVITATION);
    });

    test('inviting asks for a person, and to ask them first', function (assert) {
        const calls = [];
        this.controller.organizationActions = { addMember: (...args) => calls.push(args) };

        this.controller.invite();

        assert.deepEqual(calls, [[{ public_id: 'company_1' }, { invite: true }]]);
    });

    test('an invitation is sent again', async function (assert) {
        await this.act('Send Again');
        assert.deepEqual(this.requests, ['POST admin/organizations/company_1/invitations/invite_1/resend']);
        assert.deepEqual(this.notifications.splice(0), [['success', 'The invitation was sent to ana@acme.test.']]);
        assert.strictEqual(this.refreshed, 1);

        this.response = { sent: false };
        await this.act('Send Again');
        assert.deepEqual(this.notifications.splice(0), [['warning', 'The invitation to ana@acme.test could not be emailed.']]);

        this.failure = new Error('gone');
        await this.act('Send Again');
        assert.deepEqual(this.notifications, [['error', 'gone']]);
        assert.strictEqual(this.refreshed, 2);
    });

    test('revoking an invitation is confirmed first', async function (assert) {
        this.act('Revoke');
        assert.ok(this.prompt.body.includes('ana@acme.test'));
        assert.deepEqual(this.requests, []);

        await this.prompt.confirm({ startLoading() {} });
        assert.deepEqual(this.requests, ['DELETE admin/organizations/company_1/invitations/invite_1']);
        assert.deepEqual(this.notifications.splice(0), [['success', 'The invitation was revoked.']]);
        assert.strictEqual(this.refreshed, 1);

        this.failure = new Error('gone');
        await this.prompt.confirm({ startLoading() {} });
        assert.deepEqual(this.notifications, [['error', 'gone']]);
    });
});
