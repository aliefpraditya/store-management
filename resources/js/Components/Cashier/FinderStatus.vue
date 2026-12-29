<script setup>
import { formatQuantity } from '../../Composables/useQuantityFormat';
import { SORT_OPTIONS } from '../../Composables/useSearchSort';

defineProps({
    /** What the search box holds, split into the quantity prefix and the term. */
    searchParts: { type: Object, required: true },
    lookupTerm: { type: String, required: true },
    isLookupPending: { type: Boolean, required: true },
    resultCount: { type: Number, required: true },
    /** What {@see useSearchSort} gives. */
    searchSort: { type: Object, required: true },
});
</script>

<template>
    <div class="finder__status">
        <p v-if="lookupTerm !== '' && isLookupPending && resultCount === 0" class="finder__hint"><q-spinner size="14px" class="q-mr-xs" />Mencari…</p>
        <p v-else-if="lookupTerm !== '' && resultCount === 0" class="finder__hint">Tidak ada barang yang cocok.</p>
        <p v-else class="finder__hint"><template v-if="searchParts.isPrefixed">Jumlah: {{ formatQuantity(searchParts.quantity) }}</template></p>

        <div v-if="lookupTerm !== ''" class="finder__sorts">
            <span>Urut</span>
            <q-btn
                v-for="option in SORT_OPTIONS"
                :key="option.key"
                dense
                no-caps
                size="sm"
                tabindex="-1"
                :outline="searchSort.directionOf(option.key) === null"
                :unelevated="searchSort.directionOf(option.key) !== null"
                :color="searchSort.directionOf(option.key) === null ? 'grey-7' : 'primary'"
                :icon-right="searchSort.directionOf(option.key) === 'desc' ? 'arrow_downward' : searchSort.directionOf(option.key) === 'asc' ? 'arrow_upward' : undefined"
                :label="option.label"
                @click="searchSort.toggle(option.key)"
            >
                <q-badge v-if="searchSort.sorts.value.length > 1 && searchSort.rankOf(option.key) !== null" color="orange" floating rounded>{{ searchSort.rankOf(option.key) }}</q-badge>
                <q-tooltip>Klik untuk mengurutkan: naik ({{ option.ascendingHint }}), turun ({{ option.descendingHint }}), lalu lepas. Pilih keduanya untuk urutan bertingkat: yang dipilih dulu didahulukan.</q-tooltip>
            </q-btn>
        </div>
    </div>
</template>

<style scoped>
.finder__status {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
}

.finder__sorts {
    display: flex;
    flex-shrink: 0;
    align-items: center;
    gap: 6px;
    color: var(--app-mute);
    font-size: 13px;
}

.finder__hint {
    margin: 0;
    color: var(--app-mute);
    font-size: 13px;
}
</style>
