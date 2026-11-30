<script setup>
import { computed, nextTick, ref, watch } from 'vue';
import { roundMoney } from '../../Composables/useCart';
import { formatRupiah } from '../../Composables/useMoneyFormat';
import { formatQuantity } from '../../Composables/useQuantityFormat';
import MoneyInput from '../MoneyInput.vue';
import OrderFields from './OrderFields.vue';

const props = defineProps({
    modelValue: { type: Boolean, required: true },
    /** What is paid now: the receipt part of the cart, or what is left of an order being collected. */
    total: { type: Number, required: true },
    /** @type {{value: string, label: string}[]} */
    paymentMethods: { type: Array, required: true },
    /** How the goods reach the customer: taken at the store, or delivered. @type {{value: string, label: string}[]} */
    fulfillmentOptions: { type: Array, required: true },
    isProcessing: { type: Boolean, default: false },
    /** The cart divided into receipt and order when part of it is not in stock; null when all of it is. */
    split: { type: Object, default: null },
    /** The order being collected (its deposit is already paid and `total` is what is left), or null for a normal sale. */
    collectingOrder: { type: Object, default: null },
});

const emit = defineEmits(['update:modelValue', 'confirm']);

const COD = 'cod';

const IN_STORE = 'in_store';
const DELIVERY = 'delivery';

const FULFILLMENT_ICONS = { [IN_STORE]: 'storefront', [DELIVERY]: 'local_shipping' };

/** What the arrows of the amount field (and the up and down keys) move it by; any amount can still be typed. */
const AMOUNT_STEP = 50000;

const METHOD_ICONS = { cash: 'payments', transfer: 'account_balance', qris: 'qr_code_2', edc: 'credit_card', cod: 'local_shipping' };

/**
 * The keys that choose a payment method, in the order of the buttons (the top row of the left hand). Letters can do this because
 * the amount field only takes digits; in the other text fields they are typed.
 */
const METHOD_KEYS = ['q', 'w', 'e', 'r'];

const ADD_LINE_KEY = 'm';
const IN_STORE_KEY = 'a';
const DELIVERY_KEY = 'd';
const COD_KEY = 'c';
const DEPOSIT_KEY = 'p';

/** Brings the keyboard back to the main amount from any field; the same key goes to the main field on the till page. */
const MAIN_AMOUNT_KEY = 'F2';

/** What the Tab key skips: the choices above have keys of their own, so Tab only visits what is typed and the way out. */
const SKIPPED_BY_TAB = -1;

const blankLine = (method) => ({ method, amount: '', reference: '' });

/** The order being collected already knows who to deliver to and where, so the delivery note starts from that. */
const deliveryOf = (order) => ({ recipient_name: order?.customer_name ?? '', recipient_phone: order?.customer_phone ?? '', recipient_address: order?.customer_address ?? '', notes: '' });

const blankOrderForm = () => ({ phone: '', address: '', isPayingNow: false, deposit: '' });

const customerName = ref(props.collectingOrder?.customer_name ?? '');
const lines = ref([blankLine('cash')]);

/** The payment line the cashier last worked in, which the method keys change. */
const focusedLine = ref(null);

/** The amount field of each money line, to hand the keyboard back to after a key chose its method. */
const amountFields = new Map();

/** The order form, whose deposit choice the deposit key ticks. */
const orderFields = ref(null);

const delivery = ref(deliveryOf(props.collectingOrder));
const orderForm = ref(blankOrderForm());

/** Goods are taken at the store unless the cashier chooses to deliver them; only a delivered receipt gets a delivery note. */
const fulfillment = ref(IN_STORE);

/** Whether the cashier chose to change the recipient that came from the order. */
const isDeliveryEdited = ref(false);

watch(
    () => props.modelValue,
    (isOpen) => {
        if (isOpen) {
            customerName.value = props.collectingOrder?.customer_name ?? '';
            lines.value = [blankLine('cash')];
            focusedLine.value = null;
            delivery.value = deliveryOf(props.collectingOrder);
            orderForm.value = blankOrderForm();
            fulfillment.value = IN_STORE;
            isDeliveryEdited.value = false;
            isOriginSaleIncluded.value = true;
            isDeliveryHeld.value = true;
            isConfirmAttempted.value = false;
            isHoveringConfirm.value = false;
        }
    },
);

/**
 * What of the receipt made together with the order was not delivered yet. It can go out on the same delivery note, so the
 * customer is delivered once instead of twice.
 */
const originSaleUndelivered = computed(() => props.collectingOrder?.origin_sale_undelivered ?? []);

const isOriginSaleIncluded = ref(true);

/** Whether the delivered receipt made with an order waits for the order, so one delivery note and one collection serve both. */
const isDeliveryHeld = ref(true);

