import { toValue } from 'vue';
import { formatQuantity, formatStock } from './useQuantityFormat';

const moneyFormat = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 });

/**
 * @param {string|number} value
 * @returns {string} e.g. "+Rp 130.000" or "−Rp 130.000"
 */
export function formatMoney(value) {
    const amount = Number(value);

    return `${amount > 0 ? '+' : amount < 0 ? '−' : ''}Rp ${moneyFormat.format(Math.abs(amount))}`;
}

/**
 * @param {number} variance
 * @param {string} baseUnit
 * @returns {string} e.g. "−200 MTR"
 */
export function formatVariance(variance, baseUnit) {
    return `${variance > 0 ? '+' : variance < 0 ? '−' : ''}${formatQuantity(Math.abs(variance))} ${baseUnit}`;
}

/**
 * What an opname screen shows about the count of an item: the typed count in the base unit, the variance against the system
 * stock and the stock that would result. While counting everything follows what is typed; afterwards it is what the server
 * worked out.
 *
 * @param {import('vue').MaybeRefOrGetter<{can_count: boolean, is_counting_arrivals: boolean, is_opening_balance: boolean}>} opnameSource
 * @param {import('vue').Ref<Record<number, {parts: {unit_code: string, quantity: string}[]}>>} typedCounts what is typed, per item id
 */
export function useOpnameVariance(opnameSource, typedCounts) {
    const opname = () => toValue(opnameSource);

    /**
     * @returns {number|null} the typed count in the base unit, or null while nothing is typed
     */
    function countedBase(item) {
        const filledParts = typedCounts.value[item.id].parts.filter((part) => part.quantity !== '' && part.quantity !== null);

        if (filledParts.length === 0) {
            return null;
        }

        const factors = Object.fromEntries(item.units.map((unit) => [unit.code, Number(unit.conversion_factor)]));
        const total = filledParts.reduce((sum, part) => sum + Number(part.quantity) * (factors[part.unit_code] ?? 0), 0);

        return Math.round(total * 1000) / 1000;
    }

    /**
     * While counting the variance follows what is typed; afterwards it is the one the server worked out. When the
     * opname counts arrivals, what is typed is the variance itself.
     * @returns {number|null}
     */
    function varianceOf(item) {
        if (!opname().can_count) {
            return item.variance === null ? null : Number(item.variance);
        }

        const counted = countedBase(item);

        if (counted === null) {
            return null;
        }

        return opname().is_counting_arrivals ? counted : Math.round((counted - Number(item.system_quantity)) * 1000) / 1000;
    }

    /**
     * @returns {number|null} how many of the typed parts are whole sealed packs, or null for a product without a sealed pack unit
     *   or while nothing is typed
     */
    function countedPacksOf(item) {
        const sealedPackUnit = item.units.find((unit) => unit.is_sealed_pack);

        if (!sealedPackUnit || countedBase(item) === null) {
            return null;
        }

        return typedCounts.value[item.id].parts
            .filter((part) => part.unit_code === sealedPackUnit.code && part.quantity !== '' && part.quantity !== null)
            .reduce((sum, part) => sum + Number(part.quantity), 0);
    }

    /**
     * The variance of a product with a sealed pack unit, split the way it is counted: the whole packs and the loose rest
     * (3 whole rolls + 100 m counted as 200 m and no roll is -3 ROL and +100 MTR), so a lost roll is not hidden in the metres.
     * @returns {{packChange: number, looseChange: number, packCode: string}|null} null for a product without a sealed pack unit,
     *   or while nothing is typed
     */
    function splitVarianceOf(item) {
        const sealedPackUnit = item.units.find((unit) => unit.is_sealed_pack);
        const variance = varianceOf(item);
        const countedPacks = opname().can_count ? countedPacksOf(item) : item.counted_packs;

        if (!sealedPackUnit || variance === null || countedPacks === null) {
            return null;
        }

        const packChange = countedPacks - (opname().is_counting_arrivals ? 0 : item.system_intact_packs);
        const looseChange = Math.round((variance - packChange * Number(sealedPackUnit.conversion_factor)) * 1000) / 1000;

        return { packChange, looseChange, packCode: sealedPackUnit.code };
    }

    /**
     * @returns {string} the variance in words: "−3 ROL +100 MTR" for a product with a sealed pack unit, otherwise "−200 MTR"
     */
    function varianceTextOf(item) {
        const split = splitVarianceOf(item);

        if (split === null || (split.packChange === 0 && split.looseChange === 0)) {
            return formatVariance(varianceOf(item), item.base_unit);
        }

        return [
            split.packChange !== 0 ? formatVariance(split.packChange, split.packCode) : null,
            split.looseChange !== 0 ? formatVariance(split.looseChange, item.base_unit) : null,
        ]
            .filter(Boolean)
            .join(' ');
    }

    function varianceClass(variance) {
        if (variance === 0 || (opname().is_counting_arrivals && variance > 0)) {
            return 'chip--ok';
        }

        return variance > 0 ? 'chip--warn' : 'chip--bad';
    }

    /** A lost whole pack is a loss even when the metres add up, so it colours the chip like a shortage. */
    function varianceChipClassOf(item) {
        const packChange = splitVarianceOf(item)?.packChange ?? 0;

        return packChange < 0 ? 'chip--bad' : varianceClass(varianceOf(item));
    }

    /**
     * @returns {string|null} the stock once the typed count (or arrival) is applied, or null while nothing is typed
     */
    function stockAfter(item) {
        const variance = varianceOf(item);

        if (variance === null) {
            return null;
        }

        const countedPacks = countedPacksOf(item);
        const intactPacksAfter = countedPacks === null ? null : opname().is_counting_arrivals ? item.system_intact_packs + countedPacks : countedPacks;

        return formatStock(Number(item.system_quantity) + variance, item.units, item.base_unit, intactPacksAfter);
    }

    /**
     * An opening-balance count replaces the stock an item already has instead of adding to it, so the person counting is
     * told, and sees what the stock becomes, to check that it is the total they meant and not what is to be added.
     * @returns {string|null} the warning, or null when the item has no stock to replace or nothing is being counted
     */
    function overwriteWarningOf(item) {
        const currentQuantity = Number(item.system_quantity);

        if (!opname().is_opening_balance || !opname().can_count || currentQuantity <= 0) {
            return null;
        }

        const counted = countedBase(item);
        const current = formatStock(currentQuantity, item.units, item.base_unit, item.system_intact_packs);

        return counted === null ? `Sudah ada stok ${current}.` : `Sudah ada stok ${current}. Stok akan ditimpa jadi ${stockAfter(item)}.`;
    }

    return { varianceOf, varianceTextOf, varianceChipClassOf, stockAfter, overwriteWarningOf };
}
