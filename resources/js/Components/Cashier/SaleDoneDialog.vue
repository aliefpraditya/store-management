<script setup>
import { dateTimeFormat } from '../../Composables/dateTimeFormats';
import { computed, ref, watch } from 'vue';
import { useQuasar } from 'quasar';
import { postJson } from '../../Composables/postJson';
import { printSheet, waitForSheetPrinted } from '../../Composables/printSheet';
import { usePrintTargets } from '../../Composables/usePrintTargets';
import { formatQuantity } from '../../Composables/useQuantityFormat';
import { formatRupiah } from '../../Composables/useMoneyFormat';
import DialogCloseButton from '../DialogCloseButton.vue';

const props = defineProps({
    modelValue: { type: Boolean, required: true },
    /** @type {{number: string, sold_at: string, customer_name: string|null, total: string, paid_total: string, change_amount: string, is_cod: boolean, fulfillment: string, cod_amount: string, collected_order: {number: string, customer_phone: string, customer_address: string|null}|null, delivery_notes: {id: number, number: string, print_url: string}[], items: object[], payments: object[]}|null} */
    sale: { type: Object, default: null },
    /** @type {{number: string, customer_name: string, customer_phone: string, expected_date: string|null, total: string, deposit: string, remaining: string, origin_sale_number: string|null, print_url: string, items: object[]}|null} the customer order made together with the receipt, or alone */
    order: { type: Object, default: null },
    /** Whether the receipt (or, with no receipt, the order slip) opens for printing as soon as this dialog shows. */
    isPrintedAutomatically: { type: Boolean, default: false },
});

const emit = defineEmits(['update:modelValue', 'delivery', 'hidden']);

const $q = useQuasar();

const { printHintOf } = usePrintTargets();


const printingId = ref(null);
const isPrintingOrder = ref(false);
const isPrintingReceipt = ref(false);

/** Whether the receipt (or the order slip when there is no receipt) of what is shown was printed. */
const isDocumentPrinted = ref(false);

/** Whether a print of what is shown failed; with a printed document it is what lets the cashier leave, so a broken printer never holds up the till. */
const isPrintFailed = ref(false);

const isPrinting = computed(() => isPrintingReceipt.value || isPrintingOrder.value);

/** Until a print was done or failed the dialog cannot be dismissed by accident (Esc, backdrop), because the receipt must be printed. */
const isClosable = computed(() => isDocumentPrinted.value || isPrintFailed.value);

/** The document that was printed by itself last, so showing the dialog again does not print it twice. */
let lastAutoPrintedNumber = null;

watch(
    () => props.sale?.number ?? props.order?.number,
    () => {
        isDocumentPrinted.value = false;
        isPrintFailed.value = false;
    },
);

watch(
    () => [props.modelValue, props.sale?.number ?? props.order?.number],
    ([isOpen, number]) => {
        if (!isOpen || !number || !props.isPrintedAutomatically || number === lastAutoPrintedNumber) {
            return;
        }

        lastAutoPrintedNumber = number;
        printDocuments();
    },
    { immediate: true },
);

/**
 * Counts the print on the server and prints the receipt.
 *
 * @returns {Promise<boolean>} whether the print started without an error
 */
async function printReceipt() {
    isPrintingReceipt.value = true;

    try {
        await printSheet(async () => (await postJson(props.sale.print_url)).sheet_url);
        isDocumentPrinted.value = true;

        return true;
    } catch (error) {
        isPrintFailed.value = true;
        $q.notify({ type: 'negative', message: error.message, position: 'top' });

        return false;
    } finally {
        isPrintingReceipt.value = false;
    }
}

/**
 * Counts the print on the server and prints the order slip.
 *
 * @returns {Promise<boolean>} whether the print started without an error
 */
async function printOrder() {
    isPrintingOrder.value = true;

    try {
        await printSheet(async () => (await postJson(props.order.print_url)).sheet_url);
        isDocumentPrinted.value = true;

        return true;
    } catch (error) {
        isPrintFailed.value = true;
        $q.notify({ type: 'negative', message: error.message, position: 'top' });

        return false;
    } finally {
        isPrintingOrder.value = false;
    }
}

/**
 * Prints what the checkout made, each on a paper of its own: the receipt (nota bayar) first, then the order slip (nota inden)
 * when the checkout made one. The slip waits until the receipt is out, because a sheet in the print frame replaces the one
 * before it, and is skipped when the receipt failed. Printing again goes through here too, so it never depends on the dialog's
 * printed state.
 */
