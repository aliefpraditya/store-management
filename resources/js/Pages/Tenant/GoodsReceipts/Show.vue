<script setup>
import { dateTimeFormat } from '../../../Composables/dateTimeFormats';
import { computed } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { useQuasar } from 'quasar';
import InfoTip from '../../../Components/InfoTip.vue';
import ServedOrdersNote from '../../../Components/ServedOrdersNote.vue';
import { goodsReceiptStatusChipClass } from '../../../Composables/useGoodsReceiptStatus';
import { formatRupiah } from '../../../Composables/useMoneyFormat';
import { formatQuantity } from '../../../Composables/useQuantityFormat';
import { visitUnlessNewTab } from '../../../Composables/useVisitLink';
import StoreLayout from '../../../Layouts/StoreLayout.vue';

const props = defineProps({
    receipt: { type: Object, required: true },
    /** The customer orders this receipt sets goods aside for: an estimate while it waits for approval, what happened once approved. */
    served_orders: { type: Array, default: () => [] },
    is_served_orders_expected: { type: Boolean, default: false },
});

const $q = useQuasar();

const dateFormat = new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium' });

const isCancelled = computed(() => props.receipt.status === 'cancelled');
const isReceived = computed(() => props.receipt.status === 'received');

const hasRefund = computed(() => Number(props.receipt.totals.total_refund_amount) > 0);

const hasSupplierShortage = computed(() => props.receipt.lines.some((line) => line.supplier_shortage_quantity !== null));

/** The cost of a base unit comes with the freight in it, so show the two parts the cost is made of. */
const costBreakdown = (line) => `${formatRupiah(line.purchase_cost)} + ongkir ${formatRupiah(line.freight_cost)}`;

/** What a rise of the cost does to the selling price, for the notice and the approval dialog; empty when no price is hurt. */
const marginWarning = computed(() => {
    const { margin_drops_count: dropsCount, below_cost_count: belowCostCount } = props.receipt.totals;

    if (dropsCount === 0) {
        return '';
    }

    return belowCostCount > 0 ? `${dropsCount} barang marginnya turun, ${belowCostCount} di bawah modal.` : `${dropsCount} barang marginnya turun.`;
});

const formatPercent = (percent) => `${Number(percent).toLocaleString('id-ID')}%`;

/** The unit with the thinnest margin is the one told about, so a price below the cost says so plainly. */
function sellingPriceAlertText(alert) {
    if (alert.is_below_cost) {
        return `Harga jual ${alert.unit_code} ${formatRupiah(alert.selling_price)} di bawah modal ${formatRupiah(alert.unit_cost)}`;
    }

    const marginBefore = alert.margin_before === null ? '' : `${formatPercent(alert.margin_before)} → `;

    return `Margin ${alert.unit_code} ${marginBefore}${formatPercent(alert.margin_after)}`;
}

function submitReceipt() {
    router.post(props.receipt.urls.submit, {}, { preserveScroll: true });
}

function reopenReceipt() {
    $q.dialog({
        title: 'Kembalikan ke draft?',
        message: 'Petugas gudang bisa memperbaiki jumlahnya lalu mengajukan lagi. Stok belum berubah.',
        cancel: { label: 'Kembali', flat: true, noCaps: true },
        ok: { label: 'Kembalikan', unelevated: true, noCaps: true },
        persistent: true,
    }).onOk(() => router.post(props.receipt.urls.reopen, {}, { preserveScroll: true }));
}

function approveReceipt() {
    const costChange =
        props.receipt.totals.cost_changes_count > 0 ? ` ${props.receipt.totals.cost_changes_count} barang akan berubah harga belinya (modal).` : '';
    const marginChange = marginWarning.value === '' ? '' : ` ${marginWarning.value} Harga jual tidak ikut berubah.`;

    $q.dialog({
        title: 'Setujui penerimaan?',
        message: `Barang yang diterima masuk ke stok ${props.receipt.warehouse_name} sebesar ${formatRupiah(props.receipt.totals.good_value)}.${costChange}${marginChange}`,
        cancel: { label: 'Kembali', flat: true, noCaps: true },
        ok: { label: 'Setujui & Masukkan Stok', color: 'primary', unelevated: true, noCaps: true },
        persistent: true,
    }).onOk(() => router.post(props.receipt.urls.approve, {}, { preserveScroll: true }));
}

