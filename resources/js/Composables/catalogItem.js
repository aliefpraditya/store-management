import { formatStock } from './useQuantityFormat';

/** The unit an item is sold in unless the cashier picks another: the one marked as the default for sale. */
export const defaultUnitOf = (item) => item.units.find((unit) => unit.is_default_sale) ?? item.units[0];

/**
 * An item that is sold out can still be added: the part the shelf cannot serve becomes a customer order at the payment
 * screen. Only an item an opname is counting is held back, since it cannot be sold.
 * @param {object} item an item from the lookup
 */
export function isItemHeldBack(item) {
    return item.is_being_counted;
}

export function stockTextOf(line) {
    return formatStock(line.product.stock, line.product.units, line.product.base_unit, line.product.intact_packs);
}
