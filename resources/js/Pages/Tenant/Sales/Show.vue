<script setup>
import { dateTimeFormat } from '../../../Composables/dateTimeFormats';
import { computed, ref } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { useQuasar } from 'quasar';
import { postJson } from '../../../Composables/postJson';
import { printSheet } from '../../../Composables/printSheet';
import { formatRupiah } from '../../../Composables/useMoneyFormat';
import { formatQuantity } from '../../../Composables/useQuantityFormat';
import { visitUnlessNewTab } from '../../../Composables/useVisitLink';
import CodReceiveForm from '../../../Components/CodReceiveForm.vue';
import StoreLayout from '../../../Layouts/StoreLayout.vue';

const props = defineProps({
    sale: { type: Object, required: true },
    /** Why a COD sale cannot be voided now, or null when it can (also null for a sale that is not COD). */
    void_blocker: { type: String, default: null },
    /** What it takes to receive part of the COD bill before delivery (amount_due, methods, receive_url), or null when none can be taken or the user may not. */
    cod_advance: { type: Object, default: null },
    urls: { type: Object, required: true },
});

const $q = useQuasar();


const isPrinting = ref(false);
const printCount = ref(props.sale.print_count);

/**
 * Counts the print on the server, then prints the receipt from a hidden frame, so this page stays where it is. The receipt
 * says SALINAN from the second print on.
 */
async function printReceipt() {
    isPrinting.value = true;

    try {
        await printSheet(async () => {
            const { print_count: newPrintCount, sheet_url: sheetUrl } = await postJson(props.urls.print);
            printCount.value = newPrintCount;

            return sheetUrl;
        });
    } catch (error) {
        $q.notify({ type: 'negative', message: error.message, position: 'top' });
    } finally {
        isPrinting.value = false;
    }
}

/** What came back of a line, in words: all of it, or how much of how much. */
function returnedText(item) {
    return Number(item.returned_quantity) >= Number(item.quantity)
        ? 'Diretur semua'
        : `Diretur ${formatQuantity(item.returned_quantity)} dari ${formatQuantity(item.quantity)} ${item.unit}`;
}

const isAdvanceOpen = ref(false);

/** Whether what customers paid in advance covers the whole COD part, so nothing is left to collect on delivery. */
const isCodPaidInAdvance = computed(() => props.sale.cod_advance_payments.reduce((sum, advance) => sum + Number(advance.amount), 0) >= Number(props.sale.cod_amount));
const isVoidOpen = ref(false);
const voidReason = ref('');
const refundAccount = ref('');
const isVoiding = ref(false);

const canVoid = computed(() => props.sale.status === 'completed' && props.sale.is_cod && props.void_blocker === null);

const isVoidReady = computed(() => voidReason.value.trim() !== '' && (!props.sale.has_non_cash_deposit || refundAccount.value.trim() !== ''));

function openVoid() {
    voidReason.value = '';
    refundAccount.value = '';
    isVoidOpen.value = true;
}

const permissions = computed(() => usePage().props.auth.permissions);

const canManageDelivery = computed(() => permissions.value.includes('delivery_notes.manage'));

/**
 * A receipt taken at the store is recorded as already handed over, so turning it into a delivery is only right when the goods in
 * fact did not leave; the dialog says so before it does.
 */
function confirmChangeToDelivery() {
    $q.dialog({
        title: 'Ubah jadi diantar?',
        message: `Nota ${props.sale.number} tercatat sudah dibawa pelanggan. Ubah jadi diantar hanya kalau barangnya sebenarnya belum keluar dari toko. Setelah itu nota tampil sebagai belum diantar sampai surat jalannya selesai.`,
        cancel: { label: 'Kembali', flat: true, noCaps: true },
        ok: { label: 'Ubah jadi Diantar', color: 'primary', unelevated: true, noCaps: true },
        persistent: true,
    }).onOk(() => router.post(props.urls.delivery_mode, {}, { preserveScroll: true }));
}

