/**
 * The chip colour for each status of a shipment on the list and the detail screen.
 * @type {Record<string, string>}
 */
export const shipmentStatusChipClass = {
    draft: 'chip--off',
    shipped: 'chip--info',
    received: 'chip--ok',
    cancelled: 'chip--bad',
};
