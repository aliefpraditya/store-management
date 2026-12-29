<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, toRef, watch } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import { useQuasar } from 'quasar';
import AppFooter from '../../../Components/AppFooter.vue';
import ChangePasswordDialog from '../../../Components/ChangePasswordDialog.vue';
import InfoTip from '../../../Components/InfoTip.vue';
import CloseShiftDialog from '../../../Components/Cashier/CloseShiftDialog.vue';
import PaymentDialog from '../../../Components/Cashier/PaymentDialog.vue';
import SaleDoneDialog from '../../../Components/Cashier/SaleDoneDialog.vue';
import ShiftClosedDialog from '../../../Components/Cashier/ShiftClosedDialog.vue';
import DeliveryNoteDialog from '../../../Components/Cashier/DeliveryNoteDialog.vue';
import ReturnDialog from '../../../Components/Cashier/ReturnDialog.vue';
import ReturnLookupDialog from '../../../Components/Cashier/ReturnLookupDialog.vue';
import CodDialog from '../../../Components/Cashier/CodDialog.vue';
import OrderListDialog from '../../../Components/Cashier/OrderListDialog.vue';
import ExpenseDialog from '../../../Components/Cashier/ExpenseDialog.vue';
import HeldCartsDialog from '../../../Components/Cashier/HeldCartsDialog.vue';
import ReceiptHistoryDialog from '../../../Components/Cashier/ReceiptHistoryDialog.vue';
import ShiftOpenPanel from '../../../Components/Cashier/ShiftOpenPanel.vue';
import TintingDialog from '../../../Components/Cashier/TintingDialog.vue';
import CartPanel from '../../../Components/Cashier/CartPanel.vue';
import FinderStatus from '../../../Components/Cashier/FinderStatus.vue';
import QuickAccessGrid from '../../../Components/Cashier/QuickAccessGrid.vue';
import SearchResults from '../../../Components/Cashier/SearchResults.vue';
import ShortcutLegend from '../../../Components/Cashier/ShortcutLegend.vue';
import TillBar from '../../../Components/Cashier/TillBar.vue';
import { defaultUnitOf, isItemHeldBack } from '../../../Composables/catalogItem';
import { useCart } from '../../../Composables/useCart';
import { useCheckoutKeys } from '../../../Composables/useCheckoutKeys';
import { useFlashMessages } from '../../../Composables/useFlashMessages';
import { useHeldCarts } from '../../../Composables/useHeldCarts';
import { useCartRefresh } from '../../../Composables/useCartRefresh';
import { useCheckout } from '../../../Composables/useCheckout';
import { useLineSelection } from '../../../Composables/useLineSelection';
import { useProductSearch } from '../../../Composables/useProductSearch';
import { printSheet, SHEET_PRINTED_EVENT } from '../../../Composables/printSheet';
import { formatRupiah } from '../../../Composables/useMoneyFormat';

const props = defineProps({
    shift: { type: Object, default: null },
    summary: { type: Object, default: null },
    registers: { type: Array, required: true },
    payment_methods: { type: Array, required: true },
    /** Taken at the store or delivered, as the payment window offers them. */
    fulfillment_options: { type: Array, required: true },
    last_sale: { type: Object, default: null },
    /** The customer order made by the last checkout, alone or together with `last_sale`. */
    last_order: { type: Object, default: null },
    /** The receipt of this shift made in the last few minutes (number, total, time), so a till opened again can say it went through. */
    recent_sale: { type: Object, default: null },
    /** Open orders, and the orders among them whose goods are all set aside and ready to be collected. */
    order_counts: { type: Object, default: () => ({ open: 0, ready: 0 }) },
    /** Returns of this shift that wait for an Admin's approval. */
    pending_return_count: { type: Number, default: 0 },
    /** Receipts of this shift to be delivered that did not reach the customer yet. */
    pending_delivery_count: { type: Number, default: 0 },
    /** Delivered receipts not delivered yet, and COD ones delivered whose money is not received yet (counted only for who may receive it). */
    cod_counts: { type: Object, default: () => ({ undelivered: 0, unreceived: 0 }) },
    /** The tiles offered when nothing is searched: the store's quick access items (`is_pinned`), or else what this warehouse sold most lately. */
    quick_access: { type: Object, default: () => ({ is_pinned: false, items: [] }) },
    /** Whether the receipt opens for printing by itself once a sale is paid. */
    is_receipt_printed_automatically: { type: Boolean, default: false },
    closed_shift: { type: Object, default: null },
    can_leave_to_dashboard: { type: Boolean, required: true },
    urls: { type: Object, required: true },
});

