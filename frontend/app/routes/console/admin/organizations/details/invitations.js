import Route from '@ember/routing/route';
import { inject as service } from '@ember/service';
import { formatDate } from '@summit_logistics/console/utils/dashboard-statistics';

export default class ConsoleAdminOrganizationsDetailsInvitationsRoute extends Route {
    @service fetch;

    async model() {
        const organization = this.modelFor('console.admin.organizations.details');
        const { invitations } = await this.fetch.get(`admin/organizations/${organization.public_id}/invitations`);

        return {
            organization,
            invitations: invitations.map((invitation) => ({
                ...invitation,
                nameLabel: invitation.name ?? invitation.email,
                // Someone added at once is invited only to choose a password.
                purpose: invitation.is_member ? 'Choose a password' : 'Join the organization',
                sentLabel: formatDate(invitation.created_at),
                expiresLabel: formatDate(invitation.expires_at),
            })),
        };
    }
}
