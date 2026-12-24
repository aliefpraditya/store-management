<script setup>
import { dateTimeFormat, timeFormat } from '../../Composables/dateTimeFormats';
import { computed, ref } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { visitUnlessNewTab } from '../../Composables/useVisitLink';
import InfoTip from '../../Components/InfoTip.vue';
import StoreLayout from '../../Layouts/StoreLayout.vue';

const props = defineProps({
    summary: { type: Object, required: true },
});

const page = usePage();

const store = computed(() => page.props.store);

const rupiah = new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', minimumFractionDigits: 0, maximumFractionDigits: 2 });

/**
 * @param {string|number} amount decimal string from the server, e.g. "4850000.00"
 * @returns {string} e.g. "Rp 4.850.000"
 */
const formatRupiah = (amount) => rupiah.format(Number(amount)).replace(/ /g, ' ');

/**
 * Greets by the time of day on the viewer's clock.
 * @returns {string}
 */
function greeting() {
    const hour = new Date().getHours();

    if (hour < 11) {
        return 'Selamat Pagi';
    }
    if (hour < 15) {
        return 'Selamat Siang';
    }
    if (hour < 18) {
        return 'Selamat Sore';
    }

    return 'Selamat Malam';
}

const title = `${greeting()}, ${page.props.auth.user.name}`;

/**
 * What waits for a decision, apart by what it is, so each group says plainly what is waited for. Both lists link to the
 * screen where they are decided, already narrowed to what is waiting.
 */
const returnApprovals = computed(() => props.summary.approvals.filter((approval) => approval.kind === 'return'));
const cashDifferenceApprovals = computed(() => props.summary.approvals.filter((approval) => approval.kind === 'cash_difference'));
const codSettlementApprovals = computed(() => props.summary.approvals.filter((approval) => approval.kind === 'cod_settlement'));

/** What needs action, counted per section of the "Perlu tindakan" card; a section with nothing to do is left out. */
const salesPendingTotal = computed(() => props.summary.pending.returns + props.summary.pending.cod_approvals + props.summary.pending.delivery_notes);
const shiftPendingTotal = computed(() => props.summary.pending.cash_differences + props.summary.pending.unclosed_days);
const goodsPendingTotal = computed(() => props.summary.pending.returns_to_inspect + props.summary.pending.overdue_containers);
const pendingReturnsUrl = computed(() => `${store.value.returns_url}?status=pending`);
const pendingCashDifferencesUrl = computed(() => `${store.value.shifts_url}?difference=pending_approval`);
const unconfirmedUnitsUrl = computed(() => `${store.value.products_url}?condition=unconfirmed_units`);

const isStartingInspection = ref(false);

/**
 * Opens the inspection opname of a returns warehouse (or the one already going) and lands on it. A data-changing action,
 * so a button and not a link.
 * @param {string} startUrl
 */
function startInspection(startUrl) {
    router.post(startUrl, {}, { onStart: () => (isStartingInspection.value = true), onFinish: () => (isStartingInspection.value = false) });
}

const formatTime = (isoDate) =>
    timeFormat.format(new Date(isoDate));

const formatDateTime = (isoDate) =>
    dateTimeFormat.format(new Date(isoDate));
</script>

