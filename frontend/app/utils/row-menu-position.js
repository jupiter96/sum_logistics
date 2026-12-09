/** The height at the bottom of the window that a table's floating pagination covers. */
const BOTTOM = 72;

const TOP = 8;

const GAP = 3;

/**
 * Where a table row's menu opens: left of its button, as the table's own does, but pulled up
 * where it would run off the bottom of the window or under the pagination. For a dropdown
 * column's `calculatePosition`.
 *
 * @param {Element} trigger the menu's button
 * @param {Element} content the menu
 */
export default function rowMenuPosition(trigger, content) {
    const button = trigger.getBoundingClientRect();
    const menu = content.getBoundingClientRect();
    const lowest = window.innerHeight - BOTTOM - menu.height;

    return {
        style: {
            position: 'fixed',
            marginTop: '0px',
            left: button.left - menu.width - GAP,
            top: Math.max(TOP, Math.min(button.top, lowest)),
        },
    };
}
