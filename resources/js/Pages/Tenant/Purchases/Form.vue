<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import { router, useForm, usePage } from '@inertiajs/vue3';
import CarrierFormDialog from '../../../Components/CarrierFormDialog.vue';
import DateInput from '../../../Components/DateInput.vue';
import InfoTip from '../../../Components/InfoTip.vue';
import MoneyInput from '../../../Components/MoneyInput.vue';
import PurchaseHistoryDialog from '../../../Components/PurchaseHistoryDialog.vue';
import PurchaseProductSearch from '../../../Components/PurchaseProductSearch.vue';
import SearchableSelect from '../../../Components/SearchableSelect.vue';
import SupplierFormDialog from '../../../Components/SupplierFormDialog.vue';
import { newUuid } from '../../../Composables/useCart';
import { formatRupiah } from '../../../Composables/useMoneyFormat';
import { formatStock } from '../../../Composables/useQuantityFormat';
import StoreLayout from '../../../Layouts/StoreLayout.vue';

const props = defineProps({
    /** The draft being changed, or null for a new nota. */
    purchase: { type: Object, default: null },
    suppliers: { type: Array, required: true },
    carriers: { type: Array, required: true },
    warehouses: { type: Array, required: true },
    /** Provinces and cities already used on suppliers and carriers, offered as suggestions in the new supplier and carrier windows. */
    regions: { type: Object, required: true },
    carrier_types: { type: Array, required: true },
    supplier_store_url: { type: String, required: true },
    carrier_store_url: { type: String, required: true },
    supplier_products_url: { type: String, required: true },
    search_url: { type: String, required: true },
    /** How many products one search may ask for. */
    search_limit: { type: Number, required: true },
    store_url: { type: String, required: true },
    index_url: { type: String, required: true },
    max_attachments: { type: Number, required: true },
});

const isEditing = computed(() => props.purchase !== null);

const permissions = usePage().props.auth.permissions;
const canAddSupplier = permissions.includes('suppliers.manage');
const canAddCarrier = permissions.includes('carriers.manage');

const isSupplierDialogOpen = ref(false);
const newSupplierName = ref('');
const isCarrierDialogOpen = ref(false);
const newCarrierName = ref('');
const isHistoryOpen = ref(false);

/**
 * The ids in a list when its "add" window opened. Only what appears in the list after that window saved is the one it just
 * made, so a supplier or carrier added elsewhere in the meantime is never picked by mistake.
 */
let supplierIdsBeforeAdding = new Set();
let carrierIdsBeforeAdding = new Set();

/** A supplier name typed that is not a choice yet opens the supplier window with that name filled in. */
function openNewSupplier(name) {
    supplierIdsBeforeAdding = new Set(props.suppliers.map((supplier) => supplier.id));
    newSupplierName.value = name;
    isSupplierDialogOpen.value = true;
}

function openNewCarrier(name) {
    carrierIdsBeforeAdding = new Set(props.carriers.map((carrier) => carrier.id));
    newCarrierName.value = name;
    isCarrierDialogOpen.value = true;
}

/** The refreshed list reaches this page one tick after the window reports it saved. */
async function pickNewSupplier() {
    await nextTick();

    const addedSupplier = props.suppliers.find((supplier) => !supplierIdsBeforeAdding.has(supplier.id));

    if (addedSupplier) {
        form.supplier_id = addedSupplier.id;
    }
}

async function pickNewCarrier() {
    await nextTick();

    const addedCarrier = props.carriers.find((carrier) => !carrierIdsBeforeAdding.has(carrier.id));

    if (addedCarrier) {
        pickCarrier(addedCarrier.id);
    }
}

let nextLineKey = 0;

/**
 * One line of the nota as it is typed: the product, the unit it is bought in, how many, and the price of one unit.
 * `key` is only for the list on screen.
 */
function newLine(line) {
    return { key: nextLineKey++, unit_code: '', quantity: '', unit_cost: '', notes: '', ...line };
}

const form = useForm({
    client_uuid: newUuid(),
    supplier_id: props.purchase?.supplier_id ?? null,
    supplier_document_number: props.purchase?.supplier_document_number ?? '',
    purchase_date: props.purchase?.purchase_date ?? new Date().toLocaleDateString('sv-SE'),
    expected_date: props.purchase?.expected_date ?? '',
    carrier_id: props.purchase?.carrier_id ?? null,
    is_delivered_by_store: props.purchase?.is_delivered_by_store ?? false,
    warehouse_id: props.purchase?.warehouse_id ?? props.warehouses[0]?.id ?? null,
    notes: props.purchase?.notes ?? '',
    attachments: [],
});