<template>
    <StoreLayout :title="title">
        <div class="shifts">
            <b>Shift berjalan</b>
            <span v-if="summary.open_shifts.length === 0" class="shifts__none">Belum ada.</span>
            <span v-for="shift in summary.open_shifts" :key="shift.id" class="chip chip--ok">
                <i></i>{{ shift.cashier_name }} · {{ shift.register_name }} · {{ formatTime(shift.opened_at) }}
            </span>
        </div>

        <div class="kpis">
            <Link :href="store.sales_url" class="card card--link">
                <small>Penjualan bersih hari ini</small>
                <b>{{ formatRupiah(summary.sales.net_total) }}</b>
                <em>
                    {{ summary.sales.receipt_count }} nota ·
                    {{ formatRupiah(summary.sales.gross_total) }} − retur {{ formatRupiah(summary.sales.returns_total) }}
                </em>
            </Link>

            <Link :href="store.stock_opnames_url" class="card card--link">
                <small>Stok di bawah minimum</small>
                <b>{{ summary.low_stock_count }} barang</b>
                <em>{{ summary.low_stock_count > 0 ? 'Perlu restock' : 'Semua stok aman' }}</em>
            </Link>

            <Link :href="unconfirmedUnitsUrl" class="card card--link" :class="{ 'card--warn': summary.unconfirmed_units.units_count > 0 }">
                <small>Satuan tidak valid</small>
                <b>{{ summary.unconfirmed_units.units_count }} satuan</b>
                <em>
                    {{
                        summary.unconfirmed_units.units_count > 0
                            ? `${summary.unconfirmed_units.products_count} barang · belum bisa dijual atau diopname`
                            : 'Semua satuan valid'
                    }}
                </em>
            </Link>
        </div>

        <div class="attention">
            <h2 class="attention__title">
                Perlu tindakan
                <span v-if="summary.pending.total > 0" class="attention__count">{{ summary.pending.total }}</span>
            </h2>

            <p v-if="summary.pending.total === 0" class="empty">Semua beres.</p>

            <div v-else class="lists">
                <section v-if="salesPendingTotal > 0" class="card section">
                    <h3 class="section__title">Penjualan <span>{{ salesPendingTotal }}</span></h3>

                    <div v-if="returnApprovals.length > 0" class="group">
                        <h4 class="group__title">
                            Retur menunggu persetujuan
                            <span>{{ summary.pending.returns }}</span>
                        </h4>
                        <ul class="list">
                            <li v-for="approval in returnApprovals" :key="approval.reference">
                                <Link :href="pendingReturnsUrl" class="list__text list__link">
                                    {{ approval.reference }}
                                    <small>{{ formatRupiah(approval.amount) }}</small>
                                </Link>
                                <span class="chip chip--warn">Retur</span>
                            </li>
                        </ul>
                    </div>

                    <div v-if="codSettlementApprovals.length > 0" class="group">
                        <h4 class="group__title">
                            Uang COD menunggu persetujuan
                            <span>{{ summary.pending.cod_approvals }}</span>
                        </h4>
                        <ul class="list">
                            <li v-for="approval in codSettlementApprovals" :key="approval.reference">
                                <Link :href="approval.show_url" class="list__text list__link">
                                    {{ approval.reference }}
                                    <small>{{ formatRupiah(approval.amount) }}</small>
                                </Link>
                                <span class="chip chip--warn">Selisih COD</span>
                            </li>
                        </ul>
                    </div>

                    <div v-if="summary.unfinished_delivery_notes.length > 0" class="group">
                        <h4 class="group__title">
                            Surat jalan belum selesai
                            <span>{{ summary.pending.delivery_notes }}</span>
                        </h4>
                        <ul class="list">
                            <li v-for="note in summary.unfinished_delivery_notes" :key="note.reference">
                                <Link :href="note.show_url" class="list__text list__link">
                                    {{ note.reference }}
                                    <small>{{ note.recipient_name }}</small>
                                </Link>
                                <span class="chip chip--off">{{ note.status_label }}</span>
                            </li>
                        </ul>
                        <Link v-if="summary.pending.delivery_notes > summary.unfinished_delivery_notes.length" :href="store.delivery_notes_url" class="more">
                            Lihat semua {{ summary.pending.delivery_notes }} surat jalan
                        </Link>
                    </div>
                </section>

                <section v-if="shiftPendingTotal > 0" class="card section">
                    <h3 class="section__title">Shift &amp; kas <span>{{ shiftPendingTotal }}</span></h3>

                    <div v-if="cashDifferenceApprovals.length > 0" class="group">
                        <h4 class="group__title">
                            <span class="group__heading">
                                Selisih kas menunggu review
                                <InfoTip>Registernya tidak bisa dibuka dan kasirnya tidak bisa keluar sampai selisih ini diputuskan.</InfoTip>
                            </span>
                            <span>{{ summary.pending.cash_differences }}</span>
                        </h4>
                        <ul class="list">
                            <li v-for="approval in cashDifferenceApprovals" :key="approval.reference">
                                <Link :href="pendingCashDifferencesUrl" class="list__text list__link">
                                    {{ approval.reference }} · {{ approval.cashier_name }} · {{ approval.register_name }}
                                    <small>
                                        {{ formatRupiah(approval.amount) }}
                                        <template v-if="approval.counted_at">· dihitung {{ formatDateTime(approval.counted_at) }}</template>
                                    </small>
                                </Link>
                                <span class="chip chip--bad">Selisih kas</span>
                            </li>
                        </ul>
                    </div>

                    <div v-if="summary.unclosed_days.length > 0" class="group">
                        <h4 class="group__title">
                            <span class="group__heading">
                                Hari belum ditutup
                                <InfoTip>Hari yang sudah lewat dan punya shift, tetapi belum ditutup. Transaksinya baru terkunci setelah hari ditutup.</InfoTip>
                            </span>
                            <span>{{ summary.pending.unclosed_days }}</span>
                        </h4>
                        <ul class="list">
                            <li v-for="day in summary.unclosed_days" :key="day.date">
                                <Link :href="day.show_url" class="list__text list__link">
                                    {{ day.label }}
                                </Link>
                                <span class="chip chip--warn">Tutup hari</span>
                            </li>
                        </ul>
                    </div>
                </section>

                <section v-if="goodsPendingTotal > 0" class="card section">
                    <h3 class="section__title">Barang &amp; gudang <span>{{ goodsPendingTotal }}</span></h3>

                    <div v-if="summary.overdue_containers.length > 0" class="group">
                        <h4 class="group__title">
                            <span class="group__heading">
                                Muatan terlambat
                                <InfoTip>Perkiraan tibanya sudah lewat, tapi belum ada penerimaan gudangnya. Hubungi ekspedisinya atau cek apakah muatan sudah sampai.</InfoTip>
                            </span>
                            <span>{{ summary.pending.overdue_containers }}</span>
                        </h4>
                        <ul class="list">
                            <li v-for="container in summary.overdue_containers" :key="container.create_url">
                                <Link :href="container.create_url" class="list__text list__link">
                                    {{ container.reference }}
                                    <small>{{ container.shipment_number }} · {{ container.carrier_name }}</small>
                                </Link>
                                <span class="chip chip--bad">{{ container.days_late }} hari</span>
                            </li>
                        </ul>
                        <Link v-if="summary.pending.overdue_containers > summary.overdue_containers.length" :href="store.goods_receipts_url" class="more">
                            Lihat semua {{ summary.pending.overdue_containers }} muatan
                        </Link>
                    </div>

                    <div v-for="warehouse in summary.returns_waiting" :key="warehouse.warehouse_id" class="group">
                        <h4 class="group__title">
                            <span class="group__heading">
                                Barang retur belum diperiksa
                                <InfoTip>
                                    Barang retur menunggu di {{ warehouse.warehouse_name }} sampai diperiksa lewat opname: tiap barang ditentukan kembali ke stok jual, dead stock, atau barang DG.
                                </InfoTip>
                            </span>
                            <span>{{ warehouse.products_count }}</span>
                        </h4>
                        <ul class="list">
                            <li v-for="product in warehouse.products" :key="product.sku">
                                <span class="list__text">
                                    {{ product.name }}
                                    <small>{{ product.sku }}</small>
                                </span>
                                <span class="chip chip--warn">{{ product.quantity }} {{ product.unit }}</span>
                            </li>
                        </ul>
                        <Link v-if="warehouse.products_count > warehouse.products.length" :href="store.stock_opnames_url" class="more">
                            Lihat semua {{ warehouse.products_count }} barang di opname
                        </Link>
                        <div class="group__action">
                            <q-btn
                                v-if="warehouse.opname_url"
                                :href="warehouse.opname_url"
                                color="primary"
                                unelevated
                                no-caps
                                dense
                                icon="fact_check"
                                label="Lanjutkan opname"
                                @click="visitUnlessNewTab($event, warehouse.opname_url)"
                            />
                            <q-btn
                                v-else
                                color="primary"
                                unelevated
                                no-caps
                                dense
                                icon="fact_check"
                                label="Buat opname"
                                :loading="isStartingInspection"
                                @click="startInspection(warehouse.start_url)"
                            />
                        </div>
                    </div>
                </section>
            </div>
        </div>
    </StoreLayout>
