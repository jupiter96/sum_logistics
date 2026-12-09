import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { dropTask } from 'ember-concurrency';
import { OrganizationDraft, STATUSES } from '@summit_logistics/console/utils/organization-admin';
import readerTimeZone from '@summit_logistics/console/utils/reader-time-zone';

export const OWNER_MODES = [
    { key: 'new', label: 'New person', help: 'An account is created and an invitation to choose a password is emailed.' },
    { key: 'existing', label: 'Existing person', help: 'Someone who already has an account. They can switch to this organization at once.' },
    { key: 'none', label: 'No owner yet', help: 'Add an owner later from the Users tab.' },
];

/**
 * The form that creates an organization, with its owner.
 */
export default class AdminOrganizationsCreateComponent extends Component {
    @service fetch;
    @service router;
    @service notifications;
    @service organizationTotals;

    @tracked status = 'active';
    @tracked onboarded = true;
    @tracked ownerMode = 'new';
    @tracked ownerPerson = null;
    @tracked ownerName = '';
    @tracked ownerEmail = '';
    @tracked ownerPhone = '';

    draft = new OrganizationDraft({ timezone: readerTimeZone() });
    statuses = STATUSES;

    get ownerModes() {
        return OWNER_MODES.map((mode) => ({ ...mode, active: mode.key === this.ownerMode }));
    }

    get ownerHelp() {
        return OWNER_MODES.find((mode) => mode.key === this.ownerMode).help;
    }

    get owner() {
        if (this.ownerMode === 'existing') {
            return { user: this.ownerPerson?.uuid };
        }

        if (this.ownerMode === 'new') {
            return { name: this.ownerName.trim(), email: this.ownerEmail.trim(), phone: this.ownerPhone || null };
        }

        return null;
    }

    /**
     * What has to be filled in first, or null.
     */
    get problem() {
        if (!this.draft.isValid) {
            return 'An organization needs a name.';
        }

        if (this.ownerMode === 'existing' && !this.ownerPerson) {
            return 'Select the person who owns the organization.';
        }

        if (this.ownerMode === 'new' && (!this.owner.name || !this.owner.email)) {
            return "Enter the owner's name and email.";
        }

        return null;
    }

    @action selectOwnerMode(mode) {
        this.ownerMode = mode;
    }

    @action selectOwner(person) {
        this.ownerPerson = person;
    }

    @action cancel() {
        this.router.transitionTo('console.admin.organizations.index');
    }

    @dropTask *create(event) {
        event.preventDefault();

        if (this.problem) {
            return this.notifications.warning(this.problem);
        }

        try {
            const created = yield this.fetch.post('admin/organizations', {
                ...this.draft.values,
                status: this.status,
                onboarding_completed: this.onboarded,
                owner: this.owner,
            });

            this.announce(created);
            this.organizationTotals.load();
            yield this.router.transitionTo('console.admin.organizations.details', created.company.public_id);
        } catch (error) {
            this.notifications.serverError(error);
        }
    }

    announce({ company, invited, invitation_sent: sent }) {
        if (invited && !sent) {
            return this.notifications.warning(`${company.name} was created, but the invitation could not be emailed. Send it again from the Invitations tab.`);
        }

        this.notifications.success(invited ? `${company.name} was created and its owner was invited.` : `${company.name} was created.`);
    }
}
