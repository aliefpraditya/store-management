<script setup>
import { computed } from 'vue';
import { Deferred, usePage } from '@inertiajs/vue3';
import ExcelExportButton from '../../../Components/ExcelExportButton.vue';
import InfoTip from '../../../Components/InfoTip.vue';
import PurchaseReportTabs from '../../../Components/PurchaseReportTabs.vue';
import ReportPeriodBar from '../../../Components/ReportPeriodBar.vue';
import { formatRupiah } from '../../../Composables/useMoneyFormat';
import StoreLayout from '../../../Layouts/StoreLayout.vue';

/** `report` is a deferred prop: the page shows at once and it fills in when the server has it, so it is only read inside a `<Deferred>`. */
defineProps({
    period: { type: Object, required: true },
    report: { type: Object, default: undefined },
    /** Whether the period asked for was longer than the report allows and was cut back from its start. */
    is_period_cut_back: { type: Boolean, required: true },
    max_days: { type: Number, required: true },
});

const page = usePage();

const exportUrl = computed(() => `${page.url.split('?')[0]}/export`);
</script>

<template>
    <StoreLayout title="Laporan Pembelian">
        <template #actions>
            <ExcelExportButton :url="exportUrl" :query="period" />
        </template>

        <PurchaseReportTabs current="suppliers" />
        <ReportPeriodBar :period="period" :is-cut-back="is_period_cut_back" :max-days="max_days" />

        <Deferred data="report">
            <template #fallback>
                <div class="kpis">
                    <q-skeleton v-for="placeholder in 5" :key="placeholder" height="86px" />
                </div>
                <q-skeleton height="200px" />
            </template>

            <p v-if="report.suppliers.length === 0" class="card empty">Belum ada nota pembelian yang dipesan pada periode ini.</p>
            <template v-else>
                <div class="kpis">
                    <div class="kpi">
                        <small>Dipesan</small>
                        <b>{{ formatRupiah(report.totals.ordered_total) }}</b>
                        <em>{{ report.totals.purchase_count }} nota</em>
                    </div>
                    <div class="kpi">
                        <small>Sudah diterima <InfoTip>Nilai barang yang diterima baik dan sudah disetujui gudang, menurut harga di nota.</InfoTip></small>
                        <b>{{ formatRupiah(report.totals.received_total) }}</b>
                    </div>
                    <div class="kpi">
                        <small>Belum datang <InfoTip>Sisa nota yang masih dipesan atau dalam perjalanan: nilai nota dikurangi yang sudah diterima.</InfoTip></small>
                        <b>{{ formatRupiah(report.totals.pending_total) }}</b>
                    </div>
                    <div class="kpi" :class="{ 'kpi--loss': Number(report.totals.shortfall_total) > 0 }">
                        <small>Rusak dan kurang <InfoTip>Nilai barang pada nota yang sudah selesai diterima tetapi tidak datang dalam kondisi baik: rusak atau kurang. Ini yang diklaim ke ekspedisi atau supplier.</InfoTip></small>
                        <b>{{ formatRupiah(report.totals.shortfall_total) }}</b>
                    </div>
                    <div class="kpi">
                        <small>Ongkir <InfoTip>Biaya ekspedisi pada nota yang sudah masuk pengiriman, menurut packing list. Ikut masuk modal barang, jadi mengurangi laba saat barangnya terjual.</InfoTip></small>
                        <b>{{ formatRupiah(report.totals.freight_total) }}</b>
                    </div>
                </div>

                <section class="card">
                    <h2>Per supplier <small>(nota dipesan terbanyak dulu)</small> <InfoTip>Nota berstatus Dipesan, Dikirim, atau Selesai menurut tanggal nota. Draft dan nota yang dibatalkan tidak dihitung.</InfoTip></h2>
                    <div class="table-scroll">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Supplier</th>
                                    <th class="table__right">Nota</th>
                                    <th class="table__right">Dipesan</th>
                                    <th class="table__right">Diterima</th>
                                    <th class="table__right">Belum datang</th>
                                    <th class="table__right">Rusak dan kurang</th>
                                    <th class="table__right">Ongkir <InfoTip>Biaya ekspedisi pada nota yang sudah masuk pengiriman, menurut packing list. Ikut masuk modal barang, jadi mengurangi laba saat barangnya terjual.</InfoTip></th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="supplier in report.suppliers" :key="supplier.supplier_id">
                                    <td>{{ supplier.supplier_name }}</td>
                                    <td class="table__right">{{ supplier.purchase_count }}</td>
                                    <td class="table__right">{{ formatRupiah(supplier.ordered_total) }}</td>
                                    <td class="table__right">{{ formatRupiah(supplier.received_total) }}</td>
                                    <td class="table__right">{{ formatRupiah(supplier.pending_total) }}</td>
                                    <td class="table__right" :class="{ table__loss: Number(supplier.shortfall_total) > 0 }">{{ formatRupiah(supplier.shortfall_total) }}</td>
                                    <td class="table__right">{{ formatRupiah(supplier.freight_total) }}</td>
                                </tr>
                            </tbody>
                            <tfoot>
                                <tr>
                                    <th>Jumlah</th>
                                    <th class="table__right">{{ report.totals.purchase_count }}</th>
                                    <th class="table__right">{{ formatRupiah(report.totals.ordered_total) }}</th>
                                    <th class="table__right">{{ formatRupiah(report.totals.received_total) }}</th>
                                    <th class="table__right">{{ formatRupiah(report.totals.pending_total) }}</th>
                                    <th class="table__right">{{ formatRupiah(report.totals.shortfall_total) }}</th>
                                    <th class="table__right">{{ formatRupiah(report.totals.freight_total) }}</th>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </section>
            </template>
        </Deferred>
    </StoreLayout>
</template>

<style scoped>
.kpis {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
    gap: 12px;
    margin-bottom: 16px;
}

.kpi {
    padding: 14px 16px;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
    background: var(--app-surface);
}

.kpi small,
.kpi b,
.kpi em {
    display: block;
}

.kpi small {
    color: var(--app-mute);
    font-size: 12px;
}

.kpi b {
    font-size: 20px;
}

.kpi em {
    color: var(--app-mute);
    font-size: 12px;
    font-style: normal;
}

.kpi--loss {
    border-color: var(--q-negative);
}

.kpi--loss b {
    color: var(--q-negative);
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
}

.card h2 small {
    color: var(--app-mute);
    font-weight: 400;
}

.empty {
    color: var(--app-mute);
}

.table-scroll {
    overflow-x: auto;
}

.table {
    width: 100%;
    border-collapse: collapse;
}

.table th,
.table td {
    padding: 8px 6px;
    border-bottom: 1px solid var(--app-line);
}

.table th {
    color: var(--app-mute);
    font-size: 12px;
    font-weight: 600;
    text-align: left;
    white-space: nowrap;
}

.table tfoot th {
    border-top: 2px solid var(--app-line);
    color: var(--app-ink);
    font-size: 13px;
}

.table .table__right {
    text-align: right;
    white-space: nowrap;
}

.table .table__loss {
    color: var(--q-negative);
}
</style>
