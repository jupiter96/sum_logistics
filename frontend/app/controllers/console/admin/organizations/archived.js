import Controller from '@ember/controller';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { EMPTY, formatDate, formatNumber } from '@summit_logistics/console/utils/dashboard-statistics';
import { humanizeStatus } from '@summit_logistics/console/utils/organization-admin';
import rowMenuPosition from '@summit_logistics/console/utils/row-menu-position';

export default class ConsoleAdminOrganizationsArchivedController extends Controller {
    @service fetch;
    @service notifications;
    @service modalsManager;
    @service organizationActions;

    @tracked page = 1;
    @tracked limit = 20;
    @tracked query = '';

    queryParams = ['page', 'limit', 'query'];

    columns = [
        {
            label: 'Name',
            valuePath: 'name',
            width: '260px',
            sticky: true,
            resizable: true,
            cellComponent: 'table/cell/identity',
            resourceType: 'company',
            popover: false,
            onClick: this.view,
        },
        { label: 'Owner', valuePath: 'ownerLabel', width: '240px', resizable: true },
        { label: 'Members', valuePath: 'members_count', width: '110px', resizable: true },
        { label: 'Archived', valuePath: 'archivedLabel', width: '140px', resizable: true },
        { label: 'Archived by', valuePath: 'archived_by', width: '180px', resizable: true },
        { label: 'Reason', valuePath: 'archived_reason', width: '280px', resizable: true },
        {
            label: '',
            cellComponent: 'table/cell/dropdown',
            ddButtonText: false,
            ddButtonIcon: 'ellipsis-h',
            ddButtonIconPrefix: 'fas',
            calculatePosition: rowMenuPosition,
            ddMenuLabel: 'Organization Actions',
            cellClassNames: 'overflow-visible',
            wrapperClass: 'flex items-center justify-end mx-2',
            sticky: 'right',
            width: 60,
            actions: [
                { label: 'View Details', icon: 'eye', fn: this.view },
                { label: 'Restore', icon: 'rotate-left', fn: this.restore },
                { label: 'Copy Public ID', icon: 'copy', fn: this.copyId },
            ],
        },
    ];

    get isFiltered() {
        return Boolean(this.query);
    }

    @action search(event) {
        this.query = event.target.value ?? '';
        this.page = 1;
    }

    @action clearSearch() {
        this.query = '';
        this.page = 1;
    }

    @action restore(organization) {
        return this.organizationActions.restore(organization);
    }

    @action copyId(organization) {
        navigator.clipboard?.writeText(organization.public_id);
        this.notifications.success('Public ID copied to clipboard.');
    }

    /**
     * Shows what is known of an archived organization, with what it holds.
     */
    @action async view(organization) {
        let usage = {};

        try {
            ({ usage } = await this.fetch.get(`admin/organizations/${organization.public_id}`));
        } catch (error) {
            return this.notifications.serverError(error);
        }

        return this.modalsManager.show('modals/archived-organization', {
            title: organization.name,
            acceptButtonText: 'Restore',
            acceptButtonIcon: 'rotate-left',
            declineButtonText: 'Close',
            keepOpen: true,
            facts: this.facts(organization, usage ?? {}),
            confirm: async (modal, close) => {
                await close();
                this.restore(organization);
            },
        });
    }

    facts(organization, usage) {
        const count = (value) => (value === null || value === undefined ? 'Unavailable' : formatNumber(value));

        return [
            { key: 'archived', label: 'Archived', value: [organization.archivedLabel, organization.archived_by && `by ${organization.archived_by}`].filter(Boolean).join(' ') },
            { key: 'reason', label: 'Reason', value: organization.archived_reason || EMPTY },
            { key: 'status', label: 'Status before', value: humanizeStatus(organization.status) },
            { key: 'owner', label: 'Owner', value: organization.ownerLabel },
            { key: 'created', label: 'Registered', value: formatDate(organization.created_at) ?? EMPTY },
            { key: 'public_id', label: 'Public ID', value: organization.public_id },
            { key: 'members', label: 'Members', value: count(organization.members_count) },
            { key: 'drivers', label: 'Drivers', value: count(usage.drivers_count) },
            { key: 'customers', label: 'Customers', value: count(usage.customers_count) },
            { key: 'orders', label: 'Orders', value: count(usage.orders_count) },
        ];
    }
}
