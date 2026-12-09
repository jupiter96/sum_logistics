import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { task } from 'ember-concurrency';

/**
 * The roles a member of an organization can have.
 *
 * @argument {string}   organization  its public id
 * @argument {?string}  value         the id of the selected role
 * @argument {Function} onSelect
 * @argument {?string}  anyLabel      adds a first option for "any role", with this label
 */
export default class AdminOrganizationsRoleSelectComponent extends Component {
    @service fetch;
    @service notifications;
    @tracked roles = [];

    constructor() {
        super(...arguments);
        this.loadRoles.perform();
    }

    get options() {
        const options = this.roles.map((role) => ({ value: role.id, label: role.custom ? `${role.name} (custom)` : role.name }));

        return this.args.anyLabel ? [{ value: '', label: this.args.anyLabel }, ...options] : options;
    }

    @task *loadRoles() {
        try {
            const { roles } = yield this.fetch.get(`admin/organizations/${this.args.organization}/roles`);
            this.roles = roles;
        } catch (error) {
            this.notifications.serverError(error);
        }
    }
}
