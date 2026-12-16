<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import { useQuasar } from 'quasar';
import { postJson } from '../../Composables/postJson';
import { newUuid } from '../../Composables/useCart';
import { formatRupiah } from '../../Composables/useMoneyFormat';
import { formatQuantity } from '../../Composables/useQuantityFormat';
import { useDiscardGuard } from '../../Composables/useDiscardGuard';
import DialogCloseButton from '../DialogCloseButton.vue';
import MoneyInput from '../MoneyInput.vue';

const props = defineProps({
    modelValue: { type: Boolean, required: true },
    /** Endpoint of the cashier's item lookup; answers `?q=` and `?units[]=` with `{ data: item[] }`. */
    productsUrl: { type: String, required: true },
    /** Where saved mixes are searched (GET `?q=`) and a mix is saved (POST). */
    templatesUrl: { type: String, required: true },
    /** The cart line being changed, or null for a new mix. */
    line: { type: Object, default: null },
});

/**
 * `confirm` carries what the cart needs to add or replace a tinted line: the base item with its unit and the number of cans
 * (`quantity`: one for a new mix, what the line already has when it is changed), and the `tinting` the sale request sends
 * (colour, and the price, base quantity and colorants of one can).
 */
const emit = defineEmits(['update:modelValue', 'confirm', 'hidden']);

const SEARCH_DELAY_MS = 250;

const $q = useQuasar();

/**
 * @typedef {{key: string, name: string, unitId: number, units: {id: number, code: string}[], quantity: number|string}} ColorantRow
 * @typedef {{item: object, unitId: number}} BaseChoice
 */

/**
 * A mix is sold by the can: `price`, `baseQuantity` and the colorants are for ONE can. How many cans are sold is set on the
 * cart line, like the quantity of any other line.
 */
const blankForm = () => ({ colorCode: '', colorName: '', price: '', baseQuantity: '', /** @type {BaseChoice|null} */ base: null, /** @type {ColorantRow[]} */ colorants: [], shouldSaveTemplate: true });

const form = ref(blankForm());

/** The form as it was when the dialog opened (blank, or the line being changed), to tell whether anything was typed since. */
const openedSnapshot = ref(JSON.stringify(form.value));
const isDirty = computed(() => JSON.stringify(form.value) !== openedSnapshot.value);
const { requestClose } = useDiscardGuard(isDirty, () => emit('update:modelValue', false));
const baseOptions = ref([]);
const colorantOptions = ref([]);
const templateOptions = ref([]);
const isSaving = ref(false);
const colorantSearch = ref(null);
const colorantQuantityInputs = ref([]);
let latestSearchId = 0;

const baseUnit = computed(() => form.value.base?.item.units.find((unit) => unit.id === form.value.base.unitId) ?? null);

/** What is still missing before the mix can go into the cart, in words for the cashier, or null when it is complete. */
const problem = computed(() => {
    if (form.value.colorCode.trim() === '') {
        return 'Isi kode.';
    }

    if (form.value.colorName.trim() === '') {
        return 'Isi nama.';
    }

    if (form.value.base === null) {
        return 'Pilih base.';
    }

    if (!(Number(form.value.baseQuantity) > 0)) {
        return 'Isi jumlah base.';
    }

    if (form.value.colorants.some((colorant) => !(Number(colorant.quantity) > 0))) {
        return 'Isi jumlah pewarna.';
    }

    if (!(Number(form.value.price) > 0)) {
        return 'Isi harga.';
    }

    return null;
});

const unitCodeOf = (colorant) => colorant.units.find((unit) => unit.id === colorant.unitId)?.code ?? '';

/** A mix being changed starts from what the line holds; a new one starts empty. */
watch(
    () => props.modelValue,
    (isOpen) => {
        if (!isOpen) {
            return;
        }

        const line = props.line;

        form.value = line
            ? {
                  colorCode: line.tinting.color_code,
                  colorName: line.tinting.color_name,
                  price: String(line.tinting.price),
                  baseQuantity: line.tinting.base_quantity,
                  base: { item: line.product, unitId: line.unitId },
                  colorants: line.tinting.components.map((component) => ({ key: newUuid(), name: component.name, unitId: component.product_unit_id, units: [{ id: component.product_unit_id, code: component.unit }], quantity: component.quantity })),
                  shouldSaveTemplate: false,
              }
            : blankForm();
        openedSnapshot.value = JSON.stringify(form.value);
        isSaving.value = false;
        baseOptions.value = [];
        colorantOptions.value = [];
    },
);

