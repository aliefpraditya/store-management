<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { Deferred, router, usePage } from '@inertiajs/vue3';
import DateInput from '../../../Components/DateInput.vue';
import ExcelExportButton from '../../../Components/ExcelExportButton.vue';
import InfoTip from '../../../Components/InfoTip.vue';
import SearchableSelect from '../../../Components/SearchableSelect.vue';
import StockReportTabs from '../../../Components/StockReportTabs.vue';
import { formatRupiah } from '../../../Composables/useMoneyFormat';
import { formatQuantity } from '../../../Composables/useQuantityFormat';
import { visitUnlessNewTab } from '../../../Composables/useVisitLink';
import StoreLayout from '../../../Layouts/StoreLayout.vue';

/**
 * `summary` and `products` are deferred props, each in a group of its own: the page shows at once and each part fills in when
 * the server has it, so they are undefined until then and only read inside a `<Deferred>` that waits for them.
 */
const props = defineProps({
    /** What the table is narrowed to, and the day the worth is shown as of (`as_of`, null for now), as the address holds it. */
    filters: { type: Object, required: true },
    /** The day the first layer came in (`YYYY-MM-DD`); only sent when a past day is asked for. */
    first_layer_on: { type: String, default: null },
    summary: { type: Object, default: undefined },
    products: { type: Object, default: undefined },
    /** The conditions the table can be narrowed to, `{value, label}`. */
    filter_options: { type: Array, required: true },
    categories: { type: Array, required: true },
    per_page_options: { type: Array, required: true },
});

const page = usePage();

const exportUrl = computed(() => `${page.url.split('?')[0]}/export`);

const search = ref(props.filters.search);
const category = ref(props.filters.category);
const filter = ref(props.filters.filter);
const asOf = ref(props.filters.as_of ?? '');
const productsCard = ref(null);

/**
 * A day as people read it, from the `YYYY-MM-DD` the address holds.
 * @param {string} day
 */
const readableDay = (day) => new Date(`${day}T00:00:00`).toLocaleDateString('id-ID', { day: 'numeric', month: 'long', year: 'numeric' });

/** Whether the day asked for is before the first layer, so the stock then reads as worth nothing only on paper. */
const isBeforeLayers = computed(() => Boolean(props.filters.as_of && props.first_layer_on && props.filters.as_of < props.first_layer_on));

/**
 * The link to the layers of one product, keeping the day the table is shown as of.
 * @param {string} layersUrl
 */
const layersLink = (layersUrl) => (props.filters.as_of ? `${layersUrl}?as_of=${props.filters.as_of}` : layersUrl);

const filterOptions = [{ label: 'Semua barang', value: '' }, ...props.filter_options];

/**
 * What the screen is showing, as the address holds it, so a table that is turned does not undo the filters and the page comes
 * back as it was when it is reloaded. Only what has arrived is there.
 * @param {Record<string, string|number|undefined>} change What of the query changes.
 */
