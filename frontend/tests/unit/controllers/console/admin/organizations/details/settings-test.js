import { module, test } from 'qunit';
import { setupTest } from '@summit_logistics/console/tests/helpers';
import Service from '@ember/service';
import { formatDay } from '@summit_logistics/console/utils/dashboard-statistics';

/**
 * Every action on this controller opens a modal and does its work in the confirm callback,
 * so each test opens the modal, inspects what it was configured with, then drives confirm.
 */
module('Unit | Controller | console/admin/organizations/details/settings', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.patched = [];
        this.patchRejectsWith = null;
        const context = this;

        class FetchStub extends Service {
            patch(path, payload) {
                context.patched.push({ path, payload });
                return context.patchRejectsWith ? Promise.reject(context.patchRejectsWith) : Promise.resolve({ ok: true });
            }
        }
        class NotificationsStub extends Service {
            successes = [];
            serverErrors = [];
            success(message) {
                this.successes.push(message);
            }
            serverError(error) {
                this.serverErrors.push(error);
            }
        }
        class ModalsManagerStub extends Service {
            shown = [];
            confirmed = [];
            show(name, options) {
                this.shown.push({ name, options });
            }
            confirm(options) {
                this.confirmed.push(options);
            }
        }

        this.owner.register('service:fetch', FetchStub);
        this.owner.register('service:notifications', NotificationsStub);
        this.owner.register('service:modals-manager', ModalsManagerStub);

        this.build = () => {
            const controller = this.owner.lookup('controller:console/admin/organizations/details/settings');
            controller.model = {
                uuid: 'co_1',
                name: 'Summit_logistics',
            };

            this.refreshes = 0;
            Object.defineProperty(controller.router, 'refresh', {
                configurable: true,
                value: () => {
                    this.refreshes++;
                    return 'refreshed';
                },
            });

            return controller;
        };
        this.modals = () => this.owner.lookup('service:modals-manager');
        this.notifications = () => this.owner.lookup('service:notifications');
        this.modal = () => {
            const calls = [];
            return { calls, startLoading: () => calls.push('startLoading') };
        };
    });

    test('editing, the status and archiving go through organization-actions', function (assert) {
        const controller = this.build();
        const calls = [];
        controller.organizationActions = {
            edit: (...args) => calls.push(['edit', ...args]),
            setStatus: (...args) => calls.push(['setStatus', ...args]),
            archive: (...args) => calls.push(['archive', ...args]),
        };
        const transitions = [];
        Object.defineProperty(controller.router, 'transitionTo', { configurable: true, value: (route) => transitions.push(route) });

        controller.editOrganization();
        assert.deepEqual(calls.pop(), ['edit', controller.model]);

        controller.setStatus('suspended');
        assert.deepEqual(calls.pop(), ['setStatus', controller.model, 'suspended']);

        controller.archive();
        const [name, organization, onDone] = calls.pop();
        assert.strictEqual(name, 'archive');
        assert.strictEqual(organization, controller.model);
        onDone();
        assert.deepEqual(transitions, ['console.admin.organizations.archived']);
    });

    test('the settings list what can be edited', function (assert) {
        const controller = this.build();
        controller.model = { name: 'Acme', country: 'SG', trial_ends_at: new Date('2027-01-31T23:59:59Z') };

        const value = (label) => controller.settings.find((setting) => setting.label === label).value;
        assert.strictEqual(value('Name'), 'Acme');
        assert.strictEqual(value('Country'), 'SG');
        assert.strictEqual(value('Trial ends'), formatDay('2027-01-31'));
        assert.strictEqual(value('Plan'), undefined);

        controller.model = undefined;
        assert.strictEqual(value('Trial ends'), null, 'no trial and no organization are no trouble');
    });

    test('setOnboarding words its prompt for completing onboarding', function (assert) {
        this.build().setOnboarding(true);

        const options = this.modals().confirmed[0];
        assert.strictEqual(options.title, 'Mark Onboarding Complete');
        assert.strictEqual(options.body, 'Mark this organization onboarding as complete?');
        assert.strictEqual(options.acceptButtonText, 'Mark Complete');
    });

    test('setOnboarding words its prompt for reopening onboarding', function (assert) {
        this.build().setOnboarding(false);

        const options = this.modals().confirmed[0];
        assert.strictEqual(options.title, 'Mark Onboarding Incomplete');
        assert.strictEqual(options.body, 'Mark this organization onboarding as incomplete?');
        assert.strictEqual(options.acceptButtonText, 'Mark Incomplete');
    });

    test('confirming an onboarding change patches the organization and reloads', async function (assert) {
        this.build().setOnboarding(true);

        await this.modals().confirmed[0].confirm(this.modal());

        assert.deepEqual(this.patched, [{ path: 'companies/co_1/onboarding', payload: { completed: true } }]);
        assert.deepEqual(this.notifications().successes, ['Organization onboarding updated.']);
        assert.strictEqual(this.refreshes, 1);
    });

    test('a failed onboarding change is reported and nothing reloads', async function (assert) {
        const failure = new Error('onboarding patch rejected');
        this.patchRejectsWith = failure;
        this.build().setOnboarding(false);

        await this.modals().confirmed[0].confirm(this.modal());

        assert.deepEqual(this.notifications().serverErrors, [failure]);
        assert.strictEqual(this.refreshes, 0);
    });
});
