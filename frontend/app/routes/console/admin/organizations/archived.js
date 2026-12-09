import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';
import { listQuery } from '@summit_logistics/console/utils/organization-admin';
import { formatDate } from '@summit_logistics/console/utils/dashboard-statistics';

export default class ConsoleAdminOrganizationsArchivedRoute extends Route {
    @service fetch;

    queryParams = {
        page: { refreshModel: true },
        limit: { refreshModel: true },
        query: { refreshModel: true },
    };

    async model({ page, limit, query }) {
        const { organizations, meta } = await this.fetch.get('admin/organizations/archived', listQuery({ page, limit, query }));

        return {
            meta,
            rows: organizations.map((organization) => ({
                ...organization,
                ownerLabel: organization.owner?.email ?? organization.owner?.name ?? 'No owner',
                archivedLabel: formatDate(organization.archived_at),
            })),
        };
    }
}
