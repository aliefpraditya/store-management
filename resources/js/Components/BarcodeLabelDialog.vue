<script setup>
import { computed, ref, watch } from 'vue';
import { useQuasar } from 'quasar';
import InfoTip from './InfoTip.vue';
import { labelCommandsOf } from '../Composables/labelPrinterCommands';
import { postJson } from '../Composables/postJson';
import { printSheet } from '../Composables/printSheet';
import { printEscPos } from '../Composables/qzTray';
import { BARCODE_STOCK_STORAGE_KEY, loadSavedBarcodeOffset, saveBarcodeOffset, useLabelStock } from '../Composables/useLabelStock';
import { usePrintTargets } from '../Composables/usePrintTargets';

const props = defineProps({
    modelValue: { type: Boolean, required: true },
    /** The items ticked on the item list. @type {number[]} */
    productIds: { type: Array, required: true },
    /** @type {{products: string, sheet: string}} */
    urls: { type: Object, required: true },
    /** @type {{max_copies_per_product: number, max_offset: number, max_labels: number, min_width: number, max_width: number, min_height: number, max_height: number, max_columns: number}} */
    limits: { type: Object, required: true },
});

const emit = defineEmits(['update:modelValue']);

const { width, height, columns, problem: stockProblem, save: saveStock } = useLabelStock(BARCODE_STOCK_STORAGE_KEY, () => props.limits);

const offset = ref(loadSavedBarcodeOffset());

const { isQzTrayEnabled, targetOf } = usePrintTargets();

const $q = useQuasar();

const labelPrinter = computed(() => (isQzTrayEnabled.value ? targetOf('label') : null));

const isOffsetValid = computed(() => Number.isFinite(offset.value) && Math.abs(offset.value) <= props.limits.max_offset);

const products = ref([]);
const isLoading = ref(false);
const isPrinting = ref(false);
const loadError = ref(null);

/** How many stickers each item gets, by product id; an empty box means none. */
const copies = ref({});

async function loadProducts() {
    isLoading.value = true;
    loadError.value = null;
    products.value = [];

    try {
        products.value = await postJson(props.urls.products, { product_ids: props.productIds });
        copies.value = Object.fromEntries(products.value.map((product) => [product.id, product.is_printable ? 1 : null]));
    } catch (error) {
        loadError.value = error.message;
    } finally {
        isLoading.value = false;
    }
}

watch(
    () => props.modelValue,
    (isOpen) => {
        if (isOpen) {
            loadProducts();
        }
    },
);

const wantedCopies = computed(() => Object.entries(copies.value).map(([productId, count]) => [productId, Number(count) || 0]).filter(([, count]) => count > 0));

const totalCopies = computed(() => wantedCopies.value.reduce((sum, [, count]) => sum + count, 0));

const hasBadCount = computed(() => wantedCopies.value.some(([, count]) => count > props.limits.max_copies_per_product || !Number.isInteger(count)));

const problem = computed(() => {
    if (hasBadCount.value) {
        return `Jumlah per barang harus bilangan bulat, paling banyak ${props.limits.max_copies_per_product}.`;
    }

    if (totalCopies.value > props.limits.max_labels) {
        return `Paling banyak ${props.limits.max_labels} barcode sekali cetak. Kurangi jumlahnya atau cetak bertahap.`;
    }

    if (!isOffsetValid.value) {
        return `Geser samping paling jauh ${props.limits.max_offset} mm ke kiri atau kanan.`;
    }

    return stockProblem.value;
});

const canPrint = computed(() => totalCopies.value > 0 && problem.value === null);

/** The sheet prints from a hidden frame; the sizes and counts travel in its address so it can be reloaded. */
function printSheetPage() {
    const query = new URLSearchParams();

    wantedCopies.value.forEach(([productId, count]) => query.append(`labels[${productId}]`, count));
    query.set('width', width.value);
    query.set('height', height.value);
    query.set('columns', columns.value);
    query.set('offset', offset.value || 0);

    printSheet(() => `${props.urls.sheet}?${query}`);
}

/** The stickers as commands for the label printer, one per copy, in the order of the list. */
async function printToLabelPrinter() {
    const productsById = new Map(products.value.map((product) => [String(product.id), product]));
    const stickers = wantedCopies.value.flatMap(([productId, count]) => Array.from({ length: count }, () => productsById.get(productId)));
    const stock = { width_mm: width.value, height_mm: height.value, columns: columns.value, offset_mm: offset.value || 0 };

    await printEscPos(labelPrinter.value, labelCommandsOf(labelPrinter.value.language, stickers, stock));
}

/**
 * Prints straight to the store's label printer when it prints through QZ Tray; if that cannot be reached, or the store has no
 * label printer, the sheet goes through the print dialog instead so the print is never lost.
 */
