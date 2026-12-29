<script setup>
import { onBeforeUnmount, ref, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { formatStock } from '../../../Composables/useQuantityFormat';
import { visitUnlessNewTab } from '../../../Composables/useVisitLink';
import StoreLayout from '../../../Layouts/StoreLayout.vue';

const props = defineProps({
    /** The other stores that can be looked into. */
    stores: { type: Array, required: true },
    filters: { type: Object, required: true },
    /** A page of the chosen store's items; null when there is no other store or it could not be read. */
    products: { type: Object, default: null },
    error_message: { type: String, default: null },
    urls: { type: Object, required: true },
});

const page = usePage();
const store = ref(props.filters.store);
const search = ref(props.filters.search);

const priceFormat = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 2 });

/** @param {number} productId */
const copyUrl = (productId) => `${props.urls.create}?from_store=${props.filters.store}&from_product=${productId}`;

function applyFilters(extraParams = {}) {
    router.get(page.url.split('?')[0], { store: store.value, search: search.value || undefined, ...extraParams }, { preserveState: true, replace: true, preserveScroll: true });
}

let searchTimer;

watch(search, () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => applyFilters(), 300);
});

watch(store, () => applyFilters());

onBeforeUnmount(() => clearTimeout(searchTimer));
</script>

<template>
    <StoreLayout title="Barang Toko Lain">
        <template #actions>
            <q-btn flat no-caps dense icon="arrow_back" label="Daftar Barang" :href="urls.index" @click="visitUnlessNewTab($event, urls.index)" />
        </template>

        <p v-if="stores.length === 0" class="other__muted">Belum ada toko lain.</p>

        <template v-else>
            <div class="other__filters">
                <q-select v-model="store" :options="stores" option-value="id" option-label="name" emit-value map-options outlined dense label="Toko" class="other__store" />
                <q-input v-model="search" outlined dense clearable placeholder="Cari nama atau SKU" class="other__search">
                    <template #prepend><q-icon name="search" /></template>
                </q-input>
            </div>

            <q-banner v-if="error_message" rounded class="bg-red-1 text-negative">{{ error_message }}</q-banner>

            <template v-if="products">
                <div class="other__list">
                    <table class="other__table">
                        <thead>
                            <tr>
                                <th>SKU</th>
                                <th>Nama</th>
                                <th>Kategori</th>
                                <th>Merek</th>
                                <th class="other__right">Stok</th>
                                <th class="other__right">Modal</th>
                                <th class="other__right">Harga jual</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="products.data.length === 0">
                                <td colspan="8" class="other__empty">Belum ada barang yang cocok.</td>
                            </tr>
                            <tr v-for="product in products.data" :key="product.id">
                                <td class="other__nowrap">{{ product.sku }}</td>
                                <td>
                                    <b>{{ product.name }}</b>
                                    <span v-if="product.is_existing" class="chip chip--warn">Sudah ada</span>
                                </td>
                                <td>{{ product.category }}</td>
                                <td>{{ product.brand ?? '—' }}</td>
                                <td class="other__right">{{ formatStock(product.stock, product.unit_options, product.base_unit, product.intact_packs) }}</td>
                                <td class="other__right">
                                    <div v-for="unit in product.unit_options" :key="unit.id">{{ unit.code }} {{ priceFormat.format(unit.cost_price) }}</div>
                                </td>
                                <td class="other__right">
                                    <div v-for="unit in product.unit_options" :key="unit.id">{{ unit.code }} {{ unit.selling_price === null ? '—' : priceFormat.format(unit.selling_price) }}</div>
                                </td>
                                <td class="other__right">
                                    <q-btn flat dense no-caps color="primary" icon="content_copy" label="Salin" :href="copyUrl(product.id)" @click="visitUnlessNewTab($event, copyUrl(product.id))" />
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <div v-if="products.total > 0" class="other__pager">
                    <span class="other__muted">{{ products.from }}–{{ products.to }} dari {{ products.total }} barang</span>
                    <q-pagination v-if="products.last_page > 1" :model-value="products.current_page" :max="products.last_page" :max-pages="7" direction-links boundary-links color="primary" @update:model-value="applyFilters({ page: $event })" />
                </div>
            </template>
        </template>
    </StoreLayout>
</template>

<style scoped>
.other__filters {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-bottom: 14px;
}

.other__store {
    flex: 1 1 220px;
}

.other__search {
    flex: 2 1 260px;
}

.other__list {
    overflow-x: auto;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
    background: var(--app-surface);
}

.other__table {
    width: 100%;
    border-collapse: collapse;
}

.other__table th,
.other__table td {
    padding: 12px 16px;
    border-bottom: 1px solid var(--app-line);
    text-align: left;
    vertical-align: middle;
}

.other__table th {
    color: var(--app-mute);
    font-size: 12px;
    font-weight: 600;
    white-space: nowrap;
}

.other__table tr:last-child td {
    border-bottom: 0;
}

.other__table td b {
    display: block;
}

.other__table .other__right {
    text-align: right;
    white-space: nowrap;
}

.other__nowrap {
    white-space: nowrap;
}

.other__muted {
    color: var(--app-mute);
    font-size: 12px;
}

.other__empty {
    color: var(--app-mute);
    text-align: center !important;
}

.other__pager {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    margin-top: 14px;
}
</style>
