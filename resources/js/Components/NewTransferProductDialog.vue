<script setup>
import { computed, ref, watch } from 'vue';
import { postJson } from '../Composables/postJson';
import InfoTip from './InfoTip.vue';
import MoneyInput from './MoneyInput.vue';
import PickOrCreateSelect from './PickOrCreateSelect.vue';

const props = defineProps({
    modelValue: { type: Boolean, required: true },
    /** Where the new item is posted. */
    url: { type: String, required: true },
    /** The SKU the form starts with. */
    suggestedSku: { type: String, required: true },
    /** The categories that can be chosen. @type {{id: number, name: string}[]} */
    categories: { type: Array, required: true },
    /** What the form starts from: the name the goods came with, their base unit (the new item's only unit) and the sender's selling price when it is for that unit. @type {{name: string, unit_code: string, selling_price: string|null}} */
    starting: { type: Object, required: true },
});

const emit = defineEmits(['update:modelValue', 'created']);

const name = ref('');
const sku = ref('');
const category = ref(null);
const costPrice = ref('');
const sellingPrice = ref('');
const isSaving = ref(false);
const errorMessage = ref('');

/** Each time the window opens it starts from what the goods came with, with the next free SKU. */
watch(
    () => props.modelValue,
    (isOpen) => {
        if (!isOpen) {
            return;
        }

        name.value = props.starting.name;
        sku.value = props.suggestedSku;
        category.value = null;
        costPrice.value = '';
        sellingPrice.value = props.starting.selling_price === null ? '' : String(Number(props.starting.selling_price));
        errorMessage.value = '';
    },
);

const canSave = computed(() => name.value.trim() !== '' && sku.value.trim() !== '' && category.value !== null && costPrice.value !== '' && sellingPrice.value !== '');

async function save() {
    isSaving.value = true;
    errorMessage.value = '';

    try {
        const product = await postJson(props.url, {
            name: name.value.trim(),
            sku: sku.value.trim(),
            category: { id: category.value.id, name: category.value.name },
            unit_code: props.starting.unit_code,
            cost_price: costPrice.value,
            selling_price: sellingPrice.value,
        });

        emit('created', product);
        emit('update:modelValue', false);
    } catch (error) {
        errorMessage.value = error.message;
    } finally {
        isSaving.value = false;
    }
}
</script>

<template>
    <q-dialog :model-value="modelValue" persistent @update:model-value="emit('update:modelValue', $event)">
        <q-card class="new-product">
            <q-form @submit.prevent="save">
                <q-card-section class="new-product__title">
                    Barang baru
                    <InfoTip>Dibuat dengan satuan {{ starting.unit_code }} saja. Satuan lain, barcode, dan merek dilengkapi nanti di Daftar Barang.</InfoTip>
                </q-card-section>

                <q-card-section class="new-product__fields">
                    <q-banner v-if="errorMessage" rounded class="bg-red-1 text-negative">{{ errorMessage }}</q-banner>

                    <q-input v-model="name" outlined label="Nama barang" maxlength="255" />
                    <q-input v-model="sku" outlined label="SKU" maxlength="64" />
                    <PickOrCreateSelect v-model="category" :options="categories" label="Kategori" record-name="kategori" />
                    <q-input :model-value="starting.unit_code" outlined label="Satuan dasar" readonly />
                    <MoneyInput v-model="costPrice" outlined label="Harga beli" prefix="Rp" :suffix="`/ ${starting.unit_code}`" />
                    <MoneyInput v-model="sellingPrice" outlined label="Harga jual" prefix="Rp" :suffix="`/ ${starting.unit_code}`" />
                </q-card-section>

                <q-card-actions align="right" class="q-pa-md">
                    <q-btn flat no-caps label="Batal" @click="emit('update:modelValue', false)" />
                    <q-btn type="submit" color="primary" unelevated no-caps label="Simpan dan pilih" :loading="isSaving" :disable="!canSave" />
                </q-card-actions>
            </q-form>
        </q-card>
    </q-dialog>
</template>

<style scoped>
.new-product {
    width: 460px;
    max-width: 94vw;
    border-radius: var(--app-radius);
}

.new-product__title {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 17px;
    font-weight: 700;
}

.new-product__fields {
    display: flex;
    flex-direction: column;
    gap: 14px;
}
</style>
