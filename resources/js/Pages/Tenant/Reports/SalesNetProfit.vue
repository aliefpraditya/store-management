<script setup>
import { computed } from 'vue';
import { Deferred, usePage } from '@inertiajs/vue3';
import InfoTip from '../../../Components/InfoTip.vue';
import PeriodChange from '../../../Components/PeriodChange.vue';
import RankedBars from '../../../Components/RankedBars.vue';
import ReportPeriodBar from '../../../Components/ReportPeriodBar.vue';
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
 * result of the steps above (`total`). Dead stock loss is left out when there is none, and so is the stock variance.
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
        { key: 'cost_of_goods', kind: 'minus', label: 'Modal barang', amount: totals.cost_of_goods, tip: 'Modal barang yang terjual menurut layer FIFO-nya, dikurangi modal barang yang diretur. Barang tanpa harga beli dihitung bermodal nol.' },
        ...(Number(totals.dead_stock_loss) > 0 ? [{ key: 'dead_stock_loss', kind: 'minus', label: 'Rugi dead stock', amount: totals.dead_stock_loss, tip: 'Modal barang yang dinyatakan tidak bisa dijual lagi, pada hari pemeriksaannya diposting.' }] : []),
        { key: 'gross_profit', kind: 'total', label: 'Laba kotor', amount: totals.gross_profit },
        ...(Number(totals.stock_variance_loss) !== 0 ? [{ key: 'stock_variance_loss', kind: 'minus', label: 'Selisih stok', amount: totals.stock_variance_loss, tip: 'Barang yang hilang dari hasil opname, senilai modalnya, pada hari opname diposting. Kalau stok lebih, jumlahnya menambah laba. Stok awal, penambahan stok, dan pemeriksaan retur tidak dihitung.' }] : []),
        { key: 'expenses', kind: 'minus', label: 'Pengeluaran', amount: totals.expenses_total },
        { key: 'net_profit', kind: 'total', label: 'Laba bersih', amount: totals.net_profit },
    ];
});

/** What a step is shown as: what is taken off has its minus sign, and a negative amount taken off (a cost that came back) is an addition. */
const bridgeAmount = (row) => formatRupiah(row.kind === 'minus' ? -Number(row.amount) : row.amount);

/** The newest day first, as the receipt list shows them. */
const newestDaysFirst = computed(() => [...(props.report?.days ?? [])].reverse());

/** What was sold before returns: the quantity and revenue of a product row are after them, with what came back beside it. */
const soldQuantity = (product) => Number(product.quantity) + Number(product.returned_quantity);
const soldRevenue = (product) => Number(product.revenue) + Number(product.returned_revenue);
const soldCost = (product) => Number(product.cost) + Number(product.returned_cost);

/** The products tab on the period on screen, the biggest loss first. */
const worstProductsUrl = computed(() => urlForRange(page.props.store.sales_products_url, props.period.from, props.period.to, { products_sort: 'profit', products_direction: 'asc' }));
</script>

<template>
    <StoreLayout title="Laporan Penjualan">
        <SalesReportTabs current="net-profit" />

        <ReportPeriodBar :period="period" :is-cut-back="is_period_cut_back" :max-days="max_days" />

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
                    <PeriodChange :comparison="comparison" field="net_sales" :is-range-shown="false" />
                    <em>setelah retur</em>
                </div>
                <div class="kpi">
                    <small>Laba kotor <InfoTip>Penjualan dikurangi modal barang yang terjual, setelah retur dan rugi dead stock. Modal mengikuti layer FIFO yang nilainya bisa berupa perkiraan, jadi angkanya perkiraan.</InfoTip></small>
                    <b>{{ formatRupiah(report.totals.gross_profit) }}</b>
                    <PeriodChange :comparison="comparison" field="gross_profit" :is-range-shown="false" />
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
                    <PeriodChange :comparison="comparison" field="expenses_total" is-rise-bad :is-range-shown="false" />
                    <em>{{ report.totals.expense_count }} pengeluaran</em>
                </div>
                <div class="kpi kpi--result" :class="{ 'kpi--loss': isLoss(report.totals.net_profit) }">
                    <small>Laba bersih <InfoTip>Laba kotor dikurangi selisih stok dan pengeluaran. Margin bersih adalah laba bersih dibagi penjualan bersih.</InfoTip></small>
                    <b>{{ formatRupiah(report.totals.net_profit) }}</b>
                    <PeriodChange :comparison="comparison" field="net_profit" :is-range-shown="false" />
                    <em>margin bersih {{ report.totals.net_margin_percent }}%</em>
                </div>
            </div>
            <p v-if="comparison" class="kpis-caption">▲▼ menunjukkan perubahan dibanding periode sebelumnya, {{ formatDay(comparison.from) }} – {{ formatDay(comparison.to) }}.</p>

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
        </Deferred>

        <Deferred data="products">
            <template #fallback>
                <q-skeleton height="180px" class="skeleton-card" />
            </template>

            <section class="card">
                <div class="card__head">
                    <h2>Paling rugi <InfoTip>Barang yang labanya minus setelah retur. Kalau modalnya jauh di atas harga jual, cek harga beli barang itu.</InfoTip></h2>
                    <a :href="worstProductsUrl" class="card__more" @click="visitUnlessNewTab($event, worstProductsUrl)">Lihat semua</a>
                </div>
                <p v-if="products.worst.length === 0" class="empty">Tidak ada barang yang rugi pada periode ini.</p>
                <div v-else class="table-scroll">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Barang</th>
                                <th class="table__right">Terjual</th>
                                <th class="table__right">Penjualan kotor</th>
                                <th class="table__right">Retur <InfoTip>Uang yang dikembalikan ke pelanggan. Barangnya kembali ke stok, jadi modalnya tidak dihitung sebagai biaya. Laba = Penjualan kotor − Retur − Modal + modal barang yang diretur.</InfoTip></th>
                                <th class="table__right">Modal</th>
                                <th class="table__right">Laba</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="product in products.worst" :key="product.product_id">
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
        </Deferred>

        <Deferred data="report">
            <template #fallback>
                <q-skeleton height="200px" class="skeleton-card" />
            </template>

            <section class="card">
                <h2>Per hari <InfoTip>Hanya hari yang ada penjualan, selisih stok, atau pengeluaran.</InfoTip></h2>
                <p v-if="newestDaysFirst.length === 0" class="empty">Belum ada penjualan atau pengeluaran pada periode ini.</p>
                <div v-else class="table-scroll">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Tanggal</th>
                                <th class="table__right">Penjualan bersih</th>
                                <th class="table__right">Laba kotor</th>
                                <th class="table__right">Selisih stok</th>
                                <th class="table__right">Pengeluaran</th>
                                <th class="table__right">Laba bersih</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="day in newestDaysFirst" :key="day.date">
                                <td>{{ formatDay(day.date) }}</td>
                                <td class="table__right">{{ formatRupiah(day.net_sales) }}</td>
                                <td class="table__right">{{ formatRupiah(day.gross_profit) }}</td>
                                <td class="table__right">{{ formatRupiah(day.stock_variance_loss) }}</td>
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

.kpis-caption {
    margin: -6px 0 16px;
    color: var(--app-mute);
    font-size: 12px;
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
