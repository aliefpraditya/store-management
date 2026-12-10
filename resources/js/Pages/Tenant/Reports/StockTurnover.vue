<script setup>
import { computed, ref, watch } from 'vue';
import { Deferred, router, usePage } from '@inertiajs/vue3';
import InfoTip from '../../../Components/InfoTip.vue';
import SearchableSelect from '../../../Components/SearchableSelect.vue';
import StockReportTabs from '../../../Components/StockReportTabs.vue';
import { describeDays } from '../../../Composables/useDaysLabel';
import { formatRupiah } from '../../../Composables/useMoneyFormat';
import { formatQuantity, formatStock } from '../../../Composables/useQuantityFormat';
import StoreLayout from '../../../Layouts/StoreLayout.vue';

/**
 * `summary` and `products` are deferred props, each in a group of its own: the page shows at once and each part fills
 * in when the server has it, so they are undefined until then and only read inside a `<Deferred>` that waits for them.
 */
const props = defineProps({
    /** What the report is worked out with and narrowed to, as the address holds it. */
    filters: { type: Object, required: true },
    summary: { type: Object, default: undefined },
    products: { type: Object, default: undefined },
    /** How many days of sales the turnover can be read from. */
    period_options: { type: Array, required: true },
    categories: { type: Array, required: true },
    /** The page sizes the table offers. */
    per_page_options: { type: Array, required: true },
});

const page = usePage();

const period = ref(props.filters.period);
const category = ref(props.filters.category);

const periodOptions = [...props.period_options].sort((first, second) => first - second).map((option) => ({ label: describeDays(option), value: option }));
const dateFormat = new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium' });

/**
 * What the screen is showing, as the address holds it, so the page comes back as it was when it is reloaded.
 * @param {Record<string, string|number|undefined>} change What of the query changes.
 */
function currentQuery(change = {}) {
    return {
        period: period.value,
        category: category.value || undefined,
        page: props.products?.current_page,
        per_page: props.products?.per_page,
        sort: props.products?.sort,
        direction: props.products?.direction,
        ...change,
    };
}

/**
 * Asks the server for the named parts only, so the rest of the report is not worked out again.
 * @param {string[]} only
 * @param {Record<string, string|number|undefined>} change
 */
function reloadParts(only, change) {
    router.get(page.url.split('?')[0], currentQuery(change), { only, preserveState: true, replace: true, preserveScroll: true });
}

/** The period changes what sold, so the cards and the table both ask again; `filters` as well so the address and the fields agree. */
watch(period, () => reloadParts(['summary', 'products', 'filters'], { page: undefined }));

watch(category, () => reloadParts(['products', 'filters'], { page: undefined }));

/**
 * Ordering by the column the table is already in turns its direction; a new column starts with names A to Z (and the soonest
 * to run out first) and figures biggest first. The order is the server's, so it holds across pages, and the table starts from
 * its first page.
 * @param {string} column
 */
function sortBy(column) {
    const isSameColumn = props.products?.sort === column;
    const startsAscending = column === 'name' || column === 'days_left';
    const direction = isSameColumn ? (props.products.direction === 'desc' ? 'asc' : 'desc') : startsAscending ? 'asc' : 'desc';

    reloadParts(['products'], { page: 1, sort: column, direction });
}

const sortIcon = (column) => (props.products?.sort === column ? (props.products.direction === 'desc' ? 'arrow_downward' : 'arrow_upward') : 'unfold_more');
const sortState = (column) => (props.products?.sort === column ? (props.products.direction === 'desc' ? 'descending' : 'ascending') : 'none');

const showPage = (productsPage) => reloadParts(['products'], { page: productsPage });
const changePerPage = (perPage) => reloadParts(['products'], { page: 1, per_page: perPage });

/** The day of a sale as people read it, from the `Y-m-d` the server sends. */
const formatDay = (isoDay) => dateFormat.format(new Date(`${isoDay}T00:00:00`));

/** Whether the sales on record cover fewer days than the period, so a low turnover may only mean "not sold yet". */
const isHistoryShort = computed(() => props.summary.history_days === null || props.summary.history_days < props.filters.period);

/**
 * How long the stock lasts, for a reader: out of stock, no way to tell (nothing sold in the period), the days, or the years
 * once it is a year or more.
 * @param {string|null} daysLeft
 */