</template>

<style scoped>
.shifts {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px;
    margin-bottom: 14px;
    font-size: 13px;
}

.shifts__none {
    color: var(--app-mute);
}

.kpis {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
    gap: 14px;
}

.attention {
    margin-top: 20px;
}

.lists {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
    gap: 14px;
    align-items: start;
}

.card {
    padding: 16px;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
    background: var(--app-surface);
}

.card--link {
    display: block;
    color: inherit;
    text-decoration: none;
    transition: border-color 0.15s, box-shadow 0.15s;
}

.card--link:hover {
    border-color: var(--app-brand);
    box-shadow: 0 1px 6px rgb(0 0 0 / 8%);
}

.card--warn {
    border-color: #f0c78a;
    background: #fff8ee;
}

.card--warn b {
    color: #c2710c;
}

.card small {
    display: block;
    color: var(--app-ink-soft);
}

.card b {
    display: block;
    margin: 2px 0;
    font-size: 26px;
    letter-spacing: -0.02em;
    line-height: 1.2;
}

.card em {
    color: var(--app-mute);
    font-size: 12.5px;
    font-style: normal;
}

.attention__title {
    display: flex;
    align-items: center;
    gap: 10px;
    margin: 0 0 12px;
    font-size: 20px;
    font-weight: 700;
    letter-spacing: normal;
    line-height: 1.4;
}