async function printDocuments() {
    if (!props.sale) {
        await printOrder();

        return;
    }

    const isReceiptOut = waitForSheetPrinted();

    const wasReceiptPrinted = await printReceipt();

    if (props.order && wasReceiptPrinted) {
        await isReceiptOut;
        await printOrder();
    }
}

/** Printing is the way out: once the paper is out (also by the automatic print) the same button turns into the move to a new sale. */
const printButtonLabel = computed(() => {
    if (isDocumentPrinted.value) {
        return 'Transaksi Baru';
    }

    return props.sale ? (props.order ? 'Cetak Nota Bayar + Nota Inden' : 'Cetak Nota') : 'Cetak Nota Inden';
});

const printButtonIcon = computed(() => (isDocumentPrinted.value ? 'add_shopping_cart' : 'print'));

/**
 * The primary button: prints what was not printed yet and closes once it is out, so one press finishes a sale as it always
 * did. A failed print keeps the dialog open to try again (or to leave through the X, which a failure makes available).
 */
async function printOrFinish() {
    if (!isDocumentPrinted.value) {
        await printDocuments();
    }

    if (isDocumentPrinted.value) {
        emit('update:modelValue', false);
    }
}

/**
 * A delivered receipt always gets its note. A receipt that hands over a customer order may be taken at the store, but a
 * customer who paid ahead often has the goods brought, and there is no payment screen to say so when the order was paid in
 * full: making the note then turns the receipt into a delivery.
 */
const canMakeDeliveryNote = computed(
    () => props.sale !== null && props.sale.delivery_notes.length === 0 && (props.sale.fulfillment === 'delivery' || props.sale.collected_order !== null),
);

/** The delivery note comes after the receipt: it is printed first when it was not yet. */
async function openDelivery() {
    if (!isDocumentPrinted.value) {
        await printReceipt();
    }

    if (isDocumentPrinted.value) {
        emit('delivery', props.sale);
    }
}

/** Counts the print on the server and prints the delivery note sheet. */
async function printNote(note) {
    printingId.value = note.id;

    try {
        await printSheet(async () => (await postJson(note.print_url)).sheet_url);
    } catch (error) {
        isPrintFailed.value = true;
        $q.notify({ type: 'negative', message: error.message, position: 'top' });
    } finally {
        printingId.value = null;
    }
}
</script>

