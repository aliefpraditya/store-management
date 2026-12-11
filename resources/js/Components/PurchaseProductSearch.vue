<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useLatestFetch } from '../Composables/useLatestFetch';
import { formatStock } from '../Composables/useQuantityFormat';

const props = defineProps({
    /** Endpoint that answers `?q=` with `{ data: product[] }`. */
    searchUrl: { type: String, required: true },
    /** How many products one search asks for, as many as the server allows. */
    resultLimit: { type: Number, required: true },
    /** Products with every unit already on the nota, shown as added and not added again. */
    fullyAddedProductIds: { type: Array, default: () => [] },
});

const emit = defineEmits(['add']);

const DEBOUNCE_MS = 300;

const { isLoading, fetchLatest, cancelPending } = useLatestFetch('Pencarian barang gagal. Periksa koneksi atau masuk ulang, lalu coba lagi.');

const searchTerm = ref('');
const foundProducts = ref([]);
const isMenuOpen = ref(false);
const highlightedIndex = ref(0);

let searchTimer = null;

const fullyAddedIds = computed(() => new Set(props.fullyAddedProductIds));

const emptyText = computed(() => (isLoading.value ? 'Mencari…' : 'Tidak ditemukan.'));

async function searchProducts() {
    const answer = await fetchLatest(`${props.searchUrl}?q=${encodeURIComponent(searchTerm.value.trim())}&stock_info=1&limit=${props.resultLimit}`);

    if (answer !== null) {
        foundProducts.value = answer.data;
    }
}

/**
 * Whatever was found for the earlier text is dropped at once, and the box counts as "searching" until the new answer is in,
 * so Enter can never add a product that belongs to what was typed before.
 */
watch(searchTerm, (typed) => {
    clearTimeout(searchTimer);
    cancelPending();
    foundProducts.value = [];
    highlightedIndex.value = 0;

    if (typed.trim() === '') {
        isMenuOpen.value = false;

        return;
    }

    isMenuOpen.value = true;
    isLoading.value = true;
    searchTimer = setTimeout(searchProducts, DEBOUNCE_MS);
});

onBeforeUnmount(() => clearTimeout(searchTimer));

/** Adding clears the box (which also closes the list) and keeps the cursor in it, ready for the next search. */
function addProduct(product) {
    if (fullyAddedIds.value.has(product.id)) {
        return;
    }

    emit('add', product);
    searchTerm.value = '';
}

function moveHighlight(step) {
    if (foundProducts.value.length === 0) {
        return;
    }

    highlightedIndex.value = (highlightedIndex.value + step + foundProducts.value.length) % foundProducts.value.length;
}

function addHighlighted() {
    const product = foundProducts.value[highlightedIndex.value];

    if (!isLoading.value && product) {
        addProduct(product);
    }
}

/** The clear button (x) hands over null instead of an empty text, which the rest of this component would choke on. */
function setSearchTerm(typed) {
    searchTerm.value = typed ?? '';
}

function reopenMenu() {
    isMenuOpen.value = searchTerm.value.trim() !== '';
}
</script>

<template>
    <q-input
        :model-value="searchTerm"
        outlined
        dense
        clearable
        placeholder="Cari barang (nama, merek, atau SKU), lalu klik atau Enter untuk menambah"
        @update:model-value="setSearchTerm"
        @focus="reopenMenu"
        @blur="isMenuOpen = false"
        @keydown.down.prevent="moveHighlight(1)"
        @keydown.up.prevent="moveHighlight(-1)"
        @keydown.enter.prevent="addHighlighted"
        @keydown.esc="isMenuOpen = false"
    >
        <template #prepend><q-icon name="search" /></template>

        <q-menu v-model="isMenuOpen" persistent no-focus no-refocus no-parent-event fit class="search-menu">
            <q-list v-if="foundProducts.length > 0" separator @mousedown.prevent>
                <q-item
                    v-for="(product, index) in foundProducts"
                    :key="product.id"
                    clickable
                    :active="index === highlightedIndex && !fullyAddedIds.has(product.id)"
                    active-class="bg-blue-1"
                    :class="{ 'text-grey-6': fullyAddedIds.has(product.id) }"
                    @click="addProduct(product)"
                >
                    <q-item-section>
                        <q-item-label>{{ product.name }}</q-item-label>
                        <q-item-label caption>{{ [product.brand, product.sku].filter(Boolean).join(' · ') }}</q-item-label>
                    </q-item-section>
                    <q-item-section side>
                        <q-item-label v-if="fullyAddedIds.has(product.id)" caption class="search-menu__added"><q-icon name="check_circle" color="positive" /> Sudah di nota</q-item-label>
                        <template v-else>
                            <q-item-label caption>Stok</q-item-label>
                            <q-item-label v-if="Number(product.stock) <= 0" class="text-negative text-weight-medium">Kosong</q-item-label>
                            <q-item-label v-else class="text-weight-medium">{{ formatStock(product.stock, product.unit_options, product.base_unit, product.intact_packs) }}</q-item-label>
                        </template>
                    </q-item-section>
                </q-item>
            </q-list>
            <q-item v-else><q-item-section class="text-grey">{{ emptyText }}</q-item-section></q-item>
        </q-menu>
    </q-input>
</template>

<style scoped>
.search-menu {
    max-height: 380px;
}

.search-menu__added {
    display: flex;
    align-items: center;
    gap: 4px;
}
</style>