function currentQuery(change = {}) {
    return {
        search: search.value || undefined,
        category: category.value || undefined,
        filter: filter.value || undefined,
        as_of: asOf.value || undefined,
        products_page: props.products?.current_page,
        products_per_page: props.products?.per_page,
        products_sort: props.products?.sort,
        products_direction: props.products?.direction,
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

/** Narrowing the table starts it from its first page; `filters` is asked for as well so the address and the fields agree. */
const applyFilters = () => reloadParts(['products', 'filters'], { products_page: undefined });

let searchTimer;

watch(search, () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(applyFilters, 300);
});

watch([category, filter], applyFilters);

/** A new day changes every figure of the page, so all of it is asked for again, starting the table from its first page. */
watch(asOf, () => reloadParts(['summary', 'products', 'filters', 'first_layer_on'], { products_page: undefined }));

/** A search typed just before leaving the page must not pull the admin back to it. */
onBeforeUnmount(() => clearTimeout(searchTimer));

/**
 * A card that counts a condition narrows the table to it, and a second click on the same card lifts the narrowing. The table
 * is below the cards, so the page takes the reader to it.
 * @param {string} condition
 */
function toggleFilter(condition) {
    filter.value = filter.value === condition ? '' : condition;
    productsCard.value?.scrollIntoView({ behavior: 'smooth', block: 'start' });
}

/**
 * Ordering by the column the table is already in turns its direction; a new column starts with names and the oldest layer
 * first and figures biggest first. The order is the server's, so it holds across pages, and the table starts from its first page.
 * @param {string} column
 */
function sortProductsBy(column) {
    const isSameColumn = props.products?.sort === column;
    const isAscendingFirst = column === 'name' || column === 'oldest_entered_at';
    const direction = isSameColumn ? (props.products.direction === 'desc' ? 'asc' : 'desc') : isAscendingFirst ? 'asc' : 'desc';

    reloadParts(['products'], { products_page: 1, products_sort: column, products_direction: direction });
}

const sortIcon = (column) => (props.products?.sort === column ? (props.products.direction === 'desc' ? 'arrow_downward' : 'arrow_upward') : 'unfold_more');
const sortState = (column) => (props.products?.sort === column ? (props.products.direction === 'desc' ? 'descending' : 'ascending') : 'none');

const showProductsPage = (productsPage) => reloadParts(['products'], { products_page: productsPage });
const changeProductsPerPage = (perPage) => reloadParts(['products'], { products_page: 1, products_per_page: perPage });

const dayFormat = new Intl.DateTimeFormat('id-ID', { day: 'numeric', month: 'short', year: 'numeric' });

/** @param {string|null} enteredAt */
const dayOf = (enteredAt) => (enteredAt === null ? '-' : dayFormat.format(new Date(enteredAt)));
</script>

<template>
    <StoreLayout title="Laporan Stok">
        <template #actions>
            <ExcelExportButton :url="exportUrl" :query="currentQuery()" />
        </template>

        <StockReportTabs current="valuation" />

        <section class="card as-of">
            <DateInput v-model="asOf" label="Nilai per tanggal" outlined dense clearable class="as-of__date" />
            <p v-if="filters.as_of" class="as-of__note">
                Nilai akhir hari <b>{{ readableDay(filters.as_of) }}</b>, dihitung ulang dari pengambilan dan pengembalian tiap layer.
                <InfoTip>Tiap layer mengingat jumlah awalnya dan semua barang yang keluar atau kembali beserta waktunya, jadi sisanya pada hari itu bisa dihitung ulang. Stok pembanding diambil dari catatan pergerakan stok pada hari yang sama.</InfoTip>
            </p>
            <p v-else class="as-of__note">Kosongkan untuk melihat nilai sekarang.</p>
            <p v-if="isBeforeLayers" class="as-of__warn">Layer baru ada sejak {{ readableDay(first_layer_on) }}, jadi sebelum itu nilainya tampil 0 dan belum bisa dipercaya.</p>
        </section>

        <Deferred data="summary">
            <template #fallback>
                <div class="kpis">
                    <q-skeleton v-for="placeholder in 4" :key="placeholder" height="86px" />
                </div>
            </template>

            <div class="kpis">
                <div class="kpi">
                    <small>
                        Nilai persediaan
                        <InfoTip>Isi semua layer yang masih ada, masing-masing sisa × modal per satuan dasar (harga beli + ongkos kirim). Ini modal barang yang ada di rak, bukan harga beli terakhir.</InfoTip>
                    </small>
                    <b>{{ formatRupiah(summary.total_value) }}</b>
                    <em>{{ summary.products_count }} barang · {{ summary.layers_count }} layer</em>
                </div>
                <div class="kpi">
                    <small>Harga beli</small>
                    <b>{{ formatRupiah(summary.purchase_value) }}</b>
                    <em>bagian dari nilai persediaan</em>
                </div>
                <div class="kpi">
                    <small>Ongkos kirim</small>
                    <b>{{ formatRupiah(summary.freight_value) }}</b>
                    <em>bagian dari nilai persediaan</em>
                </div>
                <button type="button" class="kpi kpi--link" :class="{ 'kpi--on': filter === 'estimated' }" @click="toggleFilter('estimated')">
                    <small>
                        Modal estimasi
                        <InfoTip>Barang yang modalnya tidak dibaca dari pembelian: stok awal atau selisih lebih dari opname. Modalnya memakai harga beli terakhir, jadi hanya perkiraan.</InfoTip>
                    </small>
                    <b>{{ formatRupiah(summary.estimated_value) }}</b>
                    <em>bagian dari nilai persediaan</em>
                </button>
                <button type="button" class="kpi kpi--link" :class="{ 'kpi--on': filter === 'mismatched', 'kpi--alert': summary.mismatched_products_count > 0 }" @click="toggleFilter('mismatched')">
                    <small>
                        Layer tidak cocok
                        <InfoTip>Barang yang jumlah di layernya tidak sama dengan stoknya di salah satu gudang. Nilai barang itu salah sebesar selisihnya; buka barangnya untuk melihat gudang mana.</InfoTip>
                    </small>
                    <b>{{ summary.mismatched_products_count }}</b>
                    <em>barang</em>
                </button>
            </div>

            <section class="card">
                <h2>Nilai menurut gudang</h2>
                <dl class="rows">
                    <div><dt>Stok jual</dt><dd>{{ formatRupiah(summary.sellable_value) }}</dd></div>
                    <div><dt>Dead stock</dt><dd>{{ formatRupiah(summary.dead_stock_value) }}</dd></div>
                    <div><dt>Retur menunggu diperiksa</dt><dd>{{ formatRupiah(summary.returns_value) }}</dd></div>
                </dl>
            </section>
        </Deferred>

        <section ref="productsCard" class="card">
            <h2>Nilai per barang</h2>

            <div class="filters">
                <q-input v-model="search" outlined dense clearable placeholder="Cari nama atau SKU" class="filters__search">
                    <template #prepend><q-icon name="search" /></template>
                </q-input>
                <SearchableSelect v-model="category" :options="[{ id: null, name: 'Semua kategori' }, ...categories]" dense class="filters__select" aria-label="Kategori" />
                <q-select v-model="filter" :options="filterOptions" option-value="value" option-label="label" emit-value map-options outlined dense class="filters__select" aria-label="Kondisi" />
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
                                            <button type="button" class="table__sort" @click="sortProductsBy('name')">Barang<q-icon :name="sortIcon('name')" size="14px" /></button>
                                        </th>
                                        <th class="table__right" :aria-sort="sortState('layer_quantity')">
                                            <button type="button" class="table__sort" @click="sortProductsBy('layer_quantity')">Isi layer<q-icon :name="sortIcon('layer_quantity')" size="14px" /></button>
                                        </th>
                                        <th class="table__right">Modal rata-rata</th>
                                        <th class="table__right" :aria-sort="sortState('layer_value')">
                                            <button type="button" class="table__sort" @click="sortProductsBy('layer_value')">Nilai<q-icon :name="sortIcon('layer_value')" size="14px" /></button>
                                        </th>
                                        <th :aria-sort="sortState('oldest_entered_at')">
                                            <button type="button" class="table__sort" @click="sortProductsBy('oldest_entered_at')">Layer tertua<q-icon :name="sortIcon('oldest_entered_at')" size="14px" /></button>
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-if="products.data.length === 0">
                                        <td colspan="5" class="table__empty">Tidak ada barang yang cocok.</td>
                                    </tr>
                                    <tr v-for="product in products.data" :key="product.id">
                                        <td>
                                            <a :href="layersLink(product.layers_url)" class="row-link" @click="visitUnlessNewTab($event, layersLink(product.layers_url))"><b>{{ product.name }}</b></a>
                                            <span v-if="!product.is_active" class="chip chip--off table__chip">Nonaktif</span>
                                            <small class="table__muted">{{ [product.sku, product.category].filter(Boolean).join(' · ') }}</small>
                                        </td>
                                        <td class="table__right">
                                            {{ formatQuantity(product.layer_quantity) }} {{ product.base_unit }}
                                            <small v-if="product.has_mismatch" class="table__warn">stok {{ formatQuantity(product.stock_quantity) }}</small>
                                        </td>
                                        <td class="table__right">{{ formatRupiah(product.average_cost) }}</td>
                                        <td class="table__right">
                                            <b>{{ formatRupiah(product.layer_value) }}</b>
                                            <small v-if="product.is_cost_estimated" class="table__warn">sebagian estimasi</small>
                                        </td>
                                        <td>{{ dayOf(product.oldest_entered_at) }}</td>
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
                                    @update:model-value="changeProductsPerPage"
                                />
                                <q-pagination
                                    v-if="products.last_page > 1"
                                    :model-value="products.current_page"
                                    :max="products.last_page"
                                    :max-pages="7"
                                    direction-links
                                    boundary-links
                                    color="primary"
                                    @update:model-value="showProductsPage"
                                />
                            </div>
                        </div>
                    </div>
                </template>
            </Deferred>
        </section>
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
    color: inherit;
    font: inherit;
    text-align: left;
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

.kpi--link {
    cursor: pointer;
    transition: border-color 0.15s;
}

.kpi--link:hover,
.kpi--on {
    border-color: var(--q-primary);
}

.kpi--on {
    background: var(--app-brand-soft);
}

.kpi--alert b {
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

.as-of {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px 16px;
}

.as-of__date {
    width: 200px;
}

.as-of__note,
.as-of__warn {
    margin: 0;
    color: var(--app-mute);
    font-size: 12px;
}

.as-of__warn {
    flex-basis: 100%;
    color: #b45309;
}

.rows {
    display: flex;
    flex-direction: column;
    gap: 6px;
    margin: 0;
    max-width: 420px;
}

.rows div {
    display: flex;
    justify-content: space-between;
    color: var(--app-ink-soft);
}

.rows dd {
    margin: 0;
    color: var(--app-ink);
    font-weight: 600;
}

.filters {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-bottom: 14px;
}

.filters__search {
    flex: 2 1 260px;
}

.filters__select {
    flex: 1 1 170px;
    min-width: 170px;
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

.table td .row-link b {
    display: inline;
}

.table .table__right {
    text-align: right;
    white-space: nowrap;
}

.table .table__chip {
    display: inline-block;
    margin-left: 8px;
}

.table .table__muted {
    color: var(--app-mute);
    font-size: 12px;
}

.table .table__warn {
    color: #b45309;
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
</style>
