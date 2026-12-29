import { computed, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { useQuasar } from 'quasar';

/**
 * Paying: what is charged (the cart, or the goods of a customer order being collected), the request it sends and what the
 * cashier is told when it fails.
 *
 * @param {object} options
 * @param {object} options.cart what {@see useCart} gives
 * @param {object} options.checkoutKeys what {@see useCheckoutKeys} gives
 * @param {() => string} options.salesUrl
 * @param {import('vue').Ref<boolean>} options.isPaymentOpen
 * @param {() => void} options.showReceipts
 * @param {(options: {isStockReported: boolean}) => void} options.refreshCart
 */
export function useCheckout({ cart, checkoutKeys, salesUrl, isPaymentOpen, showReceipts, refreshCart }) {
    const $q = useQuasar();
    const isPaying = ref(false);

    /** The customer order whose goods the customer is collecting, with the `pickup` (lines taken and what they cost); the payment dialog then pays what the deposit does not cover. */
    const collectingOrder = ref(null);

    /** What the payment dialog charges now: what the deposit leaves of the pickup, or the part of the cart that is in stock. */
    const paymentTotal = computed(() => (collectingOrder.value ? collectingOrder.value.pickup.to_pay : cart.cartSplit.value.saleTotal));

    /** The cart divided into receipt and order, only when part of it is short of stock. */
    const splitForPayment = computed(() => (collectingOrder.value || cart.cartSplit.value.orderLines.length === 0 ? null : cart.cartSplit.value));

    /** Collecting goods of an order pays what the deposit left does not cover of them; the cart is not touched. */
    function startCollecting(order, pickup) {
        collectingOrder.value = { ...order, pickup };
        isPaymentOpen.value = true;
    }

    watch(isPaymentOpen, (isOpen) => {
        if (!isOpen) {
            collectingOrder.value = null;
        }
    });

    /**
     * What "Bayar" sends: the order being collected, or the cart divided into the receipt for what is in stock and the order
     * for what is short. The server makes both in one transaction. The codes that make a second send of the same checkout sell
     * once are kept with the cart (see {@see useCheckoutKeys}), so they survive a reloaded screen.
     *
     * @param {object} checkout what the payment dialog collected
     * @param {boolean} isRepeatConfirmed the cashier has said the same cart is to be sold again
     */
    function checkoutBody({ customer_name, payments, fulfillment, delivery_note, order, is_delivery_held }, isRepeatConfirmed) {
        const inStockItems = collectingOrder.value ? [] : cart.inStockItemsPayload.value;
        const shortItems = collectingOrder.value ? [] : cart.shortItemsPayload.value;
        const keys = checkoutKeys.keysFor(JSON.stringify({ collect: collectingOrder.value?.id ?? null, pickup: collectingOrder.value?.pickup.lines ?? null, items: inStockItems, short: shortItems }));
        const body = { client_uuid: keys.saleUuid, customer_name, payments, fulfillment, delivery_note, is_delivery_held, ...(isRepeatConfirmed ? { is_repeat_confirmed: true } : {}) };

        if (collectingOrder.value) {
            return { ...body, customer_order_id: collectingOrder.value.id, pickup: collectingOrder.value.pickup.lines };
        }

        return {
            ...body,
            ...(inStockItems.length > 0 ? { items: inStockItems } : {}),
            ...(order ? { order: { ...order, client_uuid: keys.orderUuid, items: shortItems } } : {}),
        };
    }

    /**
     * The server found a receipt with the same goods made a moment ago, which is what a cashier who did not see their receipt get
     * made would do again. Selling it again needs a yes.
     *
     * @param {string} message
     * @param {object} checkout what the payment dialog collected, sent again when the answer is yes
     */
    function confirmRepeatedSale(message, checkout) {
        $q.dialog({
            title: 'Nota dengan isi sama baru saja dibuat',
            message,
            cancel: { label: 'Jangan buat lagi', flat: true, noCaps: true },
            ok: { label: 'Tetap buat nota baru', color: 'primary', unelevated: true, noCaps: true },
            persistent: true,
        }).onOk(() => submitSale(checkout, true));
    }

    function submitSale(checkout, isRepeatConfirmed = false) {
        const isCollecting = collectingOrder.value !== null;

        router.post(salesUrl(), checkoutBody(checkout, isRepeatConfirmed), {
            preserveScroll: true,
            onStart: () => (isPaying.value = true),
            onFinish: () => {
                isPaying.value = false;

                if (!isPaymentOpen.value) {
                    collectingOrder.value = null;
                }
            },
            onSuccess: (successPage) => {
                if (successPage.props.last_sale || successPage.props.last_order) {
                    if (!isCollecting) {
                        cart.clear();
                    }

                    isPaymentOpen.value = false;
                    checkoutKeys.forget();
                }
            },
            onError: (errors) => {
                if (errors.repeated_sale) {
                    confirmRepeatedSale(errors.repeated_sale, checkout);

                    return;
                }

                $q.notify({ type: 'negative', message: Object.values(errors)[0], position: 'top' });
                refreshCart({ isStockReported: true });
            },
            onNetworkError: () => {
                notifyCheckoutUnanswered('Koneksi terputus, nota belum pasti tersimpan. Tekan Bayar lagi: bila sudah masuk, nota tidak akan ganda.');

                return false;
            },
            onHttpException: (response) => {
                notifyCheckoutUnanswered(checkoutFailureMessageOf(response.status));

                return false;
            },
        });
    }

    /**
     * The answer of a failed server (an error page, an expired session) is not something the cashier can read, and Inertia would
     * show it as a raw page over the till, so the failure is told in a toast instead and the payment window stays as it was.
     * @param {number} status
     * @returns {string}
     */
    function checkoutFailureMessageOf(status) {
        if (status === 419 || status === 401) {
            return 'Sesi kasir habis. Muat ulang halaman (keranjang tetap ada), lalu cek Riwayat Nota sebelum membayar lagi.';
        }

        return `Server bermasalah (kode ${status}), nota belum pasti tersimpan. Cek Riwayat Nota, lalu coba lagi.`;
    }

    function notifyCheckoutUnanswered(message) {
        $q.notify({
            type: 'negative',
            position: 'top',
            timeout: 0,
            message,
            actions: [{ label: 'Riwayat Nota', color: 'white', handler: () => showReceipts() }, { icon: 'close', color: 'white', round: true, dense: true, 'aria-label': 'Tutup' }],
        });
    }

    /**
     * Collecting an order that is already paid in full needs no payment screen: the cashier confirms the goods are handed
     * over and the receipt is made with the deposit as its payment.
     */
    function collectPaidOrder(order, pickup) {
        collectingOrder.value = { ...order, pickup };
        submitSale({ customer_name: null, payments: [], delivery_note: null, order: null, is_delivery_held: undefined });
    }

    return { collectingOrder, isPaying, paymentTotal, splitForPayment, startCollecting, collectPaidOrder, submitSale };
}
