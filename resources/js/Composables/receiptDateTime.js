import { storeDateFormat, storeTimeFormat } from './dateTimeFormats';

/**
 * The date and time of a receipt as it is printed, on the store's clock.
 *
 * @param {string} soldAt an ISO date and time
 * @returns {string} e.g. "26/11/2026 12.36 WIT"
 */
export function formatReceiptDateTime(soldAt) {
    const soldAtDate = new Date(soldAt);

    return `${storeDateFormat.format(soldAtDate)} ${storeTimeFormat.format(soldAtDate)}`;
}