/** A receipt is delivered when chosen so; with nothing to pay for the receipt itself (an order alone) there is nothing to deliver. */
const isDelivery = computed(() => fulfillment.value === DELIVERY && props.total > 0);

const isDeliveryHeldNow = computed(() => isDelivery.value && isOrderMade.value && isDeliveryHeld.value);

/** An order that has an address goes ahead as it is: the recipient is shown, not asked again, unless the cashier changes it. */
const isDeliveryFromOrder = computed(() => props.collectingOrder !== null && Boolean(props.collectingOrder.customer_address) && !isDeliveryEdited.value);

const isOrderMade = computed(() => props.split !== null && props.split.orderLines.length > 0);

const orderTotal = computed(() => (isOrderMade.value ? props.split.orderTotal : 0));

const isOrderPaidNow = computed(() => isOrderMade.value && orderForm.value.isPayingNow);

/** Something is paid now: the receipt, or a deposit on the order made with it. Not when the deposit already covers an order being collected. */
const isPaymentNeeded = computed(() => props.total > 0 || isOrderPaidNow.value);

const amountOf = (line) => Number(line.amount) || 0;

const paidTotal = computed(() => roundMoney(lines.value.reduce((sum, line) => sum + amountOf(line), 0)));

/**
 * What the customer puts down on the order now, as the cashier typed it. It is its own figure, apart from the receipt, so
 * money handed over beyond the receipt and the deposit is change instead of being taken as deposit.
 */
const depositAmount = computed(() => (isOrderPaidNow.value ? roundMoney(Math.min(Number(orderForm.value.deposit) || 0, orderTotal.value)) : 0));

/** Why the typed deposit cannot be used, or an empty string when it can (or when no deposit is taken). */
const depositProblem = computed(() => {
    if (!isOrderPaidNow.value) {
        return '';
    }

    const typedDeposit = Number(orderForm.value.deposit) || 0;

    if (typedDeposit <= 0) {
        return 'Isi jumlah uang muka';
    }

    return typedDeposit > orderTotal.value ? `Uang muka melebihi total pesanan ${formatRupiah(orderTotal.value)}` : '';
});

/** What of the order is left to pay when the goods are collected. */
const orderRemaining = computed(() => roundMoney(orderTotal.value - depositAmount.value));

const isOrderSettled = computed(() => isOrderPaidNow.value && depositProblem.value === '' && orderRemaining.value === 0);

/** What the customer has to hand over now: the receipt and the deposit together. */
const amountDue = computed(() => roundMoney(props.total + depositAmount.value));

/** The whole cart as the customer sees it: what is bought now plus what is ordered. */
const cartTotal = computed(() => roundMoney(props.total + orderTotal.value));

const cashPaid = computed(() => lines.value.filter((line) => line.method === 'cash').reduce((sum, line) => sum + amountOf(line), 0));

const changeAmount = computed(() => roundMoney(Math.max(paidTotal.value - amountDue.value, 0)));

const isCovered = computed(() => paidTotal.value >= amountDue.value);

const isChangeFromCash = computed(() => changeAmount.value <= cashPaid.value);

/**
 * COD is not money received now but what is left to pay when the goods arrive, so it is its own choice, apart from the ways
 * money comes in. Its amount is never typed: it is whatever the other payments leave of the total.
 */
const codLine = computed(() => lines.value.find((line) => line.method === COD));

const isCod = computed(() => codLine.value !== undefined);

const isCodOffered = computed(() => props.paymentMethods.some((method) => method.value === COD));

const moneyLines = computed(() => lines.value.filter((line) => line.method !== COD));

const moneyMethods = computed(() => props.paymentMethods.filter((method) => method.value !== COD));

const paidByMoney = computed(() => roundMoney(moneyLines.value.reduce((sum, line) => sum + amountOf(line), 0)));

const codAmount = computed(() => roundMoney(Math.max(props.total - paidByMoney.value, 0)));

/** The other payments already cover the total, so nothing is left to pay on delivery. */
const isCodWithoutBalance = computed(() => isCod.value && codAmount.value === 0);

/** COD is what is left to pay on delivery, so with it the payments add up to the total exactly. */
const isCodTheRest = computed(() => !isCod.value || paidTotal.value === roundMoney(props.total));

const isOrderReady = computed(() => !isOrderMade.value || (customerName.value.trim() !== '' && orderForm.value.phone.trim() !== '' && depositProblem.value === ''));

/** A deposit is money received now, so it cannot ride on a COD payment. */
const isCodWithDeposit = computed(() => isCod.value && depositAmount.value > 0);

/** A delivered sale goes out with a delivery note, so who and where must be known before it can be saved. */
const isDeliveryComplete = computed(() => !isDelivery.value || isDeliveryHeldNow.value || (effectiveRecipientName.value !== '' && delivery.value.recipient_address.trim() !== ''));

