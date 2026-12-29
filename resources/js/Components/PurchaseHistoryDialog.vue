<script setup>
import { computed, ref, watch } from 'vue';
import { useLatestFetch } from '../Composables/useLatestFetch';
import { formatRupiah } from '../Composables/useMoneyFormat';
import { formatStock } from '../Composables/useQuantityFormat';
import InfoTip from './InfoTip.vue';

const props = defineProps({
    modelValue: { type: Boolean, required: true },
    /** The supplier chosen on the nota ({ id, name }). */
    supplier: { type: Object, required: true },
    /** Endpoint that answers `?supplier=` with `{ data: product[], has_more: boolean }`, the products once ordered from that supplier. */
    supplierProductsUrl: { type: String, required: true },
    /** Products with every unit already on the nota, which cannot be ticked again. */
    fullyAddedProductIds: { type: Array, default: () => [] },
});

const emit = defineEmits(['update:modelValue', 'add']);

const { isLoading, fetchLatest } = useLatestFetch('Daftar barang gagal dimuat. Periksa koneksi atau masuk ulang, lalu coba lagi.');

const searchTerm = ref('');
const orderedProducts = ref([]);
const hasMore = ref(false);
const pickedProducts = ref(new Map());

const fullyAddedIds = computed(() => new Set(props.fullyAddedProductIds));

/** Narrowed by what is typed here, since the whole history is already in hand. */
const shownProducts = computed(() => {
    const needle = searchTerm.value.trim().toLowerCase();

    return orderedProducts.value.filter((product) => `${product.name} ${product.sku} ${product.brand ?? ''}`.toLowerCase().includes(needle));
});

const emptyText = computed(() => {
    if (isLoading.value) {
        return 'Memuat…';
    }

    return orderedProducts.value.length === 0 ? 'Belum ada barang yang pernah dipesan dari supplier ini.' : 'Tidak ditemukan.';
});

const formatDate = (isoDate) => isoDate.split('-').reverse().join('/');

/** The latest nota's line, as a short reminder of what was paid last time. */
const lastOrderText = (product) => `Terakhir ${formatDate(product.last_purchased_on)}: ${formatRupiah(product.last_unit_cost)} / ${product.last_unit_code}`;

async function loadOrderedBefore() {
    const answer = await fetchLatest(`${props.supplierProductsUrl}?supplier=${props.supplier.id}`);

    if (answer !== null) {
        orderedProducts.value = answer.data;
        hasMore.value = answer.has_more;
    }
}

/** Each time the window opens it starts with nothing ticked and the supplier's history fetched again. */
watch(
    () => props.modelValue,
    (isOpen) => {
        if (!isOpen) {
            return;
        }

        pickedProducts.value = new Map();
        searchTerm.value = '';
        orderedProducts.value = [];
        hasMore.value = false;
        loadOrderedBefore();
    },
);

function togglePicked(product) {
    const picked = new Map(pickedProducts.value);

    if (picked.has(product.id)) {
        picked.delete(product.id);
    } else {
        picked.set(product.id, product);
    }

    pickedProducts.value = picked;
}

/** Hands the ticked products over as they came (with their latest unit and price), for the form to turn into lines. */
function addPicked() {
    emit('add', [...pickedProducts.value.values()]);
    emit('update:modelValue', false);
}
</script>

<template>
    <q-dialog :model-value="modelValue" @update:model-value="emit('update:modelValue', $event)">
        <q-card class="history">
            <q-card-section class="history__head">
                <div class="history__title">Pernah dipesan dari {{ supplier.name }}</div>
                <q-input :model-value="searchTerm" outlined dense autofocus clearable label="Cari di daftar ini" @update:model-value="searchTerm = $event ?? ''">
                    <template #prepend><q-icon name="search" /></template>
                </q-input>
            </q-card-section>

            <q-card-section class="history__body">
                <q-list v-if="shownProducts.length > 0" separator>
                    <q-item v-for="product in shownProducts" :key="product.id" clickable :disable="fullyAddedIds.has(product.id)" @click="togglePicked(product)">
                        <q-item-section side>
                            <q-checkbox :model-value="pickedProducts.has(product.id)" :disable="fullyAddedIds.has(product.id)" dense class="history__check" />
                        </q-item-section>
                        <q-item-section>
                            <q-item-label>{{ product.name }}</q-item-label>
                            <q-item-label caption>{{ [product.brand, product.sku].filter(Boolean).join(' · ') }}</q-item-label>
                            <q-item-label caption>{{ lastOrderText(product) }}</q-item-label>
                        </q-item-section>
                        <q-item-section side>
                            <q-item-label v-if="fullyAddedIds.has(product.id)" caption>Sudah di nota</q-item-label>
                            <template v-else>
                                <q-item-label caption>Stok</q-item-label>
                                <q-item-label v-if="Number(product.stock) <= 0" class="text-negative text-weight-medium">Kosong</q-item-label>
                                <q-item-label v-else class="text-weight-medium">{{ formatStock(product.stock, product.unit_options, product.base_unit, product.intact_packs) }}</q-item-label>
                            </template>
                        </q-item-section>
                    </q-item>
                </q-list>
                <p v-else class="history__empty">{{ emptyText }}</p>
                <p v-if="hasMore" class="history__more">Hanya yang terbaru ditampilkan. <InfoTip>Barang lain bisa dicari lewat pencarian di nota.</InfoTip></p>
            </q-card-section>

            <q-card-actions align="right" class="history__foot">
                <span class="history__count">{{ pickedProducts.size }} dipilih</span>
                <q-btn flat no-caps label="Batal" v-close-popup />
                <q-btn color="primary" unelevated no-caps :label="`Tambah ${pickedProducts.size} barang`" :disable="pickedProducts.size === 0" @click="addPicked" />
            </q-card-actions>
        </q-card>
    </q-dialog>
</template>

<style scoped>
.history {
    display: flex;
    flex-direction: column;
    width: 680px;
    max-width: 96vw;
    max-height: 90vh;
}

.history__head {
    display: flex;
    flex-direction: column;
    gap: 10px;
}

.history__title {
    font-size: 17px;
    font-weight: 700;
}

.history__body {
    flex: 1;
    min-height: 200px;
    padding-top: 0;
    overflow-y: auto;
}

/* The whole row is the click target, so the box only shows the state. */
.history__check {
    pointer-events: none;
}

.history__empty,
.history__more {
    margin: 24px 0 0;
    text-align: center;
    color: var(--app-mute);
}

.history__more {
    margin-top: 12px;
    font-size: 12.5px;
}

.history__foot {
    gap: 4px;
    border-top: 1px solid var(--app-line);
}

.history__count {
    margin-right: auto;
    color: var(--app-mute);
    font-size: 13px;
}
</style>
