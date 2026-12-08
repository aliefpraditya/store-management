/**
 * Barcode stickers as the commands a label printer understands itself (Argox PPLA, PPLB or PPLZ), for a store that prints
 * through QZ Tray. The page of stickers is printed as a picture by the browser's print dialog, which the driver scales down
 * to the printer's 203 dpi and blurs; the printer draws text and Code 39 bars far sharper from its own commands.
 *
 * One layout is worked out in dots and then written in the language chosen, so the three look alike: the name on top, the
 * barcode in the middle and the SKU at the bottom, as on the printed page.
 */

/** The Argox CP-2140M prints 203 dots per inch. */
const DOTS_PER_MM = 8;

/** None: the printer prints edge to edge of its stock, and the sideways shift of the print window moves the print when needed. */
const SIDE_PADDING_DOTS = 0;
const VERTICAL_PADDING_DOTS = 4;
const GAP_DOTS = 4;

/**
 * The printer's own font for a caption (EPL font 3): 20 dots high. A caption came out about 15 dots per character on the
 * CP-2140M (measured on a printed row: 14.6 to 14.9), not the 12 of the EPL tables, so one centred by the table value sat
 * 2-3 mm to the right and ran off the sticker.
 */
const TEXT_HEIGHT_DOTS = 20;
const TEXT_PITCH_DOTS = 15;

/** A caption is printed a second time one dot to the right, which makes it bold: the printer's fonts have no bold of their own. */
const BOLD_SHIFTS_DOTS = [0, 1];

/**
 * Bar widths of a barcode in dots, the thickest first; Code 39 allows a wide bar between two and three times a narrow one,
 * so the thicker choices lean on the lower ratio to fit a 33 mm sticker. A single dot is the last resort.
 */
const BAR_CHOICES = [
    { narrow: 3, wide: 8 },
    { narrow: 2, wide: 6 },
    { narrow: 2, wide: 5 },
    { narrow: 2, wide: 4 },
    { narrow: 1, wide: 3 },
];

/**
 * How much of the sticker's width a barcode may take: the rest stays white, so the barcode does not run from edge to edge.
 * Below about 78% a six-character barcode no longer fits two-dot bars, so it prints with one-dot bars (0.125 mm): small
 * enough to stay clear of the edges, but the first thing to check with a scanner if a barcode is hard to read.
 */
const MAX_BARCODE_SHARE = 0.6;

/** A little darker than the printer's own setting: thin bars of one or two dots print light and grey on the thermal stock. */
const PPLB_DENSITY = 10;
const PPLZ_DARKNESS_STEP = 6;

/** The space between two stickers, which PPLB must be told; a roll with another gap needs it changed here. */
const PPLB_GAP_DOTS = 3 * DOTS_PER_MM;

/** PPLA starts a format with STX and ends each line with a carriage return. */
const PPLA_START = '\x02';

const CODE_39_CHARACTERS = /[^0-9A-Z\-. $/+%]/g;