/** The customer is the one the goods are delivered to, so the delivery note takes the customer's name and does not ask for it twice. */
const effectiveRecipientName = computed(() => customerName.value.trim());

const isSalePartReady = computed(() => !isPaymentNeeded.value || (isCovered.value && isChangeFromCash.value && isCodTheRest.value && isDeliveryComplete.value && !isCodWithDeposit.value && !isCodWithoutBalance.value));

const canConfirm = computed(() => (isPaymentNeeded.value || isOrderMade.value || props.collectingOrder !== null) && isSalePartReady.value && isOrderReady.value && !props.isProcessing);

const isCustomerNameMissing = computed(() => props.collectingOrder === null && (isOrderMade.value || isDelivery.value) && customerName.value.trim() === '');

const isPhoneMissing = computed(() => isOrderMade.value && orderForm.value.phone.trim() === '');

const isDeliveryAddressMissing = computed(() => isDelivery.value && !isDeliveryHeldNow.value && !isDeliveryFromOrder.value && delivery.value.recipient_address.trim() === '');

const isAmountShort = computed(() => isPaymentNeeded.value && !isCovered.value);

/** What still blocks saving, in the order of the screen, for the hint on the save button. */
const missingItems = computed(() => [
    isCustomerNameMissing.value && 'Nama pelanggan',
    isPhoneMissing.value && 'Telepon pelanggan',
    depositProblem.value !== '' && 'Jumlah uang muka (DP)',
    isAmountShort.value && `Jumlah bayar, kurang ${formatRupiah(roundMoney(amountDue.value - paidTotal.value))}`,
    isDeliveryAddressMissing.value && 'Alamat pengantaran',
].filter(Boolean));

const isHoveringConfirm = ref(false);

/** Set when the cashier tried to save (Enter or a click) while something was missing, so the marks stay until it is fixed. */
const isConfirmAttempted = ref(false);

/** The missing fields turn red when the cashier points at the save button, or tried to save, and cannot yet. */
const isMarkingMissing = computed(() => !canConfirm.value && (isHoveringConfirm.value || isConfirmAttempted.value));

watch(canConfirm, (isConfirmable) => {
    if (isConfirmable) {
        isConfirmAttempted.value = false;
    }
});

function markMissingWhenBlocked() {
    if (!canConfirm.value) {
        isConfirmAttempted.value = true;
    }
}

const confirmLabel = computed(() => {
    if (props.collectingOrder !== null) {
        if (isDelivery.value) {
            return isCod.value ? 'Buat Nota COD & Surat Jalan' : 'Bayar & Buat Surat Jalan';
        }

        return isPaymentNeeded.value ? `Ambil Pesanan, bayar ${formatRupiah(props.total)}` : 'Ambil Pesanan';
    }

    if (props.total <= 0) {
        return depositAmount.value > 0 ? `Simpan Pesanan, DP ${formatRupiah(depositAmount.value)}` : 'Simpan Pesanan';
    }

    if (isCod.value) {
        return 'Simpan Nota COD';
    }

    if (isDelivery.value) {
        return `Bayar ${formatRupiah(amountDue.value)} & Surat Jalan`;
    }

    return `Bayar ${formatRupiah(amountDue.value)}`;
});

/** Taking the goods at the store cannot be chosen while the bill is left to be paid on delivery. */
const fulfillmentChoices = computed(() => props.fulfillmentOptions.map((option) => ({
    ...option,
    icon: FULFILLMENT_ICONS[option.value],
    disable: option.value === IN_STORE && isCod.value,
    slot: option.value,
    attrs: { tabindex: SKIPPED_BY_TAB },
})));

/** COD can be chosen only when there is a receipt to pay, and not while the order takes a deposit. */
const isCodChoiceDisabled = computed(() => props.total <= 0 || depositAmount.value > 0);

/**
 * Choosing transfer, QRIS or EDC fills in what is left to pay (receipt and deposit) while the line is still empty: none of
 * them gives change, so the rest is almost always the amount. Cash is left empty because the cashier types what the
 * customer handed over.
 */
function chooseMethod(line, method) {
    line.method = method;

    if (method === 'cash' || amountOf(line) > 0) {
        return;
    }

    const paidByOthers = lines.value.filter((other) => other !== line).reduce((sum, other) => sum + amountOf(other), 0);

    line.amount = roundMoney(Math.max(amountDue.value - paidByOthers, 0)) || '';
}

function addLine() {
    const remaining = roundMoney(Math.max(amountDue.value - paidTotal.value, 0));

    lines.value.push({ ...blankLine('qris'), amount: remaining > 0 ? remaining : '' });
}

function removeLine(line) {
    lines.value.splice(lines.value.indexOf(line), 1);
}

/**
 * Puts the rest of the bill on COD, or takes it off again. COD only exists for a delivered receipt, so choosing it also
 * chooses delivery. Money lines still empty are dropped, so a sale paid on delivery alone does not keep an empty cash line.
 */
