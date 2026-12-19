<script setup>
import { computed, ref, watch } from 'vue';
import { formatRupiah } from '../../Composables/useMoneyFormat';
import { formatQuantity } from '../../Composables/useQuantityFormat';
import { pickupOf, readyItemsOf } from '../../Composables/useOrderPickup';
import DialogCloseButton from '../DialogCloseButton.vue';

const props = defineProps({
    modelValue: { type: Boolean, required: true },
    /** The order whose goods the customer takes; null while the dialog is closed. */
    order: { type: Object, default: null },
});

const emit = defineEmits(['update:modelValue', 'confirm']);

/** What the customer takes of each line that has goods set aside: whether it is ticked and how much. */
const choices = ref([]);

watch(
    () => props.modelValue,
    (isOpen) => {
        if (isOpen && props.order) {
            choices.value = readyItemsOf(props.order).map((item) => ({ item, isTaken: true, quantity: Number(item.ready_quantity) }));
        }
    },
);

/** A quantity is valid when it is more than nothing and no more than what is set aside; a sealed pack goes whole only. */
const isQuantityValid = (choice) => choice.quantity > 0 && choice.quantity <= Number(choice.item.ready_quantity) && (!choice.item.is_sealed_pack || Number.isInteger(choice.quantity));

const takenChoices = computed(() => choices.value.filter((choice) => choice.isTaken));

const isAnyInvalid = computed(() => takenChoices.value.some((choice) => !isQuantityValid(choice)));

const pickup = computed(() => pickupOf(props.order, takenChoices.value.map((choice) => ({ item_id: choice.item.id, quantity: String(choice.quantity) }))));

const canConfirm = computed(() => takenChoices.value.length > 0 && !isAnyInvalid.value);

function confirm() {
    if (canConfirm.value) {
        emit('confirm', pickup.value);
        emit('update:modelValue', false);
    }
}
</script>

<template>
    <q-dialog :model-value="modelValue" @update:model-value="emit('update:modelValue', $event)">
        <q-card v-if="order" class="pickup" @keydown.enter.prevent="confirm">
            <DialogCloseButton @close="emit('update:modelValue', false)" />

            <q-card-section class="pickup__head">
                <div class="pickup__title">Barang yang diambil</div>
                <small>{{ order.number }} · {{ order.customer_name }}</small>
            </q-card-section>

            <q-card-section class="pickup__body">
                <div v-for="choice in choices" :key="choice.item.id" class="pickup__row">
                    <q-checkbox v-model="choice.isTaken" dense :label="`${choice.item.name} (${choice.item.unit})`" />
                    <q-input
                        v-model.number="choice.quantity"
                        type="number"
                        outlined
                        dense
                        min="0"
                        :disable="!choice.isTaken"
                        :error="choice.isTaken && !isQuantityValid(choice)"
                        :suffix="`dari ${formatQuantity(choice.item.ready_quantity)}`"
                        class="pickup__quantity"
                    />
                </div>
            </q-card-section>

            <q-card-section class="pickup__sum">
                <div><span>Nilai barang</span><b>{{ formatRupiah(pickup.total) }}</b></div>
                <div v-if="pickup.deposit_used > 0"><span>Uang muka terpakai</span><b>{{ formatRupiah(pickup.deposit_used) }}</b></div>
                <div class="pickup__due"><span>Dibayar sekarang</span><b>{{ formatRupiah(pickup.to_pay) }}</b></div>
            </q-card-section>

            <q-card-actions align="right">
                <q-btn flat no-caps label="Batal" v-close-popup />
                <q-btn unelevated no-caps color="primary" label="Lanjut" :disable="!canConfirm" @click="confirm" />
            </q-card-actions>
        </q-card>
    </q-dialog>
</template>

<style scoped>
.pickup {
    width: 460px;
    max-width: 94vw;
}

.pickup__head {
    padding-right: 44px;
}

.pickup__title {
    font-size: 17px;
    font-weight: 700;
}

.pickup__head small {
    color: var(--app-mute);
}

.pickup__body {
    display: flex;
    flex-direction: column;
    gap: 10px;
    max-height: 50vh;
    overflow-y: auto;
}

.pickup__row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
}

.pickup__quantity {
    width: 170px;
    flex: none;
}

.pickup__sum {
    border-top: 1px solid var(--app-line);
}

.pickup__sum div {
    display: flex;
    justify-content: space-between;
    padding: 2px 0;
}

.pickup__due {
    font-size: 16px;
}
</style>
