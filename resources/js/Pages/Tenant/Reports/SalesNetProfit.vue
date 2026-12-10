<script setup>
import { computed, ref, watch } from 'vue';
import { Deferred, router, usePage } from '@inertiajs/vue3';
import DateInput from '../../../Components/DateInput.vue';
import InfoTip from '../../../Components/InfoTip.vue';
import RankedBars from '../../../Components/RankedBars.vue';
import SalesReportTabs from '../../../Components/SalesReportTabs.vue';
import { formatRupiah } from '../../../Composables/useMoneyFormat';
import { urlForRange } from '../../../Composables/reportRange';
import { visitUnlessNewTab } from '../../../Composables/useVisitLink';
import StoreLayout from '../../../Layouts/StoreLayout.vue';

/**
 * `report` is a deferred prop: the page shows at once and the figures fill in when the server has them, so it is undefined
 * until then and only read inside a `<Deferred>` that waits for it.
 */
const props = defineProps({
    period: { type: Object, required: true },
    report: { type: Object, default: undefined },
    /** Whether the period asked for was longer than the report allows and was cut back from its start. */
    is_period_cut_back: { type: Boolean, required: true },
    max_days: { type: Number, required: true },
});

const page = usePage();

const from = ref(props.period.from);
const to = ref(props.period.to);

const dateFormat = new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium' });

/** The day of a figure as people read it, from the `Y-m-d` the server sends. */
const formatDay = (isoDay) => dateFormat.format(new Date(`${isoDay}T00:00:00`));

const isLoss = (amount) => Number(amount) < 0;

/** The expense list is the page of the Pengeluaran menu, so the figures only link there for those who may open it. */
const canOpenExpenses = computed(() => page.props.auth.permissions.includes('expenses.manage'));

/**
 * The expense list for a stretch of days, narrowed to the expenses that count as a cost here (the voided ones do not).
 * @param {string} fromDay `Y-m-d`
 * @param {string} toDay `Y-m-d`
 */
const expensesUrl = (fromDay, toDay) => urlForRange(page.props.store.expenses_url, fromDay, toDay, { status: 'recorded' });

const categoryRows = computed(() => (props.report?.categories ?? []).map((category) => ({ key: category.id ?? 'none', label: category.name, value: category.amount })));

/** The newest day first, as the receipt list shows them. */
const newestDaysFirst = computed(() => [...(props.report?.days ?? [])].reverse());

/**
 * Asks for the period typed. Skipped when it is the period on screen already, which is also what the server answers when it
 * swapped the dates or cut the period back and the fields were set to that answer.
 */
function applyPeriod() {
    if (from.value && to.value && (from.value !== props.period.from || to.value !== props.period.to)) {
        router.get(page.url.split('?')[0], { from: from.value, to: to.value }, { preserveState: true, replace: true, preserveScroll: true });
    }
}

watch([from, to], applyPeriod);

watch(
    () => [props.period.from, props.period.to],
    ([periodFrom, periodTo]) => {
        from.value = periodFrom;
        to.value = periodTo;
    },
);
</script>