/** Whether an admin can accept the COD money that was received with a difference, which is the only thing waiting on this page. */
const canApproveSettlement = computed(() => props.sale.cod_settlement?.status === 'awaiting_approval' && permissions.value.includes('cod.approve'));

const isApproving = ref(false);

function approveSettlement() {
    router.post(props.sale.cod_settlement.approve_url, {}, {
        preserveScroll: true,
        onStart: () => (isApproving.value = true),
        onFinish: () => (isApproving.value = false),
    });
}

function submitVoid() {
    router.post(props.urls.void, { reason: voidReason.value.trim(), refund_account: refundAccount.value.trim() || null }, {
        preserveScroll: true,
        onStart: () => (isVoiding.value = true),
        onFinish: () => (isVoiding.value = false),
        onSuccess: () => (isVoidOpen.value = false),
    });
}
</script>

<template>
    <StoreLayout :title="sale.number">
        <template #back>
            <q-btn flat no-caps dense icon="arrow_back" label="Riwayat Nota" class="q-ml-sm" @click="router.visit(urls.index)" />
        </template>

        <template #actions>
            <q-btn outline no-caps dense color="primary" icon="print" :label="printCount > 0 ? 'Cetak Ulang' : 'Cetak'" :loading="isPrinting" class="q-mr-sm" @click="printReceipt" />
            <q-btn v-if="cod_advance" outline no-caps dense color="primary" icon="payments" label="Bayar di Muka" class="q-mr-sm" @click="isAdvanceOpen = true" />
            <q-btn v-if="canVoid" outline no-caps dense color="negative" icon="block" label="Void Nota COD" class="q-mr-sm" @click="openVoid" />
            <q-btn v-if="sale.status === 'completed'" outline no-caps dense color="primary" icon="undo" label="Buat Retur" class="q-mr-sm" @click="router.visit(urls.new_return)" />
            <template v-if="sale.status === 'completed' && canManageDelivery">
                <q-btn v-if="sale.fulfillment === 'delivery' && sale.has_undelivered_goods && sale.return_status !== 'full'" outline no-caps dense color="primary" icon="local_shipping" label="Buat Surat Jalan" @click="router.visit(urls.new_delivery_note)" />
                <q-btn v-else-if="sale.fulfillment !== 'delivery'" outline no-caps dense color="primary" icon="local_shipping" label="Ubah jadi Diantar" @click="confirmChangeToDelivery" />
            </template>
        </template>

        <article class="receipt">
            <header class="receipt__head">
                <div>
                    <b>{{ sale.number }}</b>
                    <small>{{ dateTimeFormat.format(new Date(sale.sold_at)) }} · {{ sale.register.code }} · {{ sale.cashier_name }}</small>
                    <small v-if="sale.customer_name">Pelanggan: {{ sale.customer_name }}</small>
                    <small v-for="order in sale.orders" :key="order.kind">
                        {{ order.kind === 'collected' ? 'Pengambilan inden' : 'Inden' }}
                        <a v-if="order.show_url" :href="order.show_url" @click="visitUnlessNewTab($event, order.show_url)">{{ order.number }}</a>
                        <template v-else>{{ order.number }}</template>
                    </small>
                </div>
                <span class="receipt__chips">
                    <span class="chip" :class="sale.status === 'completed' ? 'chip--ok' : 'chip--bad'">{{ sale.status_label }}</span>
                    <span v-if="sale.status === 'completed'" class="chip" :class="sale.is_delivery_pending ? 'chip--warn' : 'chip--off'">{{ sale.is_delivery_pending ? 'Belum diantar' : sale.fulfillment_label }}</span>
                    <span v-if="sale.return_status_label" class="chip" :class="sale.return_status === 'full' ? 'chip--bad' : 'chip--warn'">{{ sale.return_status_label }}</span>
                </span>
            </header>

            <p v-if="sale.is_delivery_pending" class="receipt__alert">
                <q-icon name="notification_important" size="18px" />
                <span>Belum diantar, jadi nota ini ikut dihitung di badge Riwayat Nota. {{ sale.has_open_delivery_note ? 'Selesaikan pengiriman di surat jalannya.' : 'Buat surat jalannya.' }}</span>
            </p>

            <p v-if="sale.status === 'voided'" class="receipt__void">
                Nota di-void<template v-if="sale.voided_at"> pada {{ dateTimeFormat.format(new Date(sale.voided_at)) }}</template><template v-if="sale.voided_by_name"> oleh {{ sale.voided_by_name }}</template><template v-if="sale.void_reason">: {{ sale.void_reason }}</template>
                <template v-if="Number(sale.void_cash_refund) > 0"><br />DP tunai {{ formatRupiah(sale.void_cash_refund) }} dikembalikan dari laci.</template>
                <template v-if="sale.void_refund_account"><br />DP non tunai dikembalikan ke: {{ sale.void_refund_account }}</template>
            </p>

            <section v-if="sale.is_cod" class="receipt__cod">
                <b>COD: {{ formatRupiah(sale.cod_amount) }} {{ isCodPaidInAdvance ? 'sudah dibayar di muka' : 'ditagih saat diantar' }}</b>
                <a v-for="note in sale.delivery_notes" :key="note.number" :href="note.show_url" @click.prevent="router.visit(note.show_url)">{{ note.number }} · {{ note.status_label }}</a>
                <small v-if="sale.status === 'completed' && void_blocker" class="receipt__cod-blocked">Tidak bisa di-void: {{ void_blocker }}</small>
            </section>

            <section v-if="sale.cod_advance_payments.length > 0" class="receipt__settlement">
                <b>Dibayar di muka</b>
                <small v-for="(advance, index) in sale.cod_advance_payments" :key="index">
                    {{ formatRupiah(advance.amount) }} lewat {{ advance.method_label }}<template v-if="advance.reference"> ({{ advance.reference }})</template>
                    oleh {{ advance.received_by_name }}, {{ dateTimeFormat.format(new Date(advance.received_at)) }}<template v-if="advance.notes"> · {{ advance.notes }}</template>
                </small>
            </section>
            <section v-if="sale.cod_settlement" class="receipt__settlement" :class="{ 'receipt__settlement--waiting': sale.cod_settlement.status === 'awaiting_approval' }">
                <b>Pelunasan COD: {{ sale.cod_settlement.status_label }}</b>
                <small>
                    Diterima {{ formatRupiah(sale.cod_settlement.amount) }} lewat {{ sale.cod_settlement.method_label }}<template v-if="sale.cod_settlement.reference"> ({{ sale.cod_settlement.reference }})</template>
                    oleh {{ sale.cod_settlement.received_by_name }}, {{ dateTimeFormat.format(new Date(sale.cod_settlement.received_at)) }}
                </small>
                <small v-if="sale.cod_settlement.notes">Catatan: {{ sale.cod_settlement.notes }}</small>
                <small v-if="sale.cod_settlement.difference_reason">Seharusnya {{ formatRupiah(sale.cod_settlement.expected_amount) }}. Alasan selisih: {{ sale.cod_settlement.difference_reason }}</small>
                <small v-if="sale.cod_settlement.approved_by_name">Disetujui {{ sale.cod_settlement.approved_by_name }}<template v-if="sale.cod_settlement.approved_at">, {{ dateTimeFormat.format(new Date(sale.cod_settlement.approved_at)) }}</template></small>
                <q-btn v-if="canApproveSettlement" unelevated dense no-caps color="primary" label="Setujui penerimaan" :loading="isApproving" class="receipt__settlement-approve" @click="approveSettlement" />
            </section>

            <table class="receipt__items">
                <thead>
                    <tr>
                        <th>Barang</th>
                        <th class="receipt__right">Jumlah</th>
                        <th class="receipt__right">Harga</th>
                        <th class="receipt__right">Subtotal</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(item, index) in sale.items" :key="index">
                        <td>
                            {{ item.name }}
                            <small v-if="Number(item.returned_quantity) > 0" class="receipt__returned">{{ returnedText(item) }}</small>
                        </td>
                        <td class="receipt__right">{{ formatQuantity(item.quantity) }} {{ item.unit }}</td>
                        <td class="receipt__right">{{ formatRupiah(item.unit_price) }}</td>
                        <td class="receipt__right">{{ formatRupiah(item.subtotal) }}</td>
                    </tr>
                </tbody>
            </table>

            <section v-if="sale.returns.length > 0" class="receipt__returns">
                <b>Retur</b>
                <div v-for="saleReturn in sale.returns" :key="saleReturn.number" class="receipt__return">
                    <a v-if="saleReturn.show_url" :href="saleReturn.show_url" @click="visitUnlessNewTab($event, saleReturn.show_url)">{{ saleReturn.number }}</a>
                    <span v-else>{{ saleReturn.number }}</span>
                    <small>{{ dateTimeFormat.format(new Date(saleReturn.returned_at)) }} · {{ saleReturn.resolution_label }}<template v-if="Number(saleReturn.refund_amount) > 0"> · {{ formatRupiah(saleReturn.refund_amount) }}</template></small>
                    <span class="chip" :class="saleReturn.status === 'completed' ? 'chip--ok' : saleReturn.status === 'pending' ? 'chip--warn' : 'chip--off'">{{ saleReturn.status_label }}</span>
                </div>
            </section>

            <dl class="receipt__totals">
                <div v-if="Number(sale.discount_total) > 0"><dt>Diskon</dt><dd>{{ formatRupiah(sale.discount_total) }}</dd></div>
                <div class="receipt__total"><dt>Total</dt><dd>{{ formatRupiah(sale.total) }}</dd></div>
                <div v-for="(payment, index) in sale.payments" :key="index">
                    <dt>{{ payment.method }}<template v-if="payment.reference"> ({{ payment.reference }})</template></dt>
                    <dd>{{ formatRupiah(payment.amount) }}</dd>
                </div>
                <div><dt>Kembalian</dt><dd>{{ formatRupiah(sale.change_amount) }}</dd></div>
            </dl>
        </article>

        <q-dialog v-if="cod_advance" v-model="isAdvanceOpen">
            <q-card class="payment-dialog">
                <q-card-section>
                    <div class="void-dialog__title">Pembayaran di muka nota {{ sale.number }}</div>
                    <small class="void-dialog__hint">Pelanggan membayar sebelum barang diantar, sebagian (sisanya ditagih saat diantar) atau penuh. Setelah ada pembayaran di muka, nota tidak bisa di-void; barang yang tidak jadi diambil lewat Retur.</small>
                </q-card-section>

                <q-card-section>
                    <p class="payment-dialog__due">Sisa tagihan COD <b>{{ formatRupiah(cod_advance.amount_due) }}</b></p>
                    <CodReceiveForm :cod="cod_advance" is-advance @received="isAdvanceOpen = false" />
                </q-card-section>
            </q-card>
        </q-dialog>
        <q-dialog v-model="isVoidOpen" persistent>
            <q-card class="void-dialog">
                <q-card-section>
                    <div class="void-dialog__title">Void nota {{ sale.number }}?</div>
                    <small class="void-dialog__hint">Barangnya kembali ke stok dan surat jalan yang masih berjalan dibatalkan. Nota tetap tercatat sebagai void di hari ini.</small>
                </q-card-section>

                <q-card-section class="void-dialog__fields">
                    <q-input v-model="voidReason" outlined dense autofocus maxlength="255" label="Alasan void" />
                    <p v-if="sale.has_cash_deposit" class="void-dialog__note">DP tunai dikembalikan dari laci shift Anda, jadi Anda perlu shift yang sedang berjalan.</p>
                    <q-input v-if="sale.has_non_cash_deposit" v-model="refundAccount" outlined dense maxlength="255" label="Rekening penerima pengembalian DP" placeholder="Bank, nomor rekening, atas nama" />
                </q-card-section>

                <q-card-actions align="right">
                    <q-btn flat no-caps label="Kembali" :disable="isVoiding" @click="isVoidOpen = false" />
                    <q-btn color="negative" unelevated no-caps label="Void Nota" :loading="isVoiding" :disable="!isVoidReady" @click="submitVoid" />
                </q-card-actions>
            </q-card>
        </q-dialog>
    </StoreLayout>
