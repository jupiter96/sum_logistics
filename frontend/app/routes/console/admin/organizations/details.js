import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';

export default class ConsoleAdminOrganizationsDetailsRoute extends Route {
    @service fetch;
    @service router;
    @service notifications;

    async model({ public_id }) {
        try {
            return await this.fetch.get(`companies/find/${public_id}`, {}, { normalizeToEmberData: true, normalizeModelType: 'company' });
        } catch (error) {
            // Only organizations in use can be opened.
            if (await this.isArchived(public_id)) {
                this.notifications.info('This organization is archived. Restore it to open it.');

                return this.router.replaceWith('console.admin.organizations.archived', { queryParams: { query: public_id } });
            }

            throw error;
        }
    }

    async isArchived(id) {
        try {
            const { archive } = await this.fetch.get(`admin/organizations/${id}`);

            return Boolean(archive);
        } catch {
            return false;
        }
    }
}