<template>
    <StoreLayout title="Laporan Penjualan">
        <SalesReportTabs current="net-profit" />

        <div class="period">
            <DateInput v-model="from" label="Dari" outlined dense :error="!from" error-message="Wajib diisi" class="period__date" />
            <DateInput v-model="to" label="Sampai" outlined dense :error="!to" error-message="Wajib diisi" class="period__date" />
        </div>
        <p v-if="is_period_cut_back" class="notice">Periode terlalu panjang, jadi laporan hanya memuat {{ max_days }} hari terakhir sampai tanggal akhir. Pilih periode yang lebih pendek untuk melihat yang lebih awal.</p>

        <Deferred data="report">
            <template #fallback>
                <div class="kpis">
                    <q-skeleton v-for="placeholder in 4" :key="placeholder" height="86px" />
                </div>
                <q-skeleton height="240px" class="skeleton-card" />
            </template>

            <div class="kpis">
                <div class="kpi">
                    <small>Penjualan bersih</small>
                    <b>{{ formatRupiah(report.totals.net_sales) }}</b>
                    <em>setelah retur</em>
                </div>
                <div class="kpi">
                    <small>Laba kotor <InfoTip>Penjualan dikurangi modal barang yang terjual, setelah retur dan rugi dead stock. Modal memakai harga beli terakhir, jadi angkanya perkiraan.</InfoTip></small>
                    <b>{{ formatRupiah(report.totals.gross_profit) }}</b>
                </div>
                <div class="kpi">
                    <small>Pengeluaran <InfoTip>Pengeluaran yang tercatat pada periode ini, dari laci kasir maupun sumber lain. Pengeluaran yang dibatalkan tidak dihitung.</InfoTip></small>
                    <b>
                        <a v-if="canOpenExpenses" :href="expensesUrl(period.from, period.to)" class="row-link" @click="visitUnlessNewTab($event, expensesUrl(period.from, period.to))">{{ formatRupiah(report.totals.expenses_total) }}</a>
                        <template v-else>{{ formatRupiah(report.totals.expenses_total) }}</template>
                    </b>
                    <em>{{ report.totals.expense_count }} pengeluaran</em>
                </div>
                <div class="kpi kpi--result" :class="{ 'kpi--loss': isLoss(report.totals.net_profit) }">
                    <small>Laba bersih <InfoTip>Laba kotor dikurangi pengeluaran. Margin bersih adalah laba bersih dibagi penjualan bersih.</InfoTip></small>
                    <b>{{ formatRupiah(report.totals.net_profit) }}</b>
                    <em>margin bersih {{ report.totals.net_margin_percent }}%</em>
                </div>
            </div>

            <div class="columns">
                <section class="card">
                    <h2>Pengeluaran per kategori</h2>
                    <RankedBars :rows="categoryRows" :format-value="formatRupiah" empty-text="Tidak ada pengeluaran pada periode ini." />
                </section>

                <section class="card">
                    <h2>Per hari <small>(hari yang ada penjualan atau pengeluaran)</small></h2>
                    <p v-if="newestDaysFirst.length === 0" class="empty">Belum ada penjualan atau pengeluaran pada periode ini.</p>
                    <div v-else class="table-scroll">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Tanggal</th>
                                    <th class="table__right">Penjualan</th>
                                    <th class="table__right">Laba kotor</th>
                                    <th class="table__right">Pengeluaran</th>
                                    <th class="table__right">Laba bersih</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="day in newestDaysFirst" :key="day.date">
                                    <td>{{ formatDay(day.date) }}</td>
                                    <td class="table__right">{{ formatRupiah(day.net_sales) }}</td>
                                    <td class="table__right">{{ formatRupiah(day.gross_profit) }}</td>
                                    <td class="table__right">
                                        <a v-if="canOpenExpenses && Number(day.expenses_total) > 0" :href="expensesUrl(day.date, day.date)" class="row-link" @click="visitUnlessNewTab($event, expensesUrl(day.date, day.date))">{{ formatRupiah(day.expenses_total) }}</a>
                                        <template v-else>{{ formatRupiah(day.expenses_total) }}</template>
                                    </td>
                                    <td class="table__right" :class="{ 'table__loss': isLoss(day.net_profit) }"><b>{{ formatRupiah(day.net_profit) }}</b></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>
            </div>
        </Deferred>
    </StoreLayout>
</template>

<style scoped>
.period {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-bottom: 14px;
}

.period__date {
    width: 170px;
}

.notice {
    margin: 0 0 14px;
    padding: 10px 12px;
    border-radius: 8px;
    background: #fff8e6;
    font-size: 13px;
}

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

/** A figure that opens the list behind it is told apart from plain text by its colour. */
.kpi .row-link,
.table .row-link {
    color: var(--q-primary);
}

.kpi--result {
    border-color: var(--q-positive);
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

.skeleton-card {
    margin-bottom: 16px;
}

.columns {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(380px, 1fr));
    gap: 16px;
    align-items: start;
}

.table-scroll {
    overflow-x: auto;
}

.table {
    width: 100%;
    border-collapse: collapse;
}

.table th {
    padding: 8px 6px;
    border-bottom: 1px solid var(--app-line);
    color: var(--app-mute);
    font-size: 12px;
    font-weight: 600;
    text-align: left;
    white-space: nowrap;
}

.table td {
    padding: 8px 6px;
    border-bottom: 1px solid var(--app-line);
}

.table .table__right {
    text-align: right;
    white-space: nowrap;
}

.table .table__loss {
    color: var(--q-negative);
}

.empty {
    margin: 0;
    color: var(--app-mute);
}
</style>