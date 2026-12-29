<script setup>
import { router, usePage } from '@inertiajs/vue3';
import InfoTip from '../../../Components/InfoTip.vue';
import { dateTimeFormat } from '../../../Composables/dateTimeFormats';
import { formatRupiah } from '../../../Composables/useMoneyFormat';
import { formatQuantity } from '../../../Composables/useQuantityFormat';
import { visitUnlessNewTab } from '../../../Composables/useVisitLink';
import StoreLayout from '../../../Layouts/StoreLayout.vue';

const props = defineProps({
    /** The item with what its layers come to and, per warehouse, the stock against the layers. */
    product: { type: Object, required: true },
    layers: { type: Object, required: true },
    /** Whether layers that have been used up are listed too. */
    is_including_used_up: { type: Boolean, required: true },
    /** The past day the layers are shown as they stood on (`YYYY-MM-DD`), or null for now. */
    as_of: { type: String, default: null },
    urls: { type: Object, required: true },
});

const page = usePage();

const unitText = (quantity) => `${formatQuantity(quantity)} ${props.product.base_unit}`;

const toggleUsedUp = (isIncluded) => router.get(page.url.split('?')[0], { include_used_up: isIncluded ? 1 : undefined, as_of: props.as_of ?? undefined });

/**
 * A day as people read it, from the `YYYY-MM-DD` the address holds.
 * @param {string} day
 */
const readableDay = (day) => new Date(`${day}T00:00:00`).toLocaleDateString('id-ID', { day: 'numeric', month: 'long', year: 'numeric' });
</script>

<template>
    <StoreLayout title="Layer Stok">
        <template #back>
            <q-btn flat no-caps dense icon="arrow_back" label="Nilai Stok" class="q-ml-sm" :href="urls.valuation" @click="visitUnlessNewTab($event, urls.valuation)" />
        </template>

        <article class="sl">
            <header class="sl__head">
                <b>{{ product.name }}</b>
                <small>{{ [product.sku, product.brand, product.category].filter(Boolean).join(' · ') }}</small>
                <small v-if="as_of" class="sl__asof">Posisi akhir hari {{ readableDay(as_of) }}</small>
            </header>

            <dl class="sl__figures">
                <div><dt>Isi layer</dt><dd>{{ unitText(product.layer_quantity) }}</dd></div>
                <div><dt>Nilai</dt><dd>{{ formatRupiah(product.layer_value) }}</dd></div>
                <div><dt>Modal rata-rata</dt><dd>{{ formatRupiah(product.average_cost) }} / {{ product.base_unit }}</dd></div>
                <div v-if="Number(product.estimated_value) > 0"><dt>Modal estimasi</dt><dd>{{ formatRupiah(product.estimated_value) }}</dd></div>
            </dl>

            <table v-if="product.warehouses.length > 0" class="sl__table">
                <thead>
                    <tr>
                        <th>
                            Gudang
                            <InfoTip>Jumlah di layer seharusnya sama dengan stok. Kalau berbeda, nilai barang ini salah sebesar selisihnya; stok bisa diluruskan lewat opname.</InfoTip>
                        </th>
                        <th class="sl__right">Stok</th>
                        <th class="sl__right">Isi layer</th>
                        <th class="sl__right">Nilai</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="warehouse in product.warehouses" :key="warehouse.id">
                        <td>
                            {{ warehouse.name }}
                            <span v-if="warehouse.is_mismatch" class="chip chip--bad sl__chip">Tidak cocok</span>
                        </td>
                        <td class="sl__right">{{ unitText(warehouse.stock_quantity) }}</td>
                        <td class="sl__right" :class="{ 'sl__warn': warehouse.is_mismatch }">{{ unitText(warehouse.layer_quantity) }}</td>
                        <td class="sl__right">{{ formatRupiah(warehouse.layer_value) }}</td>
                    </tr>
                </tbody>
            </table>
        </article>

        <article class="sl">
            <div class="sl__toolbar">
                <h2>
                    Layer
                    <InfoTip>Barang keluar diambil dari layer tertua lebih dulu. Daftar ini berurutan sesuai urutan pengambilannya.</InfoTip>
                </h2>
                <q-toggle :model-value="is_including_used_up" label="Tampilkan yang sudah habis" dense @update:model-value="toggleUsedUp" />
            </div>

            <div class="sl__scroll">
                <table class="sl__table">
                    <thead>
                        <tr>
                            <th>Masuk</th>
                            <th>Gudang</th>
                            <th>Sumber</th>
                            <th class="sl__right">Awal</th>
                            <th class="sl__right">Sisa</th>
                            <th class="sl__right">Modal</th>
                            <th class="sl__right">Ongkir</th>
                            <th class="sl__right">Total modal</th>
                            <th class="sl__right">Nilai sisa</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="layers.data.length === 0">
                            <td colspan="9" class="sl__empty">Tidak ada layer.</td>
                        </tr>
                        <tr v-for="layer in layers.data" :key="layer.id" :class="{ 'sl__used-up': Number(layer.remaining_quantity) === 0 }">
                            <td>{{ dateTimeFormat.format(new Date(layer.entered_at)) }}</td>
                            <td>{{ layer.warehouse }}</td>
                            <td>{{ layer.source ?? '-' }}</td>
                            <td class="sl__right">{{ formatQuantity(layer.original_quantity) }}</td>
                            <td class="sl__right"><b>{{ formatQuantity(layer.remaining_quantity) }}</b></td>
                            <td class="sl__right">{{ formatRupiah(layer.purchase_cost) }}</td>
                            <td class="sl__right">{{ formatRupiah(layer.freight_cost) }}</td>
                            <td class="sl__right">
                                {{ formatRupiah(layer.unit_cost) }}
                                <small v-if="layer.is_cost_estimated" class="sl__warn">estimasi</small>
                            </td>
                            <td class="sl__right"><b>{{ formatRupiah(layer.remaining_value) }}</b></td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div v-if="layers.last_page > 1" class="sl__pager">
                <span class="sl__muted">{{ layers.from }}–{{ layers.to }} dari {{ layers.total }} layer</span>
                <q-pagination
                    :model-value="layers.current_page"
                    :max="layers.last_page"
                    :max-pages="7"
                    direction-links
                    boundary-links
                    color="primary"
                    @update:model-value="router.get(page.url.split('?')[0], { include_used_up: is_including_used_up ? 1 : undefined, page: $event })"
                />
            </div>
        </article>
    </StoreLayout>
