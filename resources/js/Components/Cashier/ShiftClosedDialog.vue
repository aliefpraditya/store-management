<script setup>
import { computed, ref, watch } from 'vue';
import { useQuasar } from 'quasar';
import { printSheet } from '../../Composables/printSheet';
import { formatRupiah } from '../../Composables/useMoneyFormat';
import DialogCloseButton from '../DialogCloseButton.vue';

const props = defineProps({
    modelValue: { type: Boolean, required: true },
    /** @type {{counted_cash: string, deposit_amount: string, drawer_left_cash: string, report_url: string}|null} */
    shiftTotals: { type: Object, default: null },
});

const emit = defineEmits(['update:modelValue']);

const $q = useQuasar();

const isPrinting = ref(false);
const isReportPrinted = ref(false);
const isPrintFailed = ref(false);

/** The report is shown once, so until it was printed or its print failed the dialog cannot be dismissed by accident (Esc, backdrop). */
const isClosable = computed(() => isReportPrinted.value || isPrintFailed.value);

watch(
    () => props.modelValue,
    (isOpen) => {
        if (isOpen) {
            isReportPrinted.value = false;
            isPrintFailed.value = false;
        }
    },
);

/** The end-of-shift report prints from a hidden frame, so the dialog stays for the cashier to hand over the deposit. */
async function printReport() {
    isPrinting.value = true;

    try {
        await printSheet(() => props.shiftTotals.report_url);
        isReportPrinted.value = true;
    } catch (error) {
        isPrintFailed.value = true;
        $q.notify({ type: 'negative', message: error.message, position: 'top' });
    } finally {
        isPrinting.value = false;
    }
}

/** The primary button prints until the report was printed (a failed print is tried again), then it just closes. */
function printOrFinish() {
    if (isReportPrinted.value) {
        emit('update:modelValue', false);

        return;
    }

    printReport();
}
</script>

<template>
    <q-dialog :model-value="modelValue" :persistent="!isClosable" @update:model-value="emit('update:modelValue', $event)">
        <q-card v-if="shiftTotals" class="closed">
            <DialogCloseButton v-if="isClosable" @close="emit('update:modelValue', false)" />

            <q-card-section class="closed__body">
                <div class="closed__title">Shift ditutup</div>

                <dl class="closed__rows">
                    <div><dt>Tunai dihitung</dt><dd>{{ formatRupiah(shiftTotals.counted_cash) }}</dd></div>
                    <div class="closed__deposit"><dt>Setoran</dt><dd>{{ formatRupiah(shiftTotals.deposit_amount) }}</dd></div>
                    <div><dt>Ditinggal di laci</dt><dd>{{ formatRupiah(shiftTotals.drawer_left_cash) }}</dd></div>
                </dl>
                <p class="closed__note">Kas shift ini akan diperiksa Admin. Serahkan setoran sesuai angka di atas.</p>
            </q-card-section>

            <q-card-actions align="right">
                <q-btn v-if="isClosable" outline no-caps color="primary" icon="print" label="Cetak Ulang" :disable="isPrinting" @click="printReport">
                    <q-tooltip>Mencetak salinan laporan</q-tooltip>
                </q-btn>
                <q-btn color="primary" unelevated no-caps :icon="isReportPrinted ? 'check' : 'print'" :label="isReportPrinted ? 'Selesai' : 'Cetak Laporan Shift'" :loading="isPrinting" autofocus @click="printOrFinish" />
            </q-card-actions>
        </q-card>
    </q-dialog>
</template>

<style scoped>
.closed {
    width: 380px;
    max-width: 94vw;
}

.closed__body {
    padding-right: 44px;
}

.closed__title {
    margin-bottom: 12px;
    font-size: 17px;
    font-weight: 700;
}

.closed__rows {
    display: flex;
    flex-direction: column;
    gap: 6px;
    margin: 0;
}

.closed__rows div {
    display: flex;
    justify-content: space-between;
}

.closed__rows dd {
    margin: 0;
    font-weight: 600;
}

.closed__rows .closed__deposit {
    margin-top: 6px;
    padding-top: 8px;
    border-top: 1px solid var(--app-line);
    font-size: 17px;
    font-weight: 700;
}

.closed__note {
    margin: 10px 0 0;
    color: var(--app-mute);
    font-size: 13px;
}
</style>
