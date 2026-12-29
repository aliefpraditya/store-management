<script setup>
import { timeFormat } from '../../Composables/dateTimeFormats';
import { nextTick, ref, watch } from 'vue';
import { useQuasar } from 'quasar';
import DialogCloseButton from '../DialogCloseButton.vue';
import InfoTip from '../InfoTip.vue';
import { formatQuantity } from '../../Composables/useQuantityFormat';
import { formatRupiah } from '../../Composables/useMoneyFormat';

const props = defineProps({
    modelValue: { type: Boolean, required: true },
    /** @type {{id: string, heldAt: string, lines: {product: {name: string, units: object[]}, unitId: number, quantity: number|string}[]}[]} */
    heldCarts: { type: Array, required: true },
});

const emit = defineEmits(['update:modelValue', 'resume', 'discard']);

const $q = useQuasar();

const list = ref(null);

const unitOf = (line) => line.product.units.find((unit) => unit.id === line.unitId);

const totalOf = (heldCart) => heldCart.lines.reduce((sum, line) => sum + (Number(line.quantity) || 0) * Number(unitOf(line)?.price ?? 0), 0);

const summaryOf = (heldCart) => heldCart.lines.map((line) => `${formatQuantity(Number(line.quantity) || 0)} ${unitOf(line)?.code ?? ''} ${line.product.name}`).join(', ');

watch(
    () => props.modelValue,
    (isOpen) => {
        if (isOpen) {
            nextTick(() => list.value?.querySelector('[data-held]')?.focus());
        }
    },
);

/** Arrow keys move between the held carts, Enter brings one back, Delete throws it away. */
function onKeydown(event) {
    const items = [...list.value.querySelectorAll('[data-held]')];
    const index = items.indexOf(document.activeElement);

    if (event.key === 'ArrowDown') {
        event.preventDefault();
        items[Math.min(index + 1, items.length - 1)]?.focus();
    } else if (event.key === 'ArrowUp') {
        event.preventDefault();
        items[Math.max(index - 1, 0)]?.focus();
    } else if (event.key === 'Delete' && index >= 0) {
        event.preventDefault();
        confirmDiscard(items[index].dataset.held);
    }
}

/** A held cart belongs to a customer who is coming back, and throwing it away cannot be undone, so the Delete key and the trash button both ask first. */
function confirmDiscard(heldCartId) {
    $q.dialog({
        title: 'Buang keranjang ini?',
        message: 'Isi keranjang yang ditahan akan hilang.',
        cancel: { label: 'Kembali', flat: true, noCaps: true },
        ok: { label: 'Buang', color: 'negative', unelevated: true, noCaps: true },
        persistent: true,
    })
        .onOk(() => emit('discard', heldCartId))
        .onDismiss(() => nextTick(() => list.value?.querySelector('[data-held]')?.focus()));
}
</script>

<template>
    <q-dialog :model-value="modelValue" @update:model-value="emit('update:modelValue', $event)">
        <q-card class="held">
            <DialogCloseButton @close="emit('update:modelValue', false)" />

            <q-card-section class="held__head">
                <div class="held__title">Keranjang ditahan <InfoTip>Panah memilih, Enter memanggil, Delete membuang. Keranjang yang sedang berjalan ikut ditahan.</InfoTip></div>
            </q-card-section>

            <q-card-section>
                <div ref="list" class="held__list" @keydown="onKeydown">
                    <p v-if="heldCarts.length === 0" class="held__empty">Tidak ada keranjang yang ditahan.</p>

                    <div v-for="heldCart in heldCarts" :key="heldCart.id" class="held__item">
                        <button type="button" class="held__resume" :data-held="heldCart.id" @click="emit('resume', heldCart.id)">
                            <span class="held__main">
                                <b>{{ timeFormat.format(new Date(heldCart.heldAt)) }} · {{ heldCart.lines.length }} baris</b>
                                <small>{{ summaryOf(heldCart) }}</small>
                            </span>
                            <b>{{ formatRupiah(totalOf(heldCart)) }}</b>
                        </button>
                        <q-btn flat round dense size="sm" icon="delete_outline" color="grey-7" tabindex="-1" aria-label="Buang keranjang" @click="confirmDiscard(heldCart.id)">
                            <q-tooltip>Buang</q-tooltip>
                        </q-btn>
                    </div>
                </div>
            </q-card-section>

            <q-card-actions align="right">
                <q-btn flat no-caps label="Tutup" v-close-popup />
            </q-card-actions>
        </q-card>
    </q-dialog>
</template>

<style scoped>
.held {
    width: 520px;
    max-width: 94vw;
}

.held__title {
    font-size: 17px;
    font-weight: 700;
}

.held small {
    color: var(--app-mute);
}

.held__list {
    display: flex;
    flex-direction: column;
    gap: 8px;
    max-height: 60vh;
    overflow-y: auto;
}

.held__empty {
    margin: 0;
    padding: 20px 0;
    color: var(--app-mute);
    text-align: center;
}

.held__head {
    padding-right: 44px;
}

.held__item {
    display: flex;
    align-items: center;
    gap: 4px;
    padding-right: 8px;
    border: 1px solid var(--app-line);
    border-radius: 10px;
    background: #fff;
}

.held__item:hover,
.held__item:focus-within {
    border-color: var(--q-primary);
    outline: 2px solid var(--q-primary);
    outline-offset: -1px;
}

.held__resume {
    display: flex;
    flex: 1;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    min-width: 0;
    padding: 10px 4px 10px 12px;
    border: 0;
    background: transparent;
    font: inherit;
    text-align: left;
    cursor: pointer;
}

.held__resume:focus {
    outline: none;
}

.held__main {
    display: flex;
    flex-direction: column;
    min-width: 0;
}

.held__main small {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
</style>
