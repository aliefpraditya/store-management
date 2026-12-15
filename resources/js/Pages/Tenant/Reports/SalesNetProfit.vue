<script setup>
import { computed, ref, watch } from 'vue';
import { Deferred, router, usePage } from '@inertiajs/vue3';
import DateInput from '../../../Components/DateInput.vue';
import InfoTip from '../../../Components/InfoTip.vue';
import PeriodChange from '../../../Components/PeriodChange.vue';
import RankedBars from '../../../Components/RankedBars.vue';
import SalesReportTabs from '../../../Components/SalesReportTabs.vue';
import { formatRupiah } from '../../../Composables/useMoneyFormat';
import { formatQuantity } from '../../../Composables/useQuantityFormat';
import { urlForRange } from '../../../Composables/reportRange';
import { useProductLink } from '../../../Composables/useProductLink';
import { visitUnlessNewTab } from '../../../Composables/useVisitLink';
import StoreLayout from '../../../Layouts/StoreLayout.vue';

/**
 * `report`, `comparison` and `products` are deferred props: the page shows at once and each part fills in when the server has
 * it, so they are undefined until then. `report` is only read inside a `<Deferred>` that waits for it; `comparison` and
 * `products` fill in the parts that can come later.
 */
const props = defineProps({
    period: { type: Object, required: true },
    report: { type: Object, default: undefined },
    comparison: { type: Object, default: undefined },
    products: { type: Object, default: undefined },
    /** Whether the period asked for was longer than the report allows and was cut back from its start. */
    is_period_cut_back: { type: Boolean, required: true },
    max_days: { type: Number, required: true },
});

const page = usePage();
const { canOpenProducts, productUrl } = useProductLink();

const from = ref(props.period.from);
const to = ref(props.period.to);

const dateFormat = new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium' });
const asLocalDate = (isoDay) => new Date(`${isoDay}T00:00:00`);

/** The day of a figure as people read it, from the `Y-m-d` the server sends. */
const formatDay = (isoDay) => dateFormat.format(asLocalDate(isoDay));

const isLoss = (amount) => Number(amount) < 0;

/** The expense list is the page of the Pengeluaran menu, so the figures only link there for those who may open it. */
const canOpenExpenses = computed(() => page.props.auth.permissions.includes('expenses.manage'));

/**
 * The expense list for a stretch of days, narrowed to the expenses that count as a cost here (the voided ones do not), and
 * to one category when given.
 * @param {string} fromDay `Y-m-d`
 * @param {string} toDay `Y-m-d`
 * @param {number|null} [categoryId]
 */
const expensesUrl = (fromDay, toDay, categoryId = null) => urlForRange(page.props.store.expenses_url, fromDay, toDay, { status: 'recorded', ...(categoryId === null ? {} : { category: String(categoryId) }) });

/** A category opens the expenses of that category in the period; expenses without a category have no list of their own. */
const categoryRows = computed(() =>
    (props.report?.categories ?? []).map((category) => ({
        key: category.id ?? 'none',
        label: category.name,
        value: category.amount,
        href: canOpenExpenses.value && category.id !== null ? expensesUrl(props.period.from, props.period.to, category.id) : undefined,
    })),
);

/**
 * The steps from the receipts to the net profit, as the report adds them up: a start, what is taken off (`minus`) and the
 * result of the steps above (`total`). Dead stock loss is left out when there is none.
 */
