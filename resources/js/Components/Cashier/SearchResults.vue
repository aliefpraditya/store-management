<script setup>
import { isItemHeldBack } from '../../Composables/catalogItem';
import { formatRupiah } from '../../Composables/useMoneyFormat';
import { formatQuantity, formatStock } from '../../Composables/useQuantityFormat';

defineProps({
    items: { type: Array, required: true },
    /** The result and unit the arrow keys stand on. */
    highlightedIndex: { type: Number, required: true },
    highlightedUnitIndex: { type: Number, required: true },
    hasMore: { type: Boolean, required: true },
    isLoadingMore: { type: Boolean, required: true },
});

const emit = defineEmits(['add', 'load-more']);
</script>

<template>
    <ul class="finder__results">
        <li v-for="(item, itemIndex) in items" :key="item.id" class="item" :class="{ 'item--highlight': itemIndex === highlightedIndex }">
            <div class="item__info">
                <b>{{ item.name }}</b>
                <small :class="{ item__empty: Number(item.stock) <= 0 || item.is_being_counted }">{{ item.sku }} · {{ item.is_being_counted ? 'sedang opname, belum bisa dijual' : Number(item.stock) <= 0 ? 'stok habis, bisa diinden' : `stok ${formatStock(item.stock, item.units, item.base_unit, item.intact_packs)}` }}<template v-if="Number(item.reserved) > 0"> · {{ formatQuantity(item.reserved) }} {{ item.base_unit }} disisihkan untuk pesanan</template></small>
            </div>
            <div class="item__units">
                <q-btn
                    v-for="(unit, unitIndex) in item.units"
                    :key="unit.id"
                    :outline="!(itemIndex === highlightedIndex && unitIndex === highlightedUnitIndex)"
                    :unelevated="itemIndex === highlightedIndex && unitIndex === highlightedUnitIndex"
                    no-caps
                    dense
                    color="primary"
                    class="item__unit"
                    tabindex="-1"
                    :disable="isItemHeldBack(item)"
                    :aria-label="`Tambah ${item.name} ${unit.code}`"
                    @click="emit('add', item, unit)"
                >
                    <span>{{ unit.code }}</span>
                    <small>{{ formatRupiah(unit.price) }}</small>
                </q-btn>
            </div>
        </li>
    </ul>

    <q-btn v-if="hasMore" flat no-caps dense color="primary" icon="expand_more" label="Tampilkan lebih banyak" :loading="isLoadingMore" tabindex="-1" class="finder__more" @click="emit('load-more')">
        <q-tooltip>Urutan: paling cocok dengan nama atau SKU, lalu yang ada stok, lalu harga tertinggi. Panah bawah di barang terakhir juga memuat lanjutannya.</q-tooltip>
    </q-btn>
</template>

<style scoped>
.item--highlight {
    border-color: var(--q-primary);
    outline: 2px solid var(--q-primary);
    outline-offset: -1px;
}

.finder__more {
    flex-shrink: 0;
}

.finder__results {
    flex: 1;
    margin: 0;
    padding: 0;
    overflow-y: auto;
    list-style: none;
}

.item {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 8px 16px;
    margin-bottom: 8px;
    padding: 10px 14px;
    border: 1px solid var(--app-line);
    border-radius: 12px;
    background: var(--app-surface);
}

.item__info b,
.item__info small {
    display: block;
}

.item__info small {
    color: var(--app-mute);
    font-size: 12px;
}

.item__info .item__empty {
    color: #be123c;
    font-weight: 600;
}

.item__units {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
}

.item__unit :deep(.q-btn__content) {
    flex-direction: column;
    line-height: 1.2;
}

.item__unit small {
    font-size: 11px;
}
</style>
