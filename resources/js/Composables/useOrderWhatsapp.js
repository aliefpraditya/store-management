import { formatQuantity } from './useQuantityFormat';
import { formatRupiah } from './useMoneyFormat';
import { pickupOfAllReady, readyItemsOf } from './useOrderPickup';

/**
 * The phone number as wa.me wants it: digits only, with the country code (a number typed as 0812… is 62812…).
 *
 * @param {string} phone
 * @returns {string} empty when the text holds no digits
 */
export function whatsappNumberOf(phone) {
    const digits = String(phone ?? '').replace(/\D/g, '');

    if (digits.startsWith('0')) {
        return `62${digits.slice(1)}`;
    }

    return digits.startsWith('8') ? `62${digits}` : digits;
}

/**
 * The message that tells the customer the goods of an order can be collected, with what is ready and what they pay then.
 *
 * @param {object} order the order as the list gives it
 * @returns {string}
 */
export function readyMessageOf(order) {
    const lines = readyItemsOf(order).map((item) => `- ${formatQuantity(item.ready_quantity)} ${item.unit} ${item.name}`);
    const toPay = pickupOfAllReady(order).to_pay;

    return [
        `Halo ${order.customer_name}, ${order.is_all_ready ? 'barang inden' : 'sebagian barang inden'} ${order.number} sudah siap diambil:`,
        ...lines,
        ...(order.is_all_ready ? [] : ['Sisanya masih menunggu barang datang.']),
        toPay > 0 ? `Yang dibayar saat mengambil: ${formatRupiah(toPay)}.` : 'Tidak ada yang perlu dibayar lagi.',
        'Terima kasih.',
    ].join('\n');
}

/**
 * A link that opens WhatsApp to the customer with the ready message typed in; the cashier only presses send.
 *
 * @param {object} order
 * @returns {string|null} null when the order has no usable phone number
 */
export function whatsappUrlOf(order) {
    const number = whatsappNumberOf(order.customer_phone);

    return number === '' ? null : `https://wa.me/${number}?text=${encodeURIComponent(readyMessageOf(order))}`;
}