<template>
    <q-dialog :model-value="modelValue" :persistent="!isClosable" @update:model-value="emit('update:modelValue', $event)" @hide="emit('hidden')">
        <q-card v-if="sale || order" class="done">
            <DialogCloseButton v-if="isClosable" @close="emit('update:modelValue', false)" />

            <q-card-section v-if="sale?.is_cod" class="done__cod">
                <span>COD, ditagih saat barang diantar</span>
                <b>{{ formatRupiah(sale.cod_amount) }}</b>
            </q-card-section>
            <q-card-section v-else-if="sale" class="done__change">
                <span>Kembalian</span>
                <b>{{ formatRupiah(sale.change_amount) }}</b>
            </q-card-section>

            <q-card-section v-if="sale?.fulfillment === 'delivery' && sale.delivery_notes.length === 0" class="done__notes">
                <div class="done__note">
                    <span>Barang nota ini disimpan di toko dan diantar bersama inden. Surat jalan{{ sale.is_cod ? ' dan penagihan COD' : '' }} diselesaikan sekali saat barang inden datang.</span>
                </div>
            </q-card-section>

            <q-card-section v-if="sale?.fulfillment === 'delivery'" class="done__notes">
                <div v-for="note in sale.delivery_notes" :key="note.id" class="done__note">
                    <span>Surat jalan <b>{{ note.number }}</b> sudah dibuat. Cetak dan sertakan saat barang diantar.</span>
                    <q-btn color="primary" unelevated dense no-caps icon="print" label="Cetak Surat Jalan" :loading="printingId === note.id" @click="printNote(note)">
                        <q-tooltip v-if="printHintOf('delivery_note')">{{ printHintOf('delivery_note') }}</q-tooltip>
                    </q-btn>
                </div>
            </q-card-section>

            <q-card-section v-if="order" class="done__order">
                <b>Nota inden {{ order.number }}</b>
                <span v-if="order.origin_sale_number">Nota belanja {{ order.origin_sale_number }}</span>
                <span>{{ order.customer_name }} · {{ order.customer_phone }}</span>
                <ul>
                    <li v-for="(item, index) in order.items" :key="index">{{ formatQuantity(item.quantity) }} {{ item.unit }} {{ item.name }}</li>
                </ul>
                <span>Total {{ formatRupiah(order.total) }} · uang muka {{ formatRupiah(order.deposit) }} · sisa {{ formatRupiah(order.remaining) }}</span>
                <small v-if="sale">Nota inden tercetak sendiri setelah nota bayar, jadi pelanggan memegang dua lembar.</small>
            </q-card-section>

            <q-card-section v-if="sale">
                <div class="done__number">{{ sale.number }}</div>
                <small v-if="sale.collected_order">Inden {{ sale.collected_order.number }}</small>
                <small>{{ dateTimeFormat.format(new Date(sale.sold_at)) }}<template v-if="sale.customer_name"> · {{ sale.customer_name }}</template></small>

                <ul class="done__items">
                    <li v-for="(item, index) in sale.items" :key="index">
                        <span>{{ item.name }}<small>{{ formatQuantity(item.quantity) }} {{ item.unit }} × {{ formatRupiah(item.unit_price) }}</small></span>
                        <b>{{ formatRupiah(item.subtotal) }}</b>
                    </li>
                </ul>

                <dl class="done__totals">
                    <div class="done__total"><dt>Total</dt><dd>{{ formatRupiah(sale.total) }}</dd></div>
                    <div v-for="(payment, index) in sale.payments" :key="index">
                        <dt>{{ payment.method }}<template v-if="payment.reference"> ({{ payment.reference }})</template></dt>
                        <dd>{{ formatRupiah(payment.amount) }}</dd>
                    </div>
                </dl>
            </q-card-section>

            <q-card-section v-if="printHintOf('receipt')" class="done__printer">
                <small>{{ printHintOf('receipt') }}</small>
            </q-card-section>

            <q-card-actions align="right">
                <q-btn v-if="canMakeDeliveryNote" outline no-caps color="primary" icon="local_shipping" label="Buat Surat Jalan" :disable="isPrinting" @click="openDelivery" />
                <q-btn v-if="isClosable && isPrintedAutomatically" outline no-caps color="primary" icon="print" label="Cetak Ulang" :disable="isPrinting" @click="printDocuments">
                    <q-tooltip>Mencetak salinan nota</q-tooltip>
                </q-btn>
                <q-btn color="primary" unelevated no-caps :icon="printButtonIcon" :label="printButtonLabel" :loading="isPrinting" autofocus @click="printOrFinish" />
            </q-card-actions>
        </q-card>
    </q-dialog>
</template>

<style scoped>
.done {
    width: 420px;
    max-width: 94vw;
}

.done > div:first-of-type {
    padding-right: 44px;
}

.done__printer {
    padding-top: 0;
    padding-bottom: 0;
    color: #546e7a;
    text-align: right;
}

.done__change {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    background: #e7f8f1;
    color: #059669;
}

.done__change b {
    font-size: 28px;
}

.done__cod {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    background: #fff4e0;
    color: #b45309;
}

.done__cod b {
    font-size: 24px;
}

.done__notes {
    padding-bottom: 0;
}

.done__note {
    display: flex;
    flex-direction: column;
    gap: 8px;
    padding: 10px 12px;
    border-radius: 10px;
    background: #f1f5ff;
    font-size: 13px;
}

.done__order {
    display: flex;
    flex-direction: column;
    gap: 6px;
    background: #fff4e0;
    font-size: 13px;
}

.done__order ul {
    margin: 0;
    padding-left: 18px;
}

.done__number {
    font-weight: 700;
}

.done small {
    color: var(--app-mute);
}

.done__items {
    margin: 12px 0;
    padding: 0;
    list-style: none;
}

.done__items li {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    padding: 6px 0;
    border-bottom: 1px solid var(--app-line);
}

.done__items small {
    display: block;
}

.done__totals {
    display: flex;
    flex-direction: column;
    gap: 4px;
    margin: 0;
}

.done__totals div {
    display: flex;
    justify-content: space-between;
    color: var(--app-ink-soft);
}

.done__totals dd {
    margin: 0;
}

.done__totals .done__total {
    color: var(--app-ink);
    font-weight: 700;
}
</style>