.attention__count {
    display: inline-grid;
    place-items: center;
    min-width: 30px;
    height: 30px;
    padding: 0 9px;
    border-radius: 99px;
    background: #fdf1e0;
    color: #c2710c;
    font-size: 17px;
    font-weight: 700;
}

.card .section__title {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin: 0 0 12px;
    padding-bottom: 6px;
    border-bottom: 2px solid var(--app-ink-soft);
    font-size: 15px;
    font-weight: 700;
}

.section__title span {
    color: var(--app-mute);
    font-weight: 600;
}

.group + .group {
    margin-top: 18px;
    padding-top: 18px;
    border-top: 2px solid var(--app-line);
}

.card .group__title {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin: 0 0 4px;
    padding: 7px 12px;
    border-left: 4px solid #c2710c;
    border-radius: 6px;
    background: #f5f6f8;
    font-size: 13.5px;
    font-weight: 700;
}

.group__title span {
    color: var(--app-mute);
    font-weight: 600;
}

.group__title .group__heading {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    color: inherit;
    font-weight: inherit;
}

.group__action {
    margin-top: 10px;
}

.more {
    display: inline-block;
    margin-top: 8px;
    color: var(--app-brand);
    font-size: 13px;
}

.list__link {
    color: inherit;
    text-decoration: none;
}

.list__link:hover {
    color: var(--app-brand);
}

.empty {
    margin: 0;
    color: var(--app-mute);
    font-size: 13px;
}

.list {
    display: flex;
    flex-direction: column;
    margin: 0;
    padding: 0;
    list-style: none;
}

.list li {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 9px 0;
    border-bottom: 1px solid var(--app-line);
}

.list li:last-child {
    border-bottom: 0;
}

.list__text {
    flex: 1;
    min-width: 0;
}

.list__text small {
    color: var(--app-mute);
    font-size: 12px;
}

.chip {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 2px 10px;
    border-radius: 99px;
    font-size: 12px;
    font-weight: 600;
}

.chip i {
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: currentColor;
}

.chip--ok {
    background: #e7f8f1;
    color: #059669;
}

.chip--warn {
    background: #fdf1e0;
    color: #c2710c;
}

.chip--bad {
    background: #fde8ee;
    color: #be123c;
}

.chip--off {
    background: #eef0f3;
    color: #5b6472;
}
</style>
