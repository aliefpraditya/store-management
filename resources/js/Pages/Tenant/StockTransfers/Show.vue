<script setup>
import { dateTimeFormat } from '../../../Composables/dateTimeFormats';
import { computed, reactive, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { useQuasar } from 'quasar';
import InfoTip from '../../../Components/InfoTip.vue';
import NewTransferProductDialog from '../../../Components/NewTransferProductDialog.vue';
import ProductSearchSelect from '../../../Components/ProductSearchSelect.vue';
import { printSheet } from '../../../Composables/printSheet';
import { formatRupiah } from '../../../Composables/useMoneyFormat';
import { formatQuantity, formatStock } from '../../../Composables/useQuantityFormat';
import { stockTransferStatusChipClass } from '../../../Composables/useStockTransferStatus';
import { visitUnlessNewTab } from '../../../Composables/useVisitLink';
import StoreLayout from '../../../Layouts/StoreLayout.vue';

const props = defineProps({
    transfer: { type: Object, required: true },
});

const $q = useQuasar();

const isWorking = ref(false);

const wasPrepared = computed(() => props.transfer.prepared_at !== null);
const wasSent = computed(() => props.transfer.sent_at !== null);
const isReceived = computed(() => props.transfer.status === 'received');
const isPreparing = computed(() => props.transfer.can_edit_preparation || props.transfer.can_send);

/**
 * A step of the history as one line: when it happened, who did it and, for a rejection or a cancellation, why.
 *
 * @param {string} at ISO time of the step
 * @param {string|null|undefined} personName
 * @param {string|null} [reason]
 */
function stepText(at, personName, reason = null) {
    return [dateTimeFormat.format(new Date(at)), personName, reason].filter(Boolean).join(' · ');
}

/** The unit a product of the picker is counted in, starting from the unit the line was asked or sent in when the product has it, else its base unit. */
function startingUnit(product, unitCode) {
    return product.unit_options.find((unit) => unit.code === unitCode) ?? product.unit_options.find((unit) => unit.code === product.base_unit) ?? product.unit_options[0] ?? null;
}

function isStockOut(product) {
    return Number(product.stock) <= 0;
}

function stockText(product) {
    return isStockOut(product) ? 'Stok kosong' : `Stok ${formatStock(product.stock, product.unit_options, product.base_unit, product.intact_packs)}`;
}

/* ---------- Preparation: the giver says how many of each requested item it can give and adds substitutes ---------- */

/**
 * What the giver types for a requested line (the item is the one the requester picked): the unit and how many it can give,
 * 0 when it cannot. A line starts from what was asked until it is saved, then from what was saved.
 */
function buildPreparedLines() {
    return props.transfer.items
        .filter((item) => !item.is_added)
        .map((item) => {
            const product = props.transfer.chosen_products[item.from_product_id] ?? null;
            const unit = product ? startingUnit(product, item.entered_unit_code ?? item.requested_unit_code) : null;
            const askedQuantity = unit?.code === item.requested_unit_code ? item.requested_quantity : item.requested_base_quantity;

            return { item_id: item.id, product, product_unit_id: unit?.id ?? null, quantity: item.entered_quantity ?? askedQuantity };
        });
}

/** The substitutes the giver adds: products it sends that the requester did not ask for. */
function buildAddedLines() {
    return props.transfer.items
        .filter((item) => item.is_added)
        .map((item) => {
            const product = props.transfer.chosen_products[item.from_product_id] ?? null;

            return { product, product_unit_id: product ? (startingUnit(product, item.entered_unit_code)?.id ?? null) : null, quantity: item.entered_quantity };
        })
        .filter((line) => line.product !== null);
}

const preparedLines = reactive(buildPreparedLines());
const addedLines = reactive(buildAddedLines());
const addedPicker = ref(null);

function requestedItemOf(line) {
    return props.transfer.items.find((item) => item.id === line.item_id);
}

function markUnavailable(line) {
    line.quantity = '0';
}

function addSubstitute(product) {
    addedPicker.value = null;

    if (!product) {
        return;
    }

    const isAlreadyThere = [...preparedLines, ...addedLines].some((line) => line.product?.id === product.id);

    if (isAlreadyThere) {
        $q.notify({ type: 'warning', position: 'top', message: `${product.name} sudah ada di daftar.` });

        return;
    }

    addedLines.push({ product, product_unit_id: startingUnit(product, product.base_unit)?.id ?? null, quantity: '' });
}

const isPreparationComplete = computed(
    () =>
        preparedLines.every((line) => line.quantity !== '' && Number(line.quantity) >= 0 && (Number(line.quantity) === 0 || (line.product !== null && line.product_unit_id !== null))) &&
        addedLines.every((line) => line.product_unit_id !== null && Number(line.quantity) > 0),
);

const sendsSomething = computed(() => [...preparedLines, ...addedLines].some((line) => line.product !== null && Number(line.quantity) > 0));

function preparationPayload() {
    return {
        lines: preparedLines.map((line) => ({ item_id: line.item_id, product_unit_id: line.product_unit_id, quantity: line.quantity })),
        added_lines: addedLines.map((line) => ({ product_id: line.product.id, product_unit_id: line.product_unit_id, quantity: line.quantity })),
    };
}

function requestWork(method, url, data = {}) {
    router[method](url, data, { preserveScroll: true, onStart: () => (isWorking.value = true), onFinish: () => (isWorking.value = false) });
}

function savePreparation() {
    requestWork('put', props.transfer.urls.preparation, preparationPayload());
}

function send() {
    $q.dialog({
        title: 'Kirim barang?',
        message: 'Stok toko ini langsung berkurang sebesar yang dikirim.',
        cancel: { label: 'Kembali', flat: true, noCaps: true },
        ok: { label: 'Kirim', color: 'primary', unelevated: true, noCaps: true },
        persistent: true,
    }).onOk(() => requestWork('post', props.transfer.urls.send, preparationPayload()));
}

/* ---------- Receiving: the requester counts what arrived ---------- */

/**
 * What the receiver types for each line that was sent: the product of this store the goods go in, the unit, how many
 * arrived. The product starts as the one the server suggests (same name, else same barcode) and stays empty when there is
 * none. It starts in the unit the goods were sent in when the product has it, otherwise in its base unit, with the quantity
 * that was sent, so a delivery that arrived complete needs no typing.
 */
function buildReceiveLines() {
    return props.transfer.items
        .filter((item) => item.is_shipped)
        .map((item) => {
            const productId = item.to_product_id ?? props.transfer.suggested_product_ids[item.id] ?? null;
            const product = productId === null ? null : (props.transfer.chosen_products[productId] ?? null);
            const line = { item_id: item.id, product: null, product_unit_id: null, quantity: '', note: '', is_cost_synced: true };

            fillReceiveLine(line, item, product);

            return line;
        });
}

const receiveLines = reactive(buildReceiveLines());

/** A step changes what the forms start from (the lines are saved, the goods have left), so they start over from the new state. */
watch(
    () => props.transfer.status,
    () => {
        preparedLines.splice(0, preparedLines.length, ...buildPreparedLines());
        addedLines.splice(0, addedLines.length, ...buildAddedLines());
        receiveLines.splice(0, receiveLines.length, ...buildReceiveLines());
    },
);

function itemOf(line) {
    return props.transfer.items.find((item) => item.id === line.item_id);
}

function fillReceiveLine(line, item, product) {
    const sentUnit = product?.unit_options.find((unit) => unit.code === item.entered_unit_code);

    line.product = product;
    line.product_unit_id = product ? (startingUnit(product, item.entered_unit_code)?.id ?? null) : null;
    line.quantity = product ? (sentUnit ? item.entered_quantity : item.sent_quantity) : '';
}

function unitOf(line) {
    return line.product?.unit_options.find((unit) => unit.id === line.product_unit_id) ?? null;
}

/** How many base units the typed quantity is, or null while the line is not filled in. */
function receivedBase(line) {
    const unit = unitOf(line);

    return unit && line.quantity !== '' ? Number(line.quantity) * Number(unit.conversion_factor) : null;
}

function isVariance(line) {
    const base = receivedBase(line);

    return base !== null && Math.abs(base - Number(itemOf(line).sent_quantity)) > 0.0005;
}

const canReceiveNow = computed(() => receiveLines.every((line) => line.product !== null && line.product_unit_id !== null && line.quantity !== '' && Number(line.quantity) >= 0 && (!isVariance(line) || line.note.trim() !== '')));

/** The sender's modal of a line, null when it may not be shown or there is none. */
const senderCostOf = (line) => props.transfer.sender_costs?.[line.item_id] ?? null;

/** Whether the item picked for a line has another modal than the sender's. Both are per base unit, which receiving requires to be the same. */
function isCostDifferent(line) {
    const senderCost = senderCostOf(line);

    return senderCost !== null && line.product !== null && Number(senderCost) !== Number(line.product.cost_price);
}

const rupiah = (amount) => `Rp ${Number(amount).toLocaleString('id-ID')}`;

/* A line the store has no item for yet is made as a new item from the line itself. */
const isNewProductOpen = ref(false);
const lineOfNewProduct = ref(null);

/** What the new item's form starts from: the item as the giver names it, in its base unit, at the giver's price when that is a price for that unit. */
const startingNewProduct = computed(() => {
    const item = lineOfNewProduct.value ? itemOf(lineOfNewProduct.value) : null;

    return {
        name: item?.from_name ?? '',
        unit_code: item?.base_unit_code ?? '',
        selling_price: item && item.selling_price_unit_code === item.base_unit_code ? item.selling_price : null,
    };
});

function openNewProduct(line) {
    lineOfNewProduct.value = line;
    isNewProductOpen.value = true;
}

/** The new item is picked for the line it was made from; the page is refreshed for the next free SKU and the new category. */
function pickNewProduct(product) {
    fillReceiveLine(lineOfNewProduct.value, itemOf(lineOfNewProduct.value), product);

    $q.notify({ type: 'positive', position: 'top', message: `${product.name} dibuat dan dipilih.` });
    router.reload({ only: ['transfer'], preserveScroll: true });
}

function receive() {
    requestWork('post', props.transfer.urls.receive, {
        lines: receiveLines.map((line) => ({ item_id: line.item_id, product_id: line.product.id, product_unit_id: line.product_unit_id, quantity: line.quantity, note: line.note.trim() || null, is_cost_synced: senderCostOf(line) !== null && line.is_cost_synced })),
    });
}

/* ---------- The other steps ---------- */

function prepare() {
    requestWork('post', props.transfer.urls.prepare);
}

function resume() {
    requestWork('post', props.transfer.urls.resume);
}

/** Asks for the reason, then posts it: a rejection, a withdrawn request and a cancelled shipment all need one. */
function askReason({ title, message, okLabel, url }) {
    $q.dialog({
        title,
        message,
        prompt: { model: '', type: 'text', outlined: true, isValid: (reason) => reason.trim() !== '' },
        cancel: { label: 'Kembali', flat: true, noCaps: true },
        ok: { label: okLabel, color: 'negative', unelevated: true, noCaps: true },
        persistent: true,
    }).onOk((reason) => router.post(url, { reason }, { preserveScroll: true }));
}

const reject = () => askReason({ title: 'Tolak permintaan?', message: 'Isi alasan penolakan.', okLabel: 'Tolak', url: props.transfer.urls.reject });
const withdraw = () => askReason({ title: 'Batalkan permintaan?', message: 'Isi alasan pembatalan.', okLabel: 'Batalkan permintaan', url: props.transfer.urls.withdraw });
const cancel = () => askReason({ title: 'Batalkan kiriman?', message: 'Barang kembali ke stok toko ini. Isi alasan pembatalan.', okLabel: 'Batalkan kiriman', url: props.transfer.urls.cancel });

const isPrinting = ref(false);

/** Opens the sheet in a hidden frame, which prints itself. */
async function print(sheetUrl) {
    isPrinting.value = true;

    try {
        await printSheet(async () => sheetUrl);
    } catch (error) {
        $q.notify({ type: 'negative', message: error.message, position: 'top' });
    } finally {
        isPrinting.value = false;
    }
}
</script>

<template>
    <StoreLayout :title="transfer.number">
        <template #back>
            <q-btn flat no-caps dense icon="arrow_back" label="Transfer Antar Toko" class="q-ml-sm" :href="transfer.urls.index" @click="visitUnlessNewTab($event, transfer.urls.index)" />
        </template>

        <template #actions>
            <q-btn outline no-caps dense color="primary" icon="print" label="Surat Permintaan" :loading="isPrinting" class="q-mr-sm" @click="print(transfer.urls.request_sheet)" />
            <q-btn v-if="transfer.has_delivery_sheet" outline no-caps dense color="primary" icon="local_shipping" label="Surat Jalan" :loading="isPrinting" class="q-mr-sm" @click="print(transfer.urls.delivery_sheet)" />
            <q-btn v-if="transfer.can_resume" color="primary" unelevated no-caps dense icon="play_arrow" label="Lanjutkan" :loading="isWorking" class="q-mr-sm" @click="resume" />
            <q-btn v-if="transfer.can_prepare" color="primary" unelevated no-caps dense icon="task_alt" label="Konfirmasi" :loading="isWorking" class="q-mr-sm" @click="prepare" />
            <q-btn v-if="transfer.can_reject" flat no-caps dense color="negative" label="Tolak" class="q-mr-sm" @click="reject" />
            <q-btn v-if="transfer.can_withdraw" flat no-caps dense color="negative" label="Batalkan" @click="withdraw" />
            <q-btn v-if="transfer.can_cancel" flat no-caps dense color="negative" label="Batalkan" @click="cancel" />
        </template>

        <article class="trf">
            <header class="trf__head">
                <div>
                    <b>{{ transfer.number }}</b>
                    <small>{{ transfer.to_store_name }} meminta ke {{ transfer.from_store_name }}</small>
                </div>
                <div class="trf__chips">
                    <span class="chip" :class="stockTransferStatusChipClass[transfer.status]">{{ transfer.status_label }}</span>
                    <span v-if="transfer.has_variance" class="chip chip--warn">Ada selisih</span>
                </div>
            </header>

            <p v-if="transfer.pending_action" class="trf__stopped">
                Langkah transfer ini terhenti di tengah.
                <InfoTip>Stok bisa sudah berubah di salah satu toko. Pilih Lanjutkan untuk menyelesaikannya: stok tidak akan berubah dua kali.</InfoTip>
            </p>

            <dl class="trf__facts">
                <div v-if="transfer.requested_at"><dt>Diminta</dt><dd>{{ stepText(transfer.requested_at, transfer.requested_by_name) }}</dd></div>
                <div v-if="transfer.prepared_at"><dt>Disiapkan</dt><dd>{{ stepText(transfer.prepared_at, transfer.prepared_by_name) }}</dd></div>
                <div v-if="transfer.sent_at"><dt>Dikirim</dt><dd>{{ stepText(transfer.sent_at, transfer.sent_by_name) }}</dd></div>
                <div v-if="transfer.received_at"><dt>Diterima</dt><dd>{{ stepText(transfer.received_at, transfer.received_by_name) }}</dd></div>
                <div v-if="transfer.rejected_at"><dt>Ditolak</dt><dd>{{ stepText(transfer.rejected_at, transfer.rejected_by_name, transfer.reject_reason) }}</dd></div>
                <div v-if="transfer.cancelled_at"><dt>Dibatalkan</dt><dd>{{ stepText(transfer.cancelled_at, transfer.cancelled_by_name, transfer.cancel_reason) }}</dd></div>
                <div v-if="transfer.notes"><dt>Catatan</dt><dd>{{ transfer.notes }}</dd></div>
            </dl>

            <table class="trf__items">
                <thead>
                    <tr>
                        <th>Barang</th>
                        <th class="trf__right">Diminta</th>
                        <th v-if="wasPrepared" class="trf__right">{{ wasSent ? 'Dikirim' : 'Disiapkan' }}</th>
                        <th v-if="wasPrepared && transfer.is_requester" class="trf__right">
                            Harga jual pengirim
                            <InfoTip>Hanya pembanding saat Anda menentukan harga jual di toko ini. Harga jual di toko ini tidak diubah.</InfoTip>
                        </th>
                        <th v-if="isReceived" class="trf__right">Diterima</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="item in transfer.items" :key="item.id">
                        <td>
                            <b>{{ item.from_name }}</b>
                            <small>{{ item.from_sku }}</small>
                            <span v-if="item.is_added" class="chip chip--off">Tambahan</span>
                        </td>
                        <td class="trf__right">
                            <template v-if="item.requested_quantity !== null">{{ formatQuantity(item.requested_quantity) }} {{ item.requested_unit_code }}</template>
                            <template v-else>-</template>
                        </td>
                        <td v-if="wasPrepared" class="trf__right">
                            <template v-if="item.is_shipped">
                                {{ formatQuantity(item.entered_quantity) }} {{ item.entered_unit_code }}
                                <small v-if="item.entered_unit_code !== item.base_unit_code">({{ formatQuantity(item.sent_quantity) }} {{ item.base_unit_code }})</small>
                            </template>
                            <span v-else class="trf__muted">Tidak dikirim</span>
                        </td>
                        <td v-if="wasPrepared && transfer.is_requester" class="trf__right">{{ item.selling_price === null ? '-' : `${formatRupiah(item.selling_price)} / ${item.selling_price_unit_code}` }}</td>
                        <td v-if="isReceived" class="trf__right">
                            <template v-if="item.received_quantity !== null">
                                {{ formatQuantity(item.received_quantity) }} {{ item.base_unit_code }}
                                <small v-if="item.to_name">Masuk ke {{ item.to_name }}</small>
                                <small v-if="item.variance_note">{{ item.variance_note }}</small>
                            </template>
                            <template v-else>-</template>
                        </td>
                    </tr>
                </tbody>
            </table>
        </article>

        <section v-if="isPreparing" class="trf trf--form">
            <h2 class="trf__title">
                Siapkan barang
                <InfoTip>Barangnya sudah dipilih toko peminta. Isi jumlah yang bisa dikirim (satuan boleh diganti), atau 0 bila tidak ada. Barang pengganti bisa ditambahkan di bawah. Bila perlu, bicarakan dulu dengan toko peminta lewat telepon atau chat.</InfoTip>
            </h2>

            <div v-for="line in preparedLines" :key="line.item_id" class="prep">
                <div class="prep__asked">
                    <b>{{ requestedItemOf(line).from_name }}</b>
                    <small>{{ requestedItemOf(line).from_sku }} · diminta {{ formatQuantity(requestedItemOf(line).requested_quantity) }} {{ requestedItemOf(line).requested_unit_code }}</small>
                    <small v-if="line.product" :class="{ prep__out: isStockOut(line.product) }">{{ stockText(line.product) }}</small>
                    <small v-else class="prep__out">Barang ini sudah tidak aktif di toko ini.</small>
                </div>

                <q-select v-model="line.product_unit_id" :options="line.product?.unit_options ?? []" :disable="!line.product" option-value="id" option-label="code" emit-value map-options outlined dense behavior="menu" label="Satuan" class="prep__unit" />
                <q-input v-model="line.quantity" type="number" min="0" step="any" outlined dense label="Dikirim" class="prep__quantity" />
                <q-btn v-if="Number(line.quantity) !== 0 || line.quantity === ''" flat no-caps dense color="negative" label="Tidak ada" @click="markUnavailable(line)" />
            </div>

            <div class="prep__add">
                <ProductSearchSelect v-model="addedPicker" :search-url="transfer.urls.products" label="Tambah barang pengganti" show-stock @update:model-value="addSubstitute" />
            </div>

            <div v-for="(line, index) in addedLines" :key="line.product.id" class="prep">
                <div class="prep__asked">
                    <b>{{ line.product.name }}</b>
                    <small>{{ [line.product.brand, line.product.sku].filter(Boolean).join(' · ') }} · <span :class="{ prep__out: isStockOut(line.product) }">{{ stockText(line.product) }}</span></small>
                    <span class="chip chip--off">Tambahan</span>
                </div>
                <q-select v-model="line.product_unit_id" :options="line.product.unit_options" option-value="id" option-label="code" emit-value map-options outlined dense behavior="menu" label="Satuan" class="prep__unit" />
                <q-input v-model="line.quantity" type="number" min="0" step="any" outlined dense label="Dikirim" class="prep__quantity" />
                <q-btn flat round dense icon="close" color="negative" @click="addedLines.splice(index, 1)"><q-tooltip>Hapus baris</q-tooltip></q-btn>
            </div>

            <footer class="trf__foot">
                <q-btn v-if="transfer.can_edit_preparation" outline no-caps color="primary" icon="save" label="Simpan" :loading="isWorking" :disable="!isPreparationComplete" class="q-mr-sm" @click="savePreparation" />
                <q-btn v-if="transfer.can_send" color="primary" unelevated no-caps icon="local_shipping" label="Kirim" :loading="isWorking" :disable="!isPreparationComplete || !sendsSomething" @click="send" />
            </footer>
        </section>

        <section v-if="transfer.can_receive" class="trf trf--form">
            <h2 class="trf__title">
                Terima barang
                <InfoTip>Hitung barang yang datang dan isi jumlah yang benar-benar diterima. Untuk tiap baris pilih barang di toko ini yang sesuai; sistem menyarankan barang dengan nama yang sama, atau barcode yang sama, dan Anda bisa menggantinya. Satuan dasarnya harus sama. Belum ada barangnya? Buat lewat Barang baru. Jumlah yang berbeda dari kiriman perlu catatan.</InfoTip>
            </h2>

            <q-banner v-if="transfer.sender_cost_error" rounded class="bg-orange-1 q-mb-md">Modal pengirim tidak bisa dibaca, jadi tidak disamakan.</q-banner>

            <div v-for="line in receiveLines" :key="line.item_id" class="rcv">
                <div class="rcv__sent">
                    <b>{{ itemOf(line).from_name }}</b>
                    <small>{{ itemOf(line).from_sku }} · dikirim {{ formatQuantity(itemOf(line).entered_quantity) }} {{ itemOf(line).entered_unit_code }}</small>
                </div>

                <div class="rcv__inputs">
                    <ProductSearchSelect
                        v-if="itemOf(line).to_product_id === null"
                        v-model="line.product"
                        :search-url="transfer.urls.products"
                        label="Barang di toko ini"
                        dense
                        class="rcv__product"
                        @update:model-value="fillReceiveLine(line, itemOf(line), $event)"
                    />
                    <q-select v-model="line.product_unit_id" :options="line.product?.unit_options ?? []" :disable="!line.product" option-value="id" option-label="code" emit-value map-options outlined dense behavior="menu" label="Satuan" class="rcv__unit" />
                    <q-input v-model="line.quantity" :disable="!line.product" type="number" min="0" step="any" outlined dense label="Diterima" class="rcv__quantity" />
                    <q-btn v-if="itemOf(line).to_product_id === null && transfer.new_product" flat no-caps dense color="primary" icon="add" label="Barang baru" @click="openNewProduct(line)">
                        <q-tooltip>Belum ada di daftar barang toko ini? Buat barangnya dari sini.</q-tooltip>
                    </q-btn>
                    <div v-if="isCostDifferent(line)" class="rcv__cost">
                        <span class="rcv__costs">
                            <q-icon name="warning_amber" size="16px" />
                            Modal beda: {{ rupiah(line.product.cost_price) }} → {{ rupiah(senderCostOf(line)) }}
                            <q-tooltip>Per {{ itemOf(line).base_unit_code }}. Kita {{ rupiah(line.product.cost_price) }}, {{ transfer.from_store_name }} {{ rupiah(senderCostOf(line)) }}.</q-tooltip>
                        </span>
                        <q-checkbox v-model="line.is_cost_synced" dense :label="`Samakan modal (${rupiah(senderCostOf(line))})`" />
                    </div>
                </div>
                <q-input v-if="isVariance(line)" v-model="line.note" outlined dense label="Catatan selisih (wajib)" maxlength="255" class="rcv__note" />
            </div>

            <footer class="trf__foot">
                <q-btn color="primary" unelevated no-caps icon="move_to_inbox" label="Terima" :loading="isWorking" :disable="!canReceiveNow" @click="receive" />
            </footer>
        </section>

        <NewTransferProductDialog
            v-if="transfer.new_product"
            v-model="isNewProductOpen"
            :url="transfer.new_product.url"
            :suggested-sku="transfer.new_product.suggested_sku"
            :categories="transfer.new_product.categories"
            :starting="startingNewProduct"
            @created="pickNewProduct"
        />
    </StoreLayout>
</template>

<style scoped>
.rcv__inputs {
    display: flex;
    flex: 0 1 780px;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
}

.rcv__cost {
    display: flex;
    flex-basis: 100%;
    flex-wrap: wrap;
    align-items: center;
    gap: 4px 16px;
    font-size: 13px;
}

.rcv__costs {
    color: #b26a00;
    font-weight: 600;
}

.trf {
    max-width: 1200px;
    margin-bottom: 16px;
    padding: 20px;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
    background: var(--app-surface);
}

.trf__head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 14px;
}

