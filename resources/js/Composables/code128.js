/**
 * Code 128, the barcode of the stickers: far more compact than Code 39 (a 6-character SKU is 101 modules), and a scanner reads
 * it without any setting. Every symbol is 11 modules of three bars and three spaces; the stop is 13.
 */

/** Element widths of symbols 0-105 (bar, space, bar, space, bar, space), in modules. */
const PATTERNS = [
    '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
    '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
    '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
    '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
    '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
    '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
    '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
    '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
    '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
    '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
    '114131', '311141', '411131', '211412', '211214', '211232',
];

const STOP_PATTERN = '2331112';

const CODE_C_VALUE = 99;
const CODE_B_VALUE = 100;
const START_B_VALUE = 104;
const START_C_VALUE = 105;
const SYMBOL_MODULES = 11;
const STOP_MODULES = 13;

/** A run of digits this long or longer is worth switching to subset C, which packs two digits into one symbol. */
const MIN_DIGITS_FOR_SUBSET_C = 4;

/** What subset B can hold: printable ASCII. */
const CODE_128_B_CHARACTERS = /[^\x20-\x7E]/g;

/** Drops what Code 128 subset B cannot hold. */
export const code128Text = (value) => value.replace(CODE_128_B_CHARACTERS, '');

/** Splits the text into runs of subset B characters and subset C digit pairs, in order. */
function segmentsOf(text) {
    const segments = [];
    const add = (subset, characters) => {
        const last = segments.at(-1);

        if (last?.subset === subset) {
            last.characters += characters;
        } else {
            segments.push({ subset, characters });
        }
    };
    const digitsAt = (from) => text.slice(from).match(/^\d*/)[0].length;

    let index = 0;

    while (index < text.length) {
        let digits = digitsAt(index);

        if (digits < MIN_DIGITS_FOR_SUBSET_C) {
            add('B', text[index]);
            index += 1;
            continue;
        }

        if (digits % 2 === 1) {
            add('B', text[index]);
            index += 1;
            digits -= 1;
        }

        add('C', text.slice(index, index + digits));
        index += digits;
    }

    return segments;
}

/** The symbol values of the text: start, data with the subset switches, then the checksum. */
function symbolValuesOf(text) {
    const values = [];
    let currentSubset = null;

    segmentsOf(text).forEach(({ subset, characters }) => {
        if (currentSubset === null) {
            values.push(subset === 'C' ? START_C_VALUE : START_B_VALUE);
        } else if (currentSubset !== subset) {
            values.push(subset === 'C' ? CODE_C_VALUE : CODE_B_VALUE);
        }

        currentSubset = subset;

        if (subset === 'C') {
            for (let index = 0; index < characters.length; index += 2) {
                values.push(Number(characters.slice(index, index + 2)));
            }
        } else {
            [...characters].forEach((character) => values.push(character.charCodeAt(0) - 32));
        }
    });

    const checksum = values.reduce((sum, value, position) => sum + value * Math.max(position, 1), 0) % 103;

    return [...values, checksum];
}

/**
 * The barcode as bars: `{x, width}` in modules, and the total width in modules.
 *
 * @param {string} text printable ASCII; anything else is dropped
 * @returns {{bars: {x: number, width: number}[], totalModules: number}}
 */
export function code128Bars(text) {
    const patterns = [...symbolValuesOf(code128Text(text)).map((value) => PATTERNS[value]), STOP_PATTERN];
    const bars = [];
    let x = 0;

    patterns.forEach((pattern) => {
        [...pattern].forEach((element, index) => {
            const width = Number(element);

            if (index % 2 === 0) {
                bars.push({ x, width });
            }

            x += width;
        });
    });

    return { bars, totalModules: x };
}
