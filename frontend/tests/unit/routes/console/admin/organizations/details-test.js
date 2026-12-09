import { module, test } from 'qunit';
import { setupTest } from '@summit_logistics/console/tests/helpers';
import Service from '@ember/service';
import { formatDay } from '@summit_logistics/console/utils/dashboard-statistics';

module('Unit | Route | console/admin/organizations/details', function (hooks) {
    setupTest(hooks);

    test('model fetches the organization by public id, normalized into the store', async function (assert) {
        const requests = [];
        class FetchStub extends Service {
            get(path, query, options) {
                requests.push({ path, query, options });
                return Promise.resolve({ id: 'co_1' });
            }
        }
        this.owner.register('service:fetch', FetchStub);

        const route = this.owner.lookup('route:console/admin/organizations/details');
        const model = await route.model({ public_id: 'company_abc' });

        assert.deepEqual(requests, [
            {
                path: 'companies/find/company_abc',
                query: {},
                options: { normalizeToEmberData: true, normalizeModelType: 'company' },
            },
        ]);
        assert.deepEqual(model, { id: 'co_1' });
    });

    test('an archived organization leads to the archive; any other failure is an error', async function (assert) {
        const failure = new Error('Server Error');
        let archive = { name: 'Acme' };
        class FetchStub extends Service {
            get(path) {
                if (path.startsWith('companies/')) {
                    return Promise.reject(failure);
                }

                return path === 'admin/organizations/company_abc' ? Promise.resolve({ archive }) : Promise.reject(new Error('Not found'));
            }
        }
        class NotificationsStub extends Service {
            infos = [];
            info(message) {
                this.infos.push(message);
            }
        }
        this.owner.register('service:fetch', FetchStub);
        this.owner.register('service:notifications', NotificationsStub);

        const route = this.owner.lookup('route:console/admin/organizations/details');
        const redirects = [];
        Object.defineProperty(route.router, 'replaceWith', { configurable: true, value: (...args) => redirects.push(args) });

        await route.model({ public_id: 'company_abc' });
        assert.deepEqual(redirects, [['console.admin.organizations.archived', { queryParams: { query: 'company_abc' } }]]);
        assert.strictEqual(route.notifications.infos.length, 1);

        archive = null;
        await assert.rejects(route.model({ public_id: 'company_abc' }), /Server Error/, 'it is there and not archived');
        await assert.rejects(route.model({ public_id: 'company_none' }), /Server Error/, 'it is not there at all');
        assert.strictEqual(redirects.length, 1);
    });
});

module('Unit | Route | console/admin/organizations/details/invitations', function (hooks) {
    setupTest(hooks);

    test('model lists the invitations as they are shown', async function (assert) {
        const paths = [];
        class FetchStub extends Service {
            get(path) {
                paths.push(path);

                return Promise.resolve({
                    invitations: [
                        { uuid: 'i1', email: 'a@acme.test', name: null, is_member: false, created_at: '2026-12-01T08:00:00Z', expires_at: '2026-12-08T08:00:00Z' },
                        { uuid: 'i2', email: 'b@acme.test', name: 'Bea', is_member: true, created_at: '2026-12-02T08:00:00Z', expires_at: null },
                    ],
                });
            }
        }
        this.owner.register('service:fetch', FetchStub);
        const route = this.owner.lookup('route:console/admin/organizations/details/invitations');
        const organization = { public_id: 'company_abc' };
        route.modelFor = () => organization;

        const model = await route.model();

        assert.deepEqual(paths, ['admin/organizations/company_abc/invitations']);
        assert.strictEqual(model.organization, organization);
        assert.deepEqual(
            model.invitations.map(({ nameLabel, purpose, sentLabel, expiresLabel }) => [nameLabel, purpose, sentLabel, expiresLabel]),
            [
                ['a@acme.test', 'Join the organization', formatDay('2026-12-01'), formatDay('2026-12-08')],
                ['Bea', 'Choose a password', formatDay('2026-12-02'), null],
            ]
        );
    });
});

module('Unit | Route | console/admin/organizations/archived', function (hooks) {
    setupTest(hooks);

    test('model lists a page of archived organizations', async function (assert) {
        const requests = [];
        class FetchStub extends Service {
            get(path, query) {
                requests.push({ path, query });

                return Promise.resolve({
                    organizations: [
                        { public_id: 'company_1', owner: { name: 'Ana', email: 'ana@acme.test' }, archived_at: '2026-12-01T08:00:00Z' },
                        { public_id: 'company_2', owner: { name: 'Bo', email: null }, archived_at: '2026-12-02T08:00:00Z' },
                        { public_id: 'company_3', owner: null, archived_at: '2026-12-03T08:00:00Z' },
                    ],
                    meta: { total: 3 },
                });
            }
        }
        this.owner.register('service:fetch', FetchStub);
        const route = this.owner.lookup('route:console/admin/organizations/archived');

        const model = await route.model({ page: 2, limit: 20, query: undefined });

        assert.deepEqual(requests, [{ path: 'admin/organizations/archived', query: { page: 2, limit: 20 } }], 'a search that is not set is not sent');
        assert.deepEqual(model.meta, { total: 3 });
        assert.deepEqual(
            model.rows.map(({ ownerLabel, archivedLabel }) => [ownerLabel, archivedLabel]),
            [
                ['ana@acme.test', formatDay('2026-12-01')],
                ['Bo', formatDay('2026-12-02')],
                ['No owner', formatDay('2026-12-03')],
            ]
        );
        for (const param of ['page', 'limit', 'query']) {
            assert.true(route.queryParams[param].refreshModel, `${param} refreshes`);
        }
    });
});