async function print() {
    saveStock();
    saveBarcodeOffset(offset.value);

    if (labelPrinter.value === null) {
        printSheetPage();

        return;
    }

    isPrinting.value = true;

    try {
        await printToLabelPrinter();
        $q.notify({ type: 'positive', position: 'top', message: `Barcode dikirim ke ${labelPrinter.value.name}.` });
    } catch (error) {
        $q.notify({ type: 'warning', position: 'top', message: `QZ Tray gagal (${error?.message ?? error}). Membuka dialog cetak.` });
        printSheetPage();
    } finally {
        isPrinting.value = false;
    }
}
</script>

<template>
    <q-dialog :model-value="modelValue" @update:model-value="emit('update:modelValue', $event)">
        <q-card class="labels">
            <q-card-section>
                <div class="labels__title">
                    Cetak barcode {{ productIds.length }} barang
                    <InfoTip>Memakai barcode kemasan, atau SKU bila kosong. Satu label tiap barcode.</InfoTip>
                </div>
            </q-card-section>

            <q-card-section class="labels__body">
                <p v-if="loadError" class="labels__note labels__note--bad">{{ loadError }}</p>
                <p v-else-if="isLoading" class="labels__note"><q-spinner size="16px" class="q-mr-sm" />Memuat barang…</p>
                <table v-else class="labels__table">
                    <thead>
                        <tr>
                            <th>Barang</th>
                            <th>SKU</th>
                            <th>Barcode</th>
                            <th class="labels__count">Jumlah cetak</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="product in products" :key="product.id" :class="{ 'labels__row--off': !product.is_printable }">
                            <td><b>{{ product.name }}</b></td>
                            <td>{{ product.sku }}</td>
                            <td>
                                {{ product.barcode }}
                                <small v-if="!product.is_printable" class="labels__note--bad">
                                    Karakter tidak didukung
                                    <q-tooltip>Hanya huruf, angka, spasi, dan - . $ / + % yang bisa dicetak.</q-tooltip>
                                </small>
                            </td>
                            <td class="labels__count">
                                <q-input
                                    v-model.number="copies[product.id]"
                                    type="number"
                                    min="0"
                                    step="1"
                                    outlined
                                    dense
                                    :disable="!product.is_printable"
                                    :aria-label="`Jumlah barcode ${product.name}`"
                                />
                            </td>
                        </tr>
                    </tbody>
                </table>
            </q-card-section>

            <q-card-section class="labels__size">
                <q-input v-model.number="width" type="number" min="1" outlined dense label="Lebar stok" suffix="mm" />
                <q-input v-model.number="height" type="number" min="1" outlined dense label="Tinggi stok" suffix="mm" />
                <q-input v-model.number="columns" type="number" min="1" :max="limits.max_columns" outlined dense label="Label ke samping" />
                <q-input
                    v-model.number="offset"
                    type="number"
                    step="0.5"
                    outlined
                    dense
                    label="Geser samping"
                    suffix="mm"
                >
                    <template #append>
                        <InfoTip>Hasil terpotong di kanan? Isi minus, mis. -2.</InfoTip>
                    </template>
                </q-input>
            </q-card-section>

            <q-card-actions class="labels__actions">
                <span class="labels__note" :class="{ 'labels__note--bad': problem }">{{ problem ?? `${totalCopies} barcode` }}</span>
                <span>
                    <q-btn flat no-caps label="Tutup" @click="emit('update:modelValue', false)" />
                    <q-btn color="primary" unelevated no-caps icon="print" label="Cetak" :disable="!canPrint" :loading="isPrinting" @click="print" />
                </span>
            </q-card-actions>
        </q-card>
    </q-dialog>
</template>

<style scoped>
.labels {
    width: 720px;
    max-width: 96vw;
}

.labels__title {
    font-size: 17px;
    font-weight: 700;
}

.labels__body {
    max-height: 52vh;
    overflow-y: auto;
    padding-top: 0;
}

.labels__table {
    width: 100%;
    border-collapse: collapse;
}

.labels__table th,
.labels__table td {
    padding: 6px 8px;
    border-bottom: 1px solid var(--app-line);
    text-align: left;
    vertical-align: middle;
}

.labels__table th {
    color: var(--app-mute);
    font-size: 12px;
    font-weight: 600;
}

.labels__table small {
    display: block;
    font-size: 12px;
}

.labels__table .labels__count {
    width: 130px;
}

.labels__row--off td:not(:first-child) {
    color: var(--app-mute);
}

.labels__size {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    gap: 12px;
    border-top: 1px solid var(--app-line);
}

.labels__size .q-field {
    width: 140px;
}

.labels__actions {
    justify-content: space-between;
    padding: 8px 16px 16px;
}

.labels__note {
    margin: 0;
    color: var(--app-mute);
    font-size: 12.5px;
}

.labels__note--bad {
    color: #be123c;
}
</style>