.trf__head b,
.trf__head small {
    display: block;
}

.trf__head b {
    font-size: 17px;
}

.trf__head small {
    color: var(--app-mute);
    font-size: 12.5px;
}

.trf__chips {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}

.trf__stopped {
    display: flex;
    align-items: center;
    gap: 8px;
    margin: 0 0 14px;
    padding: 10px 14px;
    border: 1px solid #fcd9a8;
    border-radius: var(--app-radius);
    background: #fff7ec;
    color: #9a5b00;
}

.trf__facts {
    margin: 0 0 16px;
}

.trf__facts div {
    display: flex;
    gap: 12px;
    padding: 3px 0;
}

.trf__facts dt {
    flex: 0 0 100px;
    color: var(--app-mute);
}

.trf__facts dd {
    margin: 0;
}

.trf__title {
    display: flex;
    align-items: center;
    gap: 8px;
    margin: 0 0 14px;
    font-size: 15px;
    font-weight: 700;
    letter-spacing: normal;
    line-height: 1.4;
}

.trf__items {
    width: 100%;
    border-collapse: collapse;
}

.trf__items th {
    padding: 8px 8px 8px 0;
    border-bottom: 1px solid var(--app-line);
    color: var(--app-mute);
    font-size: 12px;
    font-weight: 600;
    text-align: left;
}