</template>

<style scoped>
.receipt {
    max-width: 640px;
    padding: 20px;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
    background: var(--app-surface);
}

.receipt__head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 14px;
}

.receipt__head b,
.receipt__head small {
    display: block;
}

.receipt__head b {
    font-size: 17px;
}

.receipt__head small {
    color: var(--app-mute);
    font-size: 12.5px;
}

.receipt__alert {
    display: flex;
    align-items: center;
    gap: 6px;
    margin: 0 0 14px;
    padding: 8px 12px;
    border-radius: 6px;
    background: #fdf1e0;
    color: #c2710c;
    font-size: 13.5px;
    font-weight: 600;
}

.receipt__chips {
    display: flex;
    flex-wrap: wrap;
    justify-content: flex-end;
    gap: 6px;
}

.receipt__void {
    margin: 0 0 14px;
    padding: 8px 12px;
    border-radius: 10px;
    background: #fde8ee;
    color: #be123c;
    font-size: 13px;
}

.receipt__cod {
    margin: 0 0 14px;
    padding: 10px 12px;
    border-radius: 10px;
    background: #fff4e0;
    font-size: 13px;
}

.receipt__cod b,
.receipt__cod a,
.receipt__cod small {
    display: block;
}

.receipt__cod a {
    color: var(--q-primary);
    cursor: pointer;
}