</template>

<style scoped>
.sl {
    max-width: 1100px;
    margin-bottom: 16px;
    padding: 20px;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
    background: var(--app-surface);
}

.sl__head {
    margin-bottom: 14px;
}

.sl__head b,
.sl__head small {
    display: block;
}

.sl__head b {
    font-size: 17px;
}

.sl__head .sl__asof {
    color: #b45309;
}

.sl__head small,
.sl__muted {
    color: var(--app-mute);
    font-size: 12.5px;
}

.sl__figures {
    display: flex;
    flex-wrap: wrap;
    gap: 8px 32px;
    margin: 0 0 16px;
}

.sl__figures dt {
    color: var(--app-mute);
    font-size: 12px;
}

.sl__figures dd {
    margin: 0;
    font-size: 17px;
    font-weight: 600;
}

.sl__toolbar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 8px 16px;
    margin-bottom: 8px;
}

.sl__toolbar h2 {
    margin: 0;
    font-size: 15px;
}

.sl__scroll {
    overflow-x: auto;
}

.sl__table {
    width: 100%;
    border-collapse: collapse;
}

.sl__table th {
    padding: 8px 8px 8px 0;
    border-bottom: 1px solid var(--app-line);
    color: var(--app-mute);
    font-size: 12px;
    font-weight: 600;
    text-align: left;
    white-space: nowrap;
}

.sl__table td {
    padding: 9px 8px 9px 0;
    border-bottom: 1px solid var(--app-line);
    vertical-align: top;
}

.sl__table .sl__right {
    text-align: right;
    white-space: nowrap;
}

.sl__table small {
    display: block;
}

.sl__chip {
    margin-left: 8px;
}

.sl__warn {
    color: #b45309;
    font-size: 12px;
}

.sl__used-up {
    color: var(--app-mute);
}

.sl__empty {
    padding: 24px 0 !important;
    color: var(--app-mute);
    text-align: center;
}

.sl__pager {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    margin-top: 14px;
}
</style>