const isSameCity = (first, second) => !!first && !!second && first.trim().toLowerCase() === second.trim().toLowerCase();

const pickedSupplier = computed(() => props.suppliers.find((supplier) => supplier.id === form.supplier_id) ?? null);

const supplierCity = computed(() => pickedSupplier.value?.city ?? null);

/** The carriers with their city, those in the supplier's city first so the usual one is on top. */
const carrierOptions = computed(() =>
    props.carriers
        .map((carrier) => ({ ...carrier, name: carrier.city ? `${carrier.name} (${carrier.city})` : carrier.name }))
        .sort((first, second) => Number(isSameCity(second.city, supplierCity.value)) - Number(isSameCity(first.city, supplierCity.value))),
);

/** Once the carrier is picked by hand (or the nota already had one), choosing another supplier no longer changes it. */
const isCarrierPickedByHand = ref(props.purchase?.carrier_id != null);

function pickCarrier(carrierId) {
    isCarrierPickedByHand.value = true;
    form.carrier_id = carrierId;
}

/** Once "Armada toko" is ticked or cleared by hand (or the nota was saved with a choice), choosing another supplier no longer changes it. */
const isDeliveryPickedByHand = ref(isEditing.value);

function pickDelivery(isDeliveredByStore) {
    isDeliveryPickedByHand.value = true;
    form.is_delivered_by_store = isDeliveredByStore;
}

/**
 * Choosing a supplier that needs no carrier ticks "Armada toko". Otherwise it suggests the carrier in the supplier's
 * city, when exactly one carrier is there. With none or several the carrier stays as it is, and the carriers of that city are
 * listed first to pick from.
 */
watch(
    () => form.supplier_id,
    () => {
        if (!isDeliveryPickedByHand.value) {
            form.is_delivered_by_store = pickedSupplier.value?.is_delivered_by_store ?? false;
        }

        const carriersInCity = props.carriers.filter((carrier) => isSameCity(carrier.city, supplierCity.value));

        if (!isCarrierPickedByHand.value && carriersInCity.length === 1) {
            form.carrier_id = carriersInCity[0].id;
        }
    },
);

const lines = ref(
    props.purchase
        ? props.purchase.items.map((item) =>
              newLine({
                  product: item.product,
                  unit_code: item.unit_code,
                  quantity: item.quantity === null ? '' : String(Number(item.quantity)),
                  unit_cost: item.unit_cost === null ? '' : String(Number(item.unit_cost)),
                  notes: item.notes ?? '',
              }),
          )
        : [],
);

/** The nota's total as it is typed, for the reader; the server works out the figure that is kept. */
const total = computed(() => lines.value.reduce((sum, line) => sum + (Number(line.quantity) || 0) * (Number(line.unit_cost) || 0), 0));

const subtotalOf = (line) => (Number(line.quantity) || 0) * (Number(line.unit_cost) || 0);

const isUnitOnNota = (product, unitCode) => lines.value.some((line) => line.product.id === product.id && line.unit_code === unitCode);

/**
 * The unit a product would be added in next: its base unit, or another one when that is already on the nota. A product may
 * be on the nota once per unit (5 dus and 3 pcs of the same item), never twice in the same unit.
 *
 * @returns {string|undefined} undefined when every unit of the product is already on the nota
 */
const nextFreeUnitOf = (product) => [product.base_unit, ...product.units].find((unitCode) => !isUnitOnNota(product, unitCode));

/** Products with every unit on the nota already: there is nothing left to add of them. */
const fullyAddedProductIds = computed(() =>
    lines.value
        .map((line) => line.product)
        .filter((product) => nextFreeUnitOf(product) === undefined)
        .map((product) => product.id),
);

/** A product found by the search starts in a unit it is not yet on the nota in, which the admin changes to what the supplier's nota says (a dus, a lusin). */
function addSearchedProduct(product) {
    const unitCode = nextFreeUnitOf(product);

    if (unitCode !== undefined) {
        lines.value.push(newLine({ product, unit_code: unitCode }));
    }
}

