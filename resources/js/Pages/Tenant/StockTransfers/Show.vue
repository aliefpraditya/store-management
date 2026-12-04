<script setup>
import { computed, reactive, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { useQuasar } from 'quasar';
import InfoTip from '../../../Components/InfoTip.vue';
import ProductSearchSelect from '../../../Components/ProductSearchSelect.vue';
import { formatRupiah } from '../../../Composables/useMoneyFormat';
import { formatQuantity } from '../../../Composables/useQuantityFormat';
import { stockTransferStatusChipClass } from '../../../Composables/useStockTransferStatus';
import { visitUnlessNewTab } from '../../../Composables/useVisitLink';
import StoreLayout from '../../../Layouts/StoreLayout.vue';

const props = defineProps({
    transfer: { type: Object, required: true },
});

const $q = useQuasar();

const dateTimeFormat = new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium', timeStyle: 'short' });
const isWorking = ref(false);

const isReceived = computed(() => props.transfer.status === 'received');

/** What the receiver types, one entry per line of the transfer: the product of this store it is, the unit, how many arrived. */
const receiveLines = reactive(props.transfer.items.map((item) => ({ item_id: item.id, product: null, product_unit_id: null, quantity: '', note: '' })));

function itemOf(line) {
    return props.transfer.items.find((item) => item.id === line.item_id);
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

/**
 * The receiver picked the product of this store the line is. It starts in the unit the goods were sent in when this
 * product has it, otherwise in its base unit, with the quantity that was sent, so a delivery that arrived complete needs no typing.
 */
function onPick(line, product) {
    const item = itemOf(line);
    const sentUnit = product?.unit_options.find((unit) => unit.code === item.entered_unit_code);
    const baseUnit = product?.unit_options.find((unit) => unit.code === product.base_unit);

    line.product_unit_id = (sentUnit ?? baseUnit ?? product?.unit_options[0])?.id ?? null;
    line.quantity = product ? (sentUnit ? item.entered_quantity : item.sent_quantity) : '';
}

const canReceiveNow = computed(() => receiveLines.every((line) => line.product !== null && line.product_unit_id !== null && line.quantity !== '' && Number(line.quantity) >= 0 && (!isVariance(line) || line.note.trim() !== '')));

function receive() {
    router.post(
        props.transfer.urls.receive,
        { lines: receiveLines.map((line) => ({ item_id: line.item_id, product_id: line.product.id, product_unit_id: line.product_unit_id, quantity: line.quantity, note: line.note.trim() || null })) },
        { preserveScroll: true, onStart: () => (isWorking.value = true), onFinish: () => (isWorking.value = false) },
    );
}

function cancel() {
    $q.dialog({
        title: 'Batalkan transfer?',
        message: 'Barang kembali ke stok toko ini. Isi alasan pembatalan.',
        prompt: { model: '', type: 'text', outlined: true, isValid: (reason) => reason.trim() !== '' },
        cancel: { label: 'Kembali', flat: true, noCaps: true },
        ok: { label: 'Batalkan transfer', color: 'negative', unelevated: true, noCaps: true },
        persistent: true,
    }).onOk((reason) => router.post(props.transfer.urls.cancel, { reason }, { preserveScroll: true }));
}

function resume() {
    router.post(props.transfer.urls.resume, {}, { preserveScroll: true, onStart: () => (isWorking.value = true), onFinish: () => (isWorking.value = false) });
}
</script>

<template>
    <StoreLayout :title="transfer.number">
        <template #back>
            <q-btn flat no-caps dense icon="arrow_back" label="Transfer Stok" class="q-ml-sm" :href="transfer.urls.index" @click="visitUnlessNewTab($event, transfer.urls.index)" />
        </template>

        <template #actions>
            <q-btn v-if="transfer.can_resume" color="primary" unelevated no-caps dense icon="play_arrow" label="Lanjutkan" :loading="isWorking" class="q-mr-sm" @click="resume" />
            <q-btn v-if="transfer.can_cancel" flat no-caps dense color="negative" label="Batalkan" @click="cancel" />
        </template>

        <article class="trf">
            <header class="trf__head">
                <div>
                    <b>{{ transfer.number }}</b>
                    <small>{{ transfer.from_store_name }} → {{ transfer.to_store_name }}</small>
                    <small>Dibuat {{ dateTimeFormat.format(new Date(transfer.created_at)) }}</small>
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
                <div v-if="transfer.sent_at"><dt>Dikirim</dt><dd>{{ dateTimeFormat.format(new Date(transfer.sent_at)) }}</dd></div>
                <div v-if="transfer.received_at"><dt>Diterima</dt><dd>{{ dateTimeFormat.format(new Date(transfer.received_at)) }}</dd></div>
                <div v-if="transfer.cancelled_at"><dt>Dibatalkan</dt><dd>{{ dateTimeFormat.format(new Date(transfer.cancelled_at)) }} · {{ transfer.cancel_reason }}</dd></div>
                <div v-if="transfer.notes"><dt>Catatan</dt><dd>{{ transfer.notes }}</dd></div>
            </dl>

            <table class="trf__items">
                <thead>
                    <tr>
                        <th>Barang yang dikirim</th>
                        <th class="trf__right">Jumlah</th>
                        <th class="trf__right">
                            Harga jual pengirim
                            <InfoTip>Hanya pembanding saat Anda menentukan harga jual di toko ini. Modal pengirim tidak ditampilkan.</InfoTip>
                        </th>
                        <th v-if="isReceived">Diterima sebagai</th>
                        <th v-if="isReceived" class="trf__right">Diterima</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="item in transfer.items" :key="item.id">
                        <td><b>{{ item.from_name }}</b><small>{{ item.from_sku }}</small></td>
                        <td class="trf__right">
                            {{ formatQuantity(item.entered_quantity) }} {{ item.entered_unit_code }}
                            <small v-if="item.entered_unit_code !== item.base_unit_code">{{ formatQuantity(item.sent_quantity) }} {{ item.base_unit_code }}</small>
                        </td>
                        <td class="trf__right">{{ item.selling_price === null ? '-' : `${formatRupiah(item.selling_price)} / ${item.selling_price_unit_code}` }}</td>
                        <td v-if="isReceived"><b>{{ item.to_name }}</b><small>{{ item.to_sku }}</small></td>
                        <td v-if="isReceived" class="trf__right">
                            {{ formatQuantity(item.received_quantity) }} {{ item.base_unit_code }}
                            <small v-if="item.variance_note">{{ item.variance_note }}</small>
                        </td>
                    </tr>
                </tbody>
            </table>
        </article>

        <section v-if="transfer.can_receive" class="trf trf--receive">
            <h2 class="trf__title">
                Terima barang
                <InfoTip>Untuk tiap baris, pilih barang di toko ini yang sesuai (sku dan namanya bisa beda dari toko pengirim; satuan dasarnya harus sama), lalu isi jumlah yang benar-benar diterima. Jumlah yang berbeda dari kiriman perlu catatan.</InfoTip>
            </h2>

            <div v-for="line in receiveLines" :key="line.item_id" class="rcv">
                <div class="rcv__sent">
                    <b>{{ itemOf(line).from_name }}</b>
                    <small>{{ itemOf(line).from_sku }} · dikirim {{ formatQuantity(itemOf(line).entered_quantity) }} {{ itemOf(line).entered_unit_code }}</small>
                </div>

                <ProductSearchSelect v-model="line.product" :search-url="transfer.urls.products" label="Barang di toko ini" dense class="rcv__product" @update:model-value="onPick(line, $event)" />

                <template v-if="line.product">
                    <q-select v-model="line.product_unit_id" :options="line.product.unit_options" option-value="id" option-label="code" emit-value map-options outlined dense behavior="menu" label="Satuan" class="rcv__unit" />
                    <q-input v-model="line.quantity" type="number" min="0" step="any" outlined dense label="Diterima" class="rcv__quantity" />
                    <q-input v-if="isVariance(line)" v-model="line.note" outlined dense label="Catatan selisih (wajib)" maxlength="255" class="rcv__note" />
                </template>
            </div>

            <footer class="trf__foot">
                <q-btn color="primary" unelevated no-caps icon="move_to_inbox" label="Terima" :loading="isWorking" :disable="!canReceiveNow" @click="receive" />
            </footer>
        </section>
    </StoreLayout>
</template>

<style scoped>
.trf {
    max-width: 860px;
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

.rcv {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    padding: 12px 0;
    border-bottom: 1px solid var(--app-line);
}

.rcv__sent {
    flex: 1 1 200px;
}

.rcv__sent b,
.rcv__sent small {
    display: block;
}

.rcv__sent small {
    color: var(--app-mute);
    font-size: 12.5px;
}

.rcv__product {
    flex: 2 1 260px;
}

.rcv__unit {
    flex: 0 1 120px;
}

.rcv__quantity {
    flex: 0 1 130px;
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
