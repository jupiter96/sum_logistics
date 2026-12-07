/**
 * The reader's IANA time zone, such as "Asia/Riyadh".
 *
 * The console replaces Intl with the formatjs polyfills at boot (initializers/load-intl-polyfills.js).
 * They are loaded without time zone data, so once they are in place Intl reports every reader as
 * being in UTC and rejects any other zone. The zone is therefore read from the browser's own Intl
 * before the polyfills load, by rememberReaderTimeZone(), and kept here.
 */
let remembered = null;

function zoneOf(intl) {
    try {
        return intl.DateTimeFormat().resolvedOptions().timeZone || null;
    } catch {
        return null;
    }
}

/**
 * The zone remembered from the browser, else whatever Intl reports now, else UTC.
 */
export default function readerTimeZone() {
    return remembered ?? zoneOf(Intl) ?? 'UTC';
}

/**
 * Records the zone the browser's own Intl reports. Does nothing once a zone is recorded, or when
 * Intl is already a formatjs polyfill (its DateTimeFormat has getDefaultTimeZone), which would
 * only say UTC.
 *
 * @return {?string} the zone recorded
 */
export function rememberReaderTimeZone(intl = Intl) {
    if (remembered === null && typeof intl?.DateTimeFormat?.getDefaultTimeZone !== 'function') {
        remembered = zoneOf(intl);
    }

    return remembered;
}

/**
 * Drops the recorded zone. For tests.
 *
 * @return {?string} the zone that was recorded
 */
export function forgetReaderTimeZone() {
    const zone = remembered;
    remembered = null;

    return zone;
}
