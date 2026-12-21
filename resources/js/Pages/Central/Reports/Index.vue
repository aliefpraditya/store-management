<script setup>
import { Deferred } from '@inertiajs/vue3';
import ExcelExportButton from '../../../Components/ExcelExportButton.vue';
import InfoTip from '../../../Components/InfoTip.vue';
import ReportPeriodBar from '../../../Components/ReportPeriodBar.vue';
import { formatRupiah } from '../../../Composables/useMoneyFormat';
import { visitUnlessNewTab } from '../../../Composables/useVisitLink';
import CentralLayout from '../../../Layouts/CentralLayout.vue';

/** `report` is a deferred prop: the page shows at once and it fills in when the stores have answered, so it is only read inside a `<Deferred>`. */
defineProps({
    period: { type: Object, required: true },
    report: { type: Object, default: undefined },
    /** Whether the period asked for was longer than the report allows and was cut back from its start. */
    is_period_cut_back: { type: Boolean, required: true },
    max_days: { type: Number, required: true },
    export_url: { type: String, required: true },
});
</script>

<template>
    <CentralLayout title="Laporan Gabungan">
        <template #actions>
            <ExcelExportButton :url="export_url" :query="period" />
        </template>

        <ReportPeriodBar :period="period" :is-cut-back="is_period_cut_back" :max-days="max_days" />

        <Deferred data="report">
            <template #fallback>
                <div class="kpis">
                    <q-skeleton v-for="placeholder in 4" :key="placeholder" height="86px" />
                </div>
                <q-skeleton height="200px" />
            </template>

            <p v-if="report.stores.length === 0" class="card empty">Belum ada toko yang aktif.</p>
            <template v-else>
                <p v-if="report.unreachable_count > 0" class="warning">
                    <q-icon name="warning_amber" size="18px" />
                    {{ report.unreachable_count }} toko tidak bisa dihubungi, jadi angkanya tidak ikut dijumlahkan.
                </p>

                <div class="kpis">
                    <div class="kpi">
                        <small>Penjualan bersih <InfoTip>Penjualan nota selesai dikurangi retur yang disetujui, per hari bisnis, dijumlahkan dari semua toko.</InfoTip></small>
                        <b>{{ formatRupiah(report.totals.net_total) }}</b>
                        <em>{{ report.totals.receipt_count }} nota</em>
                    </div>
                    <div class="kpi">
                        <small>Laba kotor <InfoTip>Perkiraan, karena modal barang mengikuti layer FIFO yang nilainya bisa berupa perkiraan. Angkanya sama dengan laporan penjualan tiap toko.</InfoTip></small>
                        <b>{{ formatRupiah(report.totals.gross_profit) }}</b>
                        <em>margin {{ report.margin_percent }}%</em>
                    </div>
                    <div class="kpi">
                        <small>Selisih stok <InfoTip>Barang yang hilang (atau lebih) dari hasil opname, senilai modalnya. Mengurangi laba bersih, tidak laba kotor. Tanda minus berarti stok lebih.</InfoTip></small>
                        <b>{{ formatRupiah(report.totals.stock_variance_loss) }}</b>
                    </div>
                    <div class="kpi">
                        <small>Pengeluaran</small>
                        <b>{{ formatRupiah(report.totals.expenses_total) }}</b>
                    </div>
                    <div class="kpi">
                        <small>Laba bersih</small>
                        <b>{{ formatRupiah(report.totals.net_profit) }}</b>
                    </div>
                </div>

                <section class="card">
                    <h2>Per toko <small>(nama toko membuka laporan penjualannya)</small></h2>
                    <div class="table-scroll">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Toko</th>
                                    <th class="table__right">Penjualan kotor</th>
                                    <th class="table__right">Retur</th>
                                    <th class="table__right">Penjualan bersih</th>
                                    <th class="table__right">Nota</th>
                                    <th class="table__right">Laba kotor</th>
                                    <th class="table__right">Selisih stok</th>
                                    <th class="table__right">Pengeluaran</th>
                                    <th class="table__right">Laba bersih</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="store in report.stores" :key="store.id">
                                    <td>
                                        <a :href="store.sales_report_url" class="table__link" @click="visitUnlessNewTab($event, store.sales_report_url)">{{ store.name }}</a>
                                        <q-badge v-if="!store.is_active" color="grey-6" label="Nonaktif" class="table__badge" />
                                    </td>
                                    <template v-if="store.figures">
                                        <td class="table__right">{{ formatRupiah(store.figures.gross_total) }}</td>
                                        <td class="table__right">{{ formatRupiah(store.figures.returns_total) }}</td>
                                        <td class="table__right"><b>{{ formatRupiah(store.figures.net_total) }}</b></td>
                                        <td class="table__right">{{ store.figures.receipt_count }}</td>
                                        <td class="table__right">{{ formatRupiah(store.figures.gross_profit) }}</td>
                                        <td class="table__right">{{ formatRupiah(store.figures.stock_variance_loss) }}</td>
                                        <td class="table__right">{{ formatRupiah(store.figures.expenses_total) }}</td>
                                        <td class="table__right" :class="{ table__loss: Number(store.figures.net_profit) < 0 }"><b>{{ formatRupiah(store.figures.net_profit) }}</b></td>
                                    </template>
                                    <td v-else colspan="8" class="table__loss">Database toko tidak bisa dihubungi.</td>
                                </tr>
                            </tbody>
                            <tfoot>
                                <tr>
                                    <th>Jumlah</th>
                                    <th class="table__right">{{ formatRupiah(report.totals.gross_total) }}</th>
                                    <th class="table__right">{{ formatRupiah(report.totals.returns_total) }}</th>
                                    <th class="table__right">{{ formatRupiah(report.totals.net_total) }}</th>
                                    <th class="table__right">{{ report.totals.receipt_count }}</th>
                                    <th class="table__right">{{ formatRupiah(report.totals.gross_profit) }}</th>
                                    <th class="table__right">{{ formatRupiah(report.totals.stock_variance_loss) }}</th>
                                    <th class="table__right">{{ formatRupiah(report.totals.expenses_total) }}</th>
                                    <th class="table__right">{{ formatRupiah(report.totals.net_profit) }}</th>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </section>
            </template>
        </Deferred>
    </CentralLayout>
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

.warning {
    display: flex;
    align-items: center;
    gap: 8px;
    margin: 0 0 14px;
    padding: 10px 12px;
    border-radius: 8px;
    background: #fff8e6;
    font-size: 13px;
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

.table__link {
    color: var(--q-primary);
    font-weight: 600;
    text-decoration: none;
}

.table__link:hover {
    text-decoration: underline;
}

.table__badge {
    margin-left: 8px;
}
</style>
