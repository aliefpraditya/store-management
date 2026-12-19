import { roundMoney } from './useCart';

/**
 * @typedef {{item_id: number, quantity: string}} PickupLine
 * @typedef {{lines: PickupLine[], total: number, deposit_used: number, to_pay: number}} Pickup
 */

/** Whether some of the line is set aside and still waiting for the customer. */
export const isLineReady = (item) => Number(item.ready_quantity) > 0;

/** What of the line the customer has not taken yet. */
export const untakenOf = (item) => Number(item.quantity) - Number(item.collected_quantity);

/** The lines of an order that have goods set aside, for the customer to take. */
export const readyItemsOf = (order) => order.items.filter(isLineReady);

/**
 * What a pickup comes to, and how it is paid: the deposit not yet used pays first, the customer pays only the rest. The
 * server works the same out again from the price agreed; this is what the till shows before it asks.
 *
 * @param {object} order the order as the list gives it
 * @param {PickupLine[]} lines the lines and quantities taken
 * @returns {Pickup}
 */
export function pickupOf(order, lines) {
    const priceOf = new Map(order.items.map((item) => [item.id, Number(item.unit_price)]));
    const total = roundMoney(lines.reduce((sum, line) => sum + priceOf.get(line.item_id) * Number(line.quantity), 0));
    const depositUsed = Math.min(Number(order.deposit_left), total);

    return { lines, total, deposit_used: depositUsed, to_pay: roundMoney(total - depositUsed) };
}

/** Everything that is set aside, which is what a pickup takes unless the cashier chooses lines. */
export const pickupOfAllReady = (order) => pickupOf(order, readyItemsOf(order).map((item) => ({ item_id: item.id, quantity: item.ready_quantity })));
