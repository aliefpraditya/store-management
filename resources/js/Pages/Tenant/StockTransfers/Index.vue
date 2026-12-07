<script setup>
import { ref, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import DateInput from '../../../Components/DateInput.vue';
import InfoTip from '../../../Components/InfoTip.vue';
import { stockTransferStatusChipClass } from '../../../Composables/useStockTransferStatus';
import { visitUnlessNewTab } from '../../../Composables/useVisitLink';
import StoreLayout from '../../../Layouts/StoreLayout.vue';

const props = defineProps({
    tab: { type: String, required: true },
    transfers: { type: Object, required: true },
    filters: { type: Object, required: true },
    statuses: { type: Array, required: true },
    can_request: { type: Boolean, required: true },
    /** Transfers waiting for this store: `asked_by_us` are shipments to receive, `asked_of_us` requests to prepare or send. */
    waiting_counts: { type: Object, required: true },
    create_url: { type: String, required: true },
});

const page = usePage();

const status = ref(props.filters.status);
const search = ref(props.filters.search);
const from = ref(props.filters.from ?? '');
const to = ref(props.filters.to ?? '');

const isIncoming = props.tab === 'incoming';
const dateTimeFormat = new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium', timeStyle: 'short' });

function applyFilters(extra = {}) {
    router.get(
        page.url.split('?')[0],
        { tab: props.tab, status: status.value || undefined, search: search.value || undefined, from: from.value || undefined, to: to.value || undefined, ...extra },
        { preserveState: true, replace: true, preserveScroll: true },
    );
}

function openTab(tab) {
    if (tab !== props.tab) {
        router.get(page.url.split('?')[0], { tab });
    }
}

let searchTimer;

watch(search, () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => applyFilters(), 300);
});

watch([status, from, to], () => applyFilters());
</script>

<template>
    <StoreLayout title="Transfer Antar Toko">
        <template #actions>
            <q-btn v-if="can_request" color="primary" unelevated no-caps icon="add" label="Buat Permintaan" :href="create_url" @click="visitUnlessNewTab($event, create_url)" />
        </template>

        <q-tabs :model-value="tab" dense align="left" active-color="primary" indicator-color="primary" class="tabs" @update:model-value="openTab">
            <q-tab name="mine" no-caps>
                <div class="tab-badge">
                    <span>Permintaan Saya</span>
                    <q-badge v-if="waiting_counts.asked_by_us > 0" color="negative" rounded>{{ waiting_counts.asked_by_us }}</q-badge>
                </div>
            </q-tab>
            <q-tab name="incoming" no-caps>
                <div class="tab-badge">
                    <span>Permintaan Masuk</span>
                    <q-badge v-if="waiting_counts.asked_of_us > 0" color="negative" rounded>{{ waiting_counts.asked_of_us }}</q-badge>
                </div>
            </q-tab>
        </q-tabs>

        <div v-if="!isIncoming && waiting_counts.asked_by_us > 0" class="waiting">
            <q-icon name="hourglass_top" />
            <span><b>{{ waiting_counts.asked_by_us }}</b> kiriman menunggu diterima.</span>
            <q-btn flat no-caps dense color="primary" label="Lihat" @click="status = 'sent'" />
        </div>
        <div v-else-if="isIncoming && waiting_counts.asked_of_us > 0" class="waiting">
            <q-icon name="hourglass_top" />
            <span><b>{{ waiting_counts.asked_of_us }}</b> permintaan menunggu disiapkan atau dikirim.</span>
        </div>

        <div class="filters">
            <q-input v-model="search" outlined dense clearable placeholder="Cari nomor transfer" class="filters__search">
                <template #prepend><q-icon name="search" /></template>
            </q-input>
            <q-select v-model="status" :options="[{ value: '', label: 'Semua status' }, ...statuses]" option-value="value" option-label="label" emit-value map-options outlined dense class="filters__select" />
            <DateInput v-model="from" label="Dari" outlined dense clearable class="filters__date" />
            <DateInput v-model="to" label="Sampai" outlined dense clearable class="filters__date" />
        </div>

        <div class="transfers">
            <table class="transfers__table">
                <thead>
                    <tr>
                        <th>Nomor</th>
                        <th>Dibuat</th>
                        <th>{{ isIncoming ? 'Peminta' : 'Dimintai' }}</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="transfers.data.length === 0">
                        <td colspan="4" class="transfers__empty">{{ isIncoming ? 'Belum ada permintaan masuk.' : 'Belum ada permintaan.' }}</td>
                    </tr>
                    <tr v-for="transfer in transfers.data" :key="transfer.id" class="transfers__row" @click="router.visit(transfer.show_url)">
                        <td><a :href="transfer.show_url" class="row-link" @click.stop="visitUnlessNewTab($event, transfer.show_url)"><b>{{ transfer.number }}</b></a></td>
                        <td>{{ dateTimeFormat.format(new Date(transfer.created_at)) }}</td>
                        <td>{{ isIncoming ? transfer.to_store_name : transfer.from_store_name }}</td>
                        <td class="transfers__status">
                            <span class="chip" :class="stockTransferStatusChipClass[transfer.status]">{{ transfer.status_label }}</span>
                            <span v-if="transfer.has_variance" class="chip chip--warn">Ada selisih</span>
                            <InfoTip v-if="transfer.is_interrupted">Langkah transfer ini terhenti di tengah. Buka transfernya lalu pilih Lanjutkan.</InfoTip>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div v-if="transfers.total > 0" class="pager">
            <span class="transfers__muted">{{ transfers.from }}–{{ transfers.to }} dari {{ transfers.total }} transfer</span>
            <q-pagination
                v-if="transfers.last_page > 1"
                :model-value="transfers.current_page"
                :max="transfers.last_page"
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
.tabs {
    margin-bottom: 14px;
}

.tab-badge {
    display: flex;
    align-items: center;
    gap: 8px;
}

.waiting {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: 14px;
    padding: 10px 14px;
    border: 1px solid #fcd9a8;
    border-radius: var(--app-radius);
    background: #fff7ec;
    color: #9a5b00;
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
    flex: 1 1 190px;
}

.filters__date {
    flex: 1 1 150px;
}

.transfers {
    overflow-x: auto;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
    background: var(--app-surface);
}

.transfers__table {
    width: 100%;
    border-collapse: collapse;
}

.transfers__table th {
    padding: 12px 16px;
    border-bottom: 1px solid var(--app-line);
    color: var(--app-mute);
    font-size: 12px;
    font-weight: 600;
    text-align: left;
    white-space: nowrap;
}

.transfers__table td {
    padding: 12px 16px;
    border-bottom: 1px solid var(--app-line);
    vertical-align: middle;
}

.transfers__table tr:last-child td {
    border-bottom: 0;
}

.transfers__row {
    cursor: pointer;
}

.transfers__row:hover {
    background: #fafafb;
}

.transfers__status {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
}

.transfers__muted {
    color: var(--app-mute);
    font-size: 12.5px;
}

.transfers__empty {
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
