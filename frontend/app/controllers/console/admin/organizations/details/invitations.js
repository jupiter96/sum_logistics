import Controller from '@ember/controller';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import rowMenuPosition from '@summit_logistics/console/utils/row-menu-position';

export default class ConsoleAdminOrganizationsDetailsInvitationsController extends Controller {
    @service fetch;
    @service router;
    @service notifications;
    @service modalsManager;
    @service organizationActions;

    columns = [
        { label: 'Name', valuePath: 'nameLabel', width: '200px', sticky: true, resizable: true },
        { label: 'Email', valuePath: 'email', width: '240px', resizable: true },
        { label: 'Role', valuePath: 'role', width: '150px', resizable: true },
        { label: 'Purpose', valuePath: 'purpose', width: '170px', resizable: true },
        { label: 'Status', valuePath: 'status', width: '120px', cellComponent: 'table/cell/status', resizable: true },
        { label: 'Invited by', valuePath: 'invited_by', width: '160px', resizable: true },
        { label: 'Sent', valuePath: 'sentLabel', width: '130px', resizable: true },
        { label: 'Expires', valuePath: 'expiresLabel', width: '130px', resizable: true },
        {
            label: '',
            cellComponent: 'table/cell/dropdown',
            ddButtonText: false,
            ddButtonIcon: 'ellipsis-h',
            ddButtonIconPrefix: 'fas',
            calculatePosition: rowMenuPosition,
            ddMenuLabel: 'Invitation Actions',
            cellClassNames: 'overflow-visible',
            wrapperClass: 'flex items-center justify-end mx-2',
            sticky: 'right',
            width: 60,
            actions: [
                { label: 'Send Again', icon: 'paper-plane', fn: this.resend },
                { label: 'Revoke', icon: 'ban', class: 'text-red-600', fn: this.revoke },
            ],
        },
    ];

    get organization() {
        return this.model?.organization;
    }

    get path() {
        return `admin/organizations/${this.organization.public_id}/invitations`;
    }

    @action invite() {
        return this.organizationActions.addMember(this.organization, { invite: true });
    }

    @action async resend(invitation) {
        try {
            const { sent } = await this.fetch.post(`${this.path}/${invitation.uuid}/resend`);

            if (sent) {
                this.notifications.success(`The invitation was sent to ${invitation.email}.`);
            } else {
                this.notifications.warning(`The invitation to ${invitation.email} could not be emailed.`);
            }

            return this.router.refresh();
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    @action revoke(invitation) {
        this.modalsManager.confirm({
            title: 'Revoke Invitation',
            body: `Revoke the invitation to ${invitation.email}? The link they were sent stops working.`,
            acceptButtonText: 'Revoke',
            acceptButtonIcon: 'ban',
            acceptButtonScheme: 'danger',
            confirm: async (modal) => {
                modal.startLoading();

                try {
                    await this.fetch.delete(`${this.path}/${invitation.uuid}`);
                    this.notifications.success('The invitation was revoked.');
                    return this.router.refresh();
                } catch (error) {
                    this.notifications.serverError(error);
                }
            },
        });
    }

    @action refresh() {
        return this.router.refresh();
    }
}
