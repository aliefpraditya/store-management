<script setup>
import { nextTick, ref } from 'vue';
import { formatQuantity } from '../../Composables/useQuantityFormat';
import { formatRupiah } from '../../Composables/useMoneyFormat';
import MoneyInput from '../MoneyInput.vue';

const props = defineProps({
    /** The part of the cart that is short: `{line, quantity, subtotal}` entries from the cart's split. */
    orderLines: { type: Array, required: true },
    orderTotal: { type: Number, required: true },
    /** Why the typed deposit cannot be used, or an empty string when it can. */
    depositProblem: { type: String, default: '' },
    /** Whether the phone is shown as missing (red): it is required and still empty, and the cashier is trying to save. */
    isPhoneMarked: { type: Boolean, default: false },
    /** The key that ticks the deposit choice, shown beside it; the payment screen listens for it. */
    depositKey: { type: String, required: true },
});

/** @type {import('vue').Ref<{phone: string, address: string, isPayingNow: boolean, deposit: string}>} */
const form = defineModel({ type: Object, required: true });

/** What the arrows of the deposit field (and the up and down keys) move it by; the deposit is whole rupiah, digits only. */
const DEPOSIT_STEP = 1000;

const depositField = ref(null);

/** The deposit starts as the whole order, the usual case; the cashier lowers it when the customer pays only part. */
function togglePayingNow(isChecked) {
    form.value.isPayingNow = isChecked;

    if (!isChecked) {
        return;
    }

    if (!Number(form.value.deposit)) {
        form.value.deposit = String(props.orderTotal);
    }

    nextTick(() => {
        depositField.value?.focus();
        depositField.value?.select();
    });
}

defineExpose({ toggleDeposit: () => togglePayingNow(!form.value.isPayingNow) });
</script>

<template>
    <section class="order">
        <header class="order__head">
            <div>
                <b>Pesanan (PO)</b>
                <small>Barang belum ada, dibelikan dulu. Pelanggan membawa nota ini.</small>
            </div>
            <b>{{ formatRupiah(orderTotal) }}</b>
        </header>

        <ul class="order__lines">
            <li v-for="orderLine in orderLines" :key="orderLine.line.key">
                <span>{{ orderLine.line.product.name }} <small>{{ formatQuantity(orderLine.quantity) }} {{ orderLine.line.product.units.find((unit) => unit.id === orderLine.line.unitId).code }}</small></span>
                <b>{{ formatRupiah(orderLine.subtotal) }}</b>
            </li>
        </ul>

        <q-input v-model="form.phone" outlined dense maxlength="255" label="Telepon pelanggan (wajib)" hint="Untuk dihubungi saat barang sudah datang" :error="isPhoneMarked" error-message="Wajib diisi" />
        <q-input v-model="form.address" outlined dense type="textarea" autogrow maxlength="1000" label="Alamat pengantaran (opsional)" hint="Diisi bila barang nanti diantar, jadi tidak perlu ditanya lagi" />

        <q-checkbox :model-value="form.isPayingNow" dense @update:model-value="togglePayingNow">
            Pelanggan bayar uang muka (DP) sekarang <kbd class="order__key">{{ depositKey.toUpperCase() }}</kbd>
        </q-checkbox>

        <MoneyInput
            v-if="form.isPayingNow"
            ref="depositField"
            v-model="form.deposit"
            :step="DEPOSIT_STEP"
            outlined
            stack-label
            prefix="Rp"
            placeholder="0"
            label="Jumlah uang muka (DP)"
            class="order__deposit"
            input-class="order__deposit-input"
            :error="depositProblem !== ''"
            :error-message="depositProblem"
        />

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

.order__head small {
    display: block;
    color: var(--app-mute);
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

.order__key {
    margin-left: 6px;
    padding: 0 5px;
    border: 1px solid var(--app-line);
    border-radius: 4px;
    background: #f3f4f6;
    color: var(--app-ink-soft);
    font-family: inherit;
    font-size: 11px;
    font-weight: 600;
    line-height: 16px;
}

.order__deposit :deep(.q-field__control) {
    height: 52px;
    background: #fff;
}

.order__deposit :deep(.q-field__prefix) {
    padding-right: 8px;
    color: var(--app-ink-soft);
    font-size: 18px;
    font-weight: 600;
}

.order__deposit :deep(.order__deposit-input) {
    font-size: 24px;
    font-weight: 700;
}

</style>