const page = usePage();
const $q = useQuasar();

useFlashMessages();

const cart = useCart(toRef(() => props.shift?.id ?? null));
const heldCarts = useHeldCarts(toRef(() => props.shift?.id ?? null));
const checkoutKeys = useCheckoutKeys(toRef(() => props.shift?.id ?? null));

const searchInput = ref(null);

const {
    searchSort,
    searchTerm,
    searchParts,
    lookupTerm,
    searchResults,
    isLookupPending,
    hasMoreResults,
    isLoadingMore,
    highlightedResultIndex,
    highlightedUnitIndex,
    fetchResults,
    showFoundResults,
    loadMoreResults,
    moveHighlight,
    moveHighlightedUnit,
    cancelPendingSearch,
    clearSearch,
} = useProductSearch(() => props.urls.products);

const {
    selectedLineKey,
    isBrowsingLines,
    isSelectedLineInCart,
    scrollSelectedLineIntoView,
    moveLineSelection,
    enterLines,
    leaveLines,
    stepLines,
    changeSelectedLine,
    editSelectedLineQuantity,
    editSelectedTintedLine,
    returnToSearch,
    onLineFieldKeydown,
    showAddedLine,
} = useLineSelection({ cart, searchInput, searchTerm, openTintingFor });

const isPaymentOpen = ref(false);
const isCloseOpen = ref(false);
const isClosing = ref(false);
const isSaleDoneOpen = ref(false);
const isShiftClosedOpen = ref(false);
const isReceiptsOpen = ref(false);
const isDeliveryOpen = ref(false);
const deliveryReceipt = ref(null);
const isReturnLookupOpen = ref(false);
const isReturnOpen = ref(false);
const returnReceipt = ref(null);
const isExpenseOpen = ref(false);
const isCodOpen = ref(false);
const isPasswordOpen = ref(false);
const isOrdersOpen = ref(false);
const isHeldOpen = ref(false);
const isTintingOpen = ref(false);

/** The tinted cart line the tinting window is changing, or null while it makes a new mix. */
const tintedLineBeingEdited = ref(null);

const isAnyDialogOpen = computed(
    () => [isPaymentOpen, isCloseOpen, isReceiptsOpen, isDeliveryOpen, isReturnLookupOpen, isReturnOpen, isExpenseOpen, isCodOpen, isOrdersOpen, isHeldOpen, isTintingOpen, isSaleDoneOpen].some((isOpen) => isOpen.value),
);

const refreshCart = useCartRefresh(cart, () => props.urls.products);

const { collectingOrder, isPaying, paymentTotal, splitForPayment, startCollecting, collectPaidOrder, submitSale } = useCheckout({
    cart,
    checkoutKeys,
    salesUrl: () => props.urls.sales,
    isPaymentOpen,
    showReceipts: () => (isReceiptsOpen.value = true),
    refreshCart,
});

/** The count of the drawer did not match, so the shift is held for an admin's review: the till is locked and the shift cannot be left. */
const isAwaitingReview = computed(() => props.shift?.is_awaiting_review === true);

/** The report of a counted shift that waits for the Admin's decision (a shift that closed on its own prints it from its closing dialog). */
const printShiftReport = () => printSheet(() => props.urls.shift_report);

const isTillWorking = computed(() => props.shift !== null && !isAwaitingReview.value);

function resetSearch() {
    clearSearch();
    nextTick(() => searchInput.value?.focus());
}

/**
 * The keys of the search box. With results: up and down choose an item, left and right its unit, Enter adds it. With the
 * box empty: Tab goes straight to the quantity of the line just added (the last one worked on), or, with no such line,
 * walks the lines; Shift+Tab and up and down walk them too, and Enter then edits the highlighted line's quantity and
 * unit, + and - change its quantity, left and right its unit, Delete removes it. Escape lets go of the line. Tab never
 * leaves the box for the buttons around it: they have their own keys.
 */
