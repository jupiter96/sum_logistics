import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { inject as service } from '@ember/service';
import { action } from '@ember/object';
import { task } from 'ember-concurrency';
import getCurrency from '@fleetbase/ember-ui/utils/get-currency';

/**
 * One entry per currency: the list has one per country, and countries share currencies.
 */
function currencyOptions() {
    const byCode = new Map(getCurrency().map((currency) => [currency.code, { code: currency.code, label: `${currency.code} – ${currency.title}` }]));

    return [...byCode.values()].sort((a, b) => a.code.localeCompare(b.code));
}

/**
 * The details of an organization, as fields.
 *
 * @argument {OrganizationDraft} draft  utils/organization-admin
 */
export default class AdminOrganizationsFormComponent extends Component {
    @service fetch;
    @tracked timezones = [];

    currencies = currencyOptions();

    constructor() {
        super(...arguments);
        this.loadTimezones.perform();
    }

    get currency() {
        const { currency } = this.args.draft;

        return currency ? (this.currencies.find(({ code }) => code === currency) ?? { code: currency, label: currency }) : null;
    }

    @action selectCurrency(currency) {
        this.args.draft.set('currency', currency?.code);
    }

    @task *loadTimezones() {
        try {
            this.timezones = yield this.fetch.get('lookup/timezones');
        } catch {
            // The current time zone still shows; another can be chosen once the list loads.
        }
    }
}