.trf__items td {
    padding: 9px 8px 9px 0;
    border-bottom: 1px solid var(--app-line);
    vertical-align: top;
}

.trf__items small {
    display: block;
    color: var(--app-mute);
    font-size: 12.5px;
}

.trf__items .trf__right {
    text-align: right;
    white-space: nowrap;
}

.trf__muted {
    color: var(--app-mute);
}

.prep,
.rcv {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    padding: 12px 0;
    border-bottom: 1px solid var(--app-line);
}

/* The product box carries the stock under it, so its column is taller than the other inputs: align them at the top instead of the middle. */
.prep {
    align-items: flex-start;
}

.prep__asked {
    padding-top: 2px;
}

.prep__asked,
.rcv__sent {
    flex: 1 1 160px;
}

.prep__asked b,
.prep__asked small,
.rcv__sent b,
.rcv__sent small {
    display: block;
}

.prep__asked small,
.rcv__sent small {
    color: var(--app-mute);
    font-size: 12.5px;
}

.prep__out {
    color: var(--q-negative) !important;
}

.prep__unit,
.rcv__unit {
    flex: 0 1 120px;
}

.prep__quantity,
.rcv__quantity {
    flex: 0 1 130px;
}

.prep__add {
    margin-top: 14px;
}

.rcv__product {
    flex: 1 1 220px;
    max-width: 380px;
}

.rcv__note {
    flex: 1 1 100%;
}

.trf__foot {
    display: flex;
    justify-content: flex-end;
    margin-top: 16px;
}
</style>