function onSearchKeydown(event) {
    const isSearching = lookupTerm.value !== '' && searchResults.value.length > 0;

    if (event.key === 'Escape') {
        highlightedResultIndex.value = -1;
        leaveLines();

        return;
    }

    if (event.key === 'Enter' && event.shiftKey && searchTerm.value === '' && isBrowsingLines.value && editSelectedTintedLine()) {
        event.preventDefault();

        return;
    }

    if (event.key === 'Tab') {
        event.preventDefault();

        if (searchTerm.value !== '') {
            return;
        }

        if (isBrowsingLines.value) {
            stepLines(event.shiftKey ? -1 : 1);
        } else if (!event.shiftKey && isSelectedLineInCart()) {
            isBrowsingLines.value = true;
            editSelectedLineQuantity();
        } else {
            enterLines(event.shiftKey);
        }

        return;
    }

    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();

        if (isSearching) {
            moveHighlight(event.key === 'ArrowDown' ? 1 : -1);
        } else if (searchTerm.value === '') {
            moveLineSelection(event.key === 'ArrowDown' ? 1 : -1);
        }

        return;
    }

    if (isSearching && highlightedResultIndex.value >= 0 && (event.key === 'ArrowLeft' || event.key === 'ArrowRight')) {
        event.preventDefault();
        moveHighlightedUnit(event.key === 'ArrowRight' ? 1 : -1);

        return;
    }

    if (searchTerm.value === '' && isBrowsingLines.value) {
        changeSelectedLine(event);
    }
}

/** The lookups of what was submitted with Enter, one after another, so scans are added in the order they were made. */
let submittedLookups = Promise.resolve();

/**
 * Enter: the highlighted result is added in its chosen unit; a scanned barcode (the packaging's, or the item's SKU) or a single result adds
 * the item in its default unit. Anything else leaves the results for the cashier to pick.
 *
 * The box is emptied at once and the lookup runs on what was in it: a scanner types the next code straight after Enter, long
 * before the answer arrives, and into a box that still held the old code it would be glued to it.
 */
function submitSearch() {
    const term = lookupTerm.value;

    if (term === '') {
        if (isBrowsingLines.value) {
            editSelectedLineQuantity();
        }

        return;
    }

    const highlightedItem = searchResults.value[highlightedResultIndex.value];

    if (highlightedItem && !isItemHeldBack(highlightedItem)) {
        addToCart(highlightedItem, highlightedItem.units[highlightedUnitIndex.value]);

        return;
    }

    const submitted = { typedText: searchTerm.value, term, quantity: searchParts.value.quantity };

    cancelPendingSearch();
    searchTerm.value = '';
    submittedLookups = submittedLookups.then(() => addSubmittedItem(submitted));
}

/**
 * Looks up what was submitted and adds the item it names. When it matches nothing the box stays empty and a toast says so (a
 * text that popped back into an empty-looking box was glued to what the cashier typed next). When it names no single item,
 * the text goes back into the box with the results, for the cashier to pick, unless they have already started typing something else.
 *
 * @param {{typedText: string, term: string, quantity: number}} submitted
 */
async function addSubmittedItem({ typedText, term, quantity }) {
    const found = await fetchResults(term, 1, false);

    if (found !== null) {
        const foundItems = found.data;

        // A typed or scanned code that is exactly one item's barcode is that item, and failing that its SKU (what an item without a barcode is scanned by), even when other items' codes contain it.
        const lowerTerm = term.toLowerCase();
        const itemOfExactCode = foundItems.find((item) => item.barcode?.toLowerCase() === lowerTerm) ?? foundItems.find((item) => item.sku.toLowerCase() === lowerTerm);
        const itemToAdd = itemOfExactCode && !isItemHeldBack(itemOfExactCode) ? itemOfExactCode : (foundItems.length === 1 && !found.has_more ? foundItems[0] : null);

        if (itemToAdd) {
            showAddedLine(cart.add(itemToAdd, defaultUnitOf(itemToAdd).id, quantity));

            return;
        }
    }

    if (found !== null && found.data.length === 0) {
        $q.notify({ type: 'warning', message: `Barang "${typedText}" tidak ditemukan.`, position: 'top', timeout: 2500 });

        return;
    }

    if (searchTerm.value === '') {
        searchTerm.value = typedText;

        if (found !== null) {
            showFoundResults(found);
        }
    }
}

