/**
 * Status tabs above the Fleet-Ops order table (components/order-status-tabs).
 *
 * A tab sets the orders page's `status` query param, which the API's order filter reads in
 * two ways: a comma-separated list is matched exactly, and `active` means every status except
 * created, pending, completed, canceled, order_canceled and expired.
 *
 * The groups follow the dashboard's order groups (backend app/Statistics/StatisticsQueries.php)
 * as closely as that filter allows. Two differences: the dashboard also counts any order not yet
 * dispatched or started as pending, whatever its status, and "In progress" here also includes
 * the few statuses the `active` alias does not exclude (delivered, failed, cancelled).
 */
export const ORDER_STATUS_TABS = [
    { id: 'all', label: 'All', status: null },
    { id: 'pending', label: 'Pending', status: 'created,pending' },
    { id: 'active', label: 'In progress', status: 'active' },
    { id: 'completed', label: 'Completed', status: 'completed,delivered' },
    { id: 'canceled', label: 'Canceled', status: 'canceled,cancelled,order_canceled,failed,expired' },
];

/**
 * The statuses in a `status` query param value, sorted and without duplicates. The value is a
 * comma- or pipe-separated string, or an array when the column filter set it.
 *
 * @param {String|Array|null|undefined} value
 * @returns {Array<String>}
 */
export function statusList(value) {
    const items = Array.isArray(value) ? value : typeof value === 'string' ? value.split(/[,|]/) : [];
    const statuses = items
        .map((item) =>
            String(item ?? '')
                .trim()
                .toLowerCase()
        )
        .filter(Boolean);
    return [...new Set(statuses)].sort();
}

/**
 * The id of the tab that shows exactly these statuses: `all` when there is no status filter,
 * and `null` when the filter is something the tabs do not offer (set from the filter picker).
 *
 * @param {String|Array|null|undefined} value
 * @returns {String|null}
 */
export function activeTabId(value) {
    const key = statusList(value).join(',');
    const tab = ORDER_STATUS_TABS.find((candidate) => statusList(candidate.status).join(',') === key);
    return tab ? tab.id : null;
}
