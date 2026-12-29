<script setup>
import { defaultUnitOf, isItemHeldBack } from '../../Composables/catalogItem';
import { formatRupiah } from '../../Composables/useMoneyFormat';
import { formatStock } from '../../Composables/useQuantityFormat';

defineProps({
    quickAccess: { type: Object, required: true },
});

const emit = defineEmits(['add']);
</script>

<template>
    <section class="best">
        <h3>{{ quickAccess.is_pinned ? 'Akses cepat' : 'Barang sering dijual' }}</h3>
        <div class="best__grid">
            <button v-for="(item, index) in quickAccess.items" :key="item.id" type="button" class="best__tile" tabindex="-1" :disabled="isItemHeldBack(item)" @click="emit('add', item)">
                <kbd v-if="index < 9" class="best__key">Alt+{{ index + 1 }}</kbd>
                <b>{{ item.name }}</b>
                <small>{{ formatRupiah(defaultUnitOf(item).price) }} / {{ defaultUnitOf(item).code }}</small>
                <small>stok {{ formatStock(item.stock, item.units, item.base_unit, item.intact_packs) }}</small>
            </button>
        </div>
    </section>
</template>

<style scoped>
.best h3 {
    margin: 0 0 8px;
    font-size: 14px;
    color: var(--app-ink-soft);
}

.best__grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
    gap: 8px;
}

.best__tile {
    position: relative;
    display: flex;
    flex-direction: column;
    gap: 2px;
    padding: 10px 12px;
    border: 1px solid var(--app-line);
    border-radius: 12px;
    background: var(--app-surface);
    text-align: left;
    cursor: pointer;
}

.best__tile:hover:not(:disabled),
.best__tile:focus-visible {
    border-color: var(--q-primary);
}

.best__tile:disabled {
    opacity: 0.5;
    cursor: not-allowed;
}

.best__tile small {
    color: var(--app-mute);
    font-size: 12px;
}

.best__key {
    align-self: flex-start;
    margin-bottom: 4px;
    padding: 1px 5px;
    border: 1px solid var(--app-line);
    border-radius: 4px;
    background: #f3f4f6;
    color: var(--app-ink-soft);
    font-family: inherit;
    font-size: 10px;
}
</style>