/** Adds the item in the quantity the search box asks for ("12*"), else one (the same item and unit already in the cart grows by it). */
function addAndShow(item, unitId) {
    showAddedLine(cart.add(item, unitId, searchParts.value.quantity));
    resetSearch();
}

function addToCart(item, unit) {
    addAndShow(item, unit.id);
}

function openTinting() {
    tintedLineBeingEdited.value = null;
    isTintingOpen.value = true;
}

function openTintingFor(line) {
    tintedLineBeingEdited.value = line;
    isTintingOpen.value = true;
}

/** A mix from the tinting window becomes a new cart line, or replaces the line it was opened for. */
function saveTintedLine(mix) {
    const line = tintedLineBeingEdited.value;

    if (line) {
        cart.updateTinted(line, mix);
        selectedLineKey.value = line.key;
    } else {
        selectedLineKey.value = cart.addTinted(mix.product, mix.unitId, mix.quantity, mix.tinting).key;
    }

    isBrowsingLines.value = false;
    scrollSelectedLineIntoView();
    nextTick(returnToSearch);
}

/** The nth quick access tile of the empty till is added in its default unit (Alt and the number, or a click). */
function addQuickAccessItem(item) {
    if (!isItemHeldBack(item)) {
        addToCart(item, defaultUnitOf(item));
    }
}

/** A unit picked from the line's list is the last thing to do on that line, so the keyboard goes back to the search box. */
function setLineUnit(line, code) {
    line.unitId = line.product.units.find((unit) => unit.code === code).id;
    nextTick(returnToSearch);
}

/** Whether the question about lines with no quantity is on screen, so a second F9 does not stack another one on it. */
let isAskingAboutEmptyLines = false;

/**
 * A line with quantity 0 (or a cleared field) is not sold, but it stays in the cart looking like part of the sale, so the
 * cashier is asked to take it out before paying.
 * @param {object[]} emptyLines
 */
function askToRemoveEmptyLines(emptyLines) {
    if (isAskingAboutEmptyLines) {
        return;
    }

    isAskingAboutEmptyLines = true;

    $q.dialog({
        title: 'Ada barang berjumlah 0',
        message: `${emptyLines.map((line) => (cart.isTinted(line) ? line.tinting.color_code : line.product.name)).join(', ')} berjumlah 0 dan tidak ikut terjual. Hapus dari keranjang, lalu lanjut bayar?`,
        cancel: { label: 'Kembali', flat: true, noCaps: true },
        ok: { label: 'Hapus & Bayar', color: 'primary', unelevated: true, noCaps: true },
        persistent: true,
    })
        .onOk(() => {
            emptyLines.forEach((line) => cart.remove(line));
            openPayment();
        })
        .onDismiss(() => {
            isAskingAboutEmptyLines = false;
            focusSearchWhenFree();
        });
}

function openPayment() {
    if (cart.isEmpty.value) {
        $q.notify({ type: 'warning', message: 'Keranjang masih kosong.', position: 'top' });

        return;
    }

    const emptyLines = cart.lines.value.filter((line) => cart.quantityOf(line) <= 0);

    if (emptyLines.length > 0) {
        askToRemoveEmptyLines(emptyLines);

        return;
    }

    const lineWithPartOfCan = cart.lines.value.find((line) => cart.isTinted(line) && !Number.isInteger(cart.quantityOf(line)));

    if (lineWithPartOfCan) {
        $q.notify({ type: 'warning', message: `Jumlah kaleng ${lineWithPartOfCan.tinting.color_code} harus bilangan bulat.`, position: 'top' });

        return;
    }

    isPaymentOpen.value = true;
}

function clearCart() {
    if (cart.isEmpty.value) {
        return;
    }

    $q.dialog({
        title: 'Kosongkan keranjang?',
        message: 'Semua barang di keranjang dibuang.',
        cancel: { label: 'Batal', flat: true, noCaps: true },
        ok: { label: 'Kosongkan', color: 'negative', unelevated: true, noCaps: true },
        persistent: true,
    }).onOk(() => {
        cart.clear();
        nextTick(() => searchInput.value?.focus());
    });
}

/**
 * A till opened again with goods still in the cart right after a receipt was made: the "receipt done" window is a one-time
 * message that a reloaded screen never shows, so the cashier may think the sale did not go through and ring it up again. They
 * are told that it did, and where to see it.
 */
