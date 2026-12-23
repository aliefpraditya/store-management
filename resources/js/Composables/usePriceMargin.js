/**
 * Margin is a share of the selling price: margin% = (price - cost) / price x 100, so price = cost / (1 - margin%).
 * Markup is a share of the cost (see priceFromMarkup). The item form lets the shop type the markup and only shows the
 * margin; both are worked out here. Money is worked out in whole sen with BigInt and rounded half up to the sen it is
 * stored with, the way the server does; in floating point 1.15 x 1.5 can land a sen away from the server's answer.
 */

const MONEY_DECIMALS = 2;
const MARGIN_DECIMALS = 2;
const CONVERSION_DECIMALS = 3;

/**
 * @param {string|number|null} value
 * @param {number} decimals
 * @returns {bigint|null} the value times 10^decimals, rounded half up (away from zero); null when it is not a number
 */
function toScaled(value, decimals) {
    const text = String(value ?? '').trim();
    const match = /^(-?)(\d*)(?:\.(\d*))?$/.exec(text);

    if (match === null || (match[2] === '' && !match[3])) {
        const number = Number(text);

        return text !== '' && Number.isFinite(number) ? BigInt(Math.round(number * 10 ** decimals)) : null;
    }

    const [, sign, whole, fraction = ''] = match;
    const digits = fraction.padEnd(decimals + 1, '0');
    const scaled = BigInt((whole || '0') + digits.slice(0, decimals)) + (digits[decimals] >= '5' ? 1n : 0n);

    return sign === '-' ? -scaled : scaled;
}

/**
 * @param {bigint} numerator
 * @param {bigint} denominator above 0
 * @returns {bigint} the quotient rounded half up (away from zero)
 */
function divideRounded(numerator, denominator) {
    const magnitude = numerator < 0n ? -numerator : numerator;
    const quotient = (2n * magnitude + denominator) / (2n * denominator);

    return numerator < 0n ? -quotient : quotient;
}

/**
 * @param {string|number} cost purchase price of the unit
 * @param {string|number} marginPercent
 * @returns {number|null} the selling price, or null when the margin is not a number or is 100 or more (no price gives it)
 */
export function priceFromMargin(cost, marginPercent) {
    const marginHundredths = toScaled(marginPercent, MARGIN_DECIMALS);
    const costInSen = toScaled(cost || 0, MONEY_DECIMALS);

    if (marginHundredths === null || costInSen === null || marginHundredths >= 10000n) {
        return null;
    }

    return Number(divideRounded(costInSen * 10000n, 10000n - marginHundredths)) / 100;
}

/**
 * The selling price a typed margin asks for, rounded up to the next multiple of the store's step so the shelf price is
 * a clean number. The margin the shop ends up with is then a little higher than the typed one: read it back with
 * marginFromPrice().
 *
 * @param {string|number} cost purchase price of the unit
 * @param {string|number} marginPercent
 * @param {number} stepInRupiah the store's rounding step; 0 leaves the price as it is
 * @returns {number|null} null when the margin is not a number or is 100 or more, as priceFromMargin()
 */
export function roundedPriceFromMargin(cost, marginPercent, stepInRupiah) {
    return roundUpToStep(priceFromMargin(cost, marginPercent), stepInRupiah);
}

/**
 * @param {number|null} price
 * @param {number} stepInRupiah the store's rounding step; 0 (or anything that rounds to 0) leaves the price as it is
 * @returns {number|null} the price rounded up to the next multiple of the step; null stays null
 */
export function roundUpToStep(price, stepInRupiah) {
    const wholeStep = Math.round(stepInRupiah);

    if (price === null || !(wholeStep > 0)) {
        return price;
    }

    const stepInSen = BigInt(wholeStep) * 100n;
    const priceInSen = toScaled(price, MONEY_DECIMALS);

    return Number(((priceInSen + stepInSen - 1n) / stepInSen) * stepInSen) / 100;
}

/**
 * Markup is a share of the cost: markup% = (price - cost) / cost x 100, so price = cost x (1 + markup%).
 *
 * @param {string|number} cost purchase price of the unit
 * @param {string|number} markupPercent
 * @returns {number|null} the selling price, or null when the markup is not a number or is -100 or less (no price at or
 *   below 0 is a price)
 */
export function priceFromMarkup(cost, markupPercent) {
    const markupHundredths = toScaled(markupPercent, MARGIN_DECIMALS);
    const costInSen = toScaled(cost || 0, MONEY_DECIMALS);

    if (markupHundredths === null || costInSen === null || markupHundredths <= -10000n) {
        return null;
    }

    return Number(divideRounded(costInSen * (10000n + markupHundredths), 10000n)) / 100;
}