function describeDaysLeft(daysLeft) {
    if (daysLeft === null) {
        return '—';
    }

    const days = Number(daysLeft);

    if (days === 0) {
        return 'Habis';
    }

    return days >= 365 ? `${formatQuantity(Math.round((days / 365) * 10) / 10)} tahun` : `${formatQuantity(days)} hari`;
}
</script>

<template>
    <StoreLayout title="Laporan Stok">
        <StockReportTabs current="turnover" />

        <div class="period">
            <span class="period__label">Penjualan dalam</span>
            <q-btn-toggle v-model="period" :options="periodOptions" no-caps unelevated dense toggle-color="primary" color="grey-3" text-color="grey-8" />
        </div>

        <Deferred data="summary">
            <template #fallback>
                <div class="kpis">
                    <q-skeleton v-for="placeholder in 3" :key="placeholder" height="86px" />
                </div>
            </template>

            <p v-if="isHistoryShort" class="history-notice" role="status">
                <template v-if="summary.first_sale_on">
                    Penjualan baru tercatat sejak {{ formatDay(summary.first_sale_on) }} ({{ summary.history_days }} hari), jadi perputaran {{ describeDays(filters.period) }} belum bisa dipastikan.
                </template>
                <template v-else>Belum ada penjualan tercatat, jadi belum ada perputaran yang bisa dihitung.</template>
            </p>

            <div class="kpis">
                <div class="kpi">
                    <small>
                        Perputaran stok
                        <InfoTip>Harga pokok barang yang terjual dalam periode dibagi nilai stok jual sekarang. Angka 3 berarti stok setara tiga kali habis terjual dalam periode itu.</InfoTip>
                    </small>
                    <b>{{ summary.turnover === null ? '—' : `${formatQuantity(summary.turnover)}×` }}</b>
                    <em>dalam {{ describeDays(filters.period) }}</em>
                </div>
                <div class="kpi">
                    <small>Barang terjual</small>
                    <b>{{ summary.moving_count }}</b>
                    <em>dari {{ summary.products_count }} barang aktif yang berstok atau terjual</em>
                </div>
                <div class="kpi">
                    <small>Nilai stok jual</small>
                    <b>{{ formatRupiah(summary.stock_value) }}</b>
                    <em>stok sekarang × harga beli terakhir</em>
                </div>
            </div>
        </Deferred>

        <section class="card">
            <h2>Perputaran per barang</h2>

            <div class="filters">
                <SearchableSelect v-model="category" :options="[{ id: null, name: 'Semua kategori' }, ...categories]" dense class="filters__select" aria-label="Kategori" />
            </div>

            <Deferred data="products">
                <template #fallback>
                    <q-skeleton height="300px" />
                </template>

                <template #default="{ reloading }">
                    <div :class="{ 'is-reloading': reloading }">
                        <div class="table-scroll">
                            <table class="table">
                                <thead>
                                    <tr>
                                        <th :aria-sort="sortState('name')">
                                            <button type="button" class="table__sort" @click="sortBy('name')">Barang<q-icon :name="sortIcon('name')" size="14px" /></button>
                                        </th>
                                        <th class="table__right" :aria-sort="sortState('sold_quantity')">
                                            <button type="button" class="table__sort" @click="sortBy('sold_quantity')">Terjual {{ describeDays(filters.period) }}<q-icon :name="sortIcon('sold_quantity')" size="14px" /></button>
                                        </th>
                                        <th class="table__right" :aria-sort="sortState('sellable_stock')">
                                            <button type="button" class="table__sort" @click="sortBy('sellable_stock')">Stok jual<q-icon :name="sortIcon('sellable_stock')" size="14px" /></button>
                                        </th>
                                        <th class="table__right" :aria-sort="sortState('turnover')">
                                            <button type="button" class="table__sort" @click="sortBy('turnover')">Perputaran<q-icon :name="sortIcon('turnover')" size="14px" /></button>
                                            <InfoTip>Jumlah terjual dibagi stok sekarang. Kosong kalau stoknya habis.</InfoTip>
                                        </th>
                                        <th class="table__right" :aria-sort="sortState('days_left')">
                                            <button type="button" class="table__sort" @click="sortBy('days_left')">Cukup untuk<q-icon :name="sortIcon('days_left')" size="14px" /></button>
                                            <InfoTip>Berapa lama stok sekarang bertahan kalau terjualnya secepat dalam periode ini. Kosong kalau tidak ada yang terjual.</InfoTip>
                                        </th>
                                        <th class="table__right" :aria-sort="sortState('stock_value')">
                                            <button type="button" class="table__sort" @click="sortBy('stock_value')">Nilai stok<q-icon :name="sortIcon('stock_value')" size="14px" /></button>
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-if="products.data.length === 0">
                                        <td colspan="6" class="table__empty">Belum ada barang yang berstok atau terjual.</td>
                                    </tr>
                                    <tr v-for="product in products.data" :key="product.id">
                                        <td>
                                            <b>
                                                {{ product.name }}
                                                <span v-if="product.is_damaged_goods" class="chip chip--warn table__chip">DG</span>
                                            </b>
                                            <small class="table__muted">{{ [product.sku, product.category, product.brand].filter(Boolean).join(' · ') }}</small>
                                        </td>
                                        <td class="table__right">
                                            <template v-if="Number(product.sold_quantity) > 0">{{ formatStock(product.sold_quantity, product.units, product.base_unit, null) }}</template>
                                            <span v-else class="table__muted">tidak terjual</span>
                                        </td>
                                        <td class="table__right">{{ formatStock(product.sellable_stock, product.units, product.base_unit, null) }}</td>
                                        <td class="table__right">
                                            <template v-if="product.turnover !== null"><b>{{ formatQuantity(product.turnover) }}×</b></template>
                                            <span v-else class="table__muted">—</span>
                                        </td>
                                        <td class="table__right">{{ describeDaysLeft(product.days_left) }}</td>
                                        <td class="table__right">{{ formatRupiah(product.stock_value) }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                        <div v-if="products.total > 0" class="pager">
                            <span class="pager__range">{{ products.from }}–{{ products.to }} dari {{ products.total }} barang</span>
                            <div class="pager__controls">
                                <q-select
                                    :model-value="products.per_page"
                                    :options="per_page_options"
                                    outlined
                                    dense
                                    behavior="menu"
                                    :option-label="(option) => `${option} per halaman`"
                                    class="pager__per-page"
                                    aria-label="Jumlah barang per halaman"
                                    @update:model-value="changePerPage"
                                />
                                <q-pagination
                                    v-if="products.last_page > 1"
                                    :model-value="products.current_page"
                                    :max="products.last_page"
                                    :max-pages="7"
                                    direction-links
                                    boundary-links
                                    color="primary"
                                    @update:model-value="showPage"
                                />
                            </div>
                        </div>
                    </div>
                </template>
            </Deferred>
            <p class="note">Hanya barang aktif. Yang dihitung terjual hanya nota selesai; retur belum dikurangkan.</p>
        </section>
    </StoreLayout>
</template>

<style scoped>
.period {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 8px 12px;
    margin-bottom: 16px;
}

.period__label {
    color: var(--app-mute);
    font-size: 13px;
}

.history-notice {
    margin: 0 0 12px;
    padding: 10px 14px;
    border: 1px solid #fcd34d;
    border-radius: var(--app-radius);
    background: #fffbeb;
    color: #92400e;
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
    font-size: 22px;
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

.filters {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-bottom: 14px;
}

.filters__select {
    flex: 1 1 200px;
    max-width: 320px;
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

.table__sort {
    display: inline-flex;
    align-items: center;
    gap: 2px;
    padding: 0;
    border: 0;
    background: none;
    color: inherit;
    cursor: pointer;
    font: inherit;
    white-space: nowrap;
}

.table__sort:hover {
    color: var(--app-ink);
}

.table td {
    padding: 8px 6px;
    border-bottom: 1px solid var(--app-line);
    vertical-align: middle;
}

.table td b,
.table td small {
    display: block;
}

.table .table__right {
    text-align: right;
    white-space: nowrap;
}

.table td b .table__chip {
    display: inline-block;
    margin-left: 8px;
}

.table .table__muted {
    color: var(--app-mute);
    font-size: 12px;
}

.table .table__empty {
    padding: 28px 6px;
    color: var(--app-mute);
    text-align: center;
}

.pager {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    margin-top: 14px;
}

.pager__controls {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
}

.pager__per-page {
    min-width: 150px;
}

.pager__range {
    color: var(--app-mute);
    font-size: 12px;
}

.is-reloading {
    opacity: 0.5;
    transition: opacity 0.15s;
}

.note {
    margin: 8px 0 0;
    color: var(--app-mute);
    font-size: 12px;
}
</style>
