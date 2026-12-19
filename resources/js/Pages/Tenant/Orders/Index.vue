<script setup>
import { ref, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import DateInput from '../../../Components/DateInput.vue';
import { formatRupiah } from '../../../Composables/useMoneyFormat';
import { visitUnlessNewTab } from '../../../Composables/useVisitLink';
import StoreLayout from '../../../Layouts/StoreLayout.vue';

const props = defineProps({
    orders: { type: Object, required: true },
    filters: { type: Object, required: true },
    statuses: { type: Array, required: true },
});

const page = usePage();

const status = ref(props.filters.status ?? '');
const search = ref(props.filters.search ?? '');
const from = ref(props.filters.from ?? '');
const to = ref(props.filters.to ?? '');

const dateFormat = new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium' });

const statusChipClass = { ordered: 'chip--warn', ready: 'chip--ok', completed: 'chip--off', cancelled: 'chip--bad' };

function applyFilters(extra = {}) {
    router.get(
        page.url.split('?')[0],
        { status: status.value || undefined, search: search.value || undefined, from: from.value || undefined, to: to.value || undefined, ...extra },
        { preserveState: true, replace: true, preserveScroll: true },
    );
}

let searchTimer;

watch(search, () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => applyFilters(), 300);
});

watch([status, from, to], () => applyFilters());
</script>

<template>
    <StoreLayout title="Riwayat Inden">
        <div class="filters">
            <q-input v-model="search" outlined dense clearable placeholder="Cari nomor inden, pelanggan, telepon, atau nomor nota" class="filters__search">
                <template #prepend><q-icon name="search" /></template>
            </q-input>
            <q-select v-model="status" :options="[{ value: '', label: 'Semua status' }, ...statuses]" option-value="value" option-label="label" emit-value map-options outlined dense class="filters__select" />
            <DateInput v-model="from" label="Dari" outlined dense clearable class="filters__date" />
            <DateInput v-model="to" label="Sampai" outlined dense clearable class="filters__date" />
        </div>

        <div class="orders">
            <table class="orders__table">
                <thead>
                    <tr>
                        <th>Nomor</th>
                        <th>Tanggal</th>
                        <th>Pelanggan</th>
                        <th>Nota belanja</th>
                        <th>Nota pengambilan</th>
                        <th class="orders__right">Total</th>
                        <th class="orders__right">Sisa</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="orders.data.length === 0">
                        <td colspan="8" class="orders__empty">Belum ada inden yang cocok.</td>
                    </tr>
                    <tr v-for="order in orders.data" :key="order.id" class="orders__row" @click="router.visit(order.show_url)">
                        <td><a :href="order.show_url" class="row-link" @click.stop="visitUnlessNewTab($event, order.show_url)"><b>{{ order.number }}</b></a></td>
                        <td>{{ dateFormat.format(new Date(order.ordered_at)) }}</td>
                        <td>{{ order.customer_name }}<small class="orders__muted">{{ order.customer_phone }}</small></td>
                        <td>
                            <a v-if="order.origin_sale?.show_url" :href="order.origin_sale.show_url" class="row-link" @click.stop="visitUnlessNewTab($event, order.origin_sale.show_url)">{{ order.origin_sale.number }}</a>
                            <template v-else>{{ order.origin_sale?.number }}</template>
                        </td>
                        <td>
                            <template v-for="(sale, index) in order.collected_sales" :key="sale.number">
                                <template v-if="index > 0">, </template>
                                <a v-if="sale.show_url" :href="sale.show_url" class="row-link" @click.stop="visitUnlessNewTab($event, sale.show_url)">{{ sale.number }}</a>
                                <template v-else>{{ sale.number }}</template>
                            </template>
                        </td>
                        <td class="orders__right">{{ formatRupiah(order.total) }}</td>
                        <td class="orders__right">{{ formatRupiah(order.remaining) }}</td>
                        <td><span class="chip" :class="statusChipClass[order.status]">{{ order.status_label }}</span></td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="orders.total > 0" class="pager">
            <span class="orders__muted">{{ orders.from }}–{{ orders.to }} dari {{ orders.total }} inden</span>
            <q-pagination
                v-if="orders.last_page > 1"
                :model-value="orders.current_page"
                :max="orders.last_page"
                :max-pages="7"
                direction-links
                boundary-links
                color="primary"
                @update:model-value="applyFilters({ page: $event })"
            />
        </div>
    </StoreLayout>
</template>

<style scoped>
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
}

.filters__date {
    flex: 1 1 150px;
}

.orders {
    overflow-x: auto;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
    background: var(--app-surface);
}

.orders__table {
    width: 100%;
    border-collapse: collapse;
}

.orders__table th {
    padding: 12px 16px;
    border-bottom: 1px solid var(--app-line);
    color: var(--app-mute);
    font-size: 12px;
    font-weight: 600;
    text-align: left;
    white-space: nowrap;
}

.orders__table td {
    padding: 12px 16px;
    border-bottom: 1px solid var(--app-line);
    vertical-align: middle;
}

.orders__table tr:last-child td {
    border-bottom: 0;
}

.orders__table .orders__right {
    text-align: right;
}

.orders__row {
    cursor: pointer;
}

.orders__row:hover {
    background: #fafafb;
}

.orders__muted {
    display: block;
    color: var(--app-mute);
    font-size: 12.5px;
}

.orders__empty {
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