/** The text a printer's bitmap font can draw: printable ASCII, with the characters its commands use as marks taken out. */
const printableText = (text) => text.replace(/[^\x20-\x7E]/g, '').replace(/[\\"^~]/g, ' ');

/** The barcode as Code 39 holds it: capitals, digits and a few signs. */
const barcodeText = (value) => value.toUpperCase().replace(CODE_39_CHARACTERS, '');

/**
 * Width of a Code 39 barcode in dots: every character is nine bars and spaces, three of them wide, plus one narrow space
 * between characters; the start and stop asterisks count as two characters.
 */
const code39WidthDots = (characterCount, { narrow, wide }) => (characterCount + 2) * (6 * narrow + 3 * wide + narrow) - narrow;

/**
 * A printer rejects a negative position. The clamp sits on each piece, not on the column: clamping the column would keep the
 * first column in place while the others moved with the sideways shift.
 */
const onStock = (dots) => Math.max(0, dots);

/** The thickest bars that make the barcode fit its room. */
function barsFor(characterCount, roomDots) {
    return BAR_CHOICES.find((bars) => code39WidthDots(characterCount, bars) <= roomDots) ?? BAR_CHOICES.at(-1);
}

/**
 * Where the pieces of one sticker sit, in dots from the left and the top of the whole stock.
 *
 * @param {{name: string, sku: string, barcode: string}} sticker
 * @param {{left: number, width: number, height: number}} box the room of the sticker: its column of the stock, already moved
 *   by the sideways shift, so `left` of the first column is negative when the print is moved left
 */
function layoutSticker(sticker, { left, width, height }) {
    const roomWidth = width - 2 * SIDE_PADDING_DOTS;
    const maxCharacters = Math.floor(roomWidth / TEXT_PITCH_DOTS);
    const barcode = barcodeText(sticker.barcode);
    const bars = barsFor(barcode.length, Math.floor(roomWidth * MAX_BARCODE_SHARE));
    const barcodeWidth = code39WidthDots(barcode.length, bars);
    const barcodeHeight = height - 2 * VERTICAL_PADDING_DOTS - 2 * TEXT_HEIGHT_DOTS - 2 * GAP_DOTS;

    const caption = (text, y) => {
        const shown = printableText(text).slice(0, maxCharacters);

        return {
            text: shown,
            x: onStock(left + SIDE_PADDING_DOTS + Math.floor((roomWidth - shown.length * TEXT_PITCH_DOTS) / 2)),
            y,
            boxX: onStock(left + SIDE_PADDING_DOTS),
            boxWidth: roomWidth,
        };
    };

    return {
        name: caption(sticker.name, VERTICAL_PADDING_DOTS),
        barcode: {
            data: barcode,
            x: onStock(left + SIDE_PADDING_DOTS + Math.max(0, Math.floor((roomWidth - barcodeWidth) / 2))),
            y: VERTICAL_PADDING_DOTS + TEXT_HEIGHT_DOTS + GAP_DOTS,
            height: barcodeHeight,
            ...bars,
        },
        sku: caption(sticker.sku, height - VERTICAL_PADDING_DOTS - TEXT_HEIGHT_DOTS),
    };
}

/**
 * PPLB, which follows Eltron's EPL2: one `N` ... `P1` page per row of stickers, coordinates in dots. `R0,0` puts the origin
 * back at the corner of the stock, so a margin left in the printer by an earlier job (BarTender sets one) does not move the print.
 */
function pplbPage(laidOut, { width, height }) {
    const quoted = (text) => `"${text}"`;
    const lines = ['N', `q${width}`, `Q${height},${PPLB_GAP_DOTS}`, 'R0,0', `D${PPLB_DENSITY}`];

    const caption = ({ text, x, y }) => BOLD_SHIFTS_DOTS.map((shift) => `A${x + shift},${y},0,3,1,1,N,${quoted(text)}`);

    laidOut.forEach(({ name, barcode, sku }) => {
        lines.push(...caption(name));
        lines.push(`B${barcode.x},${barcode.y},0,3,${barcode.narrow},${barcode.wide},${barcode.height},N,${quoted(barcode.data)}`);
        lines.push(...caption(sku));
    });

    lines.push('P1');

    return lines.join('\n') + '\n';
}

/**
 * PPLZ, which follows Zebra's ZPL II: the captions are centred by the printer in a field block as wide as the sticker.
 * `^LH0,0` and `^LS0` clear the label home and the left shift an earlier job may have left in the printer.
 */
function pplzPage(laidOut, { width, height }) {
    const lines = ['^XA', `^PW${width}`, `^LL${height}`, '^LH0,0', '^LS0', `^MD${PPLZ_DARKNESS_STEP}`];
    const caption = ({ text, boxX, boxWidth, y }) => BOLD_SHIFTS_DOTS.map((shift) => `^FO${boxX + shift},${y}^A0N,${TEXT_HEIGHT_DOTS + 4}^FB${boxWidth},1,0,C,0^FD${text}^FS`);

    laidOut.forEach(({ name, barcode, sku }) => {
        lines.push(...caption(name));
        lines.push(`^FO${barcode.x},${barcode.y}^BY${barcode.narrow},${(barcode.wide / barcode.narrow).toFixed(1)},${barcode.height}^B3N,N,${barcode.height},N,N^FD${barcode.data}^FS`);
        lines.push(...caption(sku));
    });

    lines.push('^PQ1', '^XZ');

    return lines.join('\n') + '\n';
}

/**
 * PPLA, Argox's own language: every record is one line of fixed fields, with positions in tenths of a millimetre (metric mode)
 * so no dot density has to be known.
 */
function pplaPage(laidOut) {
    const tenthMm = (dots) => String(Math.round((dots * 10) / DOTS_PER_MM)).padStart(4, '0');
    const barWidth = (dots) => String(Math.min(dots, 9));
    const lines = [`${PPLA_START}L`, 'm', 'D11'];

    laidOut.forEach(({ name, barcode, sku }) => {
        lines.push(`1211000${tenthMm(name.y)}${tenthMm(name.x)}${name.text}`);
        lines.push(`1A${barWidth(barcode.narrow)}${barWidth(barcode.wide)}${tenthMm(barcode.height).slice(1)}${tenthMm(barcode.y)}${tenthMm(barcode.x)}${barcode.data}`);
        lines.push(`1211000${tenthMm(sku.y)}${tenthMm(sku.x)}${sku.text}`);
    });

    lines.push('Q0001', 'E');

    return lines.join('\r') + '\r';
}

const WRITERS = { ppla: pplaPage, pplb: pplbPage, pplz: pplzPage };

/**
 * The stickers as the commands of a printer language, one label feed per row of stickers across the stock.
 *
 * @param {'ppla'|'pplb'|'pplz'} language
 * @param {{name: string, sku: string, barcode: string}[]} stickers one entry per sticker, in the order they print
 * @param {{width_mm: number, height_mm: number, columns: number, offset_mm?: number}} stock the whole row of stickers, and how far the print is moved sideways (negative is left)
 * @returns {string} all the pages in one piece, for the printer as it is
 */
export function labelCommandsOf(language, stickers, { width_mm, height_mm, columns, offset_mm = 0 }) {
    const width = Math.round(width_mm * DOTS_PER_MM);
    const height = Math.round(height_mm * DOTS_PER_MM);
    const columnWidth = Math.floor(width / columns);
    const offset = Math.round(offset_mm * DOTS_PER_MM);
    const pages = [];

    for (let first = 0; first < stickers.length; first += columns) {
        const row = stickers.slice(first, first + columns);
        const laidOut = row.map((sticker, column) => layoutSticker(sticker, { left: column * columnWidth + offset, width: columnWidth, height }));

        pages.push(WRITERS[language](laidOut, { width, height }));
    }

    return pages.join('');
}

/** The sticker of the test when the store has no item to print. */
const MADE_UP_STICKER = { name: 'TES CETAK', sku: 'MU0000', barcode: 'MU0000' };

/**
 * One row of the same sticker, for the test button of the printer settings.
 *
 * @param {'ppla'|'pplb'|'pplz'} language
 * @param {{width_mm: number, height_mm: number, columns: number, offset_mm?: number}} stock
 * @param {{name: string, sku: string, barcode: string}|null} [sticker] an item of the store; a made-up one when null
 */
export function sampleLabelCommands(language, stock, sticker = null) {
    const printed = sticker ?? MADE_UP_STICKER;

    return labelCommandsOf(language, Array.from({ length: stock.columns }, () => printed), stock);
}
