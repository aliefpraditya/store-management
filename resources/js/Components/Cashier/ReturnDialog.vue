<script setup>
import { computed, ref, watch } from 'vue';
import { useQuasar } from 'quasar';
import ExchangeEditor from '../ExchangeEditor.vue';
import { postJson } from '../../Composables/postJson';
import { printSheet } from '../../Composables/printSheet';
import { newUuid, roundMoney } from '../../Composables/useCart';
import { useDiscardGuard } from '../../Composables/useDiscardGuard';
import { refundOfLine } from '../../Composables/useLineAmounts';
import { formatRupiah } from '../../Composables/useMoneyFormat';
import { formatQuantity } from '../../Composables/useQuantityFormat';
import { returnStatusChipClass } from '../../Composables/useReturnStatus';
import DialogCloseButton from '../DialogCloseButton.vue';
import InfoTip from '../InfoTip.vue';

const props = defineProps({
    modelValue: { type: Boolean, required: true },
    /** The receipt the return is for. @type {{number: string, return_url: string, return_store_url: string}|null} */
    receipt: { type: Object, default: null },
    /** The item lookup of the till, for choosing replacement goods in an exchange. */
    productsUrl: { type: String, required: true },
});

const emit = defineEmits(['update:modelValue', 'saved']);

const $q = useQuasar();

const isLoading = ref(false);
const isSaving = ref(false);
const printingId = ref(null);

/** Set when the receipt could not be loaded, so an empty list is not mistaken for "everything is returned". */
const isLoadFailed = ref(false);
const loadErrorMessage = ref('');

/**
 * What the server says about the receipt: its lines, the returns already asked for, the choices to offer, and
 * `cod_outstanding`, the COD still owed on the receipt (a refund cuts that before it pays money out).
 */
const emptyContext = () => ({ lines: [], returns: [], refund_methods: [], resolutions: [], is_approved_at_once: false, cod_outstanding: '0.00' });

/** @type {import('vue').Ref<{lines: object[], returns: object[], refund_methods: object[], resolutions: object[], is_approved_at_once: boolean, cod_outstanding: string}>} */
const receiptReturnContext = ref(emptyContext());

/**
 * Sent with every save of one return. A retry of the same attempt (a lost answer, a second tap) carries the same
 * uuid, so the server gives back the first return instead of making another; it is renewed once a return is saved.
 */
let returnUuid = newUuid();

const quantities = ref({});
const refundMethod = ref('cash');
const refundAccount = ref('');
const reason = ref('');
const shouldPrint = ref(true);
const resolution = ref('exchange');

const isExchange = computed(() => resolution.value === 'exchange');

/** What the replacement editor last reported: its lines, extra payment, refund method and whether it is complete. */
const exchangeDraft = ref(null);

const hasAnythingLeft = computed(() => receiptReturnContext.value.lines.some((line) => Number(line.remaining) > 0));

const hasAnythingToReturn = computed(() => receiptReturnContext.value.lines.some((line) => Number(quantities.value[line.id]) > 0));

const refundTotal = computed(() => roundMoney(receiptReturnContext.value.lines.reduce((sum, line) => sum + refundOfLine(line, quantities.value[line.id]), 0)));

/**
 * The part of a refund that cuts the COD still owed on the receipt instead of paying money out: the customer has not
 * paid that part yet. An exchange is settled by the replacement receipt, so nothing is cut there.
 */
const codOffset = computed(() => (isExchange.value ? 0 : roundMoney(Math.min(refundTotal.value, Number(receiptReturnContext.value.cod_outstanding) || 0))));

/** What is really paid back after the COD cut. */
const moneyOut = computed(() => roundMoney(refundTotal.value - codOffset.value));

/** Money paid back by transfer, QRIS or EDC needs the account it goes to; nothing is needed when no money goes out. */
const isAccountMissing = computed(() => !isExchange.value && moneyOut.value > 0 && refundMethod.value !== 'cash' && refundAccount.value.trim() === '');

/** The server refuses more than what is left to return; this only gives the cashier the answer before saving. */
function isQuantityExceeded(line) {
    return Number(quantities.value[line.id]) > Number(line.remaining);
}

const isAnyQuantityExceeded = computed(() => receiptReturnContext.value.lines.some(isQuantityExceeded));

const canSave = computed(() => hasAnythingToReturn.value && !isAnyQuantityExceeded.value && !isAccountMissing.value && (!isExchange.value || exchangeDraft.value?.is_ready === true) && !isSaving.value);

/** Whether the dialog holds something typed or chosen that closing would throw away. */
const isDirty = computed(() => hasAnythingToReturn.value || reason.value.trim() !== '' || (isExchange.value && (exchangeDraft.value?.items?.length ?? 0) > 0));

