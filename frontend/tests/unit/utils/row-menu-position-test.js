import { module, test } from 'qunit';
import rowMenuPosition from '@summit_logistics/console/utils/row-menu-position';

module('Unit | Utility | row-menu-position', function () {
    const box = (rect) => ({ getBoundingClientRect: () => rect });
    const top = (buttonTop, menuHeight) => rowMenuPosition(box({ left: 500, top: buttonTop }), box({ width: 200, height: menuHeight })).style.top;

    test('a menu opens left of its button', function (assert) {
        assert.deepEqual(rowMenuPosition(box({ left: 500, top: 20 }), box({ width: 200, height: 10 })).style, {
            position: 'fixed',
            marginTop: '0px',
            left: 297,
            top: 20,
        });
    });

    test('it stays inside the window, above the pagination', function (assert) {
        const bottom = window.innerHeight;

        assert.strictEqual(top(bottom - 50, 100), bottom - 172);
        assert.strictEqual(top(bottom - 50, bottom * 2), 8, 'its start shows when it is taller than the window');
    });
});
