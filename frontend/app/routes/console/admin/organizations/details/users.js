import Route from '@ember/routing/route';
import ArrayProxy from '@ember/array/proxy';
import { inject as service } from '@ember/service';
import { isArray } from '@ember/array';
import { set } from '@ember/object';
import { formatDate } from '@summit_logistics/console/utils/dashboard-statistics';
import { listQuery } from '@summit_logistics/console/utils/organization-admin';

export default class ConsoleAdminOrganizationsDetailsUsersRoute extends Route {
    @service fetch;

    queryParams = {
        nestedPage: { refreshModel: true },
        nestedLimit: { refreshModel: true },
        nestedSort: { refreshModel: true },
        nestedQuery: { refreshModel: true },
        nestedStatus: { refreshModel: true },
        nestedRole: { refreshModel: true },
    };

    model(params) {
        const company = this.modelFor('console.admin.organizations.details');

        return this.fetch
            .get(
                `admin/organizations/${company.public_id}/members`,
                listQuery({
                    page: params.nestedPage,
                    limit: params.nestedLimit,
                    sort: params.nestedSort,
                    query: params.nestedQuery,
                    status: params.nestedStatus,
                    role: params.nestedRole,
                })
            )
            .then(this.transformResults.bind(this));
    }

    transformResults({ users, meta }) {
        if (isArray(users)) {
            users = users.map((user) => this.member(user));
        }

        return ArrayProxy.create({ content: users, meta });
    }

    /**
     * The person, with their place in this organization: the role and status on their account
     * are those of the organization they are signed in to.
     */
    member({ membership, ...user }) {
        const model = this.fetch.jsonToModel(user, 'user');
        set(model, 'membership', { ...membership, joined: formatDate(membership?.joined_at) });

        return model;
    }

    setupController(controller) {
        super.setupController(...arguments);
        controller.company = this.modelFor('console.admin.organizations.details');
    }
}