const { requestClose: askToClose } = useDiscardGuard(isDirty, () => emit('update:modelValue', false));

/** A return being saved cannot be walked away from: the answer of the server is still to come. */
function requestClose() {
    if (!isSaving.value) {
        askToClose();
    }
}

/** Fills every line with the quantity still returnable. */
function fillAllRemaining() {
    quantities.value = Object.fromEntries(receiptReturnContext.value.lines.map((line) => [line.id, Number(line.remaining)]));
}

function fail(error) {
    $q.notify({ type: 'negative', message: error.message, position: 'top' });
}

/**
 * Loads the receipt's lines and returns. Nothing is returned until a quantity is typed, and goods go back on the
 * shelf unless the cashier says otherwise.
 */
async function load() {
    isLoading.value = true;
    isLoadFailed.value = false;

    try {
        const response = await fetch(props.receipt.return_url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });

        if (!response.ok) {
            throw new Error('Retur tidak bisa dimuat.');
        }

        receiptReturnContext.value = (await response.json()).data;
        quantities.value = Object.fromEntries(receiptReturnContext.value.lines.map((line) => [line.id, 0]));
        refundMethod.value = receiptReturnContext.value.default_refund_method;
    } catch (error) {
        isLoadFailed.value = true;
        loadErrorMessage.value = error.message;
    } finally {
        isLoading.value = false;
    }
}

watch(
    () => props.modelValue,
    (isOpen) => {
        if (!isOpen) {
            return;
        }

        reason.value = '';
        refundAccount.value = '';
        resolution.value = 'exchange';
        exchangeDraft.value = null;
        receiptReturnContext.value = emptyContext();
        returnUuid = newUuid();
        load();
    },
);

/**
 * Sends the return. A cashier's waits for an admin; an admin's is done at once, and the stock is back. The return
 * slip is printed unless the cashier turned that off.
 */
async function save() {
    isSaving.value = true;

    try {
        let saleReturn = null;

        const send = async () => {
            saleReturn = await postJson(props.receipt.return_store_url, {
                client_uuid: returnUuid,
                resolution: resolution.value,
                refund_method: isExchange.value ? exchangeDraft.value.refund_method : refundMethod.value,
                refund_account: isExchange.value ? exchangeDraft.value.refund_account : refundAccount.value,
                reason: reason.value,
                items: receiptReturnContext.value.lines.map((line) => ({ sale_item_id: line.id, quantity: Number(quantities.value[line.id]) || 0 })),
                ...(isExchange.value ? { exchange_items: exchangeDraft.value.items, exchange_payments: exchangeDraft.value.payments } : {}),
            });

            return saleReturn.sheet_url;
        };

        if (shouldPrint.value) {
            await printSheet(send);
        } else {
            await send();
        }

        $q.notify({
            type: 'positive',
            position: 'top',
            message: saleReturn.status === 'pending' ? `Retur ${saleReturn.number} diajukan, menunggu persetujuan Admin.` : `Retur ${saleReturn.number} selesai.`,
        });
        emit('saved');
        returnUuid = newUuid();
        resolution.value = 'exchange';
        refundAccount.value = '';
        reason.value = '';
        exchangeDraft.value = null;
        await load();
    } catch (error) {
        fail(error);
    } finally {
        isSaving.value = false;
    }
}

/** Opens the return slip in a new window, which prints itself. */
async function print(saleReturn) {
    printingId.value = saleReturn.id;

    try {
        await printSheet(async () => saleReturn.sheet_url);
    } catch (error) {
        fail(error);
    } finally {
        printingId.value = null;
    }
}

/** Counts a print of the receipt made for the replacement goods, then opens it in a new window. */
async function printReplacement(saleReturn) {
    printingId.value = `receipt-${saleReturn.id}`;

    try {
        await printSheet(async () => (await postJson(saleReturn.exchange.print_url)).sheet_url);
    } catch (error) {
        fail(error);
    } finally {
        printingId.value = null;
    }
}
</script>

