<script setup>
import DateInput from './DateInput.vue';

defineProps({
    /** The Inertia form holding `payment_method`, `paid_date` and `payment_notes`; the fields edit it in place. */
    form: { type: Object, required: true },
    /** The ways a supplier can be paid, as { value, label }. */
    paymentMethods: { type: Array, required: true },
});
</script>

<template>
    <q-select
        v-model="form.payment_method"
        :options="paymentMethods"
        option-value="value"
        option-label="label"
        emit-value
        map-options
        outlined
        label="Cara bayar"
        :error="!!form.errors.payment_method"
        :error-message="form.errors.payment_method"
    />
    <DateInput v-model="form.paid_date" outlined label="Tanggal bayar" :error="!!form.errors.paid_date" :error-message="form.errors.paid_date" />
    <q-input v-model="form.payment_notes" outlined label="Catatan (opsional)" maxlength="255" :error="!!form.errors.payment_notes" :error-message="form.errors.payment_notes" />
</template>
