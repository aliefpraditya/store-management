/**
 * EAN-13, the barcode of a manufacturer's packaging: 95 modules for 13 digits, where Code 128 needs 123. The stickers print a
 * packaging barcode as EAN-13 so it stays small; a scanner reads it back as the same 13 digits.
 */

/** The left-hand "L" code of each digit, as modules (1 is a bar). The "R" code is its complement and the "G" code the R code reversed. */
const L_CODES = ['0001101', '0011001', '0010011', '0111101', '0100011', '0110001', '0101111', '0111011', '0110111', '0001011'];

/** Which of L or G the six left digits use, by the first digit; the first digit itself is not drawn. */
const PARITIES = ['LLLLLL', 'LLGLGG', 'LLGGLG', 'LLGGGL', 'LGLLGG', 'LGGLLG', 'LGGGLL', 'LGLGLG', 'LGLGGL', 'LGGLGL'];

const START_AND_END_GUARD = '101';
const MIDDLE_GUARD = '01010';
export const EAN13_MODULES = 95;

const complementOf = (modules) => [...modules].map((module) => (module === '1' ? '0' : '1')).join('');
const reversed = (modules) => [...modules].reverse().join('');

const R_CODES = L_CODES.map(complementOf);
const G_CODES = R_CODES.map(reversed);

/** The check digit of the first twelve digits: odd places count once, even places three times. */
function checkDigitOf(twelveDigits) {
    const sum = [...twelveDigits].reduce((total, digit, index) => total + Number(digit) * (index % 2 === 0 ? 1 : 3), 0);

    return (10 - (sum % 10)) % 10;
}

/** Whether the text is 13 digits whose last digit is the right check digit, so a printer working it out itself gets the same. */
export const isEan13 = (value) => /^\d{13}$/.test(value) && checkDigitOf(value.slice(0, 12)) === Number(value[12]);

/**
 * The barcode as bars: `{x, width}` in modules, and the total width in modules.
 *
 * @param {string} value 13 digits with a right check digit (see `isEan13`)
 * @returns {{bars: {x: number, width: number}[], totalModules: number}}
 */
export function ean13Bars(value) {
    const digits = [...value].map(Number);
    const parity = PARITIES[digits[0]];
    const left = digits.slice(1, 7).map((digit, index) => (parity[index] === 'L' ? L_CODES[digit] : G_CODES[digit]));
    const right = digits.slice(7).map((digit) => R_CODES[digit]);
    const modules = [START_AND_END_GUARD, ...left, MIDDLE_GUARD, ...right, START_AND_END_GUARD].join('');
    const bars = [];

    [...modules].forEach((module, x) => {
        if (module !== '1') {
            return;
        }

        const last = bars.at(-1);

        if (last !== undefined && last.x + last.width === x) {
            last.width += 1;
        } else {
            bars.push({ x, width: 1 });
        }
    });

    return { bars, totalModules: EAN13_MODULES };
}