<template>
    <q-dialog :model-value="modelValue" :persistent="isDirty || isSaving" @update:model-value="emit('update:modelValue', $event)">
        <q-card v-if="receipt" class="return">
            <DialogCloseButton @close="requestClose" />

            <q-card-section class="return__head">
                <div class="return__title">Retur</div>
                <small>Nota {{ receipt.number }}</small>
            </q-card-section>

            <q-card-section class="return__body">
                <q-inner-loading :showing="isLoading" />

                <div v-if="isLoadFailed" class="return__failed">
                    <span>{{ loadErrorMessage }}</span>
                    <q-btn outline dense no-caps color="primary" label="Coba lagi" :disable="isLoading" @click="load" />
                </div>

                <template v-if="receiptReturnContext.returns.length > 0">
                    <div class="return__label">Sudah diajukan</div>
                    <div v-for="saleReturn in receiptReturnContext.returns" :key="saleReturn.id" class="return__card">
                        <div class="return__row">
                            <b>{{ saleReturn.number }}</b>
                            <span class="chip" :class="returnStatusChipClass[saleReturn.status]">{{ saleReturn.status_label }}</span>
                            <q-btn outline no-caps dense color="primary" icon="print" label="Cetak" :loading="printingId === saleReturn.id" class="return__print" @click="print(saleReturn)" />
                            <q-btn v-if="saleReturn.exchange?.print_url" outline no-caps dense color="primary" icon="receipt_long" label="Nota pengganti" :loading="printingId === `receipt-${saleReturn.id}`" @click="printReplacement(saleReturn)" />
                        </div>
                        <ul class="return__items">
                            <li v-for="item in saleReturn.items" :key="item.id">
                                <span>{{ item.name }}</span>
                                <span>{{ formatQuantity(item.quantity) }} {{ item.unit }} <small>{{ item.disposition_label }}</small></span>
                            </li>
                        </ul>
                        <small v-if="saleReturn.exchange" class="return__sum">
                            Tukar dengan {{ saleReturn.exchange.items.map((item) => `${formatQuantity(item.quantity)} ${item.unit} ${item.name}`).join(', ') }}
                            <template v-if="Number(saleReturn.refund_amount) > 0"> · kembali {{ formatRupiah(saleReturn.refund_amount) }}</template>
                            <template v-if="saleReturn.exchange.payments.length > 0"> · tambah {{ formatRupiah(saleReturn.exchange.payments.reduce((sum, payment) => sum + Number(payment.amount), 0)) }}</template>
                        </small>
                        <template v-else>
                            <small v-if="Number(saleReturn.cod_offset_amount) > 0" class="return__sum">Dipotong dari tagihan COD: {{ formatRupiah(saleReturn.cod_offset_amount) }}</small>
                            <small v-if="Number(saleReturn.refund_amount) > 0 || Number(saleReturn.cod_offset_amount) <= 0" class="return__sum">{{ formatRupiah(saleReturn.refund_amount) }} lewat {{ saleReturn.refund_method_label }}</small>
                        </template>
                    </div>
                </template>

                <template v-if="hasAnythingLeft">
                    <div class="return__label return__label--row">
                        <span>Retur baru <InfoTip>Barang yang diretur masuk gudang retur, baru bisa dijual atau jadi dead stock setelah diperiksa lewat opname.</InfoTip></span>
                        <q-btn flat dense no-caps color="primary" label="Semua" @click="fillAllRemaining">
                            <q-tooltip>Isi semua barang dengan jumlah yang masih bisa diretur.</q-tooltip>
                        </q-btn>
                    </div>
                    <div v-for="line in receiptReturnContext.lines" :key="line.id" class="return__line">
                        <span class="return__what">
                            {{ line.name }}
                            <small>
                                dibeli {{ formatQuantity(line.quantity) }} {{ line.unit }} · {{ formatRupiah(line.unit_price) }}
                                <template v-if="Number(line.returned) > 0"> · sudah diretur {{ formatQuantity(line.returned) }} {{ line.unit }}</template>
                                <template v-if="line.is_tinted"> · cat tinting yang sudah dicampur tidak bisa diretur</template>
                            </small>
                        </span>
                        <q-input
                            v-model.number="quantities[line.id]"
                            type="number"
                            min="0"
                            :max="Number(line.remaining)"
                            step="any"
                            outlined
                            dense
                            hide-bottom-space
                            :suffix="line.unit"
                            :disable="Number(line.remaining) <= 0"
                            :error="isQuantityExceeded(line)"
                            :error-message="`Maksimal ${formatQuantity(line.remaining)}`"
                            :aria-label="`Jumlah retur ${line.name}`"
                            class="return__qty"
                        />
                    </div>

                    <q-btn-toggle v-model="resolution" :options="receiptReturnContext.resolutions" no-caps unelevated toggle-color="primary" color="grey-3" text-color="grey-8" />

                    <template v-if="!isExchange">
                        <template v-if="codOffset === 0 || moneyOut > 0">
                            <q-select v-model="refundMethod" :options="receiptReturnContext.refund_methods" option-value="value" option-label="label" emit-value map-options behavior="menu" outlined dense label="Uang dikembalikan lewat" />
                            <q-input v-if="refundMethod !== 'cash'" v-model="refundAccount" outlined dense label="Rekening penerima" placeholder="Bank, nomor rekening, atas nama" />
                        </template>
                        <p v-else class="return__hint">Tidak ada uang yang dikembalikan.</p>
                        <p v-if="codOffset > 0" class="return__hint">Dipotong dari COD: {{ formatRupiah(codOffset) }} <InfoTip>Nota COD ini belum lunas, jadi pelanggan membayar lebih sedikit saat uangnya diterima.</InfoTip></p>
                        <div v-if="codOffset > 0" class="return__total"><span>Nilai retur</span><b>{{ formatRupiah(refundTotal) }}</b></div>
                        <div class="return__total"><span>{{ codOffset > 0 ? 'Uang dikembalikan' : 'Total dikembalikan' }}</span><b>{{ formatRupiah(moneyOut) }}</b></div>
                    </template>
                    <ExchangeEditor v-else :products-url="productsUrl" :credit="refundTotal" :payment-methods="receiptReturnContext.refund_methods" :default-method="receiptReturnContext.default_refund_method" @change="exchangeDraft = $event" />

                    <q-input v-model="reason" outlined dense label="Alasan (opsional)" />
                    <q-checkbox v-model="shouldPrint" dense label="Cetak bukti retur setelah disimpan" />

                    <p class="return__hint">
                        <template v-if="receiptReturnContext.is_approved_at_once">
                            Retur langsung selesai.
                            <InfoTip>Barang masuk gudang tujuan<template v-if="isExchange">, barang pengganti dijual,</template> dan uang tunai dicatat di laci shift ini.</InfoTip>
                        </template>
                        <template v-else>
                            Menunggu persetujuan Admin.
                            <InfoTip>Stok dan kas berubah setelah disetujui<template v-if="isExchange">, termasuk barang pengganti</template>. Shift tidak bisa ditutup sebelum itu.</InfoTip>
                        </template>
                    </p>
                </template>
                <p v-else-if="!isLoading && !isLoadFailed" class="return__done">Semua barang di nota ini sudah diretur.</p>
            </q-card-section>

            <q-card-actions align="right">
                <q-btn flat no-caps label="Tutup" :disable="isSaving" @click="requestClose" />
                <q-btn v-if="hasAnythingLeft" color="primary" unelevated no-caps :label="receiptReturnContext.is_approved_at_once ? 'Simpan Retur' : 'Ajukan Retur'" :disable="!canSave" :loading="isSaving" @click="save" />
            </q-card-actions>
        </q-card>
    </q-dialog>
