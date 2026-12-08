<script setup>
import { computed, ref, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { useQuasar } from 'quasar';
import InfoTip from '../../../Components/InfoTip.vue';
import ProductSearchSelect from '../../../Components/ProductSearchSelect.vue';
import { newUuid } from '../../../Composables/useCart';
import { formatStock } from '../../../Composables/useQuantityFormat';
import { visitUnlessNewTab } from '../../../Composables/useVisitLink';
import StoreLayout from '../../../Layouts/StoreLayout.vue';

const props = defineProps({
    /** The other active stores that can be asked for goods, each with the URL that searches its items. @type {{id: number, name: string, products_url: string}[]} */
    stores: { type: Array, required: true },
    urls: { type: Object, required: true },
});

const $q = useQuasar();

/** One uuid per opened form: a second tap or a retry of the same request gives back the first one, not another. */
const form = useForm({ client_uuid: newUuid(), from_store_id: null, notes: '', lines: [] });

const picked = ref(null);

/** The server takes only what it needs of a line; the rest is what this page shows. */
form.transform((data) => ({
    ...data,
    lines: data.lines.map((line) => ({ product_id: line.product.id, product_unit_id: line.product_unit_id, quantity: line.quantity })),
}));

const canSubmit = computed(() => form.from_store_id !== null && form.lines.length > 0 && form.lines.every((line) => line.product_unit_id !== null && Number(line.quantity) > 0));

/** Where the items of the chosen store are searched: the lines are items of that store, so the box waits for one. */
const searchUrl = computed(() => props.stores.find((store) => store.id === form.from_store_id)?.products_url ?? null);

/** Another store has other items, so the lines picked from the first store do not carry over. */
watch(
    () => form.from_store_id,
    () => {
        form.lines.splice(0, form.lines.length);
    },
);

/**
 * Adds the product picked in the search box as a line, in its base unit, and empties the box for the next one.
 *
 * @param {object|null} product a result of the search in the chosen store, with its `unit_options`
 */
function addLine(product) {
    picked.value = null;

    if (!product) {
        return;
    }

    if (form.lines.some((line) => line.product.id === product.id)) {
        $q.notify({ type: 'warning', position: 'top', message: `${product.name} sudah ada di daftar.` });

        return;
    }

    const baseUnit = product.unit_options.find((unit) => unit.code === product.base_unit) ?? product.unit_options[0];

    form.lines.push({ product, product_unit_id: baseUnit?.id ?? null, quantity: '' });
}

function removeLine(index) {
    form.lines.splice(index, 1);
}

function submit() {
    form.post(props.urls.store);
}
</script>

<template>
    <StoreLayout title="Permintaan Barang">
        <template #back>
            <q-btn flat no-caps dense icon="arrow_back" label="Transfer Antar Toko" class="q-ml-sm" :href="urls.index" @click="visitUnlessNewTab($event, urls.index)" />
        </template>

        <form class="send" @submit.prevent="submit">
            <h2 class="send__title">
                Barang yang diminta
                <InfoTip>Pilih barang dari daftar barang toko yang dimintai, lalu isi jumlahnya. Stok yang tampil adalah stok toko itu saat ini, hanya sebagai petunjuk: yang menentukan tetap toko itu saat mengirim. Toko itu menyiapkan dan mengirimnya, dan bisa menambah barang pengganti. Saat barang tiba, Anda mencocokkannya dengan barang toko ini (atau membuat barang baru), dan stok baru bertambah saat itu.</InfoTip>
            </h2>

            <div class="send__head">
                <q-select
                    v-model="form.from_store_id"
                    :options="stores"
                    option-value="id"
                    option-label="name"
                    emit-value
                    map-options
                    outlined
                    label="Toko yang dimintai"
                    behavior="menu"
                    :error="!!form.errors.from_store_id"
                    :error-message="form.errors.from_store_id"
                    class="send__store"
                />
                <q-input v-model="form.notes" outlined label="Catatan (opsional)" maxlength="500" :error="!!form.errors.notes" :error-message="form.errors.notes" class="send__notes" />
            </div>

            <ProductSearchSelect v-if="searchUrl" :key="searchUrl" v-model="picked" :search-url="searchUrl" label="Cari barang di toko yang dimintai" show-stock @update:model-value="addLine" />
            <q-input v-else outlined disable label="Pilih toko yang dimintai dulu" />


            <table v-if="form.lines.length > 0" class="send__lines">
                <thead>
                    <tr>
                        <th>Barang</th>
                        <th class="send__unit">Satuan</th>
                        <th class="send__quantity">Jumlah</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="(line, index) in form.lines" :key="line.product.id">
                        <td>
                            <b>{{ line.product.name }}</b>
                            <small>{{ [line.product.brand, line.product.sku].filter(Boolean).join(' · ') }}</small>
                            <small :class="{ send__out: Number(line.product.stock) <= 0 }">{{ Number(line.product.stock) <= 0 ? 'Stok di toko tujuan kosong' : `Stok di toko tujuan ${formatStock(line.product.stock, line.product.unit_options, line.product.base_unit, line.product.intact_packs)}` }}</small>
                        </td>
                        <td>
                            <q-select v-model="line.product_unit_id" :options="line.product.unit_options" option-value="id" option-label="code" emit-value map-options outlined dense behavior="menu" />
                        </td>
                        <td>
                            <q-input
                                v-model="line.quantity"
                                type="number"
                                min="0"
                                step="any"
                                outlined
                                dense
                                :error="!!form.errors[`lines.${index}.quantity`]"
                                :error-message="form.errors[`lines.${index}.quantity`]"
                            />
                        </td>
                        <td class="send__remove">
                            <q-btn flat round dense icon="close" color="negative" @click="removeLine(index)"><q-tooltip>Hapus baris</q-tooltip></q-btn>
                        </td>
                    </tr>
                </tbody>
            </table>
            <p v-else class="send__empty">Belum ada barang. Cari barang di atas untuk menambahkannya.</p>

            <p v-if="form.errors.lines" class="send__error">{{ form.errors.lines }}</p>

            <footer class="send__foot">
                <q-btn color="primary" unelevated no-caps type="submit" label="Buat Permintaan" icon="send" :loading="form.processing" :disable="!canSubmit" />
            </footer>
        </form>
    </StoreLayout>
</template>

<style scoped>
.send {
    max-width: 860px;
    padding: 20px;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
    background: var(--app-surface);
}

.send__title {
    display: flex;
    align-items: center;
    gap: 8px;
    margin: 0 0 14px;
    font-size: 15px;
    font-weight: 700;
    letter-spacing: normal;
    line-height: 1.4;
}

.send__head {
    display: flex;
    flex-wrap: wrap;
    gap: 12px;
    margin-bottom: 14px;
}

.send__store {
    flex: 1 1 240px;
}

.send__notes {
    flex: 2 1 320px;
}

.send__lines {
    width: 100%;
    margin-top: 14px;
    border-collapse: collapse;
}

.send__lines th {
    padding: 8px 8px 8px 0;
    border-bottom: 1px solid var(--app-line);
    color: var(--app-mute);
    font-size: 12px;
    font-weight: 600;
    text-align: left;
}

.send__lines td {
    padding: 8px 8px 8px 0;
    border-bottom: 1px solid var(--app-line);
    vertical-align: top;
}

.send__lines small {
    display: block;
    color: var(--app-mute);
    font-size: 12.5px;
}

.send__lines .send__out {
    color: var(--q-negative);
}

.send__unit {
    width: 140px;
}

.send__quantity {
    width: 150px;
}

.send__remove {
    width: 44px;
    text-align: right;
}

.send__empty {
    margin: 16px 0 0;
    color: var(--app-mute);
}

.send__error {
    margin: 12px 0 0;
    color: var(--q-negative);
}

.send__foot {
    display: flex;
    justify-content: flex-end;
    margin-top: 18px;
}
</style>