/**
 * Products ticked in the "Pernah Dipesan" window come with the unit and price of their latest order. When that unit is gone
 * from the product, or already on the nota, the line takes the next free unit and its price is left to type, since the old
 * price was for another unit.
 */
function addOrderedBeforeLines(orderedProducts) {
    orderedProducts.forEach((product) => {
        const isLastUnitUsable = product.units.includes(product.last_unit_code) && !isUnitOnNota(product, product.last_unit_code);
        const unitCode = isLastUnitUsable ? product.last_unit_code : nextFreeUnitOf(product);

        if (unitCode !== undefined) {
            lines.value.push(newLine({ product, unit_code: unitCode, unit_cost: isLastUnitUsable ? String(Number(product.last_unit_cost)) : '' }));
        }
    });
}

/** How much of the product is on the shelf now, to weigh against how much to order. */
const stockOf = (product) => formatStock(product.stock, product.unit_options, product.base_unit, product.intact_packs);

function removeLine(line) {
    lines.value = lines.value.filter((candidate) => candidate.key !== line.key);
}

/** What the server said about one field of one line, e.g. the quantity of the second line. */
const lineError = (index, field) => form.errors[`items.${index}.${field}`];

const attachmentLimitText = computed(() => `Foto (JPG, PNG, WebP) atau PDF, paling besar 5 MB, maksimal ${props.max_attachments} file.`);

/**
 * Sends the nota. A new one is a POST; a draft being changed is a PUT, which PHP does not read with files in it, so it goes as
 * a POST that says it is a PUT. Form data turns `undefined` and `null` into an empty string, so a field with nothing to send
 * is left out rather than set to either (an empty `attachments` would fail as "not a list").
 */
function submit() {
    const items = lines.value.map((line) => ({ product_id: line.product.id, unit_code: line.unit_code, quantity: line.quantity, unit_cost: line.unit_cost, notes: line.notes || null }));

    form
        .transform(({ attachments, carrier_id: carrierId, client_uuid: clientUuid, ...fields }) => ({
            ...fields,
            expected_date: fields.expected_date || null,
            is_delivered_by_store: fields.is_delivered_by_store ? 1 : 0,
            items,
            ...(carrierId && !fields.is_delivered_by_store ? { carrier_id: carrierId } : {}),
            ...(attachments.length > 0 ? { attachments } : {}),
            ...(isEditing.value ? { _method: 'put' } : { client_uuid: clientUuid }),
        }))
        .post(isEditing.value ? props.purchase.urls.update : props.store_url, { forceFormData: true });
}
</script>