function toggleCod() {
    if (codLine.value) {
        removeLine(codLine.value);

        if (lines.value.length === 0) {
            lines.value.push(blankLine('cash'));
        }

        return;
    }

    lines.value = lines.value.filter((line) => amountOf(line) > 0);
    lines.value.push({ ...blankLine(COD), amount: codAmount.value });
    fulfillment.value = DELIVERY;
}

watch(codAmount, (amount) => {
    if (codLine.value) {
        codLine.value.amount = amount;
    }
});

/** The order part of the checkout as the request wants it; the lines are filled in by the till, which owns the cart. */
function orderInput() {
    return {
        customer_name: customerName.value.trim(),
        customer_phone: orderForm.value.phone.trim(),
        customer_address: orderForm.value.address.trim() || null,
        deposit_amount: depositAmount.value > 0 ? depositAmount.value : null,
    };
}

function confirm() {
    emit('confirm', {
        customer_name: customerName.value.trim() || null,
        payments: lines.value
            .filter((line) => isPaymentNeeded.value && amountOf(line) > 0)
            .map((line) => ({ method: line.method, amount: amountOf(line), reference: ['cash', COD].includes(line.method) ? null : line.reference.trim() || null })),
        fulfillment: isDelivery.value ? DELIVERY : IN_STORE,
        delivery_note: isDelivery.value && !isDeliveryHeldNow.value ? { ...delivery.value, recipient_name: effectiveRecipientName.value, include_linked_sale_items: originSaleUndelivered.value.length > 0 && isOriginSaleIncluded.value } : null,
        ...(isDeliveryHeldNow.value ? { hold_delivery: true } : {}),
        order: isOrderMade.value ? orderInput() : null,
    });
}

/** The line the method keys act on: the one last worked in, else the first money line. */
const activeMoneyLine = computed(() => (moneyLines.value.includes(focusedLine.value) ? focusedLine.value : moneyLines.value[0]));

/** Keeps hold of the amount field of a line while it is on screen (called by the template ref, with null when it goes). */
function setAmountField(line, component) {
    if (component) {
        amountFields.set(line, component);
    } else {
        amountFields.delete(line);
    }
}

/** Hands the keyboard back to the amount of a line, selected so what is typed replaces it; that line is then the one the method keys act on. */
function focusAmountOf(line) {
    focusedLine.value = line;

    nextTick(() => {
        amountFields.get(line)?.focus();
        amountFields.get(line)?.select();
    });
}

/** Whether the key lands in a field where letters are typed; the amount field does not count, it only takes digits. */
function isTypingText(target) {
    return ['INPUT', 'TEXTAREA'].includes(target.tagName) && target.closest('.payment__amount-field') === null;
}

/** Enter pays, except in the address, where it starts a new line. */
function onEnter(event) {
    if (event.target.tagName === 'TEXTAREA') {
        return;
    }

    event.preventDefault();

    if (canConfirm.value) {
        confirm();
    } else {
        markMissingWhenBlocked();
    }
}

/** Escape leaves a text field for the amount, one step back; from anywhere else it cancels the payment, unless it is being saved. */
function onEscape(event) {
    event.preventDefault();

    if (isTypingText(event.target) && activeMoneyLine.value && isPaymentNeeded.value) {
        focusAmountOf(activeMoneyLine.value);

        return;
    }

    if (!props.isProcessing) {
        emit('update:modelValue', false);
    }
}

/** @returns {(() => void)|undefined} what a letter does in this payment, if anything */
function actionOfKey(key) {
    const method = moneyMethods.value[METHOD_KEYS.indexOf(key)];

    if (method && isPaymentNeeded.value && activeMoneyLine.value) {
        const line = activeMoneyLine.value;

        return () => {
            chooseMethod(line, method.value);
            focusAmountOf(line);
        };
    }

    if (key === ADD_LINE_KEY && isPaymentNeeded.value) {
        return () => {
            addLine();
            focusAmountOf(lines.value[lines.value.length - 1]);
        };
    }

    if (key === IN_STORE_KEY && props.total > 0 && !isCod.value) {
        return () => (fulfillment.value = IN_STORE);
    }

    if (key === DELIVERY_KEY && props.total > 0) {
        return () => (fulfillment.value = DELIVERY);
    }

    if (key === COD_KEY && isPaymentNeeded.value && isCodOffered.value && !isCodChoiceDisabled.value) {
        return toggleCod;
    }

    if (key === DEPOSIT_KEY && isOrderMade.value) {
        return () => orderFields.value?.toggleDeposit();
    }

    return undefined;
}

/** Goes to the amount of the first payment, the one typed on every sale, even from a text field. */
function focusMainAmount() {
    if (isPaymentNeeded.value && moneyLines.value.length > 0) {
        focusAmountOf(moneyLines.value[0]);
    }
}

