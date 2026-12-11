<script setup>
import { computed, ref, watch } from 'vue';
import { useQuasar } from 'quasar';
import { formatStock } from '../Composables/useQuantityFormat';

const props = defineProps({
    /** Endpoint that answers `?q=` with `{ data: product[] }`. */
    searchUrl: { type: String, required: true },
    /** Products already on the nota, shown as added and not added twice. */
    addedProductIds: { type: Array, default: () => [] },
});

const emit = defineEmits(['add']);

const RESULT_LIMIT = 60;
const DEBOUNCE_MS = 300;

const $q = useQuasar();

const term = ref('');
const results = ref([]);
const isLoading = ref(false);
const isMenuOpen = ref(false);
const highlightedIndex = ref(0);

let latestRequestId = 0;
let searchTimer = null;

const addedIds = computed(() => new Set(props.addedProductIds));

const emptyText = computed(() => (isLoading.value ? 'Mencari…' : 'Tidak ditemukan.'));

async function search() {
    const requestId = ++latestRequestId;
    isLoading.value = true;

    try {
        const response = await fetch(`${props.searchUrl}?q=${encodeURIComponent(term.value.trim())}&stock_info=1&limit=${RESULT_LIMIT}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });

        if (!response.ok) {
            throw new Error('Lookup failed');
        }

        const { data } = await response.json();

        if (requestId === latestRequestId) {
            results.value = data;
            highlightedIndex.value = 0;
        }
    } catch {
        if (requestId === latestRequestId) {
            $q.notify({ type: 'negative', position: 'top', message: 'Pencarian barang gagal. Periksa koneksi atau masuk ulang, lalu coba lagi.' });
        }
    } finally {
        if (requestId === latestRequestId) {
            isLoading.value = false;
        }
    }
}

watch(term, (typed) => {
    clearTimeout(searchTimer);

    if (typed.trim() === '') {
        latestRequestId++;
        results.value = [];
        isLoading.value = false;
        isMenuOpen.value = false;

        return;
    }

    isMenuOpen.value = true;
    searchTimer = setTimeout(search, DEBOUNCE_MS);
});

/** Adding clears the box (which also closes the list) and keeps the cursor in it, ready for the next search. */
function addProduct(product) {
    if (addedIds.value.has(product.id)) {
        return;
    }

    emit('add', product);
    term.value = '';
}

function moveHighlight(step) {
    if (results.value.length === 0) {
        return;
    }

    highlightedIndex.value = (highlightedIndex.value + step + results.value.length) % results.value.length;
}

function addHighlighted() {
    const product = results.value[highlightedIndex.value];

    if (product) {
        addProduct(product);
    }
}

/** The clear button (x) hands over null instead of an empty text, which the rest of this component would choke on. */
function setTerm(typed) {
    term.value = typed ?? '';
}

function reopenMenu() {
    isMenuOpen.value = term.value.trim() !== '';
}
</script>

<template>
    <q-input
        :model-value="term"
        outlined
        dense
        clearable
        placeholder="Cari barang (nama, merek, atau SKU), lalu klik atau Enter untuk menambah"
        @update:model-value="setTerm"
        @focus="reopenMenu"
        @blur="isMenuOpen = false"
        @keydown.down.prevent="moveHighlight(1)"
        @keydown.up.prevent="moveHighlight(-1)"
        @keydown.enter.prevent="addHighlighted"
        @keydown.esc="isMenuOpen = false"
    >
        <template #prepend><q-icon name="search" /></template>

        <q-menu v-model="isMenuOpen" persistent no-focus no-refocus no-parent-event fit class="search-menu">
            <q-list v-if="results.length > 0" separator @mousedown.prevent>
                <q-item
                    v-for="(product, index) in results"
                    :key="product.id"
                    clickable
                    :active="index === highlightedIndex && !addedIds.has(product.id)"
                    active-class="bg-blue-1"
                    :class="{ 'text-grey-6': addedIds.has(product.id) }"
                    @click="addProduct(product)"
                >
                    <q-item-section>
                        <q-item-label>{{ product.name }}</q-item-label>
                        <q-item-label caption>{{ [product.brand, product.sku].filter(Boolean).join(' · ') }}</q-item-label>
                    </q-item-section>
                    <q-item-section side>
                        <q-item-label v-if="addedIds.has(product.id)" caption class="search-menu__added"><q-icon name="check_circle" color="positive" /> Sudah di nota</q-item-label>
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
