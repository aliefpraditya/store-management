/**
 * The two papers of a stock transfer in the shape of a delivery note, so they are printed like the store's other delivery notes
 * (same continuous form, same printer, same QZ Tray text): see `DeliveryNoteSheet` for the fields a note may carry. Neither
 * has a sales receipt or a delivery address.
 *
 * `transfer` is what `StockTransferResource` gives.
 */

/**
 * The request: the requester is the store on top and the giver the one it is addressed to; the lines are what was asked for,
 * under the names the giver gives its own items.
 *
 * @param {object} transfer
 */
export function requestNoteOf(transfer) {
    return {
        heading: 'PERMINTAAN PENGIRIMAN',
        number_label: 'No Permintaan',
        recipient_label: 'Kepada',
        signers: ['Peminta', 'Pemberi'],
        is_address_hidden: true,
        number: transfer.number,
        created_at: transfer.requested_at,
        status: transfer.status,
        is_copy: false,
        recipient_name: transfer.from_store_name,
        recipient_phone: transfer.from_store_phone,
        recipient_address: null,
        driver_name: null,
        vehicle_number: null,
        notes: transfer.notes,
        store: { name: transfer.to_store_name, address: null, phone: transfer.to_store_phone },
        items: transfer.items
            .filter((item) => !item.is_added)
            .map((item) => ({ id: item.id, name: item.from_name, quantity: item.requested_quantity, unit: item.requested_unit_code })),
    };
}

/**
 * The delivery note: the giver is the store on top and the requester the recipient; the lines are the goods that were sent, under
 * the giver's own names.
 *
 * @param {object} transfer
 */
export function deliveryNoteOf(transfer) {
    return {
        heading: 'TRANSFER ANTAR TOKO',
        is_address_hidden: true,
        number: transfer.number,
        created_at: transfer.sent_at,
        status: transfer.status,
        is_copy: false,
        recipient_name: transfer.to_store_name,
        recipient_phone: transfer.to_store_phone,
        recipient_address: null,
        driver_name: null,
        vehicle_number: null,
        notes: transfer.notes,
        store: { name: transfer.from_store_name, address: null, phone: transfer.from_store_phone },
        items: transfer.items
            .filter((item) => item.is_shipped)
            .map((item) => ({
                id: item.id,
                name: item.from_name,
                quantity: item.entered_quantity,
                unit: item.entered_unit_code,
            })),
    };
}