const bridgeRows = computed(() => {
    const totals = props.report?.totals;

    if (!totals) {
        return [];
    }

    return [
        { key: 'gross_sales', kind: 'start', label: 'Penjualan kotor', amount: totals.gross_sales, tip: 'Total nota yang selesai pada periode ini, sebelum retur.' },
        { key: 'returns', kind: 'minus', label: 'Retur', amount: totals.returns_total, tip: 'Retur mengurangi penjualan, tapi modal barangnya ikut kembali ke stok. Jadi yang menekan laba hanya selisihnya, dan retur tidak dikurangkan lagi di pengeluaran.' },
        { key: 'net_sales', kind: 'total', label: 'Penjualan bersih', amount: totals.net_sales },
        { key: 'cost_of_goods', kind: 'minus', label: 'Modal barang', amount: totals.cost_of_goods, tip: 'Harga beli terakhir barang yang terjual, dikurangi modal barang yang diretur. Barang tanpa harga beli dihitung bermodal nol.' },
        ...(Number(totals.dead_stock_loss) > 0 ? [{ key: 'dead_stock_loss', kind: 'minus', label: 'Rugi dead stock', amount: totals.dead_stock_loss, tip: 'Modal barang yang dinyatakan tidak bisa dijual lagi, pada hari pemeriksaannya diposting.' }] : []),
        { key: 'gross_profit', kind: 'total', label: 'Laba kotor', amount: totals.gross_profit },
        { key: 'expenses', kind: 'minus', label: 'Pengeluaran', amount: totals.expenses_total },
        { key: 'net_profit', kind: 'total', label: 'Laba bersih', amount: totals.net_profit },
    ];
});

/** What a step is shown as: what is taken off has its minus sign, and a negative amount taken off (a cost that came back) is an addition. */
const bridgeAmount = (row) => formatRupiah(row.kind === 'minus' ? -Number(row.amount) : row.amount);

/** A day number is written under a bar for at most this many bars, so a long period does not pile them up. */
const MAX_BAR_LABELS = 31;

/**
 * The bars of the daily chart, oldest day first: each day's gross profit, expenses and net profit against the biggest of
 * them, so all stand on one scale. A day that lost money has no bar below the line, only its figure in the details.
 */
const chartDays = computed(() => {
    const days = props.report?.days ?? [];
    const largest = Math.max(...days.flatMap((day) => [Number(day.gross_profit), Number(day.expenses_total), Number(day.net_profit)]), 1);
    const heightOf = (amount) => (Number(amount) > 0 ? Math.max((Number(amount) / largest) * 100, 2) : 0);
    const labelEvery = Math.ceil(days.length / MAX_BAR_LABELS);

    return days.map((day, index) => ({
        ...day,
        grossHeight: heightOf(day.gross_profit),
        expensesHeight: heightOf(day.expenses_total),
        netHeight: heightOf(day.net_profit),
        isLabelled: index % labelEvery === 0,
        details: `${formatDay(day.date)}\nLaba kotor ${formatRupiah(day.gross_profit)}\nPengeluaran ${formatRupiah(day.expenses_total)}\nLaba bersih ${formatRupiah(day.net_profit)}`,
    }));
});

/** The newest day first, as the receipt list shows them. */
const newestDaysFirst = computed(() => [...(props.report?.days ?? [])].reverse());

/** What was sold before returns: the quantity and revenue of a product row are after them, with what came back beside it. */
const soldQuantity = (product) => Number(product.quantity) + Number(product.returned_quantity);
const soldRevenue = (product) => Number(product.revenue) + Number(product.returned_revenue);
const soldCost = (product) => Number(product.cost) + Number(product.returned_cost);

/** The products tab on the period on screen, ordered by profit: the best first, or the biggest loss first. */
const productsTabUrl = (direction) => urlForRange(page.props.store.sales_products_url, props.period.from, props.period.to, { products_sort: 'profit', products_direction: direction });

