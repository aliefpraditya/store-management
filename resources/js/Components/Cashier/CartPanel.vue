<script setup>
import { stockTextOf } from '../../Composables/catalogItem';
import { formatRupiah } from '../../Composables/useMoneyFormat';
import { formatQuantity } from '../../Composables/useQuantityFormat';

defineProps({
    /** What {@see useCart} gives; the quantity of a line is typed straight into it. */
    cart: { type: Object, required: true },
    selectedLineKey: { type: [String, Number], default: null },
    isBrowsingLines: { type: Boolean, required: true },
    heldCount: { type: Number, required: true },
});

const emit = defineEmits(['line-keydown', 'set-unit', 'edit-tinted', 'clear', 'hold', 'pay']);

/**
 * The colorants of a tinted line as one text (`Merah 0,6 LTR + Kuning 0,1 LTR`). A mix takes up to six, so the cart line cuts
 * the text to one row and shows all of it as a tooltip, instead of growing taller.
 * @param {object} line
 * @returns {string}
 */
const colorantsTextOf = (line) => line.tinting.components.map((component) => `${component.name} ${formatQuantity(component.quantity)} ${component.unit}`).join(' + ');
</script>

<template>
    <section class="cart">
        <div class="cart__lines">
            <p v-if="cart.isEmpty.value" class="cart__empty">Keranjang kosong</p>

            <div v-for="line in cart.lines.value" :key="line.key" class="line" :class="{ 'line--over': cart.isOverStock(line), 'line--empty': cart.quantityOf(line) <= 0, 'line--selected': line.key === selectedLineKey, 'line--browsing': isBrowsingLines && line.key === selectedLineKey }">
                <template v-if="cart.isTinted(line)">
                    <div class="line__name line__name--tinted">
                        <b>{{ line.tinting.color_code }} - {{ line.tinting.color_name }} <q-badge color="primary" outline label="Tinting" /></b>
                        <small class="line__clip" :title="`Base: ${line.product.name}`">{{ formatRupiah(cart.priceOf(line)) }} / kaleng · Base: {{ line.product.name }} {{ formatQuantity(line.tinting.base_quantity) }} {{ cart.unitOf(line).code }}</small>
                        <small v-if="line.tinting.components.length > 0" class="line__clip" :title="colorantsTextOf(line)">Pewarna ({{ line.tinting.components.length }}): {{ colorantsTextOf(line) }}</small>
                    </div>
                    <q-input
                        v-model="line.quantity"
                        type="number"
                        min="1"
                        step="1"
                        outlined
                        dense
                        hide-bottom-space
                        class="line__quantity"
                        :aria-label="`Jumlah kaleng ${line.tinting.color_code}`"
                        @keydown="emit('line-keydown', $event, line, 'quantity')"
                    />
                    <q-btn flat dense no-caps icon="edit" label="Ubah" tabindex="-1" :aria-label="`Ubah campuran ${line.tinting.color_code} ${line.tinting.color_name}`" @click="emit('edit-tinted', line)" />
                </template>
                <template v-else>
                    <div class="line__name">
                        <b>{{ line.product.name }}</b>
                        <small v-if="cart.isOverStock(line)" class="line__warning">{{ cart.stockWarningOf(line) }} {{ stockTextOf(line) }}. Sisanya inden.</small>
                        <small v-else>{{ formatRupiah(cart.priceOf(line)) }} / {{ cart.unitOf(line).code }}</small>
                    </div>
                    <q-input
                        v-model="line.quantity"
                        type="number"
                        min="0"
                        step="any"
                        outlined
                        dense
                        hide-bottom-space
                        class="line__quantity"
                        :aria-label="`Jumlah ${line.product.name}`"
                        @keydown="emit('line-keydown', $event, line, 'quantity')"
                    />
                    <q-select
                        :model-value="cart.unitOf(line).code"
                        :options="line.product.units.map((unit) => unit.code)"
                        outlined
                        dense
                        hide-bottom-space
                        class="line__unit"
                        :aria-label="`Satuan ${line.product.name}`"
                        @update:model-value="emit('set-unit', line, $event)"
                        @keydown="emit('line-keydown', $event, line, 'unit')"
                    />
                </template>
                <b class="line__subtotal">{{ formatRupiah(cart.subtotalOf(line)) }}</b>
                <q-btn flat round dense icon="close" color="grey-7" tabindex="-1" :aria-label="`Hapus ${line.product.name}`" @click="cart.remove(line)" />
            </div>
        </div>

        <footer class="cart__foot">
            <div class="cart__total">
                <span>Total <small>({{ cart.lines.value.length }} baris, {{ formatQuantity(cart.lines.value.reduce((sum, line) => sum + cart.quantityOf(line), 0)) }} item)</small></span>
                <b>{{ formatRupiah(cart.total.value) }}</b>
            </div>
            <div class="cart__buttons">
                <q-btn flat no-caps color="grey-8" tabindex="-1" label="Kosongkan (F8)" :disable="cart.isEmpty.value" @click="emit('clear')" />
                <q-btn flat no-caps color="grey-8" icon="pause_circle" tabindex="-1" :disable="cart.isEmpty.value && heldCount === 0" @click="emit('hold')">
                    <span>{{ cart.isEmpty.value ? 'Panggil' : 'Tahan' }} (F4)</span>
                    <q-badge v-if="heldCount > 0" color="orange" floating :label="heldCount" />
                    <q-tooltip>{{ cart.isEmpty.value ? 'Panggil keranjang yang ditahan' : 'Tahan keranjang ini supaya antrean jalan, panggil lagi dengan F4 saat keranjang kosong' }}</q-tooltip>
                </q-btn>
                <q-btn color="primary" unelevated no-caps size="lg" class="cart__pay" tabindex="-1" :label="cart.hasOverStock.value ? 'Bayar & Pesan (F9)' : 'Bayar (F9)'" :disable="cart.isEmpty.value" @click="emit('pay')" />
            </div>
        </footer>
    </section>
</template>

<style scoped>
.cart {
    display: flex;
    flex-direction: column;
    min-height: 0;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
    background: var(--app-surface);
}

.cart__lines {
    flex: 1;
    overflow-y: auto;
}

.cart__empty {
    margin: 0;
    padding: 36px 16px;
    color: var(--app-mute);
    text-align: center;
}

.line {
    display: grid;
    grid-template-columns: minmax(0, 1fr) 84px 92px auto auto;
    align-items: center;
    gap: 8px;
    padding: 10px 14px;
    border-bottom: 1px solid var(--app-line);
}

.line--over,
.line--empty {
    background: #fff5f6;
}

.line--empty .line__subtotal {
    color: #be123c;
}

.line--browsing {
    outline: 2px solid var(--q-primary);
    outline-offset: -2px;
    background: #fff1f1;
}

.line__name b,
.line__name small {
    display: block;
}

.line__name small {
    color: var(--app-mute);
    font-size: 12px;
}

.line__name--tinted {
    min-width: 0;
}

.line__name .line__clip {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.line__name .line__warning {
    color: #be123c;
    font-weight: 600;
}

.line__subtotal {
    min-width: 96px;
    text-align: right;
}

.cart__foot {
    padding: 14px;
    border-top: 1px solid var(--app-line);
}

.cart__total {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    margin-bottom: 10px;
}

.cart__total small {
    color: var(--app-mute);
}

.cart__total b {
    font-size: 26px;
}

.cart__buttons {
    display: flex;
    gap: 8px;
}

.cart__pay {
    flex: 1;
}
</style>