<template>
    <StoreLayout :title="isEditing ? `Ubah ${purchase.number}` : 'Nota Pembelian Baru'">
        <template #actions>
            <q-btn flat no-caps label="Batal" class="q-mr-sm" @click="router.visit(isEditing ? purchase.urls.index : index_url)" />
            <q-btn color="primary" unelevated no-caps label="Simpan Draft" :loading="form.processing" @click="submit" />
        </template>

        <q-form class="purchase-form" @submit.prevent="submit">
            <section class="card">
                <h2>Nota</h2>

                <div class="grid grid--three">
                    <SearchableSelect v-model="form.supplier_id" :options="suppliers" label="Supplier" dense :is-creatable="canAddSupplier" :error="!!form.errors.supplier_id" :error-message="form.errors.supplier_id" @create="openNewSupplier" />
                    <q-input v-model="form.supplier_document_number" outlined dense label="Nomor nota supplier" maxlength="100" :error="!!form.errors.supplier_document_number" :error-message="form.errors.supplier_document_number" />
                    <DateInput v-model="form.purchase_date" label="Tanggal nota" outlined dense :error="!!form.errors.purchase_date" :error-message="form.errors.purchase_date" />
                </div>

                <div class="delivery-option">
                    <q-checkbox :model-value="form.is_delivered_by_store" dense label="Armada toko" @update:model-value="pickDelivery" />
                    <InfoTip>Tanpa ekspedisi: barang diantar supplier atau diambil toko sendiri. Setelah dikonfirmasi, barang langsung menunggu di Penerimaan Gudang.</InfoTip>
                </div>

                <div class="grid grid--three">
                    <q-select
                        v-model="form.warehouse_id"
                        :options="warehouses"
                        option-value="id"
                        option-label="name"
                        emit-value
                        map-options
                        label="Gudang tujuan"
                        outlined
                        dense
                        :error="!!form.errors.warehouse_id"
                        :error-message="form.errors.warehouse_id"
                    />
                    <SearchableSelect
                        :model-value="form.is_delivered_by_store ? null : form.carrier_id"
                        :options="carrierOptions"
                        label="Dikirim lewat ekspedisi (opsional)"
                        clearable
                        dense
                        :is-creatable="canAddCarrier"
                        :disable="form.is_delivered_by_store"
                        :error="!!form.errors.carrier_id"
                        :error-message="form.errors.carrier_id"
                        @update:model-value="pickCarrier"
                        @create="openNewCarrier"
                    />
                    <DateInput v-model="form.expected_date" :label="form.is_delivered_by_store ? 'Perkiraan tiba (opsional)' : 'Perkiraan tiba di ekspedisi (opsional)'" outlined dense clearable :error="!!form.errors.expected_date" :error-message="form.errors.expected_date" />
                </div>

                <q-input v-model="form.notes" outlined dense label="Catatan (opsional)" maxlength="1000" :error="!!form.errors.notes" :error-message="form.errors.notes" />
            </section>

            <section class="card">
                <h2>Barang</h2>

                <div class="toolbar">
                    <PurchaseProductSearch :search-url="search_url" :result-limit="search_limit" :fully-added-product-ids="fullyAddedProductIds" class="toolbar__search" @add="addSearchedProduct" />
                    <span>
                        <q-btn outline no-caps color="primary" icon="history" label="Pernah Dipesan" :disable="!pickedSupplier" @click="isHistoryOpen = true" />
                        <q-tooltip v-if="!pickedSupplier">Pilih supplier dulu.</q-tooltip>
                    </span>
                </div>

                <div class="lines">
                    <table class="lines__table">
                        <thead>
                            <tr>
                                <th>Barang</th>
                                <th class="lines__right">Stok <InfoTip>Total stok di semua gudang jual, bukan hanya di gudang tujuan nota ini.</InfoTip></th>
                                <th>Jumlah <InfoTip>Jumlah dan harga boleh dikosongkan selama masih draft. Keduanya wajib terisi sebelum nota dikonfirmasi.</InfoTip></th>
                                <th>Harga satuan</th>
                                <th class="lines__right">Subtotal</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-if="lines.length === 0">
                                <td colspan="6" class="lines__empty">Cari barang di atas, lalu klik untuk menambahkannya ke nota.</td>
                            </tr>
                            <tr v-for="(line, index) in lines" :key="line.key">
                                <td>
                                    <b>{{ line.product.name }}</b>
                                    <small>{{ [line.product.brand, line.product.sku].filter(Boolean).join(' · ') }}</small>
                                    <small v-if="lineError(index, 'product_id')" class="line__error">{{ lineError(index, 'product_id') }}</small>
                                </td>
                                <td class="lines__right">
                                    <span v-if="Number(line.product.stock) <= 0" class="lines__empty-stock">Kosong</span>
                                    <template v-else>{{ stockOf(line.product) }}</template>
                                </td>
                                <td>
                                    <div class="parts__row">
                                        <MoneyInput v-model="line.quantity" allow-decimal outlined dense hide-bottom-space placeholder="jumlah" class="parts__quantity" :aria-label="`Jumlah ${line.product.name}`" :error="!!lineError(index, 'quantity')" />
                                        <q-select v-model="line.unit_code" :options="line.product.units" outlined dense hide-bottom-space class="parts__unit" :aria-label="`Satuan ${line.product.name}`" :error="!!lineError(index, 'unit_code')" />
                                    </div>
                                    <small v-if="lineError(index, 'quantity')" class="line__error">{{ lineError(index, 'quantity') }}</small>
                                    <small v-if="lineError(index, 'unit_code')" class="line__error">{{ lineError(index, 'unit_code') }}</small>
                                </td>
                                <td>
                                    <MoneyInput v-model="line.unit_cost" allow-decimal prefix="Rp" outlined dense hide-bottom-space class="lines__cost" :aria-label="`Harga satuan ${line.product.name}`" :error="!!lineError(index, 'unit_cost')" />
                                    <small v-if="lineError(index, 'unit_cost')" class="line__error">{{ lineError(index, 'unit_cost') }}</small>
                                </td>
                                <td class="lines__right"><b>{{ formatRupiah(subtotalOf(line)) }}</b></td>
                                <td class="lines__right">
                                    <q-btn flat round dense icon="delete_outline" color="negative" :aria-label="`Hapus ${line.product.name}`" @click="removeLine(line)" />
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <small v-if="form.errors.items" class="line__error">{{ form.errors.items }}</small>

                <div class="lines__foot">
                    <div class="lines__total">Total <b>{{ formatRupiah(total) }}</b></div>
                </div>
            </section>

            <section class="card">
                <h2>Foto atau PDF nota</h2>
                <q-file v-model="form.attachments" outlined multiple append use-chips label="Pilih file nota (opsional)" accept=".jpg,.jpeg,.png,.webp,.pdf" :max-files="max_attachments" :error="!!form.errors.attachments" :error-message="form.errors.attachments">
                    <template #prepend><q-icon name="attach_file" /></template>
                </q-file>
                <small class="hint">{{ attachmentLimitText }}</small>
                <small v-for="(message, key) in form.errors" v-show="String(key).startsWith('attachments.')" :key="key" class="line__error">{{ message }}</small>
            </section>

            <p class="note">Nota disimpan sebagai draft dan belum mengubah stok maupun harga beli. Setelah dikonfirmasi, barang dan harganya terkunci.</p>
        </q-form>

        <PurchaseHistoryDialog v-if="pickedSupplier" v-model="isHistoryOpen" :supplier="pickedSupplier" :supplier-products-url="supplier_products_url" :fully-added-product-ids="fullyAddedProductIds" @add="addOrderedBeforeLines" />
        <SupplierFormDialog v-if="canAddSupplier" v-model="isSupplierDialogOpen" :initial-name="newSupplierName" :regions="regions" :store-url="supplier_store_url" @saved="pickNewSupplier" />
        <CarrierFormDialog v-if="canAddCarrier" v-model="isCarrierDialogOpen" :initial-name="newCarrierName" :types="carrier_types" :regions="regions" :store-url="carrier_store_url" @saved="pickNewCarrier" />
    </StoreLayout>
