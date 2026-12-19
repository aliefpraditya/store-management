<script setup>
import { computed, ref, watch } from 'vue';
import { useQuasar } from 'quasar';
import { postJson } from '../../Composables/postJson';
import { printSheet } from '../../Composables/printSheet';
import { formatQuantity } from '../../Composables/useQuantityFormat';
import { formatRupiah } from '../../Composables/useMoneyFormat';
import { pickupOfAllReady, untakenOf } from '../../Composables/useOrderPickup';
import { whatsappUrlOf } from '../../Composables/useOrderWhatsapp';
import DialogCloseButton from '../DialogCloseButton.vue';
import OrderPickupDialog from './OrderPickupDialog.vue';

const props = defineProps({
    modelValue: { type: Boolean, required: true },
    /** Where the customer orders that are still open are fetched. */
    listUrl: { type: String, required: true },
    /** What the search box holds when the dialog opens (an order picked elsewhere), or empty for the usual lists. */
    presetSearch: { type: String, default: '' },
});

const emit = defineEmits(['update:modelValue', 'changed', 'collect', 'collect-paid']);

const $q = useQuasar();

const isLoading = ref(false);
const isWorking = ref(false);

/** @type {import('vue').Ref<object[]>} */
const orders = ref([]);

/** How many orders match the search (all open orders when nothing is searched); more than the list holds when only some are shown. */
const totalOpen = ref(0);

/** The numbers of the till's badge, from the same server answer as the list, so a tab never counts an order it does not show. */
const counts = ref({ open: 0, ready: 0 });

/** The order being cancelled, or null while the cancel window is closed. */
const cancelTarget = ref(null);
const cancelReason = ref('');
const refundAccount = ref('');

const search = ref('');
const tab = ref('ready');

const TABS = [
    { value: 'ready', label: 'Siap diambil' },
    { value: 'waiting', label: 'Menunggu barang' },
];

const dateFormat = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short' });

/** Which list an order is in: some of its goods are set aside for the customer to take, or it still waits for all of them. */
const tabOf = (order) => (order.can_collect ? 'ready' : 'waiting');

const countOf = (value) => ({ ready: counts.value.ready, waiting: counts.value.open - counts.value.ready })[value];

/** Whether a line has all it still owes the customer set aside; a line that was taken whole owes nothing. */
const isLineReady = (item) => untakenOf(item) > 0 && Number(item.ready_quantity) >= untakenOf(item);

/** Whether the lines have to say how far each is: not when the order is ready whole and nothing was taken yet. */
const isLineStatusShown = (order) => !order.is_all_ready || order.items.some((item) => Number(item.collected_quantity) > 0);

/** What a line says about its goods: taken, ready, a part of it ready, or still waiting (and how much was already taken). */
function lineStatus(item) {
    const untaken = untakenOf(item);
    const takenText = Number(item.collected_quantity) > 0 ? ` · diambil ${formatQuantity(item.collected_quantity)}` : '';

    if (untaken <= 0) {
        return 'Sudah diambil';
    }

    if (isLineReady(item)) {
        return `Siap${takenText}`;
    }

    return `${Number(item.ready_quantity) > 0 ? `Siap ${formatQuantity(item.ready_quantity)} dari ${formatQuantity(untaken)}` : 'Menunggu'}${takenText}`;
}

const isPaidInFull = (order) => Number(order.remaining) === 0 && Number(order.deposit) > 0;

/** The order whose goods the cashier is choosing to take, or null while the choice window is closed. */
const pickupTarget = ref(null);

const isPickupChoiceOpen = computed({
    get: () => pickupTarget.value !== null,
    set: (isOpen) => {
        if (!isOpen) {
            pickupTarget.value = null;
        }
    },
});

/** What the main button says: the whole order when all of it is set aside, else what is ready. */
const collectLabel = (order) => {
    if (isPaidInFull(order)) {
        return 'Serahkan barang (lunas)';
    }

    return order.is_all_ready ? 'Ambil / antar inden' : 'Ambil / antar yang siap';
};

const isSearching = computed(() => search.value.trim() !== '');

/** Searching looks through every open order at once, on the server, by number (what a scanned barcode types), name or phone. */
const visibleOrders = computed(() => (isSearching.value ? orders.value : orders.value.filter((order) => tabOf(order) === tab.value)));

function fail(error) {
    $q.notify({ type: 'negative', message: error.message, position: 'top' });
}

