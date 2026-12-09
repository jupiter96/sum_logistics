import Component from '@glimmer/component';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';

/**
 * Asks an admin to type a phrase (an organization's name) before it is archived, and why it is.
 * The dialog's button works once the phrase matches.
 */
export default class ModalsArchiveOrganizationComponent extends Component {
    @service modalsManager;

    @action typePhrase({ target }) {
        this.modalsManager.setOption('acceptButtonDisabled', target.value.trim() !== this.args.options.phrase.trim());
    }

    @action typeReason({ target }) {
        this.modalsManager.setOption('reason', target.value);
    }
}
