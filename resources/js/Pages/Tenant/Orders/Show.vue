<script setup>
import { dateTimeFormat } from '../../../Composables/dateTimeFormats';
import { router } from '@inertiajs/vue3';
import { formatRupiah } from '../../../Composables/useMoneyFormat';
import { formatQuantity } from '../../../Composables/useQuantityFormat';
import { visitUnlessNewTab } from '../../../Composables/useVisitLink';
import StoreLayout from '../../../Layouts/StoreLayout.vue';

defineProps({
    order: { type: Object, required: true },
    urls: { type: Object, required: true },
});

const dateFormat = new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium' });

const statusChipClass = { ordered: 'chip--warn', ready: 'chip--ok', completed: 'chip--off', cancelled: 'chip--bad' };
</script>

<template>
    <StoreLayout :title="order.number">
        <template #back>
            <q-btn flat no-caps dense icon="arrow_back" label="Riwayat Inden" class="q-ml-sm" :href="urls.index" @click="visitUnlessNewTab($event, urls.index)" />
        </template>

        <article class="ord">
            <header class="ord__head">
                <div>
                    <b>{{ order.number }}</b>
                    <small>{{ dateTimeFormat.format(new Date(order.ordered_at)) }} · kasir {{ order.created_by_name }}</small>
                    <small v-if="order.origin_sale">
                        Nota belanja
                        <a v-if="order.origin_sale.show_url" :href="order.origin_sale.show_url" @click="visitUnlessNewTab($event, order.origin_sale.show_url)">{{ order.origin_sale.number }}</a>
                        <template v-else>{{ order.origin_sale.number }}</template>
                    </small>
                    <small v-if="order.collected_sales.length > 0">
                        Nota pengambilan
                        <template v-for="(sale, index) in order.collected_sales" :key="sale.number">
                            <template v-if="index > 0">, </template>
                            <a v-if="sale.show_url" :href="sale.show_url" @click="visitUnlessNewTab($event, sale.show_url)">{{ sale.number }}</a>
                            <template v-else>{{ sale.number }}</template>
                        </template>
                    </small>
                </div>
                <span class="chip" :class="statusChipClass[order.status]">{{ order.status_label }}</span>
            </header>

            <dl class="ord__facts">
                <div><dt>Pelanggan</dt><dd>{{ order.customer_name }}</dd></div>
                <div><dt>Telepon</dt><dd>{{ order.customer_phone }}</dd></div>
                <div v-if="order.customer_address"><dt>Alamat</dt><dd>{{ order.customer_address }}</dd></div>
                <div v-if="order.expected_date"><dt>Perkiraan datang</dt><dd>{{ dateFormat.format(new Date(order.expected_date)) }}</dd></div>
                <div v-if="order.ready_at"><dt>Barang datang</dt><dd>{{ dateTimeFormat.format(new Date(order.ready_at)) }}</dd></div>
                <div v-if="order.source_note"><dt>Catatan</dt><dd>{{ order.source_note }}</dd></div>
                <div v-if="order.cancelled_at"><dt>Dibatalkan</dt><dd>{{ dateTimeFormat.format(new Date(order.cancelled_at)) }}<template v-if="order.cancel_reason"> · {{ order.cancel_reason }}</template></dd></div>
            </dl>

            <table class="ord__items">
                <thead>
                    <tr>
                        <th>Barang</th>
                        <th class="ord__right">Jumlah</th>
                        <th class="ord__right">Diambil</th>
                        <th class="ord__right">Harga</th>
                        <th class="ord__right">Subtotal</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(item, index) in order.items" :key="index">
                        <td>{{ item.name }}</td>
                        <td class="ord__right">{{ formatQuantity(item.quantity) }} {{ item.unit }}</td>
                        <td class="ord__right">{{ formatQuantity(item.collected_quantity) }}</td>
                        <td class="ord__right">{{ formatRupiah(item.unit_price) }}</td>
                        <td class="ord__right">{{ formatRupiah(item.subtotal) }}</td>
                    </tr>
                </tbody>
            </table>

            <dl class="ord__facts ord__settle">
                <div><dt>Total inden</dt><dd>{{ formatRupiah(order.total) }}</dd></div>
                <div v-for="(payment, index) in order.deposit_payments" :key="index"><dt>Uang muka ({{ payment.method }})</dt><dd>{{ formatRupiah(payment.amount) }}</dd></div>
                <div><dt>Sisa yang harus dibayar</dt><dd>{{ formatRupiah(order.remaining) }}</dd></div>
            </dl>

            <q-btn flat no-caps dense color="primary" icon="arrow_back" label="Kembali ke daftar" :href="urls.index" @click="visitUnlessNewTab($event, urls.index)" />
        </article>
    </StoreLayout>
</template>

<style scoped>
.ord {
    max-width: 820px;
    padding: 20px;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
    background: var(--app-surface);
}

.ord__head {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 14px;
}

.ord__head b,
.ord__head small {
    display: block;
}

.ord__head b {
    font-size: 17px;
}

.ord__head small {
    color: var(--app-mute);
    font-size: 12.5px;
}

.ord__facts {
    display: grid;
    gap: 8px;
    margin: 0 0 16px;
}

.ord__facts div {
    display: flex;
    justify-content: space-between;
    gap: 16px;
}

.ord__facts dt {
    color: var(--app-mute);
}

.ord__facts dd {
    margin: 0;
    text-align: right;
}

.ord__items {
    width: 100%;
    margin-bottom: 16px;
    border-collapse: collapse;
}

.ord__items th,
.ord__items td {
    padding: 10px 8px;
    border-bottom: 1px solid var(--app-line);
    text-align: left;
}

.ord__items th {
    color: var(--app-mute);
    font-size: 12px;
    font-weight: 600;
}

.ord__items .ord__right {
    text-align: right;
}

.ord__settle {
    padding-top: 4px;
}
</style>