/**
 * The keys of the payment window: Enter pays, Escape steps back or cancels, F2 goes to the main amount from anywhere, and a plain letter picks a method (Q W E R),
 * adds a payment (M), chooses taking the goods (A) or delivery (D), puts the rest on COD (C), or ticks the deposit of an
 * order (P). Letters are left alone
 * while a text field is being typed in, and with Ctrl, Alt or the system key held, so the browser's own shortcuts work.
 * @param {KeyboardEvent} event
 */
function onKeydown(event) {
    if (event.key === 'Enter') {
        onEnter(event);

        return;
    }

    if (event.key === 'Escape') {
        onEscape(event);

        return;
    }

    if (event.key === MAIN_AMOUNT_KEY) {
        event.preventDefault();
        focusMainAmount();

        return;
    }

    if (event.ctrlKey || event.altKey || event.metaKey || event.repeat || isTypingText(event.target)) {
        return;
    }

    const action = actionOfKey(event.key.toLowerCase());

    if (action) {
        event.preventDefault();
        action();
    }
}
</script>

<template>
    <q-dialog :model-value="modelValue" persistent no-shake @update:model-value="emit('update:modelValue', $event)" @keydown="onKeydown">
        <q-card class="payment" :class="{ 'payment--wide': isOrderMade }">
            <q-card-section class="payment__head">
                <span v-if="collectingOrder">{{ isCod ? 'Sisa tagihan pesanan, dibayar saat barang diantar' : 'Sisa tagihan pesanan' }}</span>
                <span v-else>Total belanja</span>
                <b>{{ formatRupiah(isOrderMade ? cartTotal : total) }}</b>
            </q-card-section>

            <q-card-section v-if="isOrderMade" class="payment__breakdown">
                <div v-if="total > 0">
                    <span>Nota penjualan</span>
                    <b>{{ formatRupiah(total) }}</b>
                </div>
                <div>
                    <span>Pesanan (PO)</span>
                    <b>{{ formatRupiah(orderTotal) }}</b>
                </div>
                <div :class="{ 'payment__breakdown-settled': isOrderSettled }">
                    <span>{{ isOrderSettled ? 'Pesanan lunas' : 'Sisa, dibayar saat barang diambil' }}</span>
                    <b>{{ formatRupiah(orderRemaining) }}</b>
                </div>
                <div class="payment__breakdown-due">
                    <span>Dibayar sekarang</span>
                    <b>{{ formatRupiah(amountDue) }}</b>
                </div>
            </q-card-section>

            <q-card-section v-if="collectingOrder" class="payment__collect">
                <b>{{ collectingOrder.number }} · {{ collectingOrder.customer_name }}</b>
                <span>Total pesanan {{ formatRupiah(collectingOrder.total) }}, uang muka sudah diterima {{ formatRupiah(collectingOrder.deposit) }}.</span>
            </q-card-section>

            <q-card-section class="payment__body" :class="{ 'payment__body--two-columns': isOrderMade }">
                <div class="payment__main">
                <p v-if="!isPaymentNeeded && collectingOrder" class="payment__note">Uang muka sudah melunasi pesanan ini, tidak ada yang perlu dibayar lagi.</p>
                <p v-else-if="isOrderMade && total <= 0 && !isOrderPaidNow" class="payment__note">Tidak ada barang yang tersedia sekarang, jadi tidak ada nota penjualan. Seluruh keranjang dicatat sebagai pesanan. Tekan {{ DEPOSIT_KEY.toUpperCase() }} atau centang uang muka (DP) di sebelah kanan bila pelanggan membayar sekarang.</p>

                <div v-if="total > 0" class="payment__fulfillment">
                    <q-btn-toggle
                        v-model="fulfillment"
                        :options="fulfillmentChoices"
                        no-caps
                        unelevated
                        spread
                        toggle-color="primary"
                        color="grey-3"
                        text-color="grey-8"
                        aria-label="Barang diambil di toko atau diantar"
                    >
                        <template #[IN_STORE]><kbd class="payment__key">{{ IN_STORE_KEY.toUpperCase() }}</kbd></template>
                        <template #[DELIVERY]><kbd class="payment__key">{{ DELIVERY_KEY.toUpperCase() }}</kbd></template>
                    </q-btn-toggle>
                    <small v-if="isCod">COD hanya untuk nota yang diantar.</small>
                    <small v-else-if="!isDelivery">Barang dibawa pelanggan sekarang. Tidak ada surat jalan.</small>
                </div>

                <template v-if="isPaymentNeeded">
                <div v-for="(line, index) in moneyLines" :key="index" class="payment__line" @focusin="focusedLine = line">
                    <div v-if="lines.length > 1" class="payment__line-head">
                        <b class="payment__line-title">Pembayaran {{ index + 1 }}</b>
                        <q-btn flat round dense size="sm" icon="close" color="grey-7" class="payment__remove" :tabindex="SKIPPED_BY_TAB" :aria-label="`Hapus pembayaran ${index + 1}`" @click="removeLine(line)" />
                    </div>
                    <div class="payment__methods" role="group" aria-label="Metode pembayaran">
                        <q-btn
                            v-for="(method, methodIndex) in moneyMethods"
                            :key="method.value"
                            :tabindex="SKIPPED_BY_TAB"
                            no-caps
                            :unelevated="line.method === method.value"
                            :outline="line.method !== method.value"
                            :color="line.method === method.value ? 'primary' : 'grey-7'"
                            :icon="METHOD_ICONS[method.value] ?? 'payments'"
                            :label="method.label"
                            :aria-pressed="line.method === method.value"
                            class="payment__method"
                            @click="chooseMethod(line, method.value)"
                        >
                            <kbd v-if="METHOD_KEYS[methodIndex]" class="payment__key">{{ METHOD_KEYS[methodIndex].toUpperCase() }}</kbd>
                        </q-btn>
                    </div>
                    <div class="payment__amount">
                        <MoneyInput
                            :ref="(component) => setAmountField(line, component)"
                            v-model="line.amount"
                            allow-decimal
                            :step="AMOUNT_STEP"
                            outlined
                            prefix="Rp"
                            placeholder="0"
                            class="payment__amount-field"
                            input-class="payment__amount-input"
                            :autofocus="index === 0"
                            :aria-label="`Jumlah ${line.method}`"
                            :error="isMarkingMissing && index === 0 && isAmountShort"
                            error-message="Jumlah bayar belum menutup tagihan"
                        >
                            <template v-if="index === 0" #append><kbd class="payment__key">{{ MAIN_AMOUNT_KEY }}</kbd></template>
                        </MoneyInput>
                    </div>
                    <q-input
                        v-if="line.method !== 'cash'"
                        v-model="line.reference"
                        outlined
                        dense
                        maxlength="255"
                        placeholder="No. referensi (opsional)"
                    />
                </div>

                <div v-if="codLine" class="payment__line payment__line--cod">
                    <div class="payment__line-head">
                        <b class="payment__line-title"><q-icon name="local_shipping" /> Bayar saat diantar (COD)</b>
                        <q-btn flat round dense size="sm" icon="close" color="grey-7" class="payment__remove" :tabindex="SKIPPED_BY_TAB" aria-label="Batalkan bayar saat diantar" @click="toggleCod" />
                    </div>
                    <div class="payment__cod-amount">
                        <b>{{ formatRupiah(codLine.amount) }}</b>
                        <small>Sisa tagihan, dibayar pelanggan saat barang tiba. Cara bayarnya dipilih saat uang diterima, setelah surat jalan selesai.</small>
                    </div>
                </div>

                <div class="payment__split">
                    <q-btn flat dense no-caps size="sm" color="grey-8" icon="add" label="Metode bayar lain" :tabindex="SKIPPED_BY_TAB" @click="addLine">
                        <kbd class="payment__key">{{ ADD_LINE_KEY.toUpperCase() }}</kbd>
                        <q-tooltip>Bayar campur, mis. sebagian tunai, sisanya transfer</q-tooltip>
                    </q-btn>
                    <q-btn v-if="isCodOffered && !codLine" flat dense no-caps size="sm" color="grey-8" icon="local_shipping" label="Bayar saat diantar (COD)" :tabindex="SKIPPED_BY_TAB" :disable="isCodChoiceDisabled" @click="toggleCod">
                        <kbd class="payment__key">{{ COD_KEY.toUpperCase() }}</kbd>
                        <q-tooltip>Sisa tagihan dibayar saat barang tiba. Surat jalan dibuat bersama nota ini.</q-tooltip>
                    </q-btn>
                </div>
                </template>

                <q-input v-if="!collectingOrder" v-model="customerName" outlined dense maxlength="255" :label="isOrderMade ? 'Nama pelanggan (wajib untuk pesanan)' : isDelivery ? 'Nama pelanggan (wajib untuk pengantaran)' : 'Nama pelanggan (opsional)'" class="payment__customer" :error="isMarkingMissing && isCustomerNameMissing" error-message="Wajib diisi" />

                <div v-if="isDelivery && isOrderMade" class="payment__delivery">
                    <q-checkbox v-model="isDeliveryHeld" dense class="payment__held">
                        <span class="payment__held-text">
                            <b>Antar bersama pesanan</b>
                            <small>Barang nota ini disimpan di toko. Surat jalan dan pembayaran COD diselesaikan sekali saat barang pesanan datang.</small>
                        </span>
                    </q-checkbox>
                </div>

                <div v-if="isDelivery && !isDeliveryHeldNow" class="payment__delivery">
                    <b>Diantar: surat jalan dibuat dan siap dicetak bersama nota ini</b>

                    <div v-if="isDeliveryFromOrder" class="payment__delivery-known">
                        <span><b>{{ delivery.recipient_name }}</b><template v-if="delivery.recipient_phone"> · {{ delivery.recipient_phone }}</template></span>
                        <span>{{ delivery.recipient_address }}</span>
                        <q-btn flat dense no-caps color="primary" label="Ubah" @click="isDeliveryEdited = true" />
                    </div>

                    <template v-else>
                        <q-input v-model="delivery.recipient_phone" outlined dense maxlength="255" label="Telepon" />
                        <q-input v-model="delivery.recipient_address" outlined dense type="textarea" autogrow maxlength="1000" label="Alamat pengantaran" :error="isMarkingMissing && isDeliveryAddressMissing" error-message="Wajib diisi" />
                    </template>
                    <q-checkbox v-if="originSaleUndelivered.length > 0" v-model="isOriginSaleIncluded" dense class="payment__delivery-linked">
                        Antar sekalian barang nota {{ collectingOrder.origin_sale_number }} yang belum diantar:
                        {{ originSaleUndelivered.map((line) => `${formatQuantity(line.remaining)} ${line.unit} ${line.name}`).join(', ') }}
                    </q-checkbox>
                    <small v-if="originSaleUndelivered.length > 0 && isOriginSaleIncluded && Number(collectingOrder?.origin_sale_cod_amount) > 0" class="payment__delivery-hint">
                        Nota {{ collectingOrder.origin_sale_number }} masih COD {{ formatRupiah(collectingOrder.origin_sale_cod_amount) }}. Total ditagih di pintu {{ formatRupiah(Number(collectingOrder.origin_sale_cod_amount) + total) }}.
                    </small>
                </div>

                </div>

                <OrderFields v-if="isOrderMade" ref="orderFields" v-model="orderForm" :deposit-key="DEPOSIT_KEY" :order-lines="split.orderLines" :order-total="split.orderTotal" :deposit-problem="depositProblem" :is-phone-marked="isMarkingMissing && isPhoneMissing" />
            </q-card-section>

            <q-card-section v-if="isPaymentNeeded" class="payment__result" :class="{ 'payment__result--short': !isCovered }">
                <template v-if="!isCovered">
                    <span>Kurang</span>
                    <b>{{ formatRupiah(roundMoney(amountDue - paidTotal)) }}</b>
                </template>
                <template v-else>
                    <span>Kembalian</span>
                    <b>{{ formatRupiah(changeAmount) }}</b>
                </template>
            </q-card-section>
            <q-card-section v-if="isCovered && !isChangeFromCash" class="payment__warning">Kembalian hanya bisa diberikan dari pembayaran tunai.</q-card-section>
            <q-card-section v-if="isCodWithDeposit" class="payment__warning">COD tidak bisa digabung dengan uang muka pesanan. Batalkan bayar saat diantar atau hilangkan centang uang muka.</q-card-section>
            <q-card-section v-else-if="isCodWithoutBalance" class="payment__warning">Pembayaran lain sudah menutup total, jadi tidak ada sisa untuk dibayar saat diantar. Batalkan COD atau kurangi jumlah yang dibayar sekarang.</q-card-section>
            <q-card-section v-else-if="isCod && !isCodTheRest" class="payment__warning">Jumlah COD harus sisa tagihan setelah pembayaran lain, tepat sampai total.</q-card-section>
            <q-card-section v-else-if="isDelivery && !isDeliveryComplete" class="payment__warning">Isi nama pelanggan dan alamat pengantaran.</q-card-section>

            <q-card-actions align="right" class="payment__actions">
                <q-btn flat no-caps label="Batal" :tabindex="SKIPPED_BY_TAB" :disable="isProcessing" @click="emit('update:modelValue', false)">
                    <kbd class="payment__key">Esc</kbd>
                </q-btn>
                <span class="payment__confirm" @mouseenter="isHoveringConfirm = true" @mouseleave="isHoveringConfirm = false" @click="markMissingWhenBlocked">
                    <q-btn color="primary" unelevated no-caps :label="confirmLabel" :loading="isProcessing" :disable="!canConfirm" @click="confirm" />
                    <q-tooltip v-if="missingItems.length > 0 && !isProcessing" anchor="top middle" self="bottom middle">
                        <b>Belum lengkap:</b>
                        <ul class="q-my-none q-pl-md">
                            <li v-for="item in missingItems" :key="item">{{ item }}</li>
                        </ul>
                    </q-tooltip>
                </span>
            </q-card-actions>
        </q-card>
    </q-dialog>
