<script setup>
import { computed } from 'vue';
import { Deferred, usePage } from '@inertiajs/vue3';
import ExcelExportButton from '../../../Components/ExcelExportButton.vue';
import InfoTip from '../../../Components/InfoTip.vue';
import RankedBars from '../../../Components/RankedBars.vue';
import ReportPeriodBar from '../../../Components/ReportPeriodBar.vue';
import { formatRupiah } from '../../../Composables/useMoneyFormat';
import StoreLayout from '../../../Layouts/StoreLayout.vue';

/**
 * `summary` and `largest` are deferred props, each in a group of its own: the page shows at once and they fill in when the
 * server has them, so they are undefined until then and only read inside a `<Deferred>` that waits for them.
 */
const props = defineProps({
    period: { type: Object, required: true },
    summary: { type: Object, default: undefined },
    largest: { type: Array, default: undefined },
    /** Whether the period asked for was longer than the report allows and was cut back from its start. */
    is_period_cut_back: { type: Boolean, required: true },
    max_days: { type: Number, required: true },
});

const page = usePage();

const exportUrl = computed(() => `${page.url.split('?')[0]}/export`);

const dateFormat = new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium' });

/** The day of an expense as people read it, from the `Y-m-d` the server sends. */
const formatDay = (isoDay) => dateFormat.format(new Date(`${isoDay}T00:00:00`));

const categoryRows = computed(() => (props.summary?.categories ?? []).map((category) => ({ key: category.id ?? 'none', label: category.name, value: category.amount })));
</script>

<template>
    <StoreLayout title="Laporan Pengeluaran">
        <template #actions>
            <ExcelExportButton :url="exportUrl" :query="period" />
        </template>

        <ReportPeriodBar :period="period" :is-cut-back="is_period_cut_back" :max-days="max_days" />

        <Deferred data="summary">
            <template #fallback>
                <div class="kpis">
                    <q-skeleton v-for="placeholder in 4" :key="placeholder" height="86px" />
                </div>
                <q-skeleton height="200px" class="skeleton-card" />
            </template>

            <p v-if="summary.totals.expense_count === 0" class="card empty">
                Belum ada pengeluaran pada periode ini.
                <template v-if="summary.totals.voided_count > 0">{{ summary.totals.voided_count }} pengeluaran dibatalkan ({{ formatRupiah(summary.totals.voided_total) }}).</template>
            </p>
            <template v-else>
                <div class="kpis">
                    <div class="kpi">
                        <small>Total pengeluaran</small>
                        <b>{{ formatRupiah(summary.totals.total) }}</b>
                        <em>{{ summary.totals.expense_count }} catatan, rata-rata {{ formatRupiah(summary.totals.average) }}</em>
                    </div>
                    <div class="kpi">
                        <small>Dari laci kasir <InfoTip>Pengeluaran yang diambil dari laci kasir sebuah shift, sehingga mengurangi uang tunai yang seharusnya ada di laci.</InfoTip></small>
                        <b>{{ formatRupiah(summary.totals.drawer_total) }}</b>
                    </div>
                    <div class="kpi">
                        <small>Dari sumber lain <InfoTip>Pengeluaran yang dibayar dari luar laci kasir, jadi tidak memengaruhi kas shift.</InfoTip></small>
                        <b>{{ formatRupiah(summary.totals.other_total) }}</b>
                    </div>
                    <div class="kpi">
                        <small>Dibatalkan <InfoTip>Pengeluaran yang dibatalkan tidak dihitung dalam laporan ini; angkanya ditampilkan di sini saja.</InfoTip></small>
                        <b>{{ summary.totals.voided_count }}</b>
                        <em>{{ formatRupiah(summary.totals.voided_total) }}</em>
                    </div>
                </div>

                <section class="card">
                    <h2>Per kategori <small>(terbesar dulu)</small></h2>
                    <RankedBars :rows="categoryRows" :format-value="formatRupiah" empty-text="Tidak ada pengeluaran pada periode ini." />
                    <div class="table-scroll">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Kategori</th>
                                    <th class="table__right">Catatan</th>
                                    <th class="table__right">Laci kasir</th>
                                    <th class="table__right">Sumber lain</th>
                                    <th class="table__right">Pengeluaran</th>
                                    <th class="table__right">Porsi</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="category in summary.categories" :key="category.id ?? 'none'">
                                    <td>{{ category.name }}</td>
                                    <td class="table__right">{{ category.expense_count }}</td>
                                    <td class="table__right">{{ formatRupiah(category.drawer_amount) }}</td>
                                    <td class="table__right">{{ formatRupiah(category.other_amount) }}</td>
                                    <td class="table__right"><b>{{ formatRupiah(category.amount) }}</b></td>
                                    <td class="table__right">{{ category.share_percent }}%</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <div class="pair">
                    <section class="card">
                        <h2>Per hari <small>(hari yang ada pengeluaran)</small></h2>
                        <div class="table-scroll table-scroll--tall">
                            <table class="table">
                                <thead>
                                    <tr>
                                        <th>Tanggal</th>
                                        <th class="table__right">Catatan</th>
                                        <th class="table__right">Pengeluaran</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="day in summary.days" :key="day.date">
                                        <td>{{ formatDay(day.date) }}</td>
                                        <td class="table__right">{{ day.expense_count }}</td>
                                        <td class="table__right">{{ formatRupiah(day.amount) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </section>

                    <section class="card">
                        <h2>Pengeluaran terbesar</h2>
                        <Deferred data="largest">
                            <template #fallback>
                                <q-skeleton height="160px" />
                            </template>

                            <div class="table-scroll table-scroll--tall">
                                <table class="table">
                                    <thead>
                                        <tr>
                                            <th>Pengeluaran</th>
                                            <th>Kategori</th>
                                            <th class="table__right">Jumlah</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr v-for="expense in largest" :key="expense.id">
                                            <td>
                                                <b>{{ expense.description }}</b>
                                                <div class="table__muted">{{ formatDay(expense.business_date) }} · {{ expense.number }}<template v-if="expense.paid_to"> · {{ expense.paid_to }}</template></div>
                                            </td>
                                            <td>{{ expense.category_name }}<div class="table__muted">{{ expense.source_label }}</div></td>
                                            <td class="table__right"><b>{{ formatRupiah(expense.amount) }}</b></td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </Deferred>
                    </section>
                </div>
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

.skeleton-card {
    margin-bottom: 16px;
}

.pair {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(340px, 1fr));
    gap: 16px;
}

.table-scroll {
    margin-top: 12px;
    overflow-x: auto;
}

.pair .table-scroll {
    margin-top: 0;
}

.table-scroll--tall {
    max-height: 420px;
    overflow-y: auto;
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

.table .table__right {
    text-align: right;
    white-space: nowrap;
}

.table__muted {
    color: var(--app-mute);
    font-size: 12px;
}
</style>
