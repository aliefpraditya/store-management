<script setup>
import { computed } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import DateInput from '../../../Components/DateInput.vue';
import InfoTip from '../../../Components/InfoTip.vue';
import { newUuid } from '../../../Composables/useCart';
import { formatQuantity } from '../../../Composables/useQuantityFormat';
import StoreLayout from '../../../Layouts/StoreLayout.vue';

const props = defineProps({
    /** The draft being changed, or null when a container is being received for the first time. */
    receipt: { type: Object, default: null },
    /** The container being checked, with the lines of its packing list. */
    container: { type: Object, required: true },
    warehouses: { type: Array, required: true },
    store_url: { type: String, required: true },
    index_url: { type: String, required: true },
    today: { type: String, required: true },
});

const isEditing = computed(() => props.receipt !== null);

/** The warehouse the purchases were meant for, when it can receive; otherwise the store's default one. */
const defaultWarehouseId = () => {
    const meant = props.warehouses.find((warehouse) => warehouse.id === props.container.default_warehouse_id);

    return (meant ?? props.warehouses.find((warehouse) => warehouse.is_default) ?? props.warehouses[0])?.id ?? null;
};

const trimmedNumber = (value) => String(Number(Number(value).toFixed(3)));

/** What the warehouse counted per packing list line; a new check starts with everything received and nothing damaged. */
const countedLine = (line) => {
    const saved = props.receipt?.lines.find((receiptLine) => receiptLine.shipment_line_id === line.shipment_line_id);

    return {
        shipment_line_id: line.shipment_line_id,
        received_quantity: trimmedNumber(saved?.received_quantity ?? line.quantity),
        damaged_quantity: trimmedNumber(saved?.damaged_quantity ?? 0),
    };
};

const form = useForm({
    client_uuid: newUuid(),
    shipment_container_id: props.container.id,
    warehouse_id: props.receipt?.warehouse_id ?? defaultWarehouseId(),
    arrival_date: props.receipt?.arrival_date ?? props.today,
    notes: props.receipt?.notes ?? '',
    lines: props.container.lines.map(countedLine),
});

const shippedOf = (index) => Number(props.container.lines[index].quantity);

/** What the packing list holds that was neither received nor damaged: it did not arrive. */
const shortageOf = (index) => Math.round((shippedOf(index) - (Number(form.lines[index].received_quantity) || 0) - (Number(form.lines[index].damaged_quantity) || 0)) * 1000) / 1000;

const isOverCounted = (index) => shortageOf(index) < -0.0005;

const hasOverCountedLine = computed(() => form.lines.some((line, index) => isOverCounted(index)));

const hasShortage = computed(() => form.lines.some((line, index) => shortageOf(index) > 0.0005));

const hasDamage = computed(() => form.lines.some((line) => Number(line.damaged_quantity) > 0));

/** Every distinct thing the server complained about, as one list: a field of a line is not the same as a row on screen. */
const errorMessages = computed(() => [...new Set(Object.values(form.errors))]);

/** A new receipt is a POST (with its marker against a double tap); a draft being changed is a PUT. */
function submit() {
    form.transform(({ client_uuid: clientUuid, shipment_container_id: containerId, ...fields }) => ({
        ...fields,
        ...(isEditing.value ? {} : { client_uuid: clientUuid, shipment_container_id: containerId }),
    }));

    if (isEditing.value) {
        form.put(props.receipt.urls.update);

        return;
    }

    form.post(props.store_url);
}
</script>

