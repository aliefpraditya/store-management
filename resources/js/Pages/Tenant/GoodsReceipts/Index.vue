<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import { goodsReceiptStatusChipClass } from '../../../Composables/useGoodsReceiptStatus';
import { visitUnlessNewTab } from '../../../Composables/useVisitLink';
import StoreLayout from '../../../Layouts/StoreLayout.vue';

const props = defineProps({
    receipts: { type: Object, required: true },
    waiting_containers: { type: Array, required: true },
    filters: { type: Object, required: true },
    statuses: { type: Array, required: true },
});

const page = usePage();

const search = ref(props.filters.search ?? '');
const statusFilter = ref(props.filters.status ?? '');

const dateFormat = new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium' });

function applyFilters(extra = {}) {
    router.get(page.url.split('?')[0], { search: search.value || undefined, status: statusFilter.value || undefined, ...extra }, { preserveState: true, replace: true, preserveScroll: true });
}

let searchTimer;

watch(search, () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => applyFilters(), 300);
});

watch(statusFilter, () => applyFilters());

/** A search typed just before leaving the page must not pull the clerk back to it. */
onBeforeUnmount(() => clearTimeout(searchTimer));

/** Containers whose expected arrival date has passed without a receipt: the ones to chase with the carrier. */
const overdueCount = computed(() => props.waiting_containers.filter((container) => container.is_overdue).length);

/** The products of a container in one line, so the clerk can tell which one is at the door. */
const productsOf = (container) => {
    const names = container.lines.map((line) => line.product_name);
    const shown = names.slice(0, 3).join(', ');

    return names.length > 3 ? `${shown}, +${names.length - 3} lainnya` : shown;
};
</script>

<template>
    <StoreLayout title="Penerimaan Gudang">
        <section class="waiting">
            <h2 class="waiting__title">Muatan menunggu diterima <span class="chip chip--warn">{{ waiting_containers.length }}</span>
                <span v-if="overdueCount > 0" class="chip chip--bad">
                    {{ overdueCount }} terlambat
                    <q-tooltip>Perkiraan tibanya sudah lewat, tapi belum ada penerimaannya.</q-tooltip>
                </span>
            </h2>
            <p v-if="waiting_containers.length === 0" class="waiting__empty">Tidak ada muatan yang menunggu. Muatan muncul di sini setelah pengirimannya berangkat.</p>
            <div v-else class="waiting__list">
                <div v-for="container in waiting_containers" :key="container.id" class="waiting__card">
                    <div class="waiting__head">
                        <b>{{ container.number }}</b>
                        <small>{{ container.shipment_number }} · {{ container.carrier_name }}<template v-if="container.vessel_name"> · {{ container.vessel_name }}</template></small>
                    </div>
                    <small class="waiting__meta">
                        <template v-if="container.departure_date">Berangkat {{ dateFormat.format(new Date(container.departure_date)) }}</template>
                        <template v-if="container.expected_arrival_date"> · tiba sekitar <span :class="{ 'waiting__late': container.is_overdue }">{{ dateFormat.format(new Date(container.expected_arrival_date)) }}</span></template>
                    </small>
                    <small class="waiting__products">{{ container.lines_count }} baris: {{ productsOf(container) }}</small>
                    <q-btn color="primary" unelevated no-caps dense icon="move_to_inbox" :label="`Terima ${container.carrier_type.load_name.toLowerCase()}`" :href="container.create_url" class="waiting__action" @click="visitUnlessNewTab($event, container.create_url)" />
                </div>
            </div>
        </section>

        <div class="filters">
            <q-input v-model="search" outlined dense clearable placeholder="Cari nomor penerimaan, kontainer, polisi, atau pengiriman" class="filters__search">
                <template #prepend><q-icon name="search" /></template>
            </q-input>
            <q-select v-model="statusFilter" :options="[{ value: '', label: 'Semua status' }, ...statuses]" option-value="value" option-label="label" emit-value map-options behavior="menu" outlined dense class="filters__select" />
        </div>

        <div class="receipts">
            <table class="receipts__table">
                <thead>
                    <tr>
                        <th>Penerimaan</th>
                        <th>Muatan</th>
                        <th>Gudang</th>
                        <th>Tanggal sampai</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="receipts.data.length === 0">
                        <td colspan="5" class="receipts__empty">Belum ada penerimaan. Pilih muatan di atas untuk mulai mengecek barangnya.</td>
                    </tr>
                    <tr v-for="receipt in receipts.data" :key="receipt.id" :class="{ 'receipts__row--cancelled': receipt.status === 'cancelled' }">
                        <td>
                            <Link :href="receipt.url" class="receipts__link">{{ receipt.number }}</Link>
                            <small>{{ receipt.shipment_number }} · {{ receipt.carrier_name }}</small>
                        </td>
                        <td>{{ receipt.container_number }}</td>
                        <td>{{ receipt.warehouse_name }}</td>
                        <td>{{ dateFormat.format(new Date(receipt.arrival_date)) }}</td>
                        <td><span class="chip" :class="goodsReceiptStatusChipClass[receipt.status]">{{ receipt.status_label }}</span></td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="receipts.total > 0" class="pager">
            <span class="receipts__muted">{{ receipts.from }}–{{ receipts.to }} dari {{ receipts.total }} penerimaan</span>
            <q-pagination v-if="receipts.last_page > 1" :model-value="receipts.current_page" :max="receipts.last_page" :max-pages="7" direction-links boundary-links color="primary" @update:model-value="applyFilters({ page: $event })" />
        </div>
    </StoreLayout>
</template>

<style scoped>
.waiting {
    margin-bottom: 20px;
}

.waiting__title {
    display: flex;
    align-items: center;
    gap: 8px;
    margin: 0 0 10px;
    font-size: 15px;
    font-weight: 700;
    letter-spacing: normal;
    line-height: 1.4;
}

.waiting__empty {
    margin: 0;
    color: var(--app-mute);
}

.waiting__list {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
    gap: 10px;
}

.waiting__card {
    display: flex;
    flex-direction: column;
    gap: 4px;
    padding: 12px 14px;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
    background: var(--app-surface);
}

.waiting__head {
    display: flex;
    flex-direction: column;
}

.waiting__card small {
    color: var(--app-mute);
    font-size: 12px;
}

.waiting__late {
    color: #be123c;
    font-weight: 600;
}

.waiting__action {
    align-self: flex-start;
    margin-top: 6px;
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
    flex: 1 1 160px;
}

.receipts {
    overflow-x: auto;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
    background: var(--app-surface);
}

.receipts__table {
    width: 100%;
    border-collapse: collapse;
}

.receipts__table th {
    padding: 12px 16px;
    border-bottom: 1px solid var(--app-line);
    color: var(--app-mute);
    font-size: 12px;
    font-weight: 600;
    text-align: left;
    white-space: nowrap;
}

.receipts__table td {
    padding: 10px 16px;
    border-bottom: 1px solid var(--app-line);
    vertical-align: middle;
}

.receipts__table td small {
    display: block;
    color: var(--app-mute);
    font-size: 12px;
}

.receipts__table tr:last-child td {
    border-bottom: 0;
}

.receipts__row--cancelled td {
    color: var(--app-mute);
}

.receipts__link {
    color: var(--app-brand);
    font-weight: 600;
    text-decoration: none;
}

.receipts__muted {
    color: var(--app-mute);
    font-size: 12.5px;
}

.receipts__empty {
    padding: 28px 16px !important;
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
</style>
