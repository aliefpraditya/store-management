/**
 * The chip colour for each status of a transfer between stores, shared by its list and its detail page.
 * @type {Record<string, string>}
 */
export const stockTransferStatusChipClass = {
    requested: 'chip--warn',
    prepared: 'chip--warn',
    sent: 'chip--warn',
    received: 'chip--ok',
    cancelled: 'chip--off',
    rejected: 'chip--bad',
};
