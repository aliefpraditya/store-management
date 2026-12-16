import { computed, ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { lineSubtotal, receiptTotal } from './useLineAmounts';

/**
 * Rounds money to cents the way the server does (half up), so the screen total matches the receipt.
 * @param {number} amount
 * @returns {number}
 */
export function roundMoney(amount) {
    return Math.round((amount + Number.EPSILON) * 100) / 100;
}

/**
 * A random v4 UUID. `crypto.randomUUID` only exists on secure origins, and a store may run on plain http.
 * @returns {string}
 */
export function newUuid() {
    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = [...bytes].map((byte) => byte.toString(16).padStart(2, '0')).join('');

    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

/**
 * The cashier's cart. Each line is one product in one unit; prices and conversions are copied from the item lookup
 * and only used to show totals, because the server prices the sale again. The cart is kept in localStorage per shift
 * so a refresh does not lose it.
 *
 * @param {import('vue').Ref<number|null>} shiftId
 */
export function useCart(shiftId) {
    const storageKey = computed(() => `mitra.cart.${shiftId.value}`);

    /** @type {import('vue').Ref<{key: string, product: object, unitId: number, quantity: number|string}[]>} */
    const lines = ref(restore());

    function restore() {
        try {
            return JSON.parse(window.localStorage.getItem(storageKey.value) ?? '[]').map(withCansOfTinting);
        } catch {
            return [];
        }
    }

    /**
     * A tinted line kept in the browser before mixes were sold by the can has the base quantity as its quantity and no
     * `base_quantity` in its tinting: it becomes one can of that much base.
     * @param {object} line
     * @returns {object}
     */
    function withCansOfTinting(line) {
        if (!line.tinting || line.tinting.base_quantity !== undefined) {
            return line;
        }

        return { ...line, quantity: 1, tinting: { ...line.tinting, base_quantity: line.quantity } };
    }

    watch(
        lines,
        (cartLines) => {
            try {
                window.localStorage.setItem(storageKey.value, JSON.stringify(cartLines));
            } catch {
                // Storage can be blocked; the cart then only lives until the page reloads.
            }
        },
        { deep: true },
    );

    const unitOf = (line) => line.product.units.find((unit) => unit.id === line.unitId);

    const quantityOf = (line) => Number(line.quantity) || 0;

    /**
     * A tinted paint is a line with `tinting`, sold by the can: the line's quantity is the number of cans, and the base of one
     * can (`tinting.base_quantity`, in the line's unit), its colorants and its price (the one typed from the Nippon system, never
     * rounded to the store's step) are for ONE can. It is never short of stock or split off into an order: the server refuses it
     * when the shelf cannot serve it.
     * @param {object} line
     * @returns {boolean}
     */
    const isTinted = (line) => Boolean(line.tinting);

    /** The price of one can of a tinted line. */
    const tintedPriceOf = (line) => roundMoney(Number(line.tinting.price) || 0);

    /** What one unit of the line costs; for a tinted paint, the price of one can. */
    const priceOf = (line) => (isTinted(line) ? tintedPriceOf(line) : Number(unitOf(line).price));

    /** The store's rounding step: a line in a decimal quantity is rounded up to a multiple of it, as the server does. */
    const page = usePage();
    const sellingPriceStep = computed(() => Number(page.props.store?.selling_price_step) || 0);

    const subtotalOf = (line) => (isTinted(line) ? roundMoney(tintedPriceOf(line) * quantityOf(line)) : lineSubtotal(quantityOf(line), priceOf(line), sellingPriceStep.value));

    const total = computed(() => receiptTotal(lines.value.reduce((sum, line) => sum + subtotalOf(line), 0), sellingPriceStep.value));

    const isEmpty = computed(() => lines.value.length === 0);

    /** What a line takes off the shelf, in the product's base unit: for tinted paint, the base of one can times the cans. */
    const lineBaseQuantityOf = (line) => quantityOf(line) * (isTinted(line) ? Number(line.tinting.base_quantity) || 0 : 1) * Number(unitOf(line).conversion_factor);

    /**
     * Base-unit quantity of each product across all its lines, since the same item can be in the cart in two units. Worked out
     * once per change of the cart, not once per line shown.
     */
    const baseQuantityByProduct = computed(() => {
        const totals = new Map();

        for (const line of lines.value) {
            totals.set(line.product.id, (totals.get(line.product.id) ?? 0) + lineBaseQuantityOf(line));
        }

        return totals;
    });

    const isTotalOverStock = (line) => Math.round(baseQuantityByProduct.value.get(line.product.id) * 1000) / 1000 > Number(line.product.stock);

    /**
     * Takes the product's lines off its shelf in cart order, the way the server does: a sealed pack (a roll) takes whole packs,
     * anything smaller takes loose pieces first and opens a pack only when they run out.
     * @returns {number|null} the line that cannot be served from the whole packs left, or null when they all can
     */
    function firstLineShortOfSealedPacks(productId) {
        const productLines = lines.value.filter((line) => line.product.id === productId && !isTinted(line));

        if (productLines.length === 0) {
            return null;
        }

        const product = productLines[0].product;
        const sealedPackUnit = product.units.find((unit) => unit.is_sealed_pack);

        if (!sealedPackUnit || product.intact_packs === null || product.intact_packs === undefined) {
            return null;
        }

        const packSize = Number(sealedPackUnit.conversion_factor);
        let quantity = Number(product.stock);
        let intactPacks = product.intact_packs;

        for (const line of productLines) {
            const lineQuantity = quantityOf(line);

            if (unitOf(line).is_sealed_pack) {
                if (lineQuantity > intactPacks || !Number.isInteger(lineQuantity)) {
                    return line.key;
                }

                intactPacks -= lineQuantity;
                quantity -= lineQuantity * packSize;

                continue;
            }

            const baseQuantity = lineQuantity * Number(unitOf(line).conversion_factor);
            const shortfall = baseQuantity - (quantity - intactPacks * packSize);
            const packsToOpen = shortfall > 1e-9 ? Math.ceil(shortfall / packSize - 1e-9) : 0;

            if (packsToOpen > intactPacks) {
                return line.key;
            }

            intactPacks -= packsToOpen;
            quantity -= baseQuantity;
        }

        return null;
    }

    /** {@see firstLineShortOfSealedPacks} for every product in the cart, worked out once per change of the cart. */
    const firstShortLineKeyByProduct = computed(() => new Map([...new Set(lines.value.map((line) => line.product.id))].map((productId) => [productId, firstLineShortOfSealedPacks(productId)])));

    const isShortOfSealedPacks = (line) => firstShortLineKeyByProduct.value.get(line.product.id) === line.key;

    /** True when the cart asks for more of the product than the register's warehouse holds, in metres or in whole rolls. */
    function isOverStock(line) {
        return !isTinted(line) && (isTotalOverStock(line) || isShortOfSealedPacks(line));
    }

    /**
     * What is wrong with a line that {@see isOverStock} flags, in words for the cashier; the screen adds what is left after it.
     * @returns {string}
     */
    function stockWarningOf(line) {
        if (!isShortOfSealedPacks(line)) {
            return 'Stok tersisa';
        }

        const packCode = line.product.units.find((unit) => unit.is_sealed_pack).code;

        if (unitOf(line).is_sealed_pack && !Number.isInteger(quantityOf(line))) {
            return `${packCode} harus utuh (bilangan bulat). Tersisa`;
        }

        return `${packCode} utuh tidak cukup. Tersisa`;
    }

    const hasOverStock = computed(() => lines.value.some(isOverStock));

    const roundQuantity = (quantity) => Math.round((quantity + Number.EPSILON) * 1000) / 1000;

    /**
     * How one cart line divides between what the shelf can serve now and what has to be ordered, taking the product's stock
     * in cart order the way the server does: a sealed pack (a roll) takes whole packs, anything smaller takes loose pieces
     * first and opens a pack only when they run out. `shelf` is the product's remaining stock and is updated in place.
     * @param {object} line
     * @param {{quantity: number, intactPacks: number|null, packSize: number|null}} shelf
     * @returns {number} the quantity of the line (in the line's own unit) that is in stock
     */
    function inStockQuantityOf(line, shelf) {
        const lineQuantity = quantityOf(line);
        const conversionFactor = Number(unitOf(line).conversion_factor);
        const hasPacks = shelf.intactPacks !== null && shelf.packSize !== null;

        if (hasPacks && unitOf(line).is_sealed_pack) {
            const packsSold = Math.max(0, Math.min(Math.floor(lineQuantity), shelf.intactPacks));

            shelf.intactPacks -= packsSold;
            shelf.quantity -= packsSold * shelf.packSize;

            return packsSold;
        }

        const baseSold = Math.max(0, Math.min(lineQuantity * conversionFactor, shelf.quantity));

        if (hasPacks) {
            const loose = shelf.quantity - shelf.intactPacks * shelf.packSize;
            const packsOpened = baseSold > loose + 1e-9 ? Math.ceil((baseSold - loose) / shelf.packSize - 1e-9) : 0;

            shelf.intactPacks -= Math.min(packsOpened, shelf.intactPacks);
        }

        shelf.quantity -= baseSold;

        return Math.floor((baseSold / conversionFactor) * 1000 + 1e-6) / 1000;
    }

    /**
     * The cart divided into what the shelf can serve (a receipt) and what is short (a customer order, bought first and
     * collected later). The server checks the receipt part against the real stock again.
     * @returns {{saleLines: object[], orderLines: object[], saleTotal: number, orderTotal: number}} lines with `line`, `quantity` and `subtotal`
     */
    const cartSplit = computed(() => {
        const shelves = new Map();
        const saleLines = [];
        const orderLines = [];

        for (const line of lines.value) {
            const product = line.product;
            const sealedPackUnit = product.units.find((unit) => unit.is_sealed_pack);

            if (!shelves.has(product.id)) {
                const hasPacks = sealedPackUnit && product.intact_packs !== null && product.intact_packs !== undefined;

                shelves.set(product.id, { quantity: Number(product.stock), intactPacks: hasPacks ? product.intact_packs : null, packSize: hasPacks ? Number(sealedPackUnit.conversion_factor) : null });
            }

            if (isTinted(line)) {
                shelves.get(product.id).quantity -= lineBaseQuantityOf(line);
                saleLines.push({ line, quantity: quantityOf(line), subtotal: subtotalOf(line) });

                continue;
            }

            const inStockQuantity = roundQuantity(inStockQuantityOf(line, shelves.get(product.id)));
            const shortQuantity = roundQuantity(quantityOf(line) - inStockQuantity);

            if (inStockQuantity > 0) {
                saleLines.push({ line, quantity: inStockQuantity, subtotal: lineSubtotal(inStockQuantity, priceOf(line), sellingPriceStep.value) });
            }

            if (shortQuantity > 0) {
                orderLines.push({ line, quantity: shortQuantity, subtotal: lineSubtotal(shortQuantity, priceOf(line), sellingPriceStep.value) });
            }
        }

        const sumOf = (splitLines) => receiptTotal(splitLines.reduce((sum, splitLine) => sum + splitLine.subtotal, 0), sellingPriceStep.value);

        return { saleLines, orderLines, saleTotal: sumOf(saleLines), orderTotal: sumOf(orderLines) };
    });

    /** What the sale request wants of a tinted line: the colour, and the price, the base and the colorants of one can. */
    const tintingPayloadOf = (line) => ({
        color_code: line.tinting.color_code,
        color_name: line.tinting.color_name,
        price: Number(line.tinting.price),
        base_quantity: Number(line.tinting.base_quantity),
        components: line.tinting.components.map((component) => ({ product_unit_id: component.product_unit_id, quantity: Number(component.quantity) })),
    });

    const linePayloadOf = (line, quantity) => ({ product_unit_id: line.unitId, quantity, ...(isTinted(line) ? { tinting: tintingPayloadOf(line) } : {}) });

    const toPayload = (splitLines) => splitLines.map(({ line, quantity }) => linePayloadOf(line, quantity));

    /**
     * Adds the quantity of the unit (one unless told otherwise); the same item and unit already in the cart just grows by it.
     * A tinted paint never joins another line: each mix is its own.
     * @param {object} product an item from the lookup
     * @param {number} unitId
     * @param {number} [quantity]
     * @returns {object} the line that was added or increased, so the screen can show which one it was
     */
    function add(product, unitId, quantity = 1) {
        const existingLine = lines.value.find((line) => !isTinted(line) && line.product.id === product.id && line.unitId === unitId);

        if (existingLine) {
            existingLine.quantity = roundQuantity(quantityOf(existingLine) + quantity);

            return existingLine;
        }

        lines.value.push({ key: newUuid(), product, unitId, quantity });

        return lines.value[lines.value.length - 1];
    }

    /**
     * Adds a tinted paint: the base item in its unit, the number of cans, and what the Nippon system said about one can.
     * @param {object} product the base item from the lookup
     * @param {number} unitId the base's unit
     * @param {number|string} quantity how many cans
     * @param {{color_code: string, color_name: string, price: number|string, base_quantity: number|string, components: {product_unit_id: number, name: string, unit: string, quantity: number|string}[]}} tinting the price, base and colorants of one can
     * @returns {object} the line that was added
     */
    function addTinted(product, unitId, quantity, tinting) {
        lines.value.push({ key: newUuid(), product, unitId, quantity, tinting });

        return lines.value[lines.value.length - 1];
    }

    /** Replaces what a tinted line holds, for a mix that was changed in the tinting window. */
    function updateTinted(line, { product, unitId, quantity, tinting }) {
        Object.assign(line, { product, unitId, quantity, tinting });
    }

    /**
     * Brings the cart up to date with the server after it was kept across a refresh: prices, units and stock are taken
     * from fresh items, and a line whose item is gone (inactive, or that unit is no longer sold) is dropped. A tinted line is
     * looked up as tinting material, which need not be sold on its own, so it is not dropped for that.
     *
     * @param {(unitIds: number[], isForTinting: boolean) => Promise<object[]>} fetchItemsFor the lookup of the units' current items
     * @returns {Promise<{changed: object[], removed: object[], restocked: object[]}>} the lines whose price moved, the lines dropped, and the lines whose item's stock is no longer what the cart had
     */
    async function refresh(fetchItemsFor) {
        if (lines.value.length === 0) {
            return { changed: [], removed: [], restocked: [] };
        }

        const unitIdsOf = (isForTinting) => lines.value.filter((line) => isTinted(line) === isForTinting).map((line) => line.unitId);
        const fetchIfAny = async (isForTinting) => (unitIdsOf(isForTinting).length > 0 ? fetchItemsFor(unitIdsOf(isForTinting), isForTinting) : []);
        const [soldItems, tintingItems] = await Promise.all([fetchIfAny(false), fetchIfAny(true)]);
        const soldItemById = new Map(soldItems.map((item) => [item.id, item]));
        const tintingItemById = new Map(tintingItems.map((item) => [item.id, item]));
        const changed = [];
        const removed = [];
        const restocked = [];

        lines.value = lines.value.filter((line) => {
            const freshItem = (isTinted(line) ? tintingItemById : soldItemById).get(line.product.id);

            if (!freshItem || !freshItem.units.some((unit) => unit.id === line.unitId)) {
                removed.push(line);

                return false;
            }

            const priceBefore = priceOf(line);
            const stockBefore = Number(line.product.stock);
            line.product = freshItem;

            if (priceOf(line) !== priceBefore) {
                changed.push({ line, priceBefore });
            }

            if (!isTinted(line) && Number(freshItem.stock) !== stockBefore) {
                restocked.push(line);
            }

            return true;
        });

        return { changed, removed, restocked };
    }

    function remove(line) {
        lines.value = lines.value.filter((candidate) => candidate.key !== line.key);
    }

    function clear() {
        lines.value = [];
    }

    /** The lines as the sale request wants them. */
    const saleItemsPayload = computed(() => lines.value.map((line) => linePayloadOf(line, quantityOf(line))));

    /** The part of the cart that is in stock, as the sale request wants it; when nothing is short it is the whole cart. */
    const inStockItemsPayload = computed(() => toPayload(cartSplit.value.saleLines));

    /** The part of the cart that is short, as the order request wants it. */
    const shortItemsPayload = computed(() => toPayload(cartSplit.value.orderLines));

    return { lines, total, isEmpty, hasOverStock, cartSplit, inStockItemsPayload, shortItemsPayload, saleItemsPayload, unitOf, quantityOf, priceOf, subtotalOf, isTinted, isOverStock, stockWarningOf, add, addTinted, updateTinted, refresh, remove, clear };
}
