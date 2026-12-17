<script setup>
import { nextTick, ref } from 'vue';
import ProductSearchSelect from './ProductSearchSelect.vue';

const props = defineProps({
    modelValue: { type: Boolean, required: true },
    searchUrl: { type: String, required: true },
    isCountingArrivals: { type: Boolean, default: false },
    /** Whether the page is still sending the last product, so a second Enter does not add it twice. */
    isAdding: { type: Boolean, default: false },
});

/** `add` carries `{ product_id, parts }`; the page sends it and calls {@see reset} once the product is in. */
const emit = defineEmits(['update:modelValue', 'add']);

const productToAdd = ref(null);

/**
 * The count typed for the picked product, one part per unit (1 ROL and 200 MTR are two parts), like a row of the table.
 * @type {import('vue').Ref<{unit_code: string, quantity: string}[]>}
 */
const addedParts = ref([]);

const productSearchField = ref(null);
const firstQuantityField = ref(null);

/** Only the first quantity box is kept, to move the cursor there once a product is picked. */
function trackFirstQuantityField(field, partIndex) {
    if (partIndex === 0) {
        firstQuantityField.value = field;
    }
}

/**
 * A picked product waits for its quantity, so adding and counting it is one step.
 * @param {{id: number, base_unit: string}|null} product
 */
function pickProduct(product) {
    if (product === null) {
        return;
    }

    addedParts.value = [{ unit_code: product.base_unit, quantity: '' }];
    nextTick(() => firstQuantityField.value?.focus());
}

function addPart() {
    const unusedUnitCode = productToAdd.value.units.find((unitCode) => !addedParts.value.some((part) => part.unit_code === unitCode));

    addedParts.value.push({ unit_code: unusedUnitCode ?? productToAdd.value.units[0], quantity: '' });
}

/** A unit left empty is not part of the count. */
function submit() {
    if (productToAdd.value === null || props.isAdding) {
        return;
    }

    const filledParts = addedParts.value.filter((part) => part.quantity !== '' && part.quantity !== null);

    if (filledParts.length === 0) {
        firstQuantityField.value?.focus();

        return;
    }

    emit('add', { product_id: productToAdd.value.id, parts: filledParts });
}

/** Keeps the dialog open and back on the search box, so a shelf can be counted item after item without touching the mouse. */
function reset() {
    productToAdd.value = null;
    nextTick(() => productSearchField.value?.focus());
}

defineExpose({ reset });
</script>

<template>
    <q-dialog :model-value="modelValue" @update:model-value="emit('update:modelValue', $event)" @hide="productToAdd = null">
        <q-card class="opname-add">
            <q-card-section>
                <div class="opname-add__title">Tambah dan hitung barang</div>
                <ProductSearchSelect
                    ref="productSearchField"
                    v-model="productToAdd"
                    :search-url="searchUrl"
                    label="Cari nama, merek, atau SKU"
                    autofocus
                    @update:model-value="pickProduct"
                />
                <div v-if="productToAdd" class="opname-add__count">
                    <small v-if="productToAdd.brand" class="opname-add__brand">Merek {{ productToAdd.brand }}</small>
                    <div v-for="(part, partIndex) in addedParts" :key="partIndex" class="opname-add__part">
                        <q-input
                            :ref="(field) => trackFirstQuantityField(field, partIndex)"
                            v-model="part.quantity"
                            type="number"
                            min="0"
                            step="any"
                            outlined
                            dense
                            hide-bottom-space
                            :placeholder="isCountingArrivals ? 'jumlah datang' : 'isi hitungan'"
                            class="opname-add__quantity"
                            :aria-label="`Jumlah ${productToAdd.name}`"
                            @keydown.enter.prevent="submit"
                        />
                        <q-select
                            v-model="part.unit_code"
                            :options="productToAdd.units"
                            outlined
                            dense
                            hide-bottom-space
                            class="opname-add__unit"
                            :aria-label="`Satuan ${productToAdd.name}`"
                        />
                        <q-btn
                            v-if="partIndex > 0"
                            flat
                            round
                            dense
                            size="sm"
                            icon="close"
                            color="grey-7"
                            aria-label="Hapus satuan"
                            @click="addedParts.splice(partIndex, 1)"
                        />
                    </div>
                    <q-btn
                        v-if="addedParts.length < productToAdd.units.length"
                        flat
                        dense
                        no-caps
                        icon="add"
                        label="Satuan lain"
                        color="grey-8"
                        class="opname-add__more-units"
                        @click="addPart"
                    />
                </div>
            </q-card-section>
            <q-card-actions align="right">
                <q-btn flat no-caps label="Tutup" v-close-popup />
                <q-btn v-if="productToAdd" unelevated no-caps color="primary" label="Tambah" :loading="isAdding" @click="submit" />
            </q-card-actions>
        </q-card>
    </q-dialog>
</template>

<style scoped>
.opname-add {
    width: 460px;
    max-width: 92vw;
}

.opname-add__title {
    margin-bottom: 14px;
    font-size: 15px;
    font-weight: 700;
}

.opname-add__count {
    display: flex;
    flex-direction: column;
    gap: 8px;
    margin-top: 12px;
}

.opname-add__brand {
    color: #64748b;
}

.opname-add__part {
    display: flex;
    align-items: center;
    gap: 6px;
}

.opname-add__quantity {
    width: 130px;
}

.opname-add__unit {
    width: 104px;
}

.opname-add__more-units {
    align-self: flex-start;
}
</style>