/**
 * Looks items up as the user types; an answer that arrives after a newer search was started is dropped.
 * @param {import('vue').Ref<object[]>} target where the found items go
 */
function searchItemsInto(target) {
    return (typed, update, abort) => {
        const term = typed.trim();

        if (term === '') {
            abort();

            return;
        }

        const searchId = ++latestSearchId;

        fetch(`${props.productsUrl}?q=${encodeURIComponent(term)}&for=tinting`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then((response) => (response.ok ? response.json() : { data: [] }))
            .catch(() => ({ data: [] }))
            .then(({ data }) => (searchId === latestSearchId ? update(() => (target.value = data)) : abort()));
    };
}

const searchBases = searchItemsInto(baseOptions);
const searchColorants = searchItemsInto(colorantOptions);

/** The saved mixes matching the term, or the latest ones when nothing is typed. */
function searchTemplates(typed, update) {
    fetch(`${props.templatesUrl}?q=${encodeURIComponent(typed.trim())}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
        .then((response) => (response.ok ? response.json() : { data: [] }))
        .catch(() => ({ data: [] }))
        .then(({ data }) => update(() => (templateOptions.value = data)));
}

const defaultUnitOf = (item) => item.units.find((unit) => unit.is_default_sale) ?? item.units[0];

function pickBase(item) {
    if (item) {
        form.value.base = { item, unitId: defaultUnitOf(item).id };
    }
}

function addColorant(item) {
    if (!item) {
        return;
    }

    form.value.colorants.push({ key: newUuid(), name: item.name, unitId: defaultUnitOf(item).id, units: item.units.map((unit) => ({ id: unit.id, code: unit.code })), quantity: '' });
    nextTick(() => colorantQuantityInputs.value[form.value.colorants.length - 1]?.focus());
}

/** Enter in a colorant's amount goes back to the colorant search, ready for the next one. */
function nextColorant() {
    colorantSearch.value?.focus();
}

/** The items of these units, as the lookup gives them; a unit that is not valid any more is missing from the answer. */
async function itemsOfUnits(unitIds) {
    const query = unitIds.map((unitId) => `units[]=${unitId}`).join('&');
    const response = await fetch(`${props.productsUrl}?${query}&for=tinting`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });

    return response.ok ? (await response.json()).data : [];
}

/** Fills the whole form from a saved mix; its base and colorants are looked up again, so stock and units are current. */
async function applyTemplate(template) {
    if (!template) {
        return;
    }

    const items = await itemsOfUnits([template.base.product_unit_id, ...template.components.map((component) => component.product_unit_id)]);
    const itemOfUnit = (unitId) => items.find((item) => item.units.some((unit) => unit.id === unitId));
    const baseItem = itemOfUnit(template.base.product_unit_id);

    if (!baseItem) {
        $q.notify({ type: 'warning', position: 'top', message: `${template.base.name} tidak bisa dijual lagi, pilih base lain.` });
    }

    form.value = {
        colorCode: template.color_code,
        colorName: template.color_name,
        price: template.last_price === null ? '' : String(Number(template.last_price)),
        baseQuantity: Number(template.base.quantity),
        base: baseItem ? { item: baseItem, unitId: template.base.product_unit_id } : null,
        colorants: template.components.map((component) => {
            const colorantItem = itemOfUnit(component.product_unit_id);

            return {
                key: newUuid(),
                name: component.name,
                unitId: component.product_unit_id,
                units: colorantItem ? colorantItem.units.map((unit) => ({ id: unit.id, code: unit.code })) : [{ id: component.product_unit_id, code: component.unit }],
                quantity: Number(component.quantity),
            };
        }),
        shouldSaveTemplate: false,
    };
}

function templateLabel(template) {
    return `${template.color_code} ${template.color_name} · ${formatQuantity(template.base.quantity)} ${template.base.unit}`;
}

/**
 * Saves the mix as a template. It runs after the line is in the cart and nobody waits for it, so a failure is only told and
 * never stops the sale.
 *
 * @param {object} template the template request body
 */
async function saveTemplate(template) {
    try {
        await postJson(props.templatesUrl, template);
    } catch (error) {
        $q.notify({ type: 'warning', position: 'top', message: `Campuran belum tersimpan sebagai template: ${error.message}` });
    }
}

/**
 * Puts the mix into the cart first and saves the template afterwards, so a slow server never holds up a sale. `isSaving`
 * stays on until the dialog is opened again: it blocks a second confirm while the dialog is still closing.
 */
function confirm() {
    if (problem.value !== null || isSaving.value) {
        return;
    }

    isSaving.value = true;

    const colorants = form.value.colorants.map((colorant) => ({ unitId: colorant.unitId, name: colorant.name, unit: unitCodeOf(colorant), quantity: Number(colorant.quantity) }));
    const price = Number(form.value.price);
    const template = form.value.shouldSaveTemplate
        ? {
              color_code: form.value.colorCode,
              color_name: form.value.colorName,
              base_product_unit_id: form.value.base.unitId,
              base_quantity: Number(form.value.baseQuantity),
              last_price: price,
              components: colorants.map((colorant) => ({ product_unit_id: colorant.unitId, quantity: colorant.quantity })),
          }
        : null;

    emit('confirm', {
        product: form.value.base.item,
        unitId: form.value.base.unitId,
        quantity: Number(props.line?.quantity ?? 1),
        tinting: {
            color_code: form.value.colorCode.trim(),
            color_name: form.value.colorName.trim(),
            price,
            base_quantity: Number(form.value.baseQuantity),
            components: colorants.map((colorant) => ({ product_unit_id: colorant.unitId, name: colorant.name, unit: colorant.unit, quantity: colorant.quantity })),
        },
    });
    emit('update:modelValue', false);

    if (template !== null) {
        saveTemplate(template);
    }
}
</script>

<template>
    <q-dialog :model-value="modelValue" :persistent="isDirty" @update:model-value="emit('update:modelValue', $event)" @hide="emit('hidden')">
        <q-card class="tint" @keydown.ctrl.enter.prevent="confirm">
            <DialogCloseButton @close="requestClose" />

            <q-card-section class="tint__head">
                <div class="tint__title">Cat tinting</div>
                <small>Komposisi dan harga dari mesin tinting Nippon.</small>
            </q-card-section>

            <q-card-section class="tint__body">
                <q-select
                    :model-value="null"
                    :options="templateOptions"
                    :option-label="templateLabel"
                    label="Template"
                    outlined
                    dense
                    use-input
                    hide-selected
                    fill-input
                    behavior="menu"
                    :input-debounce="SEARCH_DELAY_MS"
                    @filter="searchTemplates"
                    @update:model-value="applyTemplate"
                >
                    <template #prepend><q-icon name="bookmarks" /></template>
                    <template #option="{ itemProps, opt }">
                        <q-item v-bind="itemProps">
                            <q-item-section>
                                <q-item-label>{{ opt.color_code }} {{ opt.color_name }}</q-item-label>
                                <q-item-label caption>{{ opt.base.name }} · {{ formatQuantity(opt.base.quantity) }} {{ opt.base.unit }} · {{ opt.components.length }} pewarna</q-item-label>
                            </q-item-section>
                            <q-item-section v-if="opt.last_price !== null" side>{{ formatRupiah(opt.last_price) }}</q-item-section>
                        </q-item>
                    </template>
                    <template #no-option>
                        <q-item><q-item-section class="text-grey">Belum ada template.</q-item-section></q-item>
                    </template>
                </q-select>

                <div class="tint__colour">
                    <q-input v-model="form.colorCode" outlined dense maxlength="30" label="Kode" class="tint__code" />
                    <q-input v-model="form.colorName" outlined dense maxlength="100" label="Nama" class="tint__name" />
                </div>

                <div class="tint__label">Base per kaleng</div>
                <div v-if="form.base" class="tint__row">
                    <span class="tint__what">{{ form.base.item.name }}<small>stok {{ formatQuantity(form.base.item.stock) }} {{ form.base.item.base_unit }}</small></span>
                    <q-input v-model="form.baseQuantity" type="number" min="0" step="any" outlined dense hide-bottom-space class="tint__qty" aria-label="Jumlah base" />
                    <q-select
                        v-model="form.base.unitId"
                        :options="form.base.item.units"
                        option-value="id"
                        option-label="code"
                        emit-value
                        map-options
                        behavior="menu"
                        outlined
                        dense
                        hide-bottom-space
                        class="tint__unit"
                        aria-label="Satuan base"
                    />
                    <q-btn flat round dense icon="close" aria-label="Ganti base" @click="form.base = null" />
                </div>
                <q-select
                    v-else
                    :model-value="null"
                    :options="baseOptions"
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
                    @filter="searchBases"
                    @update:model-value="pickBase"
                >
                    <template #prepend><q-icon name="search" /></template>
                    <template #option="{ itemProps, opt }">
                        <q-item v-bind="itemProps">
                            <q-item-section>
                                <q-item-label>{{ opt.name }}</q-item-label>
                                <q-item-label caption>{{ opt.sku }} · stok {{ formatQuantity(opt.stock) }} {{ opt.base_unit }}</q-item-label>
                            </q-item-section>
                        </q-item>
                    </template>
                    <template #no-option>
                        <q-item><q-item-section class="text-grey">Ketik untuk mencari</q-item-section></q-item>
                    </template>
                </q-select>

                <div class="tint__label">Pewarna per kaleng</div>
                <p v-if="form.colorants.length === 0" class="tint__hint">Belum ada.</p>
                <div v-for="(colorant, index) in form.colorants" :key="colorant.key" class="tint__row">
                    <span class="tint__what">{{ colorant.name }}</span>
                    <q-input
                        :ref="(field) => (colorantQuantityInputs[index] = field)"
                        v-model="colorant.quantity"
                        type="number"
                        min="0"
                        step="any"
                        outlined
                        dense
                        hide-bottom-space
                        class="tint__qty"
                        :aria-label="`Jumlah ${colorant.name}`"
                        @keydown.enter.prevent="nextColorant"
                    />
                    <q-select
                        v-model="colorant.unitId"
                        :options="colorant.units"
                        option-value="id"
                        option-label="code"
                        emit-value
                        map-options
                        behavior="menu"
                        outlined
                        dense
                        hide-bottom-space
                        class="tint__unit"
                        :aria-label="`Satuan ${colorant.name}`"
                    />
                    <q-btn flat round dense icon="close" :aria-label="`Hapus ${colorant.name}`" @click="form.colorants.splice(index, 1)" />
                </div>
                <q-select
                    ref="colorantSearch"
                    :model-value="null"
                    :options="colorantOptions"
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
                    @filter="searchColorants"
                    @update:model-value="addColorant"
                >
                    <template #prepend><q-icon name="add" /></template>
                    <template #option="{ itemProps, opt }">
                        <q-item v-bind="itemProps">
                            <q-item-section>
                                <q-item-label>{{ opt.name }}</q-item-label>
                                <q-item-label caption>{{ opt.sku }} · stok {{ formatQuantity(opt.stock) }} {{ opt.base_unit }}</q-item-label>
                            </q-item-section>
                        </q-item>
                    </template>
                    <template #no-option>
                        <q-item><q-item-section class="text-grey">Ketik untuk mencari</q-item-section></q-item>
                    </template>
                </q-select>

                <MoneyInput v-model="form.price" allow-decimal outlined dense prefix="Rp" label="Harga Nippon / kaleng" />
                <q-checkbox v-model="form.shouldSaveTemplate" dense label="Simpan template" />
                <p v-if="problem" class="tint__problem">{{ problem }}</p>
            </q-card-section>

            <q-card-actions align="right">
                <q-btn flat no-caps label="Batal" v-close-popup />
                <q-btn color="primary" unelevated no-caps :label="line ? 'Simpan' : 'Ke keranjang'" :disable="problem !== null" :loading="isSaving" @click="confirm" />
            </q-card-actions>
        </q-card>
    </q-dialog>
</template>

<style scoped>
.tint {
    display: flex;
    flex-direction: column;
    width: 600px;
    max-width: 94vw;
    max-height: 92vh;
}

.tint__head {
    padding-right: 44px;
}

.tint__title {
    font-size: 17px;
    font-weight: 700;
}

.tint__head small {
    color: var(--app-mute);
}

.tint__body {
    display: flex;
    flex: 1;
    flex-direction: column;
    gap: 10px;
    overflow-y: auto;
}

.tint__colour {
    display: flex;
    gap: 10px;
}

.tint__code {
    width: 140px;
}

.tint__name {
    flex: 1;
}

.tint__label {
    margin-top: 4px;
    color: var(--app-mute);
    font-size: 12px;
    font-weight: 600;
    letter-spacing: 0.04em;
    text-transform: uppercase;
}

.tint__hint {
    margin: 0;
    color: var(--app-mute);
    font-size: 12.5px;
}

.tint__row {
    display: flex;
    align-items: center;
    gap: 8px;
}

.tint__what {
    flex: 1;
    min-width: 0;
}

.tint__what small {
    display: block;
    color: var(--app-mute);
}

.tint__qty {
    width: 100px;
}

.tint__unit {
    width: 100px;
}

.tint__problem {
    margin: 0;
    color: var(--q-negative);
    font-size: 13px;
}
</style>