function tellAboutRecentSale() {
    if (!props.recent_sale || props.last_sale || props.last_order || cart.isEmpty.value) {
        return;
    }

    const minutesAgo = Math.floor((Date.now() - new Date(props.recent_sale.sold_at).getTime()) / 60000);

    $q.notify({
        type: 'info',
        position: 'top',
        timeout: 0,
        message: `Nota ${props.recent_sale.number} (${formatRupiah(props.recent_sale.total)}) sudah tercatat ${minutesAgo < 1 ? 'kurang dari semenit' : `${minutesAgo} menit`} lalu. Jangan buat dua kali.`,
        actions: [{ label: 'Lihat Riwayat Nota', color: 'white', handler: () => (isReceiptsOpen.value = true) }],
    });
}

function openClose() {
    if (!cart.isEmpty.value) {
        $q.notify({ type: 'warning', message: 'Selesaikan atau kosongkan keranjang dulu.', position: 'top' });

        return;
    }

    isCloseOpen.value = true;
}

function closeShift(closingForm) {
    router.post(props.shift.close_url, closingForm, {
        onStart: () => (isClosing.value = true),
        onFinish: () => (isClosing.value = false),
        onSuccess: () => (isCloseOpen.value = false),
        onError: (errors) => $q.notify({ type: 'negative', message: Object.values(errors)[0], position: 'top' }),
    });
}

watch(
    () => [props.last_sale, props.last_order],
    ([sale, order]) => {
        if (sale || order) {
            isSaleDoneOpen.value = true;
            nextTick(() => searchInput.value?.focus());
        }
    },
    { immediate: true },
);

watch(
    () => props.closed_shift,
    (closedShiftTotals) => {
        if (closedShiftTotals) {
            isShiftClosedOpen.value = true;
        }
    },
    { immediate: true },
);

/**
 * Opens the delivery note dialog for a receipt, from the receipt list or from the sale that was just paid; the
 * dialog that sent it makes way for it.
 */
function openDelivery(receipt) {
    deliveryReceipt.value = receipt;
    isSaleDoneOpen.value = false;
    isDeliveryOpen.value = true;
}

function confirmSignOut() {
    $q.dialog({
        title: 'Keluar?',
        message: 'Anda akan keluar dari akun ini.',
        cancel: { label: 'Batal', flat: true, noCaps: true },
        ok: { label: 'Keluar', color: 'negative', unelevated: true, noCaps: true },
        persistent: true,
    }).onOk(() => router.post(page.props.app_urls.logout));
}

/** What the order dialog searches for when it opens, e.g. the order of a receipt that was picked in the receipt list. */
const ordersPresetSearch = ref('');

function openOrders() {
    ordersPresetSearch.value = '';
    isOrdersOpen.value = true;
}

/** Opens the order dialog on one order, from the receipt list. The list makes way for it. */
function openOrdersFor(number) {
    ordersPresetSearch.value = number;
    isReceiptsOpen.value = false;
    isOrdersOpen.value = true;
}

/** Opens the return dialog for a receipt of the receipt list. */
function openReturn(receipt) {
    returnReceipt.value = receipt;
    isReturnOpen.value = true;
}

/**
 * A finished return or an expense changes the drawer, so the figures of the close-shift dialog are fetched again in the
 * background. It is async so it never cancels the visit of a payment in flight (a new Inertia visit cancels the running one
 * on the client, and the receipt that comes back would be thrown away).
 */
const refreshShiftSummary = () => router.reload({ only: ['summary', 'order_counts', 'pending_return_count', 'cod_counts', 'pending_delivery_count'], async: true });

/**
 * F4 puts the cart on hold, or, when the cart is empty, brings a held one back. The cart being worked on goes on hold
 * first when another is brought back, so nothing is lost.
 */
function holdOrRecallCart() {
    if (!cart.isEmpty.value) {
        heldCarts.hold(cart.lines.value);
        cart.clear();
        $q.notify({ type: 'info', position: 'top', message: 'Keranjang ditahan. Tekan F4 untuk memanggilnya lagi.' });
        nextTick(() => searchInput.value?.focus());

        return;
    }

    if (heldCarts.held.value.length === 0) {
        $q.notify({ type: 'info', position: 'top', message: 'Belum ada keranjang yang ditahan.' });

        return;
    }

    isHeldOpen.value = true;
}

