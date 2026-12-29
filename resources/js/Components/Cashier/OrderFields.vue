<script setup>
import { formatQuantity } from '../../Composables/useQuantityFormat';
import { formatRupiah } from '../../Composables/useMoneyFormat';
import InfoTip from '../InfoTip.vue';

defineProps({
    /** The part of the cart that is short: `{line, quantity, subtotal}` entries from the cart's split. */
    orderLines: { type: Array, required: true },
    orderTotal: { type: Number, required: true },
    /** Whether the phone is shown as missing (red): it is required and still empty, and the cashier is trying to save. */
    isPhoneMarked: { type: Boolean, default: false },
});

/** @type {import('vue').Ref<{phone: string, address: string}>} */
const form = defineModel({ type: Object, required: true });
</script>

<template>
    <section class="order">
        <header class="order__head">
            <div>
                <b>Inden</b>
                <InfoTip tabindex="-1">Barang belum ada, dibelikan dulu. Pelanggan membawa nota inden.</InfoTip>
            </div>
            <b>{{ formatRupiah(orderTotal) }}</b>
        </header>

        <ul class="order__lines">
            <li v-for="orderLine in orderLines" :key="orderLine.line.key">
                <span>{{ orderLine.line.product.name }} <small>{{ formatQuantity(orderLine.quantity) }} {{ orderLine.line.product.units.find((unit) => unit.id === orderLine.line.unitId).code }}</small></span>
                <b>{{ formatRupiah(orderLine.subtotal) }}</b>
            </li>
        </ul>

        <q-input v-model="form.phone" outlined dense maxlength="255" label="Telepon pelanggan (wajib)" :error="isPhoneMarked" error-message="Wajib diisi" />
        <q-input v-model="form.address" outlined dense type="textarea" autogrow maxlength="1000" label="Alamat pengantaran (opsional)" />
    </section>
</template>

<style scoped>
.order {
    display: flex;
    flex-direction: column;
    gap: 10px;
    padding: 12px;
    border: 1px solid var(--app-line);
    border-radius: 10px;
    background: #fff9ee;
}

.order__head {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: 12px;
}

.order__lines {
    margin: 0;
    padding: 0;
    list-style: none;
}

.order__lines li {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    padding: 4px 0;
    border-bottom: 1px dashed var(--app-line);
}

.order__lines small {
    color: var(--app-mute);
}

</style>