const productLists = computed(() => [
    { key: 'best', title: 'Paling untung', rows: props.products?.best ?? [], emptyText: 'Belum ada barang yang untung pada periode ini.', url: productsTabUrl('desc'), tip: null },
    { key: 'worst', title: 'Paling rugi', rows: props.products?.worst ?? [], emptyText: 'Tidak ada barang yang rugi pada periode ini.', url: productsTabUrl('asc'), tip: 'Barang yang labanya minus setelah retur. Kalau modalnya jauh di atas harga jual, cek harga beli barang itu.' },
]);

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
                    <PeriodChange :comparison="comparison" field="net_sales" />
                    <em>setelah retur</em>
                </div>
                <div class="kpi">
                    <small>Laba kotor <InfoTip>Penjualan dikurangi modal barang yang terjual, setelah retur dan rugi dead stock. Modal memakai harga beli terakhir, jadi angkanya perkiraan.</InfoTip></small>
                    <b>{{ formatRupiah(report.totals.gross_profit) }}</b>
                    <PeriodChange :comparison="comparison" field="gross_profit" />
                    <em>margin kotor {{ report.totals.gross_margin_percent }}%</em>
                    <em v-if="report.products_without_cost > 0" class="kpi__warn">
                        {{ report.products_without_cost }} barang belum punya harga beli
                        <InfoTip>Laba barang itu dihitung sama dengan penjualannya, jadi laba kotor bisa terlalu besar.</InfoTip>
                    </em>
                </div>
                <div class="kpi">
                    <small>Pengeluaran <InfoTip>Pengeluaran yang tercatat pada periode ini, dari laci kasir maupun sumber lain. Pengeluaran yang dibatalkan tidak dihitung.</InfoTip></small>
                    <b>
                        <a v-if="canOpenExpenses" :href="expensesUrl(period.from, period.to)" class="row-link" @click="visitUnlessNewTab($event, expensesUrl(period.from, period.to))">{{ formatRupiah(report.totals.expenses_total) }}</a>
                        <template v-else>{{ formatRupiah(report.totals.expenses_total) }}</template>
                    </b>
                    <PeriodChange :comparison="comparison" field="expenses_total" is-rise-bad />
                    <em>{{ report.totals.expense_count }} pengeluaran</em>
                </div>
                <div class="kpi kpi--result" :class="{ 'kpi--loss': isLoss(report.totals.net_profit) }">
                    <small>Laba bersih <InfoTip>Laba kotor dikurangi pengeluaran. Margin bersih adalah laba bersih dibagi penjualan bersih.</InfoTip></small>
                    <b>{{ formatRupiah(report.totals.net_profit) }}</b>
                    <PeriodChange :comparison="comparison" field="net_profit" />
                    <em>margin bersih {{ report.totals.net_margin_percent }}%</em>
                </div>
            </div>

            <div class="columns">
                <section class="card">
                    <h2>Dari penjualan ke laba bersih</h2>
                    <dl class="bridge">
                        <div v-for="row in bridgeRows" :key="row.key" class="bridge__row" :class="`bridge__row--${row.kind}`">
                            <dt>
                                {{ row.label }}
                                <InfoTip v-if="row.tip">{{ row.tip }}</InfoTip>
                            </dt>
                            <dd :class="{ 'bridge__loss': row.kind === 'total' && isLoss(row.amount) }">{{ bridgeAmount(row) }}</dd>
                        </div>
                    </dl>
                </section>

                <section class="card">
                    <h2>Pengeluaran per kategori</h2>
                    <RankedBars :rows="categoryRows" :format-value="formatRupiah" empty-text="Tidak ada pengeluaran pada periode ini." />
                </section>
            </div>

            <section v-if="chartDays.length > 1" class="card">
                <div class="card__head">
                    <h2>Laba per hari</h2>
                    <div class="legend">
                        <span><i class="legend__swatch legend__swatch--gross"></i>Laba kotor</span>
                        <span><i class="legend__swatch legend__swatch--expenses"></i>Pengeluaran</span>
                        <span><i class="legend__swatch legend__swatch--net"></i>Laba bersih</span>
                    </div>
                </div>
                <div class="bars">
                    <div v-for="day in chartDays" :key="day.date" class="bars__day" :title="day.details">
                        <span class="bars__track">
                            <i class="bars__gross" :style="{ height: `${day.grossHeight}%` }"></i>
                            <i class="bars__expenses" :style="{ height: `${day.expensesHeight}%` }"></i>
                            <i class="bars__net" :style="{ height: `${day.netHeight}%` }"></i>
                        </span>
                        <span class="bars__label">{{ day.isLabelled ? asLocalDate(day.date).getDate() : '' }}</span>
                    </div>
                </div>
            </section>
        </Deferred>

        <Deferred data="products">
            <template #fallback>
                <q-skeleton height="180px" class="skeleton-card" />
            </template>

            <div class="columns">
                <section v-for="list in productLists" :key="list.key" class="card">
                    <div class="card__head">
                        <h2>
                            {{ list.title }}
                            <InfoTip v-if="list.tip">{{ list.tip }}</InfoTip>
                        </h2>
                        <a :href="list.url" class="card__more" @click="visitUnlessNewTab($event, list.url)">Lihat semua</a>
                    </div>
                    <p v-if="list.rows.length === 0" class="empty">{{ list.emptyText }}</p>
                    <div v-else class="table-scroll">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Barang</th>
                                    <th class="table__right">Terjual</th>
                                    <th class="table__right">Penjualan</th>
                                    <th class="table__right">Retur <InfoTip>Uang yang dikembalikan ke pelanggan. Barangnya kembali ke stok, jadi modalnya tidak dihitung sebagai biaya. Laba = Penjualan − Retur − Modal + modal barang yang diretur.</InfoTip></th>
                                    <th class="table__right">Modal</th>
                                    <th class="table__right">Laba</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="product in list.rows" :key="product.product_id">
                                    <td>
                                        <a v-if="canOpenProducts" :href="productUrl(product.product_id)" class="row-link" @click="visitUnlessNewTab($event, productUrl(product.product_id))">{{ product.name }}</a>
                                        <template v-else>{{ product.name }}</template>
                                    </td>
                                    <td class="table__right">{{ formatQuantity(soldQuantity(product)) }} {{ product.unit }}</td>
                                    <td class="table__right">{{ formatRupiah(soldRevenue(product)) }}</td>
                                    <td class="table__right">{{ Number(product.returned_revenue) > 0 ? formatRupiah(-product.returned_revenue) : '-' }}</td>
                                    <td class="table__right">{{ formatRupiah(soldCost(product)) }}</td>
                                    <td class="table__right" :class="{ 'table__loss': isLoss(product.profit) }"><b>{{ formatRupiah(product.profit) }}</b></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>
            </div>
        </Deferred>

        <Deferred data="report">
            <template #fallback>
                <q-skeleton height="200px" class="skeleton-card" />
            </template>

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

