import { module, test } from 'qunit';
import { setupTest } from '@summit_logistics/console/tests/helpers';
import Service from '@ember/service';

const ACME = { uuid: 'uuid-1', public_id: 'company_1', name: 'Acme', country: 'SG' };
const BETA = { uuid: 'uuid-2', public_id: 'company_2', name: 'Beta' };

module('Unit | Service | organization-actions', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.requests = [];
        this.response = {};
        this.failure = null;
        const context = this;

        const request =
            (method) =>
            (path, data = null) => {
                if (path === 'admin/organizations/summary') {
                    context.summaries = (context.summaries ?? 0) + 1;
                    return Promise.resolve({ totals: { total: context.summaries } });
                }

                context.requests.push({ method, path, data });

                return context.failure ? Promise.reject(context.failure) : Promise.resolve(context.response);
            };

        class FetchStub extends Service {
            get = request('GET');
            post = request('POST');
            patch = request('PATCH');
            delete = request('DELETE');
        }
        class NotificationsStub extends Service {
            all = [];
            success = (message) => this.all.push(['success', message]);
            warning = (message) => this.all.push(['warning', message]);
            serverError = (error) => this.all.push(['error', error.message]);
        }
        class ModalsManagerStub extends Service {
            show(name, options) {
                this.name = name;
                this.options = options;
            }
            confirm(options) {
                this.show('confirm', options);
            }
            setOption(key, value) {
                this.options[key] = value;
            }
            getOption(key) {
                return this.options[key];
            }
        }

        this.owner.register('service:fetch', FetchStub);
        this.owner.register('service:notifications', NotificationsStub);
        this.owner.register('service:modals-manager', ModalsManagerStub);

        this.actions = this.owner.lookup('service:organization-actions');
        this.modals = this.owner.lookup('service:modals-manager');
        this.notifications = this.owner.lookup('service:notifications').all;

        this.refreshed = 0;
        Object.defineProperty(this.actions.router, 'refresh', { configurable: true, value: () => this.refreshed++ });

        /** Presses the dialog's button, recording what it does to the dialog. */
        this.accept = async () => {
            this.dialog = [];
            await this.modals.options.confirm(
                { startLoading: () => this.dialog.push('loading'), stopLoading: () => this.dialog.push('ready'), getOption: (key) => this.modals.getOption(key) },
                () => this.dialog.push('closed')
            );
        };
    });

    test('editing sends only what changed, then reloads the page and the tab counts', async function (assert) {
        this.actions.edit(ACME);
        assert.strictEqual(this.modals.name, 'modals/organization-details');

        this.modals.options.draft.name = 'Acme Asia';
        await this.accept();

        assert.deepEqual(this.requests, [{ method: 'PATCH', path: 'admin/organizations/company_1', data: { name: 'Acme Asia' } }]);
        assert.deepEqual(this.notifications, [['success', 'Organization updated.']]);
        assert.deepEqual(this.dialog, ['loading', 'closed']);
        assert.strictEqual(this.refreshed, 1);
        assert.strictEqual(this.summaries, 1);
    });

    test('editing nothing closes the dialog, and a name cannot be emptied', async function (assert) {
        this.actions.edit(ACME);
        await this.accept();
        assert.deepEqual(this.dialog, ['closed']);

        this.modals.options.draft.name = ' ';
        await this.accept();
        assert.deepEqual(this.dialog, [], 'it stays open');
        assert.deepEqual(this.notifications, [['warning', 'An organization needs a name.']]);
        assert.deepEqual(this.requests, []);
    });

    test('what the API refuses stays in the dialog', async function (assert) {
        this.failure = new Error('The website must be a valid URL.');
        this.actions.edit(ACME);
        this.modals.options.draft.website_url = 'nope';

        await this.accept();

        assert.deepEqual(this.dialog, ['loading', 'ready']);
        assert.deepEqual(this.notifications, [['error', 'The website must be a valid URL.']]);
        assert.strictEqual(this.refreshed, 0);
    });

    test('a status says what it does before it is set', async function (assert) {
        this.actions.setStatus(ACME, 'suspended');
        assert.strictEqual(this.modals.options.title, 'Suspend Organization');
        assert.ok(this.modals.options.body.includes('can no longer use the console'));
        assert.strictEqual(this.modals.options.acceptButtonScheme, 'danger');

        await this.accept();
        assert.deepEqual(this.requests, [{ method: 'PATCH', path: 'companies/uuid-1/status', data: { status: 'suspended' } }]);
        assert.deepEqual(this.notifications, [['success', 'Acme was suspended.']]);
        assert.strictEqual(this.refreshed, 1);

        this.actions.setStatus(ACME, 'inactive');
        assert.ok(this.modals.options.body.includes('only a label'));
    });

    test('archiving takes a typed confirmation and a reason', async function (assert) {
        let done = 0;
        this.actions.archive(ACME, () => done++);
        assert.strictEqual(this.modals.name, 'modals/archive-organization');
        assert.strictEqual(this.modals.options.phrase, 'Acme');
        assert.true(this.modals.options.acceptButtonDisabled, 'until the name has been typed');

        this.modals.setOption('reason', '  Merged  ');
        await this.accept();

        assert.deepEqual(this.requests, [{ method: 'DELETE', path: 'admin/organizations/company_1', data: { reason: 'Merged' } }]);
        assert.deepEqual(this.notifications, [['success', 'Acme was archived.']]);
        assert.strictEqual(done, 1);
        assert.strictEqual(this.refreshed, 0, 'the caller says where to go next');
    });

    test('an archived organization is restored', async function (assert) {
        this.actions.restore(ACME);
        await this.accept();

        assert.deepEqual(this.requests, [{ method: 'POST', path: 'admin/organizations/company_1/restore', data: null }]);
        assert.deepEqual(this.notifications, [['success', 'Acme was restored.']]);
    });

    test('several organizations are given a status together', async function (assert) {
        this.response = { done: 1, failed: [{ id: 'company_2', name: 'Beta', error: 'It is yours.' }] };
        this.actions.setStatuses([ACME, BETA], 'inactive');
        assert.ok(this.modals.options.body.includes('Acme and Beta'));

        await this.accept();

        assert.deepEqual(this.requests, [{ method: 'POST', path: 'admin/organizations/bulk', data: { action: 'deactivate', organizations: ['company_1', 'company_2'] } }]);
        assert.deepEqual(this.notifications, [
            ['success', '1 organization was marked as inactive.'],
            ['warning', 'Beta: It is yours.'],
        ]);
        assert.deepEqual(this.dialog, ['loading', 'closed']);
    });

    test('several organizations are archived together', async function (assert) {
        this.response = { done: 2, failed: [] };
        this.actions.archiveAll([ACME, BETA]);
        assert.strictEqual(this.modals.options.phrase, 'ARCHIVE');

        await this.accept();

        assert.deepEqual(this.requests[0].data, { action: 'archive', organizations: ['company_1', 'company_2'], reason: null });
        assert.deepEqual(this.notifications, [['success', '2 organizations were archived.']]);
    });

    test('organizations are named, up to a point', function (assert) {
        const named = (...names) => this.actions.describe(names.map((name) => ({ name })));

        assert.strictEqual(named('A'), 'A');
        assert.strictEqual(named('A', 'B'), 'A and B');
        assert.strictEqual(named('A', 'B', 'C', 'D'), 'A, B and 2 more');
    });

    test('a member is added once the form is complete', async function (assert) {
        this.response = { user: { name: 'Ana' }, joined: true, invited: false, invitation_sent: false };
        this.actions.addMember(ACME, { invite: true });
        assert.strictEqual(this.modals.name, 'modals/organization-member');
        assert.strictEqual(this.modals.options.organization, ACME);

        await this.accept();
        assert.deepEqual(this.notifications.splice(0), [['warning', 'Select a person.']]);

        Object.assign(this.modals.options.form, { person: { uuid: 'user_1' }, role: 'role_1' });
        await this.accept();
        assert.deepEqual(this.requests, [{ method: 'POST', path: 'admin/organizations/company_1/members', data: { user: 'user_1', role: 'role_1', owner: false, invite: true } }]);
        assert.deepEqual(this.notifications, [['success', 'Ana was added.']]);
        assert.strictEqual(this.refreshed, 1);
    });

    test('it says what became of the person', function (assert) {
        const announce = (joined, invited, sent) => {
            this.actions.announceMember({ user: { name: null, email: 'ana@acme.test' }, joined, invited, invitation_sent: sent });
            return this.notifications.pop();
        };

        assert.deepEqual(announce(true, false, false), ['success', 'ana@acme.test was added.']);
        assert.deepEqual(announce(false, true, true), ['success', 'ana@acme.test was invited.']);
        assert.deepEqual(announce(true, true, true), ['success', 'ana@acme.test was added, and emailed an invitation to choose a password.']);
        assert.strictEqual(announce(true, true, false)[0], 'warning');
        assert.ok(announce(false, true, false)[1].includes('could not be emailed'));
    });

    test("a member's role is changed", async function (assert) {
        const user = { uuid: 'user_1', name: 'Ana', membership: { role_id: 'role_1' } };
        this.actions.changeRole(ACME, user);
        assert.strictEqual(this.modals.options.role, 'role_1', 'starting with the role they have');

        this.modals.options.selectRole('role_2');
        await this.accept();

        assert.deepEqual(this.requests, [{ method: 'PATCH', path: 'admin/organizations/company_1/members/user_1', data: { role: 'role_2' } }]);
        assert.deepEqual(this.notifications.splice(0), [['success', 'The role of Ana was changed.']]);

        this.modals.options.selectRole(null);
        await this.accept();
        assert.deepEqual(this.notifications, [['warning', 'Select a role.']]);
    });
});

module('Unit | Service | organization-totals', function (hooks) {
    setupTest(hooks);

    test('the counts are kept when they cannot be reloaded', async function (assert) {
        let response = Promise.resolve({ totals: { total: 3 } });
        class FetchStub extends Service {
            get(path, query) {
                assert.step(`${path} ${Object.keys(query).join()}`);
                return response;
            }
        }
        this.owner.register('service:fetch', FetchStub);
        const service = this.owner.lookup('service:organization-totals');
        assert.strictEqual(service.totals, null);

        await service.load();
        assert.deepEqual(service.totals, { total: 3 });

        response = Promise.reject(new Error('offline'));
        await service.load();
        assert.deepEqual(service.totals, { total: 3 });
        assert.verifySteps(['admin/organizations/summary timezone', 'admin/organizations/summary timezone']);
    });
});
