import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { restartableTask, timeout } from 'ember-concurrency';
import config from '@summit_logistics/console/config/environment';

const SEARCH_DELAY_MS = config.environment === 'test' ? 0 : 250;

/**
 * Finds someone with an account by name, email or phone.
 *
 * @argument {?object}  selected
 * @argument {Function} onSelect      called with the person, or null when cleared
 * @argument {?string}  organization  an organization whose members cannot be picked again
 */
export default class AdminOrganizationsPersonPickerComponent extends Component {
    @service fetch;
    @service notifications;

    @restartableTask *search(term) {
        yield timeout(SEARCH_DELAY_MS);

        try {
            const { people } = yield this.fetch.get('admin/organizations/people', {
                query: term.trim(),
                ...(this.args.organization ? { organization: this.args.organization } : {}),
            });

            return people.map((person) => ({ ...person, disabled: person.is_member, detail: this.detail(person) }));
        } catch (error) {
            this.notifications.serverError(error);

            return [];
        }
    }

    detail(person) {
        const parts = [person.email, person.phone].filter(Boolean);

        if (person.is_member) {
            parts.push('already a member');
        } else if (person.is_admin) {
            parts.push('system admin');
        }

        return parts.join(' · ');
    }
}