function resumeHeldCart(id) {
    const heldLines = heldCarts.take(id);

    if (!cart.isEmpty.value) {
        heldCarts.hold(cart.lines.value);
    }

    cart.lines.value = heldLines;
    isHeldOpen.value = false;
    nextTick(() => searchInput.value?.focus());
    refreshCart();
}

/**
 * End is a second key for paying, but in a text box it moves the caret, so it pays only from the empty search box or from
 * outside any box (not from a line's quantity).
 */
function isEndKeyForPayment(event) {
    if (event.key !== 'End') {
        return false;
    }

    const isInTextBox = ['INPUT', 'TEXTAREA', 'SELECT'].includes(event.target.tagName);

    return !isInTextBox || (event.target === searchInput.value?.nativeEl && searchTerm.value === '');
}

/** F9 or End pays, F8 empties the cart, F4 holds or recalls a cart, F7 opens the orders, F6 the tinting window, F2 goes to the search box, Alt and 1 to 9 add a best seller. */
function onKeydown(event) {
    if (!isTillWorking.value || isAnyDialogOpen.value) {
        return;
    }

    if (isEndKeyForPayment(event)) {
        event.preventDefault();
        openPayment();

        return;
    }

    const quickAccessIndex = event.altKey && /^[1-9]$/.test(event.key) ? Number(event.key) - 1 : -1;

    if (quickAccessIndex >= 0 && props.quick_access.items[quickAccessIndex]) {
        event.preventDefault();
        addQuickAccessItem(props.quick_access.items[quickAccessIndex]);

        return;
    }

    const shortcuts = { F9: openPayment, F8: clearCart, F4: holdOrRecallCart, F7: openOrders, F6: openTinting, F2: () => searchInput.value?.focus() };

    if (shortcuts[event.key]) {
        event.preventDefault();
        shortcuts[event.key]();
    }
}

/**
 * Goods come into stock from another screen, so the badges are fetched again now and then; without it the badge of a
 * waiting order would stay as it was until the cashier reloads the page.
 */
const BADGE_REFRESH_MS = 60000;
let badgeTimer;

/**
 * While the shift waits for an admin's review the till has nothing else to do but wait, so the shift is fetched again every
 * few seconds; once the admin has decided the shift is gone from the screen and the way to open a new one is shown.
 */
const REVIEW_REFRESH_MS = 15000;
let reviewTimer;

function startReviewWatch() {
    reviewTimer = setInterval(() => {
        if (isAwaitingReview.value) {
            router.reload({ only: ['shift', 'registers'], async: true });
        }
    }, REVIEW_REFRESH_MS);
}

/**
 * Puts the keyboard back on the search box for the next customer, unless a dialog is still being worked in. It runs
 * after the dialog has left (the dialog hands focus back to the button that opened it) and after a sheet was printed
 * (the print dialog leaves the focus in the hidden frame).
 */
function focusSearchWhenFree() {
    setTimeout(() => {
        if (isTillWorking.value && !isAnyDialogOpen.value) {
            searchInput.value?.focus();
        }
    }, 0);
}

/** Whether the keyboard is already in a field where letters are typed. */
const isInTypingField = () => {
    const focusedElement = document.activeElement;

    return focusedElement instanceof HTMLElement && (focusedElement.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(focusedElement.tagName));
};

/**
 * After the cashier came back from another tab (a delivery note or an order opened from a link in a dialog) Chromium on
 * Windows can leave this tab deaf to typed letters until Alt is pressed. Putting the focus in a field again wakes it: the
 * search box when no dialog is open, else the first text field of the dialog on top. A keyboard that is already in a field
 * is left alone.
 */
function refocusAfterReturn() {
    setTimeout(() => {
        if (document.visibilityState !== 'visible' || isInTypingField()) {
            return;
        }

        if (isTillWorking.value && !isAnyDialogOpen.value) {
            searchInput.value?.focus();

            return;
        }

        const topDialog = [...document.querySelectorAll('.q-dialog')].at(-1);

        topDialog?.querySelector('input:not([type="hidden"]):not([disabled]), textarea:not([disabled])')?.focus();
    }, 0);
}

