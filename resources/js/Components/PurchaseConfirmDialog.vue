<script setup>
import { computed, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import InfoTip from './InfoTip.vue';
import PurchasePaymentFields from './PurchasePaymentFields.vue';
import { formatRupiah } from '../Composables/useMoneyFormat';

const props = defineProps({
    modelValue: { type: Boolean, required: true },
    /** The draft nota being confirmed ({ number, total_amount, can_pay_on_confirm, urls }). */
    purchase: { type: Object, required: true },
    /** The ways a supplier can be paid, as { value, label }. */
    paymentMethods: { type: Array, required: true },
});

const emit = defineEmits(['update:modelValue']);

const form = useForm({ is_paid: false, payment_method: 'transfer', paid_date: '', payment_notes: '' });

const submitLabel = computed(() => (form.is_paid ? 'Konfirmasi & Bayar' : 'Konfirmasi'));

/** Each time the window opens the nota is not paid yet, and the payment starts from today and the usual way. */
watch(
    () => props.modelValue,
    (isOpen) => {
        if (!isOpen) {
            return;
        }

        form.clearErrors();
        form.is_paid = false;
        form.payment_method = props.paymentMethods[0]?.value ?? 'transfer';
        form.paid_date = new Date().toLocaleDateString('sv-SE');
        form.payment_notes = '';
    },
);

/** Without the tick only the confirmation is sent; an empty note is left out too, since form data would turn it into an empty string. */
form.transform((data) => (data.is_paid ? { ...data, payment_notes: data.payment_notes.trim() || undefined } : {}));

function submit() {
    form.post(props.purchase.urls.confirm, { preserveScroll: true, onSuccess: () => emit('update:modelValue', false) });
}
</script>

<template>
    <q-dialog :model-value="modelValue" persistent @update:model-value="emit('update:modelValue', $event)">
        <q-card class="confirm-dialog">
            <q-form @submit.prevent="submit">
                <q-card-section>
                    <div class="confirm-dialog__title">Konfirmasi nota ini?</div>
                    <p class="confirm-dialog__lead">
                        Barang dan harga akan terkunci.
                        <InfoTip>Tidak bisa diubah lagi. Stok baru bertambah setelah barangnya diterima.</InfoTip>
                    </p>

                    <div v-if="purchase.can_pay_on_confirm" class="confirm-dialog__pay">
                        <q-checkbox v-model="form.is_paid" dense label="Langsung dibayar" />
                        <InfoTip>Centang bila nota ini sudah dibayar ke supplier saat dikonfirmasi. Nota langsung tercatat lunas sebesar total nota.</InfoTip>
                    </div>
                </q-card-section>

                <q-card-section v-if="form.is_paid" class="confirm-dialog__fields">
                    <div class="confirm-dialog__total">
                        <span>Dibayar</span>
                        <b>{{ formatRupiah(purchase.total_amount) }}</b>
                    </div>
                    <PurchasePaymentFields :form="form" :payment-methods="paymentMethods" />
                </q-card-section>

                <q-card-actions align="right">
                    <q-btn flat no-caps label="Kembali" v-close-popup />
                    <q-btn type="submit" color="primary" unelevated no-caps :label="submitLabel" :loading="form.processing" />
                </q-card-actions>
            </q-form>
        </q-card>
    </q-dialog>
</template>

<style scoped>
.confirm-dialog {
    width: 440px;
    max-width: 94vw;
}

.confirm-dialog__title {
    font-size: 17px;
    font-weight: 700;
}

.confirm-dialog__lead {
    margin: 6px 0 12px;
    color: var(--app-mute);
    font-size: 13px;
}

.confirm-dialog__pay {
    display: flex;
    align-items: center;
    gap: 6px;
}

.confirm-dialog__fields {
    display: flex;
    flex-direction: column;
    gap: 8px;
    padding-top: 0;
}

.confirm-dialog__total {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    padding: 10px 14px;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
    background: var(--app-surface);
}

.confirm-dialog__total b {
    font-size: 20px;
}
</style>
