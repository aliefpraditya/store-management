<script setup>
import { router, usePage } from '@inertiajs/vue3';
import InfoTip from '../../../Components/InfoTip.vue';
import { formatRupiah } from '../../../Composables/useMoneyFormat';
import { visitUnlessNewTab } from '../../../Composables/useVisitLink';
import StoreLayout from '../../../Layouts/StoreLayout.vue';

const props = defineProps({
    product: { type: Object, required: true },
    /** The price the list is about: `purchase` or `selling`. */
    type: { type: String, required: true },
    types: { type: Array, required: true },
    histories: { type: Object, required: true },
    urls: { type: Object, required: true },
});

const page = usePage();

const dateTimeFormat = new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium', timeStyle: 'short' });
const percentFormat = new Intl.NumberFormat('id-ID', { minimumFractionDigits: 1, maximumFractionDigits: 1 });

function openTab(type) {
    if (type !== props.type) {
        router.get(page.url.split('?')[0], { type });
    }
}

/** @param {string|null} changePercent signed percent as the server worked it out, null when the old price was 0 */
function changeText(changePercent) {
    if (changePercent === null) {
        return '-';
    }

    const percent = Number(changePercent);

    return `${percent > 0 ? '+' : ''}${percentFormat.format(percent)}%`;
}

function marginText(marginPercent) {
    return marginPercent === null ? '-' : `${percentFormat.format(Number(marginPercent))}%`;
}
</script>

<template>
    <StoreLayout title="Histori Harga">
        <template #back>
            <q-btn flat no-caps dense icon="arrow_back" label="Daftar Barang" class="q-ml-sm" :href="urls.index" @click="visitUnlessNewTab($event, urls.index)" />
        </template>

        <template #actions>
            <q-btn flat no-caps color="primary" icon="edit" label="Edit Barang" :href="urls.edit" @click="visitUnlessNewTab($event, urls.edit)" />
        </template>

        <article class="ph">
            <header class="ph__head">
                <b>{{ product.name }}</b>
                <small>{{ [product.sku, product.brand, product.category].filter(Boolean).join(' · ') }}</small>
            </header>

            <table class="ph__table">
                <thead>
                    <tr>
                        <th>Satuan</th>
                        <th class="ph__right">Harga beli</th>
                        <th class="ph__right">Harga jual</th>
                        <th class="ph__right">
                            Untung
                            <InfoTip>Bagian harga jual yang menjadi untung: (harga jual - harga beli) / harga jual.</InfoTip>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="unit in product.units" :key="unit.id">
                        <td>{{ unit.unit_code }}</td>
                        <td class="ph__right">{{ formatRupiah(unit.cost_price) }}</td>
                        <td class="ph__right">{{ formatRupiah(unit.selling_price) }}</td>
                        <td class="ph__right">{{ marginText(unit.margin_percent) }}</td>
                    </tr>
                </tbody>
            </table>
        </article>

        <article class="ph">
            <q-tabs :model-value="type" dense align="left" active-color="primary" indicator-color="primary" class="ph__tabs" @update:model-value="openTab">
                <q-tab v-for="tab in types" :key="tab.value" :name="tab.value" no-caps :label="tab.label" />
            </q-tabs>

            <table class="ph__table">
                <thead>
                    <tr>
                        <th>Tanggal</th>
                        <th>Satuan</th>
                        <th class="ph__right">Lama</th>
                        <th class="ph__right">Baru</th>
                        <th class="ph__right">Ubah</th>
                        <th>Sumber</th>
                        <th>
                            Oleh
                            <InfoTip>Perubahan sebelum histori ini ada diambil dari jejak audit. Harga awal sebuah barang baru tidak dihitung sebagai perubahan.</InfoTip>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="histories.data.length === 0">
                        <td colspan="7" class="ph__empty">Belum ada perubahan {{ type === 'purchase' ? 'harga beli' : 'harga jual' }}.</td>
                    </tr>
                    <tr v-for="history in histories.data" :key="history.id">
                        <td>{{ dateTimeFormat.format(new Date(history.created_at)) }}</td>
                        <td>{{ history.unit_code ?? product.base_unit }}</td>
                        <td class="ph__right">{{ formatRupiah(history.old_value) }}</td>
                        <td class="ph__right"><b>{{ formatRupiah(history.new_value) }}</b></td>
                        <td class="ph__right" :class="{ 'ph__up': Number(history.change_percent) > 0, 'ph__down': Number(history.change_percent) < 0 }">{{ changeText(history.change_percent) }}</td>
                        <td>
                            {{ history.source_label }}
                            <small v-if="history.note" class="ph__muted">{{ history.note }}</small>
                        </td>
                        <td>{{ history.user_name ?? '-' }}</td>
                    </tr>
                </tbody>
            </table>

            <div v-if="histories.last_page > 1" class="ph__pager">
                <span class="ph__muted">{{ histories.from }}–{{ histories.to }} dari {{ histories.total }} perubahan</span>
                <q-pagination
                    :model-value="histories.current_page"
                    :max="histories.last_page"
                    :max-pages="7"
                    direction-links
                    boundary-links
                    color="primary"
                    @update:model-value="router.get(page.url.split('?')[0], { type, page: $event })"
                />
            </div>
        </article>
    </StoreLayout>
</template>

<style scoped>
.ph {
    max-width: 1100px;
    margin-bottom: 16px;
    padding: 20px;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
    background: var(--app-surface);
}

.ph__head {
    margin-bottom: 14px;
}

.ph__head b,
.ph__head small {
    display: block;
}

.ph__head b {
    font-size: 17px;
}

.ph__head small {
    color: var(--app-mute);
    font-size: 12.5px;
}

.ph__tabs {
    margin-bottom: 8px;
}

.ph__table {
    width: 100%;
    border-collapse: collapse;
}

.ph__table th {
    padding: 8px 8px 8px 0;
    border-bottom: 1px solid var(--app-line);
    color: var(--app-mute);
    font-size: 12px;
    font-weight: 600;
    text-align: left;
    white-space: nowrap;
}

.ph__table td {
    padding: 9px 8px 9px 0;
    border-bottom: 1px solid var(--app-line);
    vertical-align: top;
}

.ph__table .ph__right {
    text-align: right;
    white-space: nowrap;
}

.ph__up {
    color: var(--q-positive);
}

.ph__down {
    color: var(--q-negative);
}

.ph__empty {
    padding: 24px 0 !important;
    color: var(--app-mute);
    text-align: center;
}

.ph__muted {
    color: var(--app-mute);
    font-size: 12.5px;
}

.ph__table small {
    display: block;
}

.ph__pager {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    margin-top: 14px;
}
</style>