.receipt__settlement {
    display: flex;
    flex-direction: column;
    gap: 2px;
    margin: 0 0 14px;
    padding: 10px 12px;
    border-radius: 10px;
    background: #e8f5ec;
    font-size: 13px;
}

.receipt__settlement--waiting {
    background: #fff4e0;
}

.receipt__settlement small {
    color: var(--app-ink-soft);
}

.receipt__settlement-approve {
    align-self: flex-start;
    margin-top: 6px;
}

.receipt__returned {
    display: block;
    color: #c2710c;
    font-size: 12px;
    font-weight: 600;
}

.receipt__returns {
    display: flex;
    flex-direction: column;
    gap: 6px;
    margin: 14px 0 0;
    font-size: 13px;
}

.receipt__return {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 4px 10px;
}

.receipt__return a {
    color: var(--q-primary);
    font-weight: 600;
}

.receipt__return small {
    flex: 1;
    color: var(--app-mute);
}

.receipt__cod-blocked {
    margin-top: 4px;
    color: #be123c;
}

.void-dialog,
.payment-dialog {
    width: 440px;
    max-width: 94vw;
}

.payment-dialog__due {
    margin: 0 0 12px;
}

.void-dialog__title {
    font-size: 17px;
    font-weight: 700;
}

.void-dialog__hint {
    color: var(--app-mute);
}

.void-dialog__fields {
    display: flex;
    flex-direction: column;
    gap: 10px;
}

.void-dialog__note {
    margin: 0;
    color: var(--app-ink-soft);
    font-size: 13px;
}

.receipt__items {
    width: 100%;
    border-collapse: collapse;
}

.receipt__items th {
    padding: 8px 0;
    border-bottom: 1px solid var(--app-line);
    color: var(--app-mute);
    font-size: 12px;
    font-weight: 600;
    text-align: left;
}

.receipt__items td {
    padding: 9px 0;
    border-bottom: 1px solid var(--app-line);
}

.receipt__items .receipt__right {
    text-align: right;
    white-space: nowrap;
}

.receipt__totals {
    display: flex;
    flex-direction: column;
    gap: 5px;
    margin: 14px 0 0;
}

.receipt__totals div {
    display: flex;
    justify-content: space-between;
    color: var(--app-ink-soft);
}

.receipt__totals dd {
    margin: 0;
}

.receipt__totals .receipt__total {
    color: var(--app-ink);
    font-size: 17px;
    font-weight: 700;
}
</style>