.kpi .kpi__warn {
    margin-top: 4px;
    color: #b45309;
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

.card__head {
    display: flex;
    flex-wrap: wrap;
    align-items: baseline;
    justify-content: space-between;
    gap: 8px 16px;
    margin-bottom: 12px;
}

.card__head h2 {
    margin: 0;
}

.card__more {
    font-size: 13px;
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

.bridge {
    margin: 0;
}

.bridge__row {
    display: flex;
    justify-content: space-between;
    gap: 16px;
    padding: 7px 0;
    border-bottom: 1px solid var(--app-line);
    font-size: 14px;
}

.bridge__row dt {
    color: var(--app-ink-soft);
}

.bridge__row dd {
    margin: 0;
    white-space: nowrap;
}

.bridge__row--total {
    font-weight: 700;
}

.bridge__row--total dt {
    color: inherit;
}

.bridge__row--minus dd {
    color: var(--app-ink-soft);
}

.bridge .bridge__loss {
    color: var(--q-negative);
}

.legend {
    display: flex;
    gap: 14px;
    color: var(--app-mute);
    font-size: 12px;
}

.legend__swatch {
    display: inline-block;
    width: 10px;
    height: 10px;
    margin-right: 6px;
    border-radius: 2px;
}

.legend__swatch--gross,
.bars__gross {
    background: var(--q-primary);
}

.legend__swatch--expenses,
.bars__expenses {
    background: #eb6834;
}

.legend__swatch--net,
.bars__net {
    background: var(--q-positive);
}

.bars {
    display: flex;
    align-items: flex-end;
    gap: 6px;
    height: 170px;
}

.bars__day {
    display: flex;
    flex: 1;
    flex-direction: column;
    align-items: center;
    min-width: 0;
    height: 100%;
    border-radius: 6px;
    color: var(--app-mute);
    font-size: 11px;
}

.bars__day:hover {
    background: var(--app-brand-soft);
}

/** Holds only the bars, so every day stands on the same baseline whether or not it is labelled. */
.bars__track {
    display: flex;
    flex: 1;
    align-items: flex-end;
    justify-content: center;
    gap: 2px;
    width: 100%;
    min-height: 0;
}

.bars__track i {
    display: block;
    flex: 1;
    min-width: 0;
    max-width: 14px;
    border-radius: 4px 4px 0 0;
}

.bars__label {
    flex: none;
    height: 16px;
    line-height: 16px;
    white-space: nowrap;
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