/** Whether the tab still has to be picked for this opening; a search on open postpones it to the first unfiltered list. */
let isTabPending = true;

/**
 * Picks the first list that holds orders, but only on the first unfiltered load after the dialog opens or when the current
 * list has run empty; after an action the cashier stays on the list they were working in.
 */
function chooseTab() {
    if (isTabPending || countOf(tab.value) === 0) {
        tab.value = TABS.find((candidate) => countOf(candidate.value) > 0)?.value ?? 'ready';
    }

    isTabPending = false;
}

/** The newest request wins: an answer for an earlier search that arrives late must not replace the list. */
let lastRequestNumber = 0;

async function load() {
    const requestNumber = ++lastRequestNumber;
    const query = search.value.trim();

    isLoading.value = true;

    try {
        const response = await fetch(query === '' ? props.listUrl : `${props.listUrl}?q=${encodeURIComponent(query)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });

        if (!response.ok) {
            throw new Error('Daftar inden tidak bisa dimuat.');
        }

        const body = await response.json();

        if (requestNumber !== lastRequestNumber) {
            return;
        }

        orders.value = body.data;
        totalOpen.value = body.meta.total;
        counts.value = body.meta.counts;

        if (query === '') {
            chooseTab();
        }
    } catch (error) {
        fail(error);
    } finally {
        if (requestNumber === lastRequestNumber) {
            isLoading.value = false;
        }
    }
}

let searchTimer = null;

/** Waits for a pause in typing before asking the server; a scanner types the whole number at once. */
function onSearchInput(value) {
    search.value = value ?? '';
    clearTimeout(searchTimer);
    searchTimer = setTimeout(load, 300);
}

watch(
    () => props.modelValue,
    (isOpen) => {
        if (isOpen) {
            clearTimeout(searchTimer);
            orders.value = [];
            isTabPending = true;
            search.value = props.presetSearch;
            load();
        }
    },
);

function openCancel(order) {
    cancelTarget.value = order;
    cancelReason.value = '';
    refundAccount.value = '';
}

const canCancel = () => cancelReason.value.trim() !== '' && (!cancelTarget.value?.has_non_cash_deposit || refundAccount.value.trim() !== '') && !isWorking.value;

/** The cancel window stays open when the server refuses, so the reason that was typed is not lost. */
async function submitCancel() {
    const order = cancelTarget.value;

    const isDone = await act(order.cancel_url, { reason: cancelReason.value.trim(), refund_account: refundAccount.value.trim() || null }, `Inden ${order.number} dibatalkan.`);

    if (isDone) {
        cancelTarget.value = null;
    }
}

/** The order whose address, expected date and note are being corrected, or null while that window is closed. */
const editTarget = ref(null);
const editForm = ref({ customer_address: '', expected_date: '', source_note: '' });

function openEdit(order) {
    editTarget.value = order;
    editForm.value = { customer_address: order.customer_address ?? '', expected_date: order.expected_date ?? '', source_note: order.source_note ?? '' };
}

/** The window stays open when the server refuses, so what was typed is not lost. */
async function submitEdit() {
    const order = editTarget.value;
    const body = {
        customer_address: editForm.value.customer_address.trim() || null,
        expected_date: editForm.value.expected_date || null,
        source_note: editForm.value.source_note.trim() || null,
    };

    if (await act(order.update_url, body, `Inden ${order.number} diperbarui.`, 'PATCH')) {
        editTarget.value = null;
    }
}

/** Counts the print on the server and prints the order slip. */
async function printOrder(order) {
    try {
        await printSheet(async () => (await postJson(order.print_url)).sheet_url);
    } catch (error) {
        fail(error);
    }
}

/**
 * Hands goods to the customer: everything that is set aside unless the cashier chose lines. A pickup the deposit already
 * pays for needs no payment screen, only a confirmation that says so; any other goes to the payment screen for the rest.
 *
 * @param {object} order
 * @param {import('../../Composables/useOrderPickup').Pickup} pickup
 */
function collect(order, pickup = pickupOfAllReady(order)) {
    if (pickup.to_pay === 0) {
        $q.dialog({
            title: 'Sudah dibayar uang muka',
            message: `${order.number} atas nama ${order.customer_name}: barang yang diambil senilai ${formatRupiah(pickup.total)} sudah tercukupi uang muka. Serahkan barangnya ke pelanggan, tidak ada yang perlu dibayar lagi.`,
            cancel: { label: 'Kembali', flat: true, noCaps: true },
            ok: { label: 'Serahkan Barang', color: 'positive', unelevated: true, noCaps: true },
            persistent: true,
        }).onOk(() => {
            emit('collect-paid', order, pickup);
            emit('update:modelValue', false);
        });

        return;
    }

    emit('collect', order, pickup);
    emit('update:modelValue', false);
}

/** The one thing to do next with an order, which is collecting it; says why when it cannot be, so Enter never seems to be ignored. */
function proceed(order) {
    if (isWorking.value) {
        return;
    }

    if (order.can_collect) {
        collect(order);
    } else {
        $q.notify({ type: 'warning', position: 'top', message: `Inden ${order.number} masih menunggu barang.` });
    }
}

/** Enter in the search box acts on the order found, so scanning the number on a slip is enough to start. */
async function onSearchEnter() {
    clearTimeout(searchTimer);
    await load();

    if (visibleOrders.value.length === 1) {
        proceed(visibleOrders.value[0]);
    }
}

/**
 * Posts one action on an order and reloads the list.
 *
 * @returns {Promise<boolean>} whether the server accepted it
 */
async function act(url, body, successMessage, method = 'POST') {
    isWorking.value = true;

    try {
        await postJson(url, body, method);
        $q.notify({ type: 'positive', position: 'top', message: successMessage });
        emit('changed');
        await load();

        return true;
    } catch (error) {
        fail(error);

        return false;
    } finally {
        isWorking.value = false;
    }
}
</script>

<template>
    <q-dialog :model-value="modelValue" @update:model-value="emit('update:modelValue', $event)">
        <q-card class="orders">
            <DialogCloseButton @close="emit('update:modelValue', false)" />

            <q-card-section class="orders__head">
                <div class="orders__title">Inden pelanggan</div>
                <q-input
                    :model-value="search"
                    outlined
                    dense
                    clearable
                    autofocus
                    placeholder="Cari atau scan nomor inden, nama, telepon (Enter)"
                    class="orders__search"
                    @update:model-value="onSearchInput"
                    @keydown.enter.prevent="onSearchEnter"
                >
                    <template #prepend><q-icon name="search" /></template>
                </q-input>
            </q-card-section>

            <q-tabs v-if="!isSearching" v-model="tab" dense no-caps align="left" active-color="primary" indicator-color="primary" class="orders__tabs">
                <q-tab v-for="candidate in TABS" :key="candidate.value" :name="candidate.value">
                    <span>{{ candidate.label }}</span>
                    <q-badge v-if="countOf(candidate.value) > 0" :color="candidate.value === 'ready' ? 'positive' : 'grey-6'" :label="countOf(candidate.value)" class="orders__tab-count" />
                </q-tab>
            </q-tabs>
            <small v-else class="orders__found">Hasil pencarian di semua daftar</small>

            <q-card-section class="orders__body">
                <q-inner-loading :showing="isLoading" />

                <p v-if="!isLoading && visibleOrders.length === 0" class="orders__empty">{{ isSearching ? 'Tidak ada inden yang cocok.' : 'Tidak ada inden di daftar ini.' }}</p>
                <p v-if="totalOpen > orders.length" class="orders__more">Menampilkan {{ orders.length }} inden dari {{ totalOpen }}. Yang lain muncul setelah yang di atas selesai atau dibatalkan.</p>

                <div v-for="order in visibleOrders" :key="order.id" class="order">
                    <div class="order__main">
                        <b>
                            {{ order.number }}
                            <q-badge :color="order.is_all_ready ? 'positive' : 'orange'" :label="order.status_label" />
                            <q-badge v-if="order.can_collect && !order.is_all_ready" color="positive" outline label="Siap sebagian" />
                            <q-badge v-if="isPaidInFull(order)" color="positive" outline label="LUNAS" />
                        </b>
                        <small v-if="order.origin_sale_number">
                            Nota bayar
                            <a v-if="order.origin_sale_url" :href="order.origin_sale_url" target="_blank" rel="noopener" class="order__sale-link" :aria-label="`Buka nota ${order.origin_sale_number} di tab baru`">{{ order.origin_sale_number }}</a>
                            <b v-else>{{ order.origin_sale_number }}</b>
                        </small>
                        <small>{{ dateFormat.format(new Date(order.ordered_at)) }} · {{ order.customer_name }} · {{ order.customer_phone }}</small>
                        <ul class="order__lines">
                            <li v-for="(item, index) in order.items" :key="index">
                                {{ formatQuantity(item.quantity) }} {{ item.unit }} {{ item.name }}
                                <span v-if="isLineStatusShown(order)" :class="isLineReady(item) ? 'order__line-ready' : 'order__line-waiting'">· {{ lineStatus(item) }}</span>
                            </li>
                        </ul>
                        <small v-if="order.arrivals.length > 0" class="order__covered">
                            Stok sudah tersedia
                            (<template v-for="(source, index) in order.arrivals" :key="index"><template v-if="index > 0">, </template><a v-if="source.url" :href="source.url" target="_blank" rel="noopener" class="order__sale-link">{{ source.label }}</a><template v-else>{{ source.label }}</template></template>)
                        </small>
                        <small v-if="order.customer_address">Alamat: {{ order.customer_address }}</small>
                        <small v-if="order.origin_sale_undelivered.length > 0">
                            Belum diantar dari nota bayar: {{ order.origin_sale_undelivered.map((line) => `${formatQuantity(line.remaining)} ${line.unit} ${line.name}`).join(', ') }} (bisa diantar sekalian)
                        </small>
                        <small v-if="Number(order.deposit) > 0 && !isPaidInFull(order)">Uang muka diterima {{ formatRupiah(order.deposit) }} ({{ order.deposit_methods.join(', ') }})</small>
                    </div>
                    <b class="order__amount">{{ isPaidInFull(order) ? 'Lunas' : formatRupiah(order.remaining) }}<small>{{ isPaidInFull(order) ? 'tidak ada sisa' : 'sisa' }}</small></b>
                    <div class="order__actions">
                        <q-btn v-if="order.can_collect" unelevated dense no-caps color="primary" :label="collectLabel(order)" :disable="isWorking" @click="collect(order)" />
                        <q-btn v-if="order.can_collect" flat dense no-caps color="primary" label="Pilih barang" :disable="isWorking" @click="pickupTarget = order" />
                        <q-btn v-if="order.can_collect && whatsappUrlOf(order)" flat dense no-caps color="positive" icon="chat" label="WhatsApp" :href="whatsappUrlOf(order)" target="_blank" rel="noopener">
                            <q-tooltip>Buka WhatsApp pelanggan dengan pesan barang siap diambil</q-tooltip>
                        </q-btn>
                        <small v-else-if="isSearching" class="order__waiting">Menunggu barang datang</small>
                        <q-space />
                        <q-btn flat dense round icon="more_vert" color="grey-8" :disable="isWorking" aria-label="Cetak atau batalkan inden">
                            <q-menu auto-close>
                                <q-list dense>
                                    <q-item clickable @click="printOrder(order)">
                                        <q-item-section avatar><q-icon name="print" /></q-item-section>
                                        <q-item-section>Cetak nota inden</q-item-section>
                                    </q-item>
                                    <q-item v-if="order.can_update" clickable @click="openEdit(order)">
                                        <q-item-section avatar><q-icon name="edit" /></q-item-section>
                                        <q-item-section>Ubah alamat / perkiraan / catatan</q-item-section>
                                    </q-item>
                                    <q-item v-if="order.can_cancel" clickable class="text-negative" @click="openCancel(order)">
                                        <q-item-section avatar><q-icon name="cancel" /></q-item-section>
                                        <q-item-section>Batalkan inden</q-item-section>
                                    </q-item>
                                </q-list>
                            </q-menu>
                        </q-btn>
                    </div>
                </div>
            </q-card-section>

            <q-card-actions align="right">
                <q-btn flat no-caps label="Tutup" v-close-popup />
            </q-card-actions>
        </q-card>

        <OrderPickupDialog v-model="isPickupChoiceOpen" :order="pickupTarget" @confirm="collect(pickupTarget, $event)" />

        <q-dialog :model-value="editTarget !== null" persistent @update:model-value="editTarget = null">
            <q-card v-if="editTarget" class="cancel" @keydown.esc="editTarget = null">
                <q-card-section>
                    <div class="orders__title">Ubah inden {{ editTarget.number }}</div>
                    <small class="cancel__hint">Barang dan uang muka tidak bisa diubah di sini.</small>
                </q-card-section>

                <q-card-section class="cancel__fields">
                    <q-input v-model="editForm.customer_address" outlined dense autofocus type="textarea" autogrow maxlength="1000" label="Alamat pengantaran" />
                    <q-input v-model="editForm.expected_date" outlined dense type="date" label="Perkiraan barang datang" stack-label clearable />
                    <q-input v-model="editForm.source_note" outlined dense maxlength="255" label="Catatan" />
                </q-card-section>

                <q-card-actions align="right">
                    <q-btn flat no-caps label="Kembali" :disable="isWorking" @click="editTarget = null" />
                    <q-btn color="primary" unelevated no-caps label="Simpan" :loading="isWorking" @click="submitEdit" />
                </q-card-actions>
            </q-card>
        </q-dialog>

        <q-dialog :model-value="cancelTarget !== null" persistent @update:model-value="cancelTarget = null">
            <q-card v-if="cancelTarget" class="cancel">
                <q-card-section>
                    <div class="orders__title">Batalkan inden {{ cancelTarget.number }}?</div>
                    <small class="cancel__hint">
                        {{ cancelTarget.items.some((item) => Number(item.collected_quantity) > 0) ? 'Hanya barang yang belum diambil yang dibatalkan.' : 'Inden ditutup.' }}
                        Barang yang sudah disisihkan kembali bisa dijual.
                    </small>
                </q-card-section>

                <q-card-section class="cancel__fields">
                    <q-input v-model="cancelReason" outlined dense autofocus maxlength="255" label="Alasan pembatalan" />
                    <template v-if="Number(cancelTarget.deposit_left) > 0">
                        <p v-if="cancelTarget.has_cash_deposit" class="cancel__note">Uang muka tunai dikembalikan dari laci shift Anda dan mengurangi tunai seharusnya.</p>
                        <q-input v-if="cancelTarget.has_non_cash_deposit" v-model="refundAccount" outlined dense maxlength="255" label="Rekening penerima pengembalian uang muka" placeholder="Bank, nomor rekening, atas nama" />
                    </template>
                </q-card-section>

                <q-card-actions align="right">
                    <q-btn flat no-caps label="Kembali" :disable="isWorking" @click="cancelTarget = null" />
                    <q-btn color="negative" unelevated no-caps label="Batalkan Inden" :loading="isWorking" :disable="!canCancel()" @click="submitCancel" />
                </q-card-actions>
            </q-card>
        </q-dialog>
    </q-dialog>
</template>

<style scoped>
.orders {
    display: flex;
    flex-direction: column;
    width: 640px;
    max-width: 94vw;
    max-height: 90vh;
}

.orders__head {
    padding-right: 44px;
}

.orders__title {
    margin-bottom: 8px;
    font-size: 17px;
    font-weight: 700;
}

.orders__tabs {
    border-bottom: 1px solid var(--app-line);
}

.orders__tab-count {
    margin-left: 6px;
}

.orders__found {
    padding: 0 16px 8px;
    color: var(--app-mute);
}

.orders__body {
    position: relative;
    flex: 1;
    min-height: 120px;
    overflow-y: auto;
}

.orders__empty {
    margin: 0;
    padding: 24px 0;
    color: var(--app-mute);
    text-align: center;
}

.orders__more {
    margin: 0 0 8px;
    color: var(--app-mute);
    font-size: 12px;
}

.order {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    gap: 8px 12px;
    padding: 12px 0;
    border-bottom: 1px solid var(--app-line);
}

.order__main b,
.order__main small {
    display: block;
}

.order__main b {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
}

.order__main small {
    margin-top: 2px;
    color: var(--app-mute);
    font-size: 12px;
}

.order__main .order__sale-link {
    color: var(--q-primary, #c62828);
    font-weight: 600;
    text-decoration: underline;
}

.order__main .order__covered {
    color: #047857;
    font-weight: 600;
}

.order__lines {
    margin: 4px 0 0;
    padding: 0;
    list-style: none;
    font-size: 13px;
}

.order__line-ready {
    color: #047857;
    font-weight: 600;
}

.order__line-waiting {
    color: #b45309;
}

.order__waiting {
    color: var(--app-mute);
}

.order__amount {
    align-self: center;
    text-align: right;
}

.order__amount small {
    display: block;
    color: var(--app-mute);
    font-size: 11px;
    font-weight: 400;
}

.order__actions {
    display: flex;
    align-items: center;
    grid-column: 1 / -1;
    gap: 8px;
}

.cancel {
    width: 440px;
    max-width: 94vw;
}

.cancel__hint {
    color: var(--app-mute);
}

.cancel__fields {
    display: flex;
    flex-direction: column;
    gap: 10px;
}

.cancel__note {
    margin: 0;
    color: var(--app-ink-soft);
    font-size: 13px;
}
</style>