</template>

<style scoped>
.return {
    display: flex;
    flex-direction: column;
    width: 620px;
    max-width: 94vw;
    max-height: 90vh;
}

.return__head {
    padding-right: 44px;
}

.return__title {
    font-size: 17px;
    font-weight: 700;
}

.return__failed {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding: 8px 10px;
    border-radius: var(--app-radius);
    background: #fff1f2;
    color: #be123c;
    font-size: 13px;
}

.return__label--row {
    display: flex;
    align-items: center;
    justify-content: space-between;
}

.return__head small,
.return__sum {
    color: var(--app-mute);
}

.return__body {
    position: relative;
    display: flex;
    flex: 1;
    flex-direction: column;
    gap: 10px;
    min-height: 120px;
    overflow-y: auto;
}

.return__label {
    margin-top: 4px;
    color: var(--app-mute);
    font-size: 12px;
    font-weight: 600;
    letter-spacing: 0.04em;
    text-transform: uppercase;
}

.return__card {
    display: flex;
    flex-direction: column;
    gap: 6px;
    padding: 8px 10px;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
}

.return__row {
    display: flex;
    align-items: center;
    gap: 10px;
}

.return__print {
    margin-left: auto;
}

.return__items {
    margin: 0;
    padding: 0;
    list-style: none;
    font-size: 13px;
}

.return__items li {
    display: flex;
    justify-content: space-between;
    gap: 12px;
}

.return__items small {
    margin-left: 4px;
    color: var(--app-mute);
}

.return__line {
    display: flex;
    align-items: center;
    gap: 10px;
}

.return__what {
    flex: 1;
}

.return__what small {
    display: block;
    color: var(--app-mute);
}

.return__qty {
    width: 130px;
}

.return__hint {
    margin: 0;
    color: var(--app-mute);
    font-size: 12.5px;
}

.return__total {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
}

.return__total b {
    font-size: 20px;
}

.return__hint,
.return__done {
    margin: 0;
    color: var(--app-mute);
    font-size: 12.5px;
}
</style>