</template>

<style scoped>
.purchase-form {
    display: flex;
    flex-direction: column;
    gap: 16px;
}

.card {
    padding: 16px 18px;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
    background: var(--app-surface);
}

.card h2 {
    margin: 0 0 12px;
    font-size: 15px;
    font-weight: 700;
    letter-spacing: normal;
    line-height: 1.4;
}

.grid {
    display: grid;
    gap: 12px;
    margin-bottom: 12px;
}

.delivery-option {
    display: flex;
    align-items: center;
    gap: 4px;
    margin: -4px 0 12px;
}

.grid--three {
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
}

.toolbar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    margin-bottom: 14px;
}

.toolbar__search {
    flex: 1 1 320px;
}

.lines {
    overflow-x: auto;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
}

.lines__table {
    width: 100%;
    border-collapse: collapse;
}

.lines__table th {
    padding: 12px 16px;
    border-bottom: 1px solid var(--app-line);
    color: var(--app-mute);
    font-size: 12px;
    font-weight: 600;
    text-align: left;
    white-space: nowrap;
}

.lines__table td {
    padding: 10px 16px;
    border-bottom: 1px solid var(--app-line);
    vertical-align: middle;
}

.lines__table tr:last-child td {
    border-bottom: 0;
}

.lines__table td b,
.lines__table td small {
    display: block;
}

.lines__table td small {
    color: var(--app-mute);
    font-size: 12px;
}

.lines__table .lines__right {
    text-align: right;
    white-space: nowrap;
}

.lines__table .lines__empty {
    padding: 28px 16px;
    color: var(--app-mute);
    text-align: center;
}

.lines__empty-stock {
    color: #be123c;
    font-weight: 600;
}

.parts__row {
    display: flex;
    align-items: center;
    gap: 6px;
}

.parts__quantity {
    width: 130px;
}

.parts__unit {
    width: 104px;
}

.lines__cost {
    width: 160px;
}

.lines__table td small.line__error,
.line__error {
    display: block;
    color: #be123c;
    font-size: 12px;
}

.lines__foot {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    margin-top: 12px;
}

.lines__total {
    font-size: 15px;
}

.lines__total b {
    margin-left: 8px;
    font-size: 18px;
}

.hint {
    display: block;
    margin-top: 6px;
    color: var(--app-mute);
}

.note {
    margin: 0;
    color: var(--app-mute);
    font-size: 12.5px;
}

</style>
