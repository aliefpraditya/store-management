<script setup>
import { computed } from 'vue';
import { formatQuantity } from '../Composables/useQuantityFormat';
import { formatMoney } from '../Composables/useOpnameVariance';

const props = defineProps({
    modelValue: { type: Boolean, required: true },
    opname: { type: Object, required: true },
    summary: { type: Object, required: true },
    /** What the damaged goods decisions add up to; null outside the review of a routine opname. */
    damageSummary: { type: Object, default: null },
    sealedPackDrops: { type: Array, default: () => [] },
});

const emit = defineEmits(['update:modelValue', 'confirm']);

/** How many rows of a list the confirmation shows before saying how many more there are. */
const ROWS_SHOWN = 6;

const rupiahFormat = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 0 });

const rupiah = (value) => `Rp ${rupiahFormat.format(Number(value))}`;

/** An inspection of returns moves every counted item out of the returns warehouse, so what it changes is not "the variance". */
const message = computed(() => {
    if (props.opname.is_returns_check) {
        return `${props.summary.counted_count} barang akan dilepas dari gudang retur dan dibagi ke stok jual, dead stock, atau barang DG sesuai keputusan. Selisih dengan catatan stok dicatat lebih dulu. Setelah diposting, opname tidak bisa diubah.`;
    }

    return props.opname.is_counting_arrivals
        ? `Stok sekitar ${props.summary.variance_count} barang akan bertambah, dengan nilai sekitar ${formatMoney(props.summary.variance_value)}. Setelah diposting, opname tidak bisa diubah.`
        : `Stok sekitar ${props.summary.variance_count} barang akan diperbarui, dengan nilai selisih sekitar ${formatMoney(props.summary.variance_value)}. Setelah diposting, opname tidak bisa diubah.`;
});

const damageRows = computed(() => props.damageSummary?.items.slice(0, ROWS_SHOWN) ?? []);

const sealedPackDropRows = computed(() => props.sealedPackDrops.slice(0, ROWS_SHOWN));

const hasDamageSummary = computed(() => (props.damageSummary?.items.length ?? 0) > 0);
</script>

