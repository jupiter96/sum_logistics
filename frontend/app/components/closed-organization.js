import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';

/**
 * Wraps the console's pages. When a system admin has suspended or archived the organization the
 * user is signed in to, the API refuses everything they would show, so this says so instead and
 * offers their other organizations.
 *
 * The API is only asked when the organization looks closed: it has some status, or is missing from
 * the user's organizations.
 *
 * @argument {Function} onSwitch  called with the organization to switch to
 */
export default class ClosedOrganizationComponent extends Component {
    @service currentUser;
    @service fetch;
    @service session;

    @tracked message = null;

    constructor() {
        super(...arguments);

        if (this.mayBeClosed) {
            this.check.perform();
        }
    }

    get organizations() {
        return [...(this.currentUser.organizations ?? [])];
    }

    get others() {
        return this.organizations.filter(({ uuid, status }) => uuid !== this.currentUser.companyId && status !== 'suspended');
    }

    get mayBeClosed() {
        const { companyId, isAdmin } = this.currentUser;
        if (!companyId || isAdmin) {
            return false;
        }

        const current = this.organizations.find(({ uuid }) => uuid === companyId);

        return !current || Boolean(current.status && current.status !== 'active');
    }

    @task *check() {
        try {
            const { open, message } = yield this.fetch.get('auth/organization-access');
            this.message = open ? null : message;
        } catch {
            // The pages report their own errors.
        }
    }

    @action signOut() {
        return this.session.invalidateWithLoader();
    }
}
