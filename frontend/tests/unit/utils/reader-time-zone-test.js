import { module, test } from 'qunit';
import readerTimeZone, { forgetReaderTimeZone, rememberReaderTimeZone } from '@summit_logistics/console/utils/reader-time-zone';

const nativeIntl = (timeZone) => ({ DateTimeFormat: () => ({ resolvedOptions: () => ({ timeZone }) }) });
const polyfilledIntl = () => {
    const DateTimeFormat = () => ({ resolvedOptions: () => ({ timeZone: 'UTC' }) });
    DateTimeFormat.getDefaultTimeZone = () => 'UTC';
    return { DateTimeFormat };
};

module('Unit | Utility | reader-time-zone', function (hooks) {
    // The app remembered the real zone at boot; put it back after each test.
    hooks.beforeEach(function () {
        this.saved = forgetReaderTimeZone();
    });

    hooks.afterEach(function () {
        forgetReaderTimeZone();
        if (this.saved) {
            rememberReaderTimeZone(nativeIntl(this.saved));
        }
    });

    test('the zone the browser reported before the polyfills', function (assert) {
        assert.strictEqual(rememberReaderTimeZone(nativeIntl('Asia/Riyadh')), 'Asia/Riyadh');
        assert.strictEqual(readerTimeZone(), 'Asia/Riyadh');
    });

    test('the first zone recorded is kept', function (assert) {
        rememberReaderTimeZone(nativeIntl('Asia/Riyadh'));

        assert.strictEqual(rememberReaderTimeZone(nativeIntl('Europe/Paris')), 'Asia/Riyadh');
        assert.strictEqual(readerTimeZone(), 'Asia/Riyadh');
    });

    test('a polyfilled Intl is not asked, since it only knows UTC', function (assert) {
        assert.strictEqual(rememberReaderTimeZone(polyfilledIntl()), null);

        rememberReaderTimeZone(nativeIntl('America/New_York'));
        assert.strictEqual(readerTimeZone(), 'America/New_York', 'a later native reading still counts');
    });

    test('an Intl that fails or says nothing records nothing', function (assert) {
        assert.strictEqual(rememberReaderTimeZone({ DateTimeFormat: () => ({ resolvedOptions: () => ({}) }) }), null);
        assert.strictEqual(
            rememberReaderTimeZone({
                DateTimeFormat: () => {
                    throw new Error('no Intl');
                },
            }),
            null
        );
        assert.strictEqual(rememberReaderTimeZone({}), null, 'no DateTimeFormat at all');
        assert.strictEqual(rememberReaderTimeZone(null), null);
    });

    test('without a recorded zone, whatever Intl says now', function (assert) {
        assert.strictEqual(readerTimeZone(), Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC');
    });

    test('UTC when Intl cannot say', function (assert) {
        const original = Intl.DateTimeFormat;
        Object.defineProperty(Intl, 'DateTimeFormat', {
            configurable: true,
            writable: true,
            value: () => ({ resolvedOptions: () => ({ timeZone: undefined }) }),
        });

        try {
            assert.strictEqual(readerTimeZone(), 'UTC');
        } finally {
            Object.defineProperty(Intl, 'DateTimeFormat', { configurable: true, writable: true, value: original });
        }
    });

    test('forgetting returns what was recorded', function (assert) {
        rememberReaderTimeZone(nativeIntl('Asia/Tokyo'));

        assert.strictEqual(forgetReaderTimeZone(), 'Asia/Tokyo');
        assert.strictEqual(forgetReaderTimeZone(), null);
    });
});
