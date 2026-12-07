import { module, test } from 'qunit';
import { initialize, pinDefaultLocale, preferredLanguage } from '@summit_logistics/console/initializers/load-intl-polyfills';
import readerTimeZone, { forgetReaderTimeZone, rememberReaderTimeZone } from '@summit_logistics/console/utils/reader-time-zone';

module('Unit | Initializer | load-intl-polyfills', function () {
    test('it defers readiness while the polyfills load and advances afterwards', async function (assert) {
        const calls = [];
        let advanced;
        const didAdvance = new Promise((resolve) => (advanced = resolve));

        const application = {
            deferReadiness: () => calls.push('defer'),
            advanceReadiness: () => {
                calls.push('advance');
                advanced();
            },
        };

        initialize(application);

        assert.deepEqual(calls, ['defer'], 'readiness is deferred synchronously');

        // The polyfills load through dynamic imports in a bare async IIFE, which settled()
        // does not track — wait on advanceReadiness itself.
        await didAdvance;

        assert.deepEqual(calls, ['defer', 'advance'], 'readiness advances once the polyfills resolve');
    });
});

module('Unit | Initializer | load-intl-polyfills | default locale', function () {
    test('the preferred language is the first browser language with locale data, else English', function (assert) {
        const langs = ['ar', 'de', 'en', 'fr'];

        assert.strictEqual(preferredLanguage(langs, ['fr-CA', 'en-US']), 'fr');
        assert.strictEqual(preferredLanguage(langs, ['ja-JP', 'en-SG']), 'en');
        assert.strictEqual(preferredLanguage(langs, ['ja-JP']), 'en');
        assert.strictEqual(preferredLanguage(['ar', 'de'], []), 'ar');
    });

    test('a polyfill is pinned to that language instead of the first locale data it loaded', function (assert) {
        // A polyfill records the first locale data it receives as its default ("ar" here); native
        // constructors carry no __defaultLocale and must be left untouched.
        const polyfilled = { __defaultLocale: 'ar' };
        const native = function NativeDateTimeFormat() {};
        const intl = { NumberFormat: polyfilled, PluralRules: { __defaultLocale: 'ar' }, DateTimeFormat: native };

        pinDefaultLocale('en', intl);

        assert.strictEqual(intl.NumberFormat.__defaultLocale, 'en');
        assert.strictEqual(intl.PluralRules.__defaultLocale, 'en');
        assert.strictEqual(native.__defaultLocale, undefined);
    });

    test('after loading, formatting without a locale follows the browser language, not the first locale loaded', async function (assert) {
        let advanced;
        const didAdvance = new Promise((resolve) => (advanced = resolve));

        initialize({ deferReadiness() {}, advanceReadiness: () => advanced() });
        await didAdvance;

        const language = (tag) => String(tag).toLowerCase().split('-')[0];
        const browser = preferredLanguage(['ar', 'bg', 'de', 'en', 'es', 'fa', 'fr', 'it', 'mn', 'pt', 'ru', 'uz', 'vi', 'zh'], navigator.languages);

        assert.strictEqual(language(new Intl.NumberFormat().resolvedOptions().locale), browser);
        assert.strictEqual(language(new Intl.DateTimeFormat().resolvedOptions().locale), browser);
        // Every console language still has data, which ember-intl needs to start.
        assert.strictEqual(Intl.NumberFormat.supportedLocalesOf(['mn']).length, 1);
    });

    test('with no browser languages it falls back to English', function (assert) {
        assert.strictEqual(preferredLanguage(['ar', 'en', 'mn']), 'en');
    });
});

module('Unit | Initializer | load-intl-polyfills | time zone', function () {
    test('the reader zone is read from the browser before the polyfills replace Intl', async function (assert) {
        let advanced;
        const didAdvance = new Promise((resolve) => (advanced = resolve));
        const saved = forgetReaderTimeZone();
        const original = Intl.DateTimeFormat;
        // Stand in for the browser's own Intl, which the polyfills have long since replaced here.
        Object.defineProperty(Intl, 'DateTimeFormat', { configurable: true, writable: true, value: () => ({ resolvedOptions: () => ({ timeZone: 'Pacific/Auckland' }) }) });

        try {
            initialize({ deferReadiness() {}, advanceReadiness: () => advanced() });
        } finally {
            Object.defineProperty(Intl, 'DateTimeFormat', { configurable: true, writable: true, value: original });
        }

        assert.strictEqual(readerTimeZone(), 'Pacific/Auckland', 'recorded synchronously, before any polyfill loads');
        await didAdvance;
        assert.strictEqual(readerTimeZone(), 'Pacific/Auckland', 'and kept once they have');

        forgetReaderTimeZone();
        rememberReaderTimeZone({ DateTimeFormat: () => ({ resolvedOptions: () => ({ timeZone: saved }) }) });
    });

    test('after boot the reader zone is the machine zone, not the polyfill UTC', function (assert) {
        assert.strictEqual(typeof Intl.DateTimeFormat.getDefaultTimeZone, 'function', 'Intl is the polyfill');

        const offsetsFromUtc = [new Date(2026, 0, 1).getTimezoneOffset(), new Date(2026, 6, 1).getTimezoneOffset()];
        if (offsetsFromUtc.some((offset) => offset !== 0)) {
            assert.notStrictEqual(readerTimeZone(), 'UTC', 'this machine is not on UTC');
        } else {
            assert.ok(readerTimeZone(), 'this machine is on UTC');
        }
    });
});
