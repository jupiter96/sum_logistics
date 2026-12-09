import { module, test } from 'qunit';
import { setupTest } from '@summit_logistics/console/tests/helpers';
import Service from '@ember/service';

const ROW = {
    public_id: 'company_1',
    name: 'Acme',
    status: 'suspended',
    ownerLabel: 'ana@acme.test',
    members_count: 4,
    archivedLabel: 'Dec 1, 2026',
    archived_by: 'Root',
    archived_reason: null,
    created_at: '2025-03-04T00:00:00Z',
};

module('Unit | Controller | console/admin/organizations/archived', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        const context = this;
        this.usage = { orders_count: 1200, drivers_count: null };
        this.errors = [];

        class FetchStub extends Service {
            get(path) {
                context.path = path;
                return context.usage ? Promise.resolve({ usage: context.usage }) : Promise.reject(new Error('gone'));
            }
        }
        class NotificationsStub extends Service {
            serverError(error) {
                context.errors.push(error.message);
            }
        }
        class ModalsManagerStub extends Service {
            show(name, options) {
                context.modal = { name, options };
            }
        }
        this.owner.register('service:fetch', FetchStub);
        this.owner.register('service:notifications', NotificationsStub);
        this.owner.register('service:modals-manager', ModalsManagerStub);

        this.controller = this.owner.lookup('controller:console/admin/organizations/archived');
        this.restored = [];
        this.controller.organizationActions = { restore: (organization) => this.restored.push(organization) };
    });

    test('the name opens an organization', function (assert) {
        // A handler of the whole row would also answer clicks on its menu.
        assert.strictEqual(this.controller.columns[0].onClick, this.controller.view);
    });

    test('searching starts from the first page', function (assert) {
        assert.false(this.controller.isFiltered);

        this.controller.page = 3;
        this.controller.search({ target: { value: 'acme' } });
        assert.strictEqual(this.controller.query, 'acme');
        assert.strictEqual(this.controller.page, 1);
        assert.true(this.controller.isFiltered);

        this.controller.clearSearch();
        assert.strictEqual(this.controller.query, '');
    });

    test('a row restores its organization', function (assert) {
        this.controller.columns
            .at(-1)
            .actions.find(({ label }) => label === 'Restore')
            .fn(ROW);

        assert.deepEqual(this.restored, [ROW]);
    });

    test('the details show who archived it, why, and what it holds', async function (assert) {
        await this.controller.view(ROW);

        assert.strictEqual(this.path, 'admin/organizations/company_1');
        assert.strictEqual(this.modal.name, 'modals/archived-organization');
        assert.strictEqual(this.modal.options.title, 'Acme');

        const fact = (key) => this.modal.options.facts.find((candidate) => candidate.key === key).value;
        assert.strictEqual(fact('archived'), 'Dec 1, 2026 by Root');
        assert.strictEqual(fact('reason'), '—');
        assert.strictEqual(fact('status'), 'Suspended');
        assert.strictEqual(fact('members'), '4');
        assert.strictEqual(fact('orders'), new Intl.NumberFormat().format(1200));
        assert.strictEqual(fact('drivers'), 'Unavailable', 'an extension that is not installed has no count');

        let closed = 0;
        await this.modal.options.confirm({}, () => closed++);
        assert.strictEqual(closed, 1, 'the details make way for the question');
        assert.deepEqual(this.restored, [ROW]);
    });

    test('details that do not load are reported', async function (assert) {
        this.usage = null;
        await this.controller.view(ROW);

        assert.deepEqual(this.errors, ['gone']);
        assert.strictEqual(this.modal, undefined);
    });
});