</template>

<style scoped>
.payment {
    display: flex;
    flex-direction: column;
    width: 680px;
    max-width: 94vw;
    max-height: 94vh;
}

/** The order form sits beside the payments, so a cart with an order does not become a long page. */
.payment--wide {
    width: 1040px;
}

.payment > :not(.payment__body) {
    flex-shrink: 0;
}

.payment__head {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    background: var(--app-dark);
    color: #b4b8c2;
}

.payment__head b {
    color: #fff;
    font-size: 26px;
}

.payment__body {
    flex: 1;
    min-height: 0;
    overflow-y: auto;
}

.payment__main {
    display: flex;
    flex-direction: column;
    gap: 20px;
}

.payment__body--two-columns {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 20px;
    align-items: start;
}

@media (max-width: 900px) {
    .payment__body--two-columns {
        grid-template-columns: 1fr;
    }
}

.payment__line {
    display: flex;
    flex-direction: column;
    gap: 10px;
    padding: 12px;
    border: 1px solid var(--app-line);
    border-radius: 10px;
    background: #f8f9fb;
}

.payment__line-head {
    display: flex;
    align-items: center;
    width: 100%;
}

.payment__remove {
    margin-left: auto;
}

.payment__line-title {
    color: var(--app-ink-soft);
    font-size: 13px;
}