/** Drops a draft or submitted receipt, or takes an approved one back, which is the same screen with a heavier warning. */
function cancelReceipt() {
    const isTakingBack = isReceived.value;

    $q.dialog({
        title: isTakingBack ? 'Batalkan penerimaan yang sudah disetujui?' : 'Batalkan penerimaan?',
        message: isTakingBack
            ? 'Barangnya keluar dari stok lagi. Hanya bisa bila belum ada yang terjual atau berpindah. Harga beli barang tidak dikembalikan otomatis. Isi alasannya.'
            : `${props.receipt.number} tetap ada di daftar sebagai dibatalkan dan muatannya bisa diterima lagi. Isi alasannya.`,
        prompt: { model: '', type: 'text', label: 'Alasan pembatalan', outlined: true, dense: true, isValid: (reason) => reason.trim() !== '' },
        cancel: { label: 'Kembali', flat: true, noCaps: true },
        ok: { label: 'Batalkan Penerimaan', color: 'negative', unelevated: true, noCaps: true },
        persistent: true,
    }).onOk((reason) => router.post(isTakingBack ? props.receipt.urls.reverse : props.receipt.urls.cancel, { reason }, { preserveScroll: true }));
}
</script>

<template>
    <StoreLayout :title="receipt.number">
        <template #actions>
            <q-btn flat no-caps label="Daftar penerimaan" class="q-mr-sm" :href="receipt.urls.index" @click="visitUnlessNewTab($event, receipt.urls.index)" />
            <q-btn v-if="receipt.can_cancel || receipt.can_reverse" flat no-caps color="negative" label="Batalkan" class="q-mr-sm" @click="cancelReceipt" />
            <q-btn v-if="receipt.can_reopen" flat no-caps label="Kembalikan ke draft" class="q-mr-sm" @click="reopenReceipt" />
            <q-btn v-if="receipt.is_editable" flat no-caps icon="edit" label="Ubah" class="q-mr-sm" :href="receipt.urls.edit" @click="visitUnlessNewTab($event, receipt.urls.edit)" />
            <q-btn v-if="receipt.can_submit" color="primary" unelevated no-caps icon="send" label="Ajukan" @click="submitReceipt" />
            <q-btn v-if="receipt.can_approve" color="primary" unelevated no-caps icon="check" label="Setujui" @click="approveReceipt" />
        </template>

        <p v-if="isCancelled" class="notice">
            Dibatalkan {{ receipt.cancelled_at ? dateTimeFormat.format(new Date(receipt.cancelled_at)) : '' }}: {{ receipt.cancel_reason }}
        </p>
        <p v-else-if="receipt.status === 'submitted'" class="notice notice--info">
            Menunggu persetujuan. Stok baru bertambah setelah penerimaan ini disetujui.
            <template v-if="receipt.totals.cost_changes_count > 0"><b>{{ receipt.totals.cost_changes_count }} barang akan berubah harga belinya.</b></template>
            <b v-if="marginWarning"> {{ marginWarning }}</b>
        </p>
        <p v-else-if="isReceived && marginWarning" class="notice notice--info">
            Modal naik tetapi harga jual tidak ikut berubah. <b>{{ marginWarning }}</b>
            <InfoTip>Harga jual tersimpan sebagai nominal per satuan, jadi tidak mengikuti modal. Margin dihitung dari satuan jual dengan margin paling tipis, memakai harga jual saat ini.</InfoTip>
        </p>

        <ServedOrdersNote :orders="served_orders" :is-expected="is_served_orders_expected" />

        <section class="card">
            <div class="card__head">
                <h2>Penerimaan</h2>
                <span class="chip" :class="goodsReceiptStatusChipClass[receipt.status]">{{ receipt.status_label }}</span>
            </div>

            <dl class="facts">
                <div><dt>{{ receipt.container.carrier_type.load_name }}</dt><dd>{{ receipt.container.number }}</dd></div>
                <div><dt>Pengiriman</dt><dd>{{ receipt.container.shipment_number }}<small>{{ receipt.container.carrier_name }}</small></dd></div>
                <div><dt>Gudang tujuan</dt><dd>{{ receipt.warehouse_name }}</dd></div>
                <div><dt>Tanggal sampai</dt><dd>{{ dateFormat.format(new Date(receipt.arrival_date)) }}</dd></div>
                <div><dt>Dicek oleh</dt><dd>{{ receipt.created_by_name }}</dd></div>
                <div v-if="receipt.submitted_by_name"><dt>Diajukan oleh</dt><dd>{{ receipt.submitted_by_name }}<small v-if="receipt.submitted_at">{{ dateTimeFormat.format(new Date(receipt.submitted_at)) }}</small></dd></div>
                <div v-if="receipt.approved_by_name"><dt>Disetujui oleh</dt><dd>{{ receipt.approved_by_name }}<small v-if="receipt.received_at">{{ dateTimeFormat.format(new Date(receipt.received_at)) }}</small></dd></div>
            </dl>
            <p v-if="receipt.notes" class="notes">{{ receipt.notes }}</p>
        </section>

        <section class="card">
            <h2>Hasil cek barang</h2>

            <div class="table-scroll">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Barang</th>
                            <th class="table__right">Di packing list</th>
                            <th class="table__right">Diterima</th>
                            <th class="table__right">Rusak</th>
                            <th class="table__right">Kurang</th>
                            <th class="table__right">Modal per satuan</th>
                            <th class="table__right">Nilai diterima</th>
                            <th class="table__right">Refund</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="line in receipt.lines" :key="line.shipment_line_id">
                            <td>
                                <b>{{ line.product_name }}</b>
                                <small>{{ line.sku }} · {{ line.purchase_number }} · {{ line.supplier_name }}</small>
                            </td>
                            <td class="table__right">{{ formatQuantity(line.shipped_quantity) }} {{ line.unit_code }}</td>
                            <td class="table__right">{{ formatQuantity(line.received_quantity) }} {{ line.unit_code }}</td>
                            <td class="table__right">
                                <span v-if="Number(line.damaged_quantity) > 0" class="chip chip--bad">{{ formatQuantity(line.damaged_quantity) }} {{ line.unit_code }}</span>
                                <span v-else class="table__muted">—</span>
                            </td>
                            <td class="table__right">
                                <span v-if="Number(line.carrier_shortage_quantity) > 0" class="chip chip--warn">{{ formatQuantity(line.carrier_shortage_quantity) }} {{ line.unit_code }}</span>
                                <span v-else class="table__muted">—</span>
                            </td>
                            <td class="table__right">
                                {{ formatRupiah(line.unit_cost) }}
                                <small>{{ costBreakdown(line) }}</small>
                                <small v-if="line.is_cost_changed" class="table__changed">modal berubah dari {{ formatRupiah(line.current_cost_price) }}</small>
                                <small v-if="line.selling_price_alert" :class="line.selling_price_alert.is_below_cost ? 'table__loss' : 'table__changed'">
                                    {{ sellingPriceAlertText(line.selling_price_alert) }}
                                    <Link v-if="line.product_url" :href="line.product_url" class="table__link">Atur harga</Link>
                                </small>
                            </td>
                            <td class="table__right">{{ formatRupiah(line.good_value) }}</td>
                            <td class="table__right">
                                <template v-if="Number(line.carrier_refund_amount) > 0">{{ formatRupiah(line.carrier_refund_amount) }}</template>
                                <span v-else class="table__muted">—</span>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <dl class="totals">
                <div><dt>Nilai barang diterima</dt><dd>{{ formatRupiah(receipt.totals.good_value) }}</dd></div>
                <div v-if="hasRefund">
                    <dt>Refund barang kurang & rusak</dt>
                    <dd>{{ formatRupiah(receipt.totals.total_refund_amount) }}</dd>
                </div>
            </dl>
        </section>

        <section v-if="hasSupplierShortage" class="card">
            <h2>Kurang dari supplier</h2>
            <p class="hint">Barang yang ada di nota tetapi tidak pernah masuk packing list. Direfund sebesar harga barangnya saja, karena tidak memakai ongkir.</p>
            <ul class="shortages">
                <li v-for="line in receipt.lines.filter((candidate) => candidate.supplier_shortage_quantity !== null)" :key="line.shipment_line_id">
                    {{ line.purchase_number }} · {{ line.product_name }}: kurang <b>{{ formatQuantity(line.supplier_shortage_quantity) }} {{ line.unit_code }}</b>, refund
                    <b>{{ formatRupiah(line.supplier_refund_amount) }}</b>
                </li>
            </ul>
            <dl class="totals">
                <div><dt>Refund dari supplier</dt><dd>{{ formatRupiah(receipt.totals.supplier_refund_amount) }}</dd></div>
            </dl>
        </section>
    </StoreLayout>