onMounted(() => {
    window.addEventListener('keydown', onKeydown);
    window.addEventListener('focus', refocusAfterReturn);
    document.addEventListener('visibilitychange', refocusAfterReturn);
    window.addEventListener(SHEET_PRINTED_EVENT, focusSearchWhenFree);
    searchInput.value?.focus();

    if (props.shift) {
        refreshCart();
        tellAboutRecentSale();
        startReviewWatch();
        badgeTimer = setInterval(() => {
            if (!isPaying.value) {
                router.reload({ only: ['order_counts', 'pending_return_count', 'cod_counts', 'pending_delivery_count'], async: true });
            }
        }, BADGE_REFRESH_MS);
    }
});

onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKeydown);
    window.removeEventListener('focus', refocusAfterReturn);
    document.removeEventListener('visibilitychange', refocusAfterReturn);
    window.removeEventListener(SHEET_PRINTED_EVENT, focusSearchWhenFree);
    clearInterval(badgeTimer);
    clearInterval(reviewTimer);
});
</script>

<template>
    <Head title="Kasir" />

    <q-layout view="hHh lpR fFf">
        <q-page-container>
            <q-page class="till">
                <TillBar
                    :store-name="page.props.store.name"
                    :shift="shift"
                    :is-awaiting-review="isAwaitingReview"
                    :is-till-working="isTillWorking"
                    :pending-delivery-count="pending_delivery_count"
                    :pending-return-count="pending_return_count"
                    :cod-counts="cod_counts"
                    :order-counts="order_counts"
                    :can-leave-to-dashboard="can_leave_to_dashboard"
                    :dashboard-url="urls.dashboard"
                    @receipts="isReceiptsOpen = true"
                    @returns="isReturnLookupOpen = true"
                    @cod="isCodOpen = true"
                    @orders="openOrders"
                    @expense="isExpenseOpen = true"
                    @close-shift="openClose"
                    @password="isPasswordOpen = true"
                    @sign-out="confirmSignOut"
                />

                <ShiftOpenPanel v-if="!shift" :registers="registers" :open-url="urls.open_shift" :store-name="page.props.store.name" />

                <section v-else-if="isAwaitingReview" class="till__locked">
                    <q-icon name="hourglass_top" size="40px" color="warning" />
                    <h2>Shift menunggu review {{ shift.reviewer_label }}</h2>
                    <p>
                        Kas belum cocok. Jangan ubah isi laci.
                        <InfoTip>Hitungan Anda tidak bisa diubah. Shift ditutup setelah {{ shift.reviewer_label }} memutuskan; halaman diperbarui sendiri.</InfoTip>
                    </p>
                    <q-btn outline no-caps color="primary" icon="print" label="Cetak Laporan Shift" @click="printShiftReport" />
                </section>

                <div v-else class="till__main">
                    <section class="finder">
                        <q-input
                            ref="searchInput"
                            :model-value="searchTerm"
                            outlined
                            clearable
                            placeholder="Cari nama atau SKU, atau scan barcode (Enter)"
                            @update:model-value="searchTerm = $event ?? ''"
                            class="finder__input"
                            @keydown.enter.exact.prevent="submitSearch"
                            @keydown="onSearchKeydown"
                        >
                            <template #prepend><q-icon name="search" /></template>
                            <template #append>
                                <ShortcutLegend />
                            </template>
                        </q-input>

                        <q-btn color="positive" unelevated no-caps icon="palette" label="Tinting (F6)" tabindex="-1" class="finder__tinting" @click="openTinting">
                            <q-tooltip>Cat tinting Nippon</q-tooltip>
                        </q-btn>

                        <FinderStatus :search-parts="searchParts" :lookup-term="lookupTerm" :is-lookup-pending="isLookupPending" :result-count="searchResults.length" :search-sort="searchSort" />

                        <QuickAccessGrid v-if="lookupTerm === '' && quick_access.items.length > 0" :quick-access="quick_access" @add="addQuickAccessItem" />

                        <SearchResults
                            :items="searchResults"
                            :highlighted-index="highlightedResultIndex"
                            :highlighted-unit-index="highlightedUnitIndex"
                            :has-more="hasMoreResults"
                            :is-loading-more="isLoadingMore"
                            @add="addToCart"
                            @load-more="loadMoreResults"
                        />
                    </section>

                    <CartPanel
                        :cart="cart"
                        :selected-line-key="selectedLineKey"
                        :is-browsing-lines="isBrowsingLines"
                        :held-count="heldCarts.held.value.length"
                        @line-keydown="onLineFieldKeydown"
                        @set-unit="setLineUnit"
                        @edit-tinted="openTintingFor"
                        @clear="clearCart"
                        @hold="holdOrRecallCart"
                        @pay="openPayment"
                    />
                </div>

                <AppFooter />
            </q-page>
        </q-page-container>

        <PaymentDialog v-model="isPaymentOpen" :total="paymentTotal" :payment-methods="payment_methods" :fulfillment-options="fulfillment_options" :is-processing="isPaying" :split="splitForPayment" :collecting-order="collectingOrder" @confirm="submitSale" />
        <CloseShiftDialog v-if="summary" v-model="isCloseOpen" :summary="summary" :is-processing="isClosing" @confirm="closeShift" />
        <SaleDoneDialog v-model="isSaleDoneOpen" :sale="last_sale" :order="last_order" :is-printed-automatically="is_receipt_printed_automatically" @delivery="openDelivery" @hidden="focusSearchWhenFree" />
        <TintingDialog v-if="shift" v-model="isTintingOpen" :products-url="urls.products" :templates-url="urls.tinting_templates" :line="tintedLineBeingEdited" @confirm="saveTintedLine" @hidden="focusSearchWhenFree" />
        <HeldCartsDialog v-model="isHeldOpen" :held-carts="heldCarts.held.value" @resume="resumeHeldCart" @discard="heldCarts.discard" />
        <ShiftClosedDialog v-model="isShiftClosedOpen" :shift-totals="closed_shift" />
        <ReceiptHistoryDialog v-if="shift" v-model="isReceiptsOpen" :receipts-url="urls.receipts" :history-url="urls.sales_history" :can-open-history="can_leave_to_dashboard" @delivery="openDelivery" @return="openReturn" @open-order="openOrdersFor" @changed="refreshShiftSummary" />
        <ChangePasswordDialog v-model="isPasswordOpen" />
        <DeliveryNoteDialog v-model="isDeliveryOpen" :receipt="deliveryReceipt" />
        <ReturnLookupDialog v-if="shift" v-model="isReturnLookupOpen" :lookup-url="urls.return_lookup" @found="openReturn" />
        <ReturnDialog v-model="isReturnOpen" :receipt="returnReceipt" :products-url="urls.products" @saved="refreshShiftSummary" />
        <CodDialog v-if="shift" v-model="isCodOpen" :list-url="urls.cod" :settlements-url="urls.cod_settlements" @changed="refreshShiftSummary" />
        <OrderListDialog v-if="shift" v-model="isOrdersOpen" :list-url="urls.orders" :preset-search="ordersPresetSearch" @changed="refreshShiftSummary" @collect="startCollecting" @collect-paid="collectPaidOrder" />
        <ExpenseDialog v-if="shift" v-model="isExpenseOpen" :list-url="urls.expenses" :store-url="urls.expenses_store" @saved="refreshShiftSummary" />
    </q-layout>
</template>

<style scoped>
.till {
    display: flex;
    flex-direction: column;
    height: 100vh;
    background: var(--app-bg);
}

.till__locked {
    display: flex;
    flex: 1;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 8px;
    max-width: 520px;
    margin: 0 auto;
    padding: 24px;
    color: var(--app-ink-soft);
    text-align: center;
}

.till__locked h2 {
    margin: 0;
    color: var(--app-ink);
    font-size: 20px;
}

.till__locked p {
    margin: 0;
}

.till__main {
    display: grid;
    flex: 1;
    grid-template-columns: minmax(0, 1.3fr) minmax(360px, 1fr);
    gap: 16px;
    min-height: 0;
    padding: 16px 20px 0;
}

.finder {
    display: flex;
    flex-direction: column;
    gap: 10px;
    min-height: 0;
}

.finder__input {
    background: var(--app-surface);
}

.finder__tinting {
    width: 100%;
}

@media screen and (max-width: 900px) {
    .till {
        height: auto;
        min-height: 100vh;
    }

    .till__main {
        grid-template-columns: 1fr;
    }
}
</style>