.payment__amount {
    display: flex;
    align-items: center;
    gap: 6px;
}

.payment__amount :deep(.q-field) {
    flex: 1;
}

/** The amount is what the cashier types on every sale, so it is the biggest thing in the line. */
.payment__amount-field :deep(.q-field__control) {
    height: 68px;
    background: #fff;
}

.payment__amount-field :deep(.q-field__prefix) {
    padding-right: 8px;
    color: var(--app-ink-soft);
    font-size: 22px;
    font-weight: 600;
}

.payment__amount-field :deep(.payment__amount-input) {
    font-size: 30px;
    font-weight: 700;
    letter-spacing: 0.5px;
}

.payment__breakdown {
    display: flex;
    justify-content: space-between;
    gap: 16px;
    padding-block: 10px;
    border-bottom: 1px solid var(--app-line);
    color: var(--app-ink-soft);
    font-size: 15px;
}

.payment__breakdown > div {
    display: flex;
    flex-direction: column;
}

.payment__breakdown b {
    color: var(--app-ink);
    font-size: 20px;
}

.payment__breakdown-due {
    align-items: flex-end;
}

.payment__breakdown-due b {
    color: var(--q-primary);
}

.payment__breakdown-settled,
.payment__breakdown-settled b {
    color: #059669;
}