<template>
    <StoreLayout :title="isEditing ? `Ubah ${receipt.number}` : `Terima ${container.carrier_type.load_name} ${container.number}`">
        <template #actions>
            <q-btn flat no-caps label="Batal" class="q-mr-sm" @click="router.visit(isEditing ? receipt.urls.index : index_url)" />
            <q-btn color="primary" unelevated no-caps label="Simpan Draft" :disable="hasOverCountedLine" :loading="form.processing" @click="submit" />
        </template>

        <div class="receipt-form">
            <div v-if="errorMessages.length > 0" class="notice">
                <b>Belum bisa disimpan:</b>
                <ul>
                    <li v-for="message in errorMessages" :key="message">{{ message }}</li>
                </ul>
            </div>

            <section class="card">
                <h2>{{ container.carrier_type.load_name }}</h2>
                <dl class="facts">
                    <div><dt>{{ container.carrier_type.load_number_label }}</dt><dd>{{ container.number }}</dd></div>
                    <div><dt>Pengiriman</dt><dd>{{ container.shipment_number }}</dd></div>
                    <div><dt>Ekspedisi</dt><dd>{{ container.carrier_name }}<small v-if="container.vessel_name">{{ container.vessel_name }}</small></dd></div>
                    <div v-if="container.departure_date"><dt>Berangkat</dt><dd>{{ new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium' }).format(new Date(container.departure_date)) }}</dd></div>
                </dl>

                <div class="grid">
                    <q-select
                        v-model="form.warehouse_id"
                        :options="warehouses"
                        option-value="id"
                        option-label="name"
                        emit-value
                        map-options
                        behavior="menu"
                        outlined
                        label="Gudang tujuan"
                        :error="!!form.errors.warehouse_id"
                        :error-message="form.errors.warehouse_id"
                    />
                    <DateInput v-model="form.arrival_date" label="Tanggal tiba" outlined :error="!!form.errors.arrival_date" :error-message="form.errors.arrival_date" />
                </div>
                <q-input v-model="form.notes" outlined label="Catatan (opsional)" maxlength="1000" :error="!!form.errors.notes" :error-message="form.errors.notes" />
            </section>

            <section class="card">
                <h2>
                    Cek barang
                    <InfoTip>Isi jumlah yang diterima dan rusak dalam satuan nota. Sisanya dianggap kurang {{ container.is_delivered_by_store ? 'dari supplier' : 'di ekspedisi' }}.</InfoTip>
                </h2>

                <div class="table-scroll">
                    <table class="table">
                        <thead>
                            <tr>
                                <th>Barang</th>
                                <th class="table__right">Di packing list</th>
                                <th class="table__right">Diterima</th>
                                <th class="table__right">Rusak</th>
                                <th class="table__right">Kurang</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(line, index) in container.lines" :key="line.shipment_line_id" :class="{ 'table__row--bad': isOverCounted(index) }">
                                <td>
                                    <b>{{ line.product_name }}</b>
                                    <small>{{ line.sku }} · {{ line.purchase_number }} · {{ line.supplier_name }}</small>
                                </td>
                                <td class="table__right">{{ formatQuantity(line.quantity) }} {{ line.unit_code }}</td>
                                <td class="table__right">
                                    <q-input
                                        v-model="form.lines[index].received_quantity"
                                        type="number"
                                        min="0"
                                        step="any"
                                        outlined
                                        dense
                                        class="qty"
                                        :suffix="line.unit_code"
                                        :error="!!form.errors[`lines.${index}.received_quantity`]"
                                        :aria-label="`Diterima ${line.product_name}`"
                                    />
                                </td>
                                <td class="table__right">
                                    <q-input
                                        v-model="form.lines[index].damaged_quantity"
                                        type="number"
                                        min="0"
                                        step="any"
                                        outlined
                                        dense
                                        class="qty"
                                        :suffix="line.unit_code"
                                        :error="!!form.errors[`lines.${index}.damaged_quantity`]"
                                        :aria-label="`Rusak ${line.product_name}`"
                                    />
                                </td>
                                <td class="table__right">
                                    <span v-if="isOverCounted(index)" class="chip chip--bad">Melebihi</span>
                                    <span v-else-if="shortageOf(index) > 0.0005" class="chip chip--warn">{{ formatQuantity(shortageOf(index)) }} {{ line.unit_code }}</span>
                                    <span v-else class="table__muted">—</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <p v-if="hasOverCountedLine" class="warn">Diterima ditambah rusak tidak boleh melebihi isi packing list.</p>
                <p v-else-if="hasShortage || hasDamage" class="warn warn--soft">
                    Kurang/rusak akan direfund.
                    <InfoTip>Sebesar nilai barang ditambah ongkirnya. Nominalnya dihitung di halaman detail.</InfoTip>
                </p>
            </section>
        </div>
    </StoreLayout>
</template>

<style scoped>
.notice {
    margin-bottom: 14px;
    padding: 10px 12px;
    border-radius: 8px;
    background: #fff1f2;
    color: #be123c;
    font-size: 13px;
}

.notice ul {
    margin: 4px 0 0;
    padding-left: 18px;
}

.card {
    margin-bottom: 16px;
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

.facts {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
    gap: 12px;
    margin: 0 0 16px;
}

.facts dt {
    color: var(--app-mute);
    font-size: 12px;
}

.facts dd {
    margin: 2px 0 0;
    font-weight: 600;
}

.facts dd small {
    display: block;
    color: var(--app-mute);
    font-weight: 400;
}

.grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 12px;
    margin-bottom: 12px;
}

.table-scroll {
    overflow-x: auto;
}

.table {
    width: 100%;
    border-collapse: collapse;
}

.table th {
    padding: 8px 12px;
    border-bottom: 1px solid var(--app-line);
    color: var(--app-mute);
    font-size: 12px;
    font-weight: 600;
    text-align: left;
    white-space: nowrap;
}

.table td {
    padding: 8px 12px;
    border-bottom: 1px solid var(--app-line);
    vertical-align: middle;
}

.table td small {
    display: block;
    color: var(--app-mute);
    font-size: 12px;
}

.table tr:last-child td {
    border-bottom: 0;
}

.table .table__right {
    text-align: right;
}

.table__row--bad td {
    background: #fff1f2;
}

.table__muted {
    color: var(--app-mute);
}

.qty {
    min-width: 150px;
}

.warn {
    margin: 12px 0 0;
    padding: 8px 12px;
    border-radius: 8px;
    background: #fff1f2;
    color: #be123c;
    font-size: 13px;
}

.warn--soft {
    background: #fffbeb;
    color: #92400e;
}
</style>