</template>

<style scoped>
.notice {
    margin: 0 0 14px;
    padding: 10px 12px;
    border-radius: 8px;
    background: #fff1f2;
    color: #be123c;
    font-size: 13px;
}

.notice--info {
    background: #fffbeb;
    color: #92400e;
}

.card {
    margin-bottom: 16px;
    padding: 16px 18px;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
    background: var(--app-surface);
}

.card h2 {
    margin: 0 0 12px;
    font-size: 15px;
    font-weight: 700;
    letter-spacing: normal;
    line-height: 1.4;
}

.card__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.card__head h2 {
    margin: 0;
}

.facts {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 12px;
    margin: 12px 0 0;
}

.facts dt {
    color: var(--app-mute);
    font-size: 12px;
}

.facts dd {
    margin: 2px 0 0;
    font-weight: 600;
}

.facts dd small {
    display: block;
    color: var(--app-mute);
    font-weight: 400;
}

.notes {
    margin: 12px 0 0;
    color: var(--app-mute);
    white-space: pre-line;
}

.hint {
    margin: 10px 0 0;
    color: var(--app-mute);
    font-size: 12.5px;
}

.table-scroll {
    overflow-x: auto;
}

.table {
    width: 100%;
    border-collapse: collapse;
}

.table th {
    padding: 8px 12px;
    border-bottom: 1px solid var(--app-line);
    color: var(--app-mute);
    font-size: 12px;
    font-weight: 600;
    text-align: left;
    white-space: nowrap;
}

.table td {
    padding: 8px 12px;
    border-bottom: 1px solid var(--app-line);
    vertical-align: top;
}

.table td small {
    display: block;
    color: var(--app-mute);
    font-size: 12px;
}

.table tr:last-child td {
    border-bottom: 0;
}

.table .table__right {
    text-align: right;
}

.table__muted {
    color: var(--app-mute);
}

.table td .table__changed {
    color: #92400e;
}

.table td .table__loss {
    color: #be123c;
    font-weight: 600;
}

.table__link {
    margin-left: 6px;
    font-weight: 400;
}

.totals {
    display: flex;
    flex-wrap: wrap;
    justify-content: flex-end;
    gap: 8px 28px;
    margin: 14px 0 0;
}

.totals dt {
    color: var(--app-mute);
    font-size: 12px;
}

.totals dd {
    margin: 2px 0 0;
    font-size: 16px;
    font-weight: 700;
}

.shortages {
    margin: 10px 0 0;
    padding-left: 18px;
}
</style>