module('Unit | Route | console/admin/organizations/details/activity', function (hooks) {
    setupTest(hooks);

    test('model reuses the organization already loaded by the parent route', function (assert) {
        const route = this.owner.lookup('route:console/admin/organizations/details/activity');
        const organization = { id: 'co_1' };
        let askedFor;
        route.modelFor = (name) => {
            askedFor = name;
            return organization;
        };

        assert.strictEqual(route.model(), organization, 'no second request is made');
        assert.strictEqual(askedFor, 'console.admin.organizations.details');
    });
});

module('Unit | Route | console/admin/organizations/details/extensions', function (hooks) {
    setupTest(hooks);

    test('existing extension URLs redirect to the organization overview', function (assert) {
        const route = this.owner.lookup('route:console/admin/organizations/details/extensions');
        let destination;
        Object.defineProperty(route.router, 'replaceWith', {
            configurable: true,
            value: (name) => {
                destination = name;
                return 'redirected';
            },
        });

        assert.strictEqual(route.beforeModel(), 'redirected');
        assert.strictEqual(destination, 'console.admin.organizations.details.index');
    });
});

module('Unit | Route | console/admin/organizations/details/extensions-tab', function (hooks) {
    setupTest(hooks);

    test('model pairs the organization with the requested tab slug', function (assert) {
        const route = this.owner.lookup('route:console/admin/organizations/details/extensions-tab');
        const organization = { uuid: 'co-uuid-1' };
        route.modelFor = () => organization;

        const model = route.model({ slug: 'fleet-ops' });

        assert.strictEqual(model.organization, organization);
        assert.strictEqual(model.slug, 'fleet-ops');
    });

    test('setupController exposes both to the template', function (assert) {
        const route = this.owner.lookup('route:console/admin/organizations/details/extensions-tab');
        const organization = { uuid: 'co-uuid-1' };
        const controller = {};

        route.setupController(controller, { organization, slug: 'fleet-ops' });

        assert.strictEqual(controller.organization, organization);
        assert.strictEqual(controller.slug, 'fleet-ops');
    });
});

module('Unit | Route | console/admin/organizations/details/users', function (hooks) {
    setupTest(hooks);

    hooks.beforeEach(function () {
        this.response = { users: [{ uuid: 'user_1', membership: { role_name: 'Driver', joined_at: '2026-12-01T08:00:00Z' } }], meta: { total: 1 } };
        const context = this;
        class FetchStub extends Service {
            get(path, query) {
                context.request = { path, query };
                return Promise.resolve(context.response);
            }
            jsonToModel(json, modelName) {
                return { ...json, modelName };
            }
        }
        this.owner.register('service:fetch', FetchStub);

        this.build = () => {
            const route = this.owner.lookup('route:console/admin/organizations/details/users');
            route.modelFor = () => ({ public_id: 'company_abc' });
            return route;
        };
    });

    test('every nested list param refreshes the model', function (assert) {
        const route = this.build();

        for (const param of ['nestedPage', 'nestedLimit', 'nestedSort', 'nestedQuery', 'nestedStatus', 'nestedRole']) {
            assert.true(route.queryParams[param].refreshModel, `${param} refreshes`);
        }
    });

    test('model requests a paginated page of the organization members', async function (assert) {
        const model = await this.build().model({ nestedPage: 2, nestedLimit: 10, nestedSort: '-created_at', nestedQuery: 'jane', nestedStatus: 'pending', nestedRole: '' });

        assert.strictEqual(this.request.path, 'admin/organizations/company_abc/members');
        assert.deepEqual(this.request.query, { page: 2, limit: 10, sort: '-created_at', query: 'jane', status: 'pending' }, 'a filter that is not set is not sent');
        assert.deepEqual(model.meta, { total: 1 }, 'the paging meta is kept for the table');
        assert.deepEqual(
            model.toArray(),
            [{ uuid: 'user_1', modelName: 'user', membership: { role_name: 'Driver', joined_at: '2026-12-01T08:00:00Z', joined: formatDay('2026-12-01') } }],
            'each row is turned into a user model that knows its place in the organization'
        );
    });

    test('a response that is not a list is passed through untouched', async function (assert) {
        this.response = { users: undefined, meta: {} };

        const model = await this.build().model({});

        assert.strictEqual(model.get('content'), undefined, 'nothing is mapped');
    });

    test('setupController hands the organization to the controller', function (assert) {
        const route = this.build();
        const controller = {};

        route.setupController(controller);

        assert.deepEqual(controller.company, { public_id: 'company_abc' });
    });
});