<template>
    <q-dialog :model-value="modelValue" @update:model-value="emit('update:modelValue', $event)">
        <q-card class="opname-post">
            <q-card-section>
                <div class="opname-post__title">Posting opname?</div>
                <p class="opname-post__message">{{ message }}</p>

                <div v-if="sealedPackDropRows.length > 0" class="opname-post__warning">
                    <b>Rol utuh berkurang</b>
                    <ul>
                        <li v-for="row in sealedPackDropRows" :key="row.product_name">
                            {{ row.product_name }}: {{ row.pack_unit }} utuh turun dari {{ row.system_packs }} jadi {{ row.counted_packs }}
                        </li>
                    </ul>
                    <p v-if="sealedPackDrops.length > sealedPackDropRows.length" class="opname-post__more">Dan {{ sealedPackDrops.length - sealedPackDropRows.length }} barang lain.</p>
                    <small>Yang tidak dihitung sebagai kemasan utuh tidak bisa dijual per kemasan lagi. Bila ada kemasan yang sebenarnya masih utuh, kembali ke hitungan dan tulis dalam satuan kemasannya.</small>
                </div>

                <template v-if="hasDamageSummary">
                    <div class="opname-post__heading">{{ opname.is_returns_check ? 'Barang retur dibagi ke' : 'Barang rusak' }}</div>
                    <table class="opname-post__table">
                        <thead>
                            <tr>
                                <th>Barang</th>
                                <th class="opname-post__right">Dead stock</th>
                                <th class="opname-post__right">Barang DG</th>
                                <th class="opname-post__right">{{ opname.is_returns_check ? 'Kembali ke stok jual' : 'Layak jual penuh' }}</th>
                                <th class="opname-post__right">Rugi</th>
                                <th class="opname-post__right">Loss profit</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in damageRows" :key="row.product_name">
                                <td><b>{{ row.product_name }}</b></td>
                                <td class="opname-post__right">{{ formatQuantity(row.dead_stock_quantity) }} {{ row.base_unit }}</td>
                                <td class="opname-post__right">
                                    {{ formatQuantity(row.damaged_goods_quantity) }} {{ row.base_unit }}
                                    <small v-if="Number(row.damaged_goods_quantity) > 0">
                                        dijual {{ rupiah(row.damaged_goods_price) }}, asli {{ rupiah(row.original_price) }}, beli {{ rupiah(row.cost_price) }}
                                        <template v-if="row.existing_price !== null && Number(row.existing_price) !== Number(row.damaged_goods_price)"><br />harga DG sekarang {{ rupiah(row.existing_price) }}, jadi {{ rupiah(row.damaged_goods_price) }}</template>
                                    </small>
                                </td>
                                <td class="opname-post__right">{{ formatQuantity(row.full_price_quantity) }} {{ row.base_unit }}</td>
                                <td class="opname-post__right opname-post__loss">{{ rupiah(row.loss) }}</td>
                                <td class="opname-post__right">{{ rupiah(row.loss_profit) }}</td>
                            </tr>
                        </tbody>
                    </table>
                    <p v-if="damageSummary.items.length > damageRows.length" class="opname-post__more">Dan {{ damageSummary.items.length - damageRows.length }} barang rusak lain, ikut dihitung di total.</p>

                    <div class="opname-post__total">
                        <b>Rugi: {{ rupiah(damageSummary.total_loss) }}</b>
                        <small>Dead stock {{ rupiah(damageSummary.dead_stock_loss) }} + barang DG dijual di bawah harga beli {{ rupiah(damageSummary.damaged_goods_loss) }}</small>
                        <b>Loss profit: {{ rupiah(damageSummary.loss_profit) }}</b>
                    </div>
                    <small class="opname-post__note">Rugi dihitung dari harga beli: dead stock tidak bisa dijual lagi (rugi sebesar harga beli), barang DG baru rugi bila dijual di bawah harga beli (selisihnya ke harga beli). Selisih harga yang masih di atas harga beli dihitung loss profit, juga pada barang yang rugi (dead stock: harga asli dikurangi harga beli).</small>
                </template>
            </q-card-section>

            <q-card-actions align="right">
                <q-btn flat no-caps color="negative" label="Batal" v-close-popup />
                <q-btn unelevated no-caps color="positive" label="Posting" @click="emit('confirm')" />
            </q-card-actions>
        </q-card>
    </q-dialog>
</template>

<style scoped>
.opname-post {
    width: 720px;
    max-width: 96vw;
}

.opname-post__title {
    font-size: 20px;
    font-weight: 700;
}

.opname-post__message {
    margin: 12px 0 0;
}

.opname-post__heading {
    margin: 16px 0 6px;
    font-weight: 700;
}

.opname-post__table {
    width: 100%;
    border-collapse: collapse;
}

.opname-post__table th,
.opname-post__table td {
    padding: 6px 8px;
    border-bottom: 1px solid var(--app-line);
    text-align: left;
    vertical-align: top;
}

.opname-post__table th {
    color: var(--app-mute);
    font-size: 12px;
    font-weight: 600;
}

.opname-post__table small {
    display: block;
    color: var(--app-mute);
    font-size: 12px;
}

.opname-post__table .opname-post__right {
    text-align: right;
    white-space: nowrap;
}

.opname-post__table .opname-post__loss {
    color: #be123c;
    font-weight: 600;
}

.opname-post__warning {
    margin: 10px 0;
    padding: 10px 12px;
    border-radius: 8px;
    background: #fffbeb;
    border: 1px solid #fcd34d;
    color: #92400e;
}

.opname-post__warning ul {
    margin: 6px 0;
    padding-left: 18px;
}

.opname-post__more {
    margin: 6px 0 0;
    color: var(--app-mute);
    font-size: 12.5px;
}

.opname-post__total {
    display: flex;
    flex-direction: column;
    gap: 2px;
    margin-top: 12px;
    padding: 10px 12px;
    border-radius: 10px;
    background: #fde8ee;
    color: #be123c;
}

.opname-post__total small {
    color: #be123c;
}

.opname-post__note {
    display: block;
    margin-top: 6px;
    color: var(--app-mute);
}
</style>
