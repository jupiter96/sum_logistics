import Component from '@glimmer/component';
import { tracked } from '@glimmer/tracking';
import { action } from '@ember/object';
import { ORDER_STATUS_TABS, activeTabId } from '../utils/order-status-tabs';

/**
 * All / Pending / In progress / Completed / Canceled tabs for the Fleet-Ops order table, in the
 * dashboard's style.
 *
 * Fleet-Ops' template cannot be changed, so this is registered as a header button of the order
 * table (instance-initializers/register-order-status-tabs) and moves its tabs into a strip of
 * their own, just below the page header and above the table.
 *
 * @argument {Function} fn Returns the orders controller: the registry calls it with the table
 *   header's view context, whose `controller` is the page's.
 */
export default class OrderStatusTabsComponent extends Component {
    @tracked strip = null;

    get controller() {
        return this.args.fn?.() ?? null;
    }

    get tabs() {
        const activeId = activeTabId(this.controller?.status);
        return ORDER_STATUS_TABS.map((tab) => ({ ...tab, active: tab.id === activeId }));
    }

    @action mount(anchor) {
        const header = anchor.closest('.next-view-section-subheader');
        if (!header) {
            return;
        }

        const strip = document.createElement('div');
        strip.className = 'sl-page-tabs-row';
        header.after(strip);
        this.strip = strip;
    }

    @action select(tab) {
        const { controller } = this;
        if (!controller || tab.active) {
            return;
        }

        // Both are query params that reload the orders; `undefined` drops `status` from the URL.
        controller.status = tab.status ?? undefined;
        controller.page = 1;
    }

    willDestroy() {
        super.willDestroy(...arguments);
        this.strip?.remove();
    }
}
