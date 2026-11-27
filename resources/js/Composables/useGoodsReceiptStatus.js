/**
 * The chip colour for each status of a goods receipt on the list and the detail screen.
 * @type {Record<string, string>}
 */
export const goodsReceiptStatusChipClass = {
    draft: 'chip--off',
    submitted: 'chip--warn',
    received: 'chip--ok',
    cancelled: 'chip--bad',
};