/**
 * The selling price a typed markup asks for, rounded up to the next multiple of the store's step, as
 * roundedPriceFromMargin() does for a margin. Read the markup the shop ends up with back with markupFromPrice().
 *
 * @param {string|number} cost purchase price of the unit
 * @param {string|number} markupPercent
 * @param {number} stepInRupiah the store's rounding step; 0 leaves the price as it is
 * @returns {number|null} null when the markup is not a number or is -100 or less, as priceFromMarkup()
 */
export function roundedPriceFromMarkup(cost, markupPercent, stepInRupiah) {
    return roundUpToStep(priceFromMarkup(cost, markupPercent), stepInRupiah);
}

/**
 * @param {string|number} cost purchase price of the unit
 * @param {string|number} price selling price of the unit
 * @returns {number|null} the markup in percent, or null when there is no price to take it from or no cost to measure it
 *   against (anything on a free item would read as infinite)
 */
export function markupFromPrice(cost, price) {
    const priceInSen = toScaled(price, MONEY_DECIMALS);
    const costInSen = toScaled(cost || 0, MONEY_DECIMALS);

    if (priceInSen === null || priceInSen <= 0n || costInSen === null || costInSen <= 0n) {
        return null;
    }

    return Number(divideRounded((priceInSen - costInSen) * 10000n, costInSen)) / 100;
}

/**
 * @param {string|number} cost purchase price of the unit
 * @param {string|number} price selling price of the unit
 * @returns {number|null} the margin in percent, or null when there is no price to take it from or no cost to measure
 *   it against (a free item would read as 100 percent)
 */
export function marginFromPrice(cost, price) {
    const priceInSen = toScaled(price, MONEY_DECIMALS);
    const costInSen = toScaled(cost || 0, MONEY_DECIMALS);

    if (priceInSen === null || priceInSen <= 0n || costInSen === null || costInSen <= 0n) {
        return null;
    }

    return Number(divideRounded((priceInSen - costInSen) * 10000n, priceInSen)) / 100;
}

/**
 * @param {string|number} cost purchase price of the unit, without PPN
 * @param {string|number} vatPercent the store's PPN rate
 * @returns {number} the cost plus PPN (10.000 at 11% is 11.100), rounded half up to the sen; the cost itself when the rate is 0 or not a number
 */
export function costWithVat(cost, vatPercent) {
    const costInSen = toScaled(cost || 0, MONEY_DECIMALS);
    const vatHundredths = toScaled(vatPercent || 0, MARGIN_DECIMALS);

    if (costInSen === null || vatHundredths === null || vatHundredths <= 0n) {
        return Number(cost) || 0;
    }

    return Number(divideRounded(costInSen * (10000n + vatHundredths), 10000n)) / 100;
}

/**
 * The reverse of costWithVat(): takes the PPN back out of a cost that has it.
 *
 * @param {string|number} cost purchase price of the unit, with PPN
 * @param {string|number} vatPercent the store's PPN rate
 * @returns {number} the cost without PPN (11.100 at 11% is 10.000), rounded half up to the sen; the cost itself when the rate is 0 or not a number
 */
export function costWithoutVat(cost, vatPercent) {
    const costInSen = toScaled(cost || 0, MONEY_DECIMALS);
    const vatHundredths = toScaled(vatPercent || 0, MARGIN_DECIMALS);

    if (costInSen === null || vatHundredths === null || vatHundredths <= 0n) {
        return Number(cost) || 0;
    }

    return Number(divideRounded(costInSen * 10000n, 10000n + vatHundredths)) / 100;
}

/**
 * What a unit costs when it simply follows the base unit: the base cost times the conversion, to the sen.
 *
 * @param {string|number} baseCost purchase price of the base unit
 * @param {string|number} conversionFactor how many base units one of this unit holds
 * @returns {number} 0 when either is not a number
 */
export function costFromBase(baseCost, conversionFactor) {
    const costInSen = toScaled(baseCost || 0, MONEY_DECIMALS);
    const conversionInThousandths = toScaled(conversionFactor || 0, CONVERSION_DECIMALS);

    if (costInSen === null || conversionInThousandths === null) {
        return 0;
    }

    return Number(divideRounded(costInSen * conversionInThousandths, 10n ** BigInt(CONVERSION_DECIMALS))) / 100;
}
