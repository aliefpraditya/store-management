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

        <PurchaseReportTabs current="receiving" />
        <ReportPeriodBar :period="period" :is-cut-back="is_period_cut_back" :max-days="max_days" />

        <Deferred data="report">
            <template #fallback>
                <div class="kpis">
                    <q-skeleton v-for="placeholder in 4" :key="placeholder" height="86px" />
                </div>
                <q-skeleton height="200px" />
            </template>

            <p v-if="report.suppliers.length === 0" class="card empty">Belum ada penerimaan gudang yang disetujui pada periode ini.</p>
            <template v-else>
                <div class="kpis">
                    <div class="kpi">
                        <small>Modal barang masuk <InfoTip>Nilai barang yang diterima baik (menurut harga di nota) ditambah ongkos ekspedisinya.</InfoTip></small>
                        <b>{{ formatRupiah(report.totals.cost_total) }}</b>
                        <em>{{ report.totals.receipt_count }} penerimaan</em>
                    </div>
                    <div class="kpi">
                        <small>Nilai barang</small>
                        <b>{{ formatRupiah(report.totals.goods_total) }}</b>
                    </div>
                    <div class="kpi">
                        <small>Ongkos ekspedisi <InfoTip>Biaya ekspedisi yang dibebankan pada barang yang diterima baik, yang ikut menjadi modal barang.</InfoTip></small>
                        <b>{{ formatRupiah(report.totals.freight_total) }}</b>
                    </div>
                    <div class="kpi" :class="{ 'kpi--loss': Number(report.totals.damaged_total) > 0 }">
                        <small>Barang rusak <InfoTip>Nilai barang yang tiba rusak, menurut harga di nota. Tidak masuk stok jual dan tidak masuk modal di atas.</InfoTip></small>
                        <b>{{ formatRupiah(report.totals.damaged_total) }}</b>
                    </div>
                </div>

                <section class="card">
                    <h2>Per supplier <small>(modal terbesar dulu)</small> <InfoTip>Penerimaan yang disetujui menurut tanggal barang tiba. Satu penerimaan (satu kontainer) bisa memuat barang beberapa supplier dan dihitung sekali untuk tiap supplier, tetapi hanya sekali pada jumlahnya.</InfoTip></h2>
                    <div class="table-scroll">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Supplier</th>
                                    <th class="table__right">Penerimaan</th>
                                    <th class="table__right">Nilai barang</th>
                                    <th class="table__right">Ongkos ekspedisi</th>
                                    <th class="table__right">Modal</th>
                                    <th class="table__right">Barang rusak</th>
                                    <th class="table__right">Klaim ekspedisi</th>
                                    <th class="table__right">Klaim supplier</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="supplier in report.suppliers" :key="supplier.supplier_id">
                                    <td>{{ supplier.supplier_name }}</td>
                                    <td class="table__right">{{ supplier.receipt_count }}</td>
                                    <td class="table__right">{{ formatRupiah(supplier.goods_total) }}</td>
                                    <td class="table__right">{{ formatRupiah(supplier.freight_total) }}</td>
                                    <td class="table__right"><b>{{ formatRupiah(supplier.cost_total) }}</b></td>
                                    <td class="table__right" :class="{ table__loss: Number(supplier.damaged_total) > 0 }">{{ formatRupiah(supplier.damaged_total) }}</td>
                                    <td class="table__right">{{ formatRupiah(supplier.carrier_refund_total) }}</td>
                                    <td class="table__right">{{ formatRupiah(supplier.supplier_refund_total) }}</td>
                                </tr>
                            </tbody>
                            <tfoot>
                                <tr>
                                    <th>Jumlah</th>
                                    <th class="table__right">{{ report.totals.receipt_count }}</th>
                                    <th class="table__right">{{ formatRupiah(report.totals.goods_total) }}</th>
                                    <th class="table__right">{{ formatRupiah(report.totals.freight_total) }}</th>
                                    <th class="table__right">{{ formatRupiah(report.totals.cost_total) }}</th>
                                    <th class="table__right">{{ formatRupiah(report.totals.damaged_total) }}</th>
                                    <th class="table__right">{{ formatRupiah(report.totals.carrier_refund_total) }}</th>
                                    <th class="table__right">{{ formatRupiah(report.totals.supplier_refund_total) }}</th>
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
