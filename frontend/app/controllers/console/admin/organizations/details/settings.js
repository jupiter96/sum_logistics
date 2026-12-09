import Controller from '@ember/controller';
import { action } from '@ember/object';
import { inject as service } from '@ember/service';
import { formatDay } from '@summit_logistics/console/utils/dashboard-statistics';
import { dayOf } from '@summit_logistics/console/utils/organization-admin';

export default class ConsoleAdminOrganizationsDetailsSettingsController extends Controller {
    @service router;
    @service fetch;
    @service notifications;
    @service modalsManager;
    @service organizationActions;

    get settings() {
        const organization = this.model ?? {};

        return [
            { label: 'Name', value: organization.name },
            { label: 'Description', value: organization.description },
            { label: 'Type', value: organization.type },
            { label: 'Phone', value: organization.phone },
            { label: 'Website', value: organization.website_url },
            { label: 'Country', value: organization.country },
            { label: 'Time zone', value: organization.timezone },
            { label: 'Currency', value: organization.currency },
            { label: 'Plan', value: organization.plan },
            { label: 'Trial ends', value: formatDay(dayOf(organization.trial_ends_at)) },
        ];
    }

    @action editOrganization() {
        return this.organizationActions.edit(this.model);
    }

    @action setStatus(status) {
        return this.organizationActions.setStatus(this.model, status);
    }

    @action archive() {
        return this.organizationActions.archive(this.model, () => this.router.transitionTo('console.admin.organizations.archived'));
    }

    @action setOnboarding(completed) {
        this.modalsManager.confirm({
            title: completed ? 'Mark Onboarding Complete' : 'Mark Onboarding Incomplete',
            body: completed ? 'Mark this organization onboarding as complete?' : 'Mark this organization onboarding as incomplete?',
            acceptButtonText: completed ? 'Mark Complete' : 'Mark Incomplete',
            confirm: async (modal) => {
                modal.startLoading();

                try {
                    await this.fetch.patch(`companies/${this.model.uuid}/onboarding`, { completed });
                    this.notifications.success('Organization onboarding updated.');
                    return this.router.refresh();
                } catch (error) {
                    this.notifications.serverError(error);
                }
            },
        });
    }
}
