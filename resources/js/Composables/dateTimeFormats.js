import { usePage } from '@inertiajs/vue3';

/*
 * `dateStyle`/`timeStyle` cannot be combined with `timeZoneName`, so the formats here are spelled out in their parts. The
 * zone name ("WIB", "WIT") tells the reader which clock a time is on, since the screens follow the zone of the browser.
 */
const DATE_PARTS = { day: 'numeric', month: 'short', year: 'numeric' };
const TIME_PARTS = { hour: '2-digit', minute: '2-digit', timeZoneName: 'short' };

/**
 * A formatter that reads the store's timezone from the shared page props only when it is used (they do not exist yet when
 * this module is imported), and builds the underlying formatter again if that zone ever differs.
 *
 * @param {Intl.DateTimeFormatOptions} options
 * @returns {{format: (date: Date) => string}}
 */
function storeZoneFormat(options) {
    let zone;
    let formatter;

    return {
        format(date) {
            const storeZone = usePage().props.timezone;

            if (formatter === undefined || zone !== storeZone) {
                zone = storeZone;
                formatter = new Intl.DateTimeFormat('id-ID', { ...options, timeZone: storeZone });
            }

            return formatter.format(date);
        },
    };
}

/** Screens: the zone of the browser, with its name, e.g. "7 Des 2026, 13.04 WIB". */
export const dateTimeFormat = new Intl.DateTimeFormat('id-ID', { ...DATE_PARTS, ...TIME_PARTS });
export const timeFormat = new Intl.DateTimeFormat('id-ID', TIME_PARTS);

/** Printed papers: always the store's clock, e.g. "7 Des 2026, 15.04 WIT", however far the printing browser is from the store. */
export const storeDateTimeFormat = storeZoneFormat({ ...DATE_PARTS, ...TIME_PARTS });
export const storeTimeFormat = storeZoneFormat(TIME_PARTS);
export const storeDateFormat = storeZoneFormat({ day: '2-digit', month: '2-digit', year: 'numeric' });
