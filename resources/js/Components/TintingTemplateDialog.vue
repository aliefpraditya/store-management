<script setup>
import { computed, ref, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { newUuid } from '../Composables/useCart';
import InfoTip from './InfoTip.vue';
import MoneyInput from './MoneyInput.vue';

const props = defineProps({
    modelValue: { type: Boolean, required: true },
    /** The saved mix being changed ({ color_code, color_name, last_price, base, components, update_url }). */
    template: { type: Object, default: null },
    /** Where the items of the tinting category are searched (`?q=`) and the units of a mix are looked up (`?units[]=`). */
    productsUrl: { type: String, required: true },
});

const emit = defineEmits(['update:modelValue']);

const SEARCH_DELAY_MS = 250;

const form = useForm({ color_code: '', color_name: '', base_product_unit_id: null, base_quantity: '', last_price: '', components: [] });

/**
 * What the form shows of an item beside its fields: its name and the units it can be counted in.
 * @typedef {{name: string, units: {id: number, code: string}[]}} PartItem
 */

/** @type {import('vue').Ref<PartItem|null>} */
const base = ref(null);
/** @type {import('vue').Ref<(PartItem & {key: string})[]>} */
const colorants = ref([]);
const searchedItems = ref([]);
let latestSearchId = 0;

/** Each time the window opens it starts from the mix being changed. */
watch(
    () => props.modelValue,
    (isOpen) => {
        if (!isOpen || !props.template) {
            return;
        }

        const { template } = props;

        form.clearErrors();
        form.color_code = template.color_code;
        form.color_name = template.color_name;
        form.base_product_unit_id = template.base.product_unit_id;
        form.base_quantity = Number(template.base.quantity);
        form.last_price = template.last_price === null ? '' : String(Number(template.last_price));
        form.components = template.components.map((component) => ({ key: newUuid(), product_unit_id: component.product_unit_id, quantity: Number(component.quantity) }));

        loadUnitsOfMix(template);
    },
);

/**
 * Shows the mix at once with the one unit each part holds, then looks up the other units of each item, so a unit can be switched
 * without leaving the window. An item that cannot be found any more keeps its one unit.
 * @param {object} template
 */
async function loadUnitsOfMix(template) {
    const partOf = (part) => ({ name: part.name, units: [{ id: part.product_unit_id, code: part.unit }] });

    base.value = partOf(template.base);
    colorants.value = template.components.map((component, index) => ({ key: form.components[index].key, ...partOf(component) }));

    const unitIds = [template.base.product_unit_id, ...template.components.map((component) => component.product_unit_id)];
    const items = await fetchItems(`units[]=${unitIds.join('&units[]=')}`);
    const unitsOfUnit = (unitId) => items.find((item) => item.unit_options.some((unit) => unit.id === unitId))?.unit_options;

    base.value = { ...base.value, units: unitsOfUnit(template.base.product_unit_id) ?? base.value.units };
    colorants.value = colorants.value.map((colorant, index) => ({ ...colorant, units: unitsOfUnit(template.components[index].product_unit_id) ?? colorant.units }));
}

/**
 * @param {string} query
 * @returns {Promise<{id: number, name: string, sku: string, unit_options: {id: number, code: string}[]}[]>}
 */
async function fetchItems(query) {
    try {
        const response = await fetch(`${props.productsUrl}?${query}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });

        return response.ok ? (await response.json()).data : [];
    } catch {
        return [];
    }
}

/** Looks items up as the user types; an answer that arrives after a newer search was started is dropped. */
function searchItems(typed, update, abort) {
    const term = typed.trim();

    if (term === '') {
        abort();

        return;
    }

    const searchId = ++latestSearchId;

    fetchItems(`q=${encodeURIComponent(term)}`).then((items) => (searchId === latestSearchId ? update(() => (searchedItems.value = items)) : abort()));
}

const partOfItem = (item) => ({ name: item.name, units: item.unit_options.map((unit) => ({ id: unit.id, code: unit.code })) });

function pickBase(item) {
    if (item) {
        base.value = partOfItem(item);
        form.base_product_unit_id = base.value.units[0].id;
    }
}

function addColorant(item) {
    if (item) {
        const part = partOfItem(item);
        const key = newUuid();

        colorants.value.push({ key, ...part });
        form.components.push({ key, product_unit_id: part.units[0].id, quantity: '' });
    }
}

function removeColorant(index) {
    colorants.value.splice(index, 1);
    form.components.splice(index, 1);
}

/** What the server said about the colorants (`components.*`), once each, since several rows can fail the same way. */
const colorantErrors = computed(() => [...new Set(Object.entries(form.errors).filter(([field]) => field.startsWith('components')).map(([, message]) => message))]);

form.transform((data) => ({
    ...data,
    last_price: data.last_price === '' ? null : data.last_price,
    components: data.components.map(({ product_unit_id, quantity }) => ({ product_unit_id, quantity })),
}));

function submit() {
    form.put(props.template.update_url, {
        preserveScroll: true,
        onSuccess: () => emit('update:modelValue', false),
    });
}
</script>

<template>
    <q-dialog :model-value="modelValue" persistent @update:model-value="emit('update:modelValue', $event)">
        <q-card class="tt-dialog">
            <q-form @submit.prevent="submit">
                <q-card-section class="tt-dialog__head">
                    <div class="tt-dialog__title">Ubah template</div>
                    <InfoTip>Hanya mengubah campuran yang ditawarkan ke kasir. Nota yang sudah ada tidak berubah.</InfoTip>
                </q-card-section>

                <q-card-section class="tt-dialog__body">
                    <div class="tt-dialog__pair">
                        <q-input v-model="form.color_code" outlined dense maxlength="30" label="Kode" autofocus :error="!!form.errors.color_code" :error-message="form.errors.color_code" />
                        <q-input v-model="form.color_name" outlined dense maxlength="100" label="Nama" :error="!!form.errors.color_name" :error-message="form.errors.color_name" />
                    </div>

                    <div class="tt-dialog__label">Base per kaleng</div>
                    <div v-if="base" class="tt-dialog__row">
                        <span class="tt-dialog__what">{{ base.name }}</span>
                        <q-input v-model="form.base_quantity" type="number" min="0" step="any" outlined dense hide-bottom-space class="tt-dialog__qty" aria-label="Jumlah base" :error="!!form.errors.base_quantity" />
                        <q-select
                            v-model="form.base_product_unit_id"
                            :options="base.units"
                            option-value="id"
                            option-label="code"
                            emit-value
                            map-options
                            behavior="menu"
                            outlined
                            dense
                            hide-bottom-space
                            class="tt-dialog__unit"
                            aria-label="Satuan base"
                        />
                        <q-btn flat round dense icon="close" aria-label="Ganti base" @click="base = null" />
                    </div>
                    <q-select
                        v-else
                        :model-value="null"
                        :options="searchedItems"
                        option-label="name"
                        option-value="id"
                        label="Cari base"
                        outlined
                        dense
                        use-input
                        hide-selected
                        fill-input
                        behavior="menu"
                        :input-debounce="SEARCH_DELAY_MS"
                        @filter="searchItems"
                        @update:model-value="pickBase"
                    >
                        <template #prepend><q-icon name="search" /></template>
                        <template #option="{ itemProps, opt }">
                            <q-item v-bind="itemProps">
                                <q-item-section>
                                    <q-item-label>{{ opt.name }}</q-item-label>
                                    <q-item-label caption>{{ opt.sku }}</q-item-label>
                                </q-item-section>
                            </q-item>
                        </template>
                        <template #no-option>
                            <q-item><q-item-section class="text-grey">Ketik untuk mencari</q-item-section></q-item>
                        </template>
                    </q-select>
                    <p v-if="form.errors.base_quantity" class="tt-dialog__error">{{ form.errors.base_quantity }}</p>

                    <div class="tt-dialog__label">Pewarna per kaleng</div>
                    <p v-if="colorants.length === 0" class="tt-dialog__hint">Belum ada.</p>
                    <div v-for="(colorant, index) in colorants" :key="colorant.key" class="tt-dialog__row">
                        <span class="tt-dialog__what">{{ colorant.name }}</span>
                        <q-input v-model="form.components[index].quantity" type="number" min="0" step="any" outlined dense hide-bottom-space class="tt-dialog__qty" :aria-label="`Jumlah ${colorant.name}`" :error="!!form.errors[`components.${index}.quantity`]" />
                        <q-select
                            v-model="form.components[index].product_unit_id"
                            :options="colorant.units"
                            option-value="id"
                            option-label="code"
                            emit-value
                            map-options
                            behavior="menu"
                            outlined
                            dense
                            hide-bottom-space
                            class="tt-dialog__unit"
                            :aria-label="`Satuan ${colorant.name}`"
                        />
                        <q-btn flat round dense icon="close" :aria-label="`Hapus ${colorant.name}`" @click="removeColorant(index)" />
                    </div>
                    <p v-for="message in colorantErrors" :key="message" class="tt-dialog__error">{{ message }}</p>
                    <q-select
                        :model-value="null"
                        :options="searchedItems"
                        option-label="name"
                        option-value="id"
                        label="Tambah pewarna"
                        outlined
                        dense
                        use-input
                        hide-selected
                        fill-input
                        behavior="menu"
                        :input-debounce="SEARCH_DELAY_MS"
                        @filter="searchItems"
                        @update:model-value="addColorant"
                    >
                        <template #prepend><q-icon name="add" /></template>
                        <template #option="{ itemProps, opt }">
                            <q-item v-bind="itemProps">
                                <q-item-section>
                                    <q-item-label>{{ opt.name }}</q-item-label>
                                    <q-item-label caption>{{ opt.sku }}</q-item-label>
                                </q-item-section>
                            </q-item>
                        </template>
                        <template #no-option>
                            <q-item><q-item-section class="text-grey">Ketik untuk mencari</q-item-section></q-item>
                        </template>
                    </q-select>

                    <MoneyInput v-model="form.last_price" allow-decimal outlined dense prefix="Rp" label="Harga terakhir / kaleng" :error="!!form.errors.last_price" :error-message="form.errors.last_price" />
                </q-card-section>

                <q-card-actions align="right">
                    <q-btn flat no-caps label="Batal" v-close-popup />
                    <q-btn type="submit" color="primary" unelevated no-caps label="Simpan" :disable="base === null" :loading="form.processing" />
                </q-card-actions>
            </q-form>
        </q-card>
    </q-dialog>
</template>

<style scoped>
.tt-dialog {
    display: flex;
    flex-direction: column;
    width: 600px;
    max-width: 94vw;
    max-height: 92vh;
}

.tt-dialog__head {
    display: flex;
    gap: 6px;
    align-items: center;
}

.tt-dialog__title {
    font-size: 17px;
    font-weight: 700;
}

.tt-dialog__body {
    display: flex;
    flex-direction: column;
    gap: 10px;
    overflow-y: auto;
}

.tt-dialog__pair {
    display: grid;
    grid-template-columns: 1fr 2fr;
    gap: 8px;
}

.tt-dialog__label {
    color: var(--app-ink-soft);
    font-size: 12px;
    font-weight: 600;
}

.tt-dialog__row {
    display: flex;
    gap: 8px;
    align-items: center;
}

.tt-dialog__what {
    flex: 1;
    min-width: 0;
    overflow-wrap: anywhere;
}

.tt-dialog__qty {
    width: 96px;
}

.tt-dialog__unit {
    width: 96px;
}

.tt-dialog__hint {
    margin: 0;
    color: var(--app-mute);
    font-size: 12.5px;
}

.tt-dialog__error {
    margin: 0;
    color: var(--q-negative);
    font-size: 12px;
}
</style>