.payment__collect {
    display: flex;
    flex-direction: column;
    gap: 2px;
    background: #fff4e0;
    color: #92400e;
    font-size: 13px;
}

.payment__note {
    margin: 0;
    color: var(--app-ink-soft);
    font-size: 14px;
}

.payment__methods {
    display: flex;
    gap: 8px;
}

.payment__method {
    flex: 1 1 0;
    min-width: 0;
    min-height: 40px;
    padding: 4px 6px;
    background: #fff;
    font-size: 13px;
}

.payment__method :deep(.q-btn__content) {
    flex-wrap: nowrap;
    white-space: nowrap;
}

.payment__confirm {
    display: inline-flex;
}

.payment__key {
    margin-left: 6px;
    padding: 0 5px;
    border: 1px solid var(--app-line);
    border-radius: 4px;
    background: #f3f4f6;
    color: var(--app-ink-soft);
    font-family: inherit;
    font-size: 11px;
    font-weight: 600;
    line-height: 16px;
}

.payment__held {
    align-items: flex-start;
}

.payment__held-text {
    display: flex;
    flex-direction: column;
    gap: 2px;
    margin-left: 6px;
}

.payment__held-text small {
    color: var(--app-mute);
    font-size: 12px;
    line-height: 1.35;
}

.payment__split {
    display: flex;
    flex-wrap: wrap;
    justify-content: flex-end;
    gap: 4px 12px;
    margin-top: -12px;
}

.payment__fulfillment {
    display: flex;
    flex-direction: column;
    gap: 4px;
}

.payment__fulfillment small {
    color: var(--app-mute);
}

.payment__line--cod {
    border-style: dashed;
}

.payment__cod-amount {
    display: flex;
    flex-direction: column;
    gap: 2px;
}

.payment__cod-amount b {
    font-size: 20px;
}

.payment__cod-amount small {
    color: var(--app-mute);
}

.payment__result {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    background: #e7f8f1;
    color: #059669;
}

.payment__result b {
    font-size: 24px;
}

.payment__result--short {
    background: #fde8ee;
    color: #be123c;
}

.payment__warning {
    color: #be123c;
    font-size: 13px;
}

.payment__delivery {
    display: flex;
    flex-direction: column;
    gap: 8px;
    padding: 12px;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
    background: #fafafb;
}

.payment__delivery-known {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    gap: 2px;
    font-size: 13px;
}

.payment__delivery-hint {
    color: var(--app-mute);
}
</style>
