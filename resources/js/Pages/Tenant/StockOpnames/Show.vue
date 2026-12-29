<script setup>
import { dateTimeFormat } from '../../../Composables/dateTimeFormats';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { useQuasar } from 'quasar';
import DamagedGoodsDialog from '../../../Components/DamagedGoodsDialog.vue';
import InfoTip from '../../../Components/InfoTip.vue';
import OpnameAddProductDialog from '../../../Components/OpnameAddProductDialog.vue';
import OpnameHistory from '../../../Components/OpnameHistory.vue';
import OpnamePostDialog from '../../../Components/OpnamePostDialog.vue';
import ServedOrdersNote from '../../../Components/ServedOrdersNote.vue';
import { formatStock } from '../../../Composables/useQuantityFormat';
import { formatMoney, useOpnameVariance } from '../../../Composables/useOpnameVariance';
import { visitUnlessNewTab } from '../../../Composables/useVisitLink';
import StoreLayout from '../../../Layouts/StoreLayout.vue';

const props = defineProps({
    opname: { type: Object, required: true },
    summary: { type: Object, required: true },
    items: { type: Object, required: true },
    /** What happened to the opname, oldest first, as { label, at, by }. */
    history: { type: Array, required: true },
    filters: { type: Object, required: true },
    /** The reasons a variance can be given; `needs_damage_decision` marks the one that asks where damaged goods go. */
    reasons: { type: Array, required: true },
    /** What the damaged goods decisions add up to, for the posting confirmation; null outside the review of a routine opname. */
    goods_decision_summary: { type: Object, default: null },
    sealed_pack_drops: { type: Array, default: () => [] },
    /** The customer orders this opname sets goods aside for: an estimate while counting or in review, what happened once posted. */
    served_orders: { type: Array, default: () => [] },
    is_served_orders_expected: { type: Boolean, default: false },
});

const page = usePage();
const $q = useQuasar();

/** The stock history is a menu of its own, so the product links there only for those who may open it. */
const canOpenStockHistory = computed(() => page.props.auth.permissions.includes('stock_history.view'));

/** @param {{id: number}} product */
const historyUrlOf = (product) => `${page.props.store.stock_history_url}?product=${product.id}`;

const steps = [
    { status: 'counting', label: 'Menghitung' },
    { status: 'review', label: 'Review' },
    { status: 'posted', label: 'Diposting' },
];

const currentStepIndex = computed(() => steps.findIndex((step) => step.status === props.opname.status));

const dateFormat = new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium' });

const scopeSummary = computed(() =>
    props.opname.scope === 'category'
        ? [props.opname.category && `Kategori ${props.opname.category}`, props.opname.brand && `Merek ${props.opname.brand}`].filter(Boolean).join(' · ')
        : props.opname.scope_label,
);

const search = ref(props.filters.search);
const filter = ref(props.filters.filter);

const filterOptions = computed(() => [
    { label: 'Semua barang', value: '' },
    { label: 'Belum dihitung', value: 'uncounted' },
    { label: 'Ada selisih', value: 'variance' },
    ...(props.opname.requires_review ? [{ label: 'Selisih belum direview', value: 'unreviewed' }] : []),
]);

/**
 * What the admin is typing, per item id: one quantity per unit counted (5 DUS and 3 PAIL are two parts), the reason of the
 * variance from the store's list, and a note.
 * @type {import('vue').Ref<Record<number, {parts: {unit_code: string, quantity: string}[], reason_id: number|null, note: string}>>}
 */
const typedCounts = ref({});

/** The typed counts as they were last loaded from the server, to tell which ones were edited. */
const loadedCounts = ref({});

const { varianceOf, varianceTextOf, varianceChipClassOf, stockAfter, overwriteWarningOf } = useOpnameVariance(() => props.opname, typedCounts);

/**
 * A saved count comes back as one base-unit quantity, so it is shown as a single part in the base unit. A product with a
 * sealed pack unit (a roll of wire) is split into the whole packs counted and the loose rest, so that saving it again does
 * not lose which of the metres were whole rolls.
 */
function savedPartsOf(item) {
    if (item.counted_quantity === null) {
        return [{ unit_code: item.base_unit, quantity: '' }];
    }

    const sealedPackUnit = item.units.find((unit) => unit.is_sealed_pack);

    if (!sealedPackUnit || item.counted_packs === null) {
        return [{ unit_code: item.base_unit, quantity: String(Number(item.counted_quantity)) }];
    }

    const looseQuantity = Math.round((Number(item.counted_quantity) - item.counted_packs * Number(sealedPackUnit.conversion_factor)) * 1000) / 1000;

    return [
        { unit_code: sealedPackUnit.code, quantity: String(item.counted_packs) },
        { unit_code: item.base_unit, quantity: String(looseQuantity) },
    ];
}

function typedCountOf(item) {
    return {
        parts: savedPartsOf(item),
        reason_id: item.reason_id,
        note: item.note ?? '',
    };
}

/**
 * What the admin decides while reviewing the variances, per item id: the reason, a note, whether the item is reviewed, and
 * for damaged goods where the units go (dead stock, DG product with its price per base unit, full price).
 * The `...Packs` say how many whole sealed packs (rolls) each of the three parts holds, '' when they were not said.
 * @type {import('vue').Ref<Record<number, {reason_id: number|null, note: string, is_reviewed: boolean, dead: string, dg: string, full: string, price: string, deadPacks: string, dgPacks: string, fullPacks: string}>>}
 */
const reviews = ref({});

/** The reviews as they were last loaded from the server, to tell which ones were edited. */
const loadedReviews = ref({});

const textOf = (value) => (value === null || value === undefined ? '' : String(Number(value)));

function reviewOf(item) {
    return {
        reason_id: item.reason_id,
        note: item.note ?? '',
        is_reviewed: item.is_reviewed,
        dead: textOf(item.damage?.dead_stock_quantity),
        dg: textOf(item.damage?.damaged_goods_quantity),
        full: textOf(item.damage?.full_price_quantity),
        price: textOf(item.damage?.damaged_goods_price ?? item.damage?.existing?.price),
        deadPacks: textOf(item.damage?.dead_stock_packs),
        dgPacks: textOf(item.damage?.damaged_goods_packs),
        fullPacks: textOf(item.damage?.full_price_packs),
    };
}

watch(
    () => props.items.data,
    (items) => {
        typedCounts.value = Object.fromEntries(items.map((item) => [item.id, typedCountOf(item)]));
        loadedCounts.value = Object.fromEntries(items.map((item) => [item.id, JSON.stringify(typedCountOf(item))]));
        reviews.value = Object.fromEntries(items.map((item) => [item.id, reviewOf(item)]));
        loadedReviews.value = Object.fromEntries(items.map((item) => [item.id, JSON.stringify(reviewOf(item))]));
    },
    { immediate: true },
);

const dirtyItems = computed(() => props.items.data.filter((item) => JSON.stringify(typedCounts.value[item.id]) !== loadedCounts.value[item.id]));

const isDirty = computed(() => dirtyItems.value.length > 0);

const dirtyReviews = computed(() => props.items.data.filter((item) => JSON.stringify(reviews.value[item.id]) !== loadedReviews.value[item.id]));

const isReviewDirty = computed(() => dirtyReviews.value.length > 0);

/** Whether the variances are explained and reviewed on this screen: only in the review step of a routine opname. */
const isReviewing = computed(() => props.opname.can_review);

/** The row an input of the item edits: the count while counting, the review while reviewing. */
const editableRow = (item) => (props.opname.can_count ? typedCounts.value[item.id] : reviews.value[item.id]);

const hasVariance = (item) => varianceOf(item) !== null && varianceOf(item) !== 0;

/** Counting lets every item be given a reason; reviewing only the ones that have a variance. */
const isReasonEditable = (item) => props.opname.can_count || (isReviewing.value && (props.opname.is_returns_check || hasVariance(item)));

/** An inspection of returns is always that, so its items are given no reason; only a note and where the goods go. */
const isReasonPickable = (item) => !props.opname.is_returns_check && isReasonEditable(item);

const reasonOptionsOf = (item) =>
    props.reasons.filter((reason) => reason.is_active || reason.id === editableRow(item)?.reason_id).map((reason) => ({ label: reason.name, value: reason.id }));

const reasonOf = (reasonId) => props.reasons.find((reason) => reason.id === reasonId) ?? null;

/**
 * Whether the item has to be reviewed: one with a variance, or, when inspecting returns, every counted one, since each unit
 * still has to be sent on to the shelf, dead stock or a DG product.
 */
const needsReview = (item) => (props.opname.is_returns_check ? item.counted_quantity !== null : hasVariance(item));

/** A damaged reason asks where the damaged units go; an inspection of returns asks it for everything counted. */
const isDamagedReason = (item) =>
    props.opname.is_returns_check ? Number(item.counted_quantity ?? 0) > 0 : (reasonOf(reviews.value[item.id]?.reason_id)?.needs_damage_decision ?? false);

const damageNumber = (value) => (value === '' ? 0 : Number(value));

/** What the decision has to split, in the base unit: the shortage of a damaged reason, or everything counted when inspecting returns. */
const shortageOf = (item) => (props.opname.is_returns_check ? Number(item.counted_quantity ?? 0) : Math.abs(Math.min(varianceOf(item) ?? 0, 0)));

/**
 * @returns {boolean} whether the three parts of the damaged decision are filled and add up to the shortage
 */
function isDamageDecided(item) {
    const row = reviews.value[item.id];

    if ([row.dead, row.dg, row.full].some((part) => part === '')) {
        return false;
    }

    const sum = Math.round((damageNumber(row.dead) + damageNumber(row.dg) + damageNumber(row.full)) * 1000) / 1000;

    return sum === shortageOf(item) && (damageNumber(row.dg) === 0 || (row.price !== '' && item.damage?.damaged_goods_problem === null));
}

/**
 * An item can be marked reviewed once a variance has a reason and, for damaged goods (or any returned unit), a complete
 * decision. A returned item without a variance needs no reason.
 */
function isReviewable(item) {
    const row = reviews.value[item.id];

    if (!needsReview(item) || (!props.opname.is_returns_check && row.reason_id === null)) {
        return false;
    }

    if (props.opname.is_returns_check) {
        return !isDamagedReason(item) || isDamageDecided(item);
    }

    return !isDamagedReason(item) || (varianceOf(item) < 0 && isDamageDecided(item));
}

/**
 * A new reason is a new thing to review, and a reason that is not damaged goods has no decision to keep. Picking the reason
 * is the admin's action, so the item is marked reviewed on its own once nothing else is missing (a damaged reason still
 * waits for its decision); the admin can untick it again.
 */
function changeReason(item) {
    const row = reviews.value[item.id];

    if (!isDamagedReason(item)) {
        Object.assign(row, { dead: '', dg: '', full: '', price: '', deadPacks: '', dgPacks: '', fullPacks: '' });
    }

    row.is_reviewed = isReviewable(item);
}

const bulkReasonId = ref(null);

const bulkReasonOptions = computed(() => props.reasons.filter((reason) => reason.is_active).map((reason) => ({ label: reason.name, value: reason.id })));

/** Whether the "one reason for all" tool is shown: only where each variance is explained one by one. */
const isBulkReasonAvailable = computed(() => isReviewing.value && !props.opname.is_returns_check);

/**
 * Gives the chosen reason to every variance of the whole opname (not just this page) that has none yet. What was typed on the
 * page is saved first, so a reason picked by hand is kept and not overwritten. A damaged reason only goes to the shortages and
 * leaves them to be decided per item, so it does not mark them reviewed.
 */
function applyReasonToAll() {
    const reason = reasonOf(bulkReasonId.value);

    confirmDialog(
        {
            title: 'Pakai satu alasan untuk semua selisih?',
            message: reason.needs_damage_decision
                ? `Semua selisih kurang yang belum punya alasan diberi alasan "${reason.name}". Selisih lebih dan yang sudah punya alasan tidak diubah. Keputusan ke mana barang rusaknya tetap diisi di tiap baris.`
                : `Semua selisih yang belum punya alasan diberi alasan "${reason.name}" dan ditandai sudah direview. Yang sudah punya alasan tidak diubah.`,
            okLabel: 'Terapkan',
        },
        () =>
            afterSavingCounts(() =>
                router.post(
                    props.opname.urls.apply_reason,
                    { reason_id: reason.id },
                    {
                        preserveScroll: true,
                        onSuccess: () => (bulkReasonId.value = null),
                        onError: (errors) => $q.notify({ type: 'negative', position: 'top', message: Object.values(errors)[0] ?? 'Alasan gagal dipakai.' }),
                    },
                ),
            ),
    );
}

function markAllReviewed() {
    props.items.data.filter(isReviewable).forEach((item) => {
        reviews.value[item.id].is_reviewed = true;
    });
}

/**
 * How many whole sealed packs (rolls) the decision of the item can send on: the rolls counted in a returns warehouse, or the
 * rolls a routine count found missing from the shelf. The same rule the server checks when posting.
 * @returns {number|null} null for a product without a sealed pack unit
 */
function packsToDivideOf(item) {
    const sealedPackUnit = item.units.find((unit) => unit.is_sealed_pack);

    if (!sealedPackUnit) {
        return null;
    }

    const factor = Number(sealedPackUnit.conversion_factor);
    const systemPacks = item.system_intact_packs ?? 0;
    const countedPacks = Math.min(item.counted_packs ?? systemPacks, Math.floor(Number(item.counted_quantity ?? 0) / factor + 1e-9));

    return props.opname.is_returns_check ? countedPacks : Math.max(0, systemPacks - countedPacks);
}

const damageDialog = ref({ isOpen: false, itemId: null });

const damageDialogItem = computed(() => {
    const item = props.items.data.find((candidate) => candidate.id === damageDialog.value.itemId);

    if (item === undefined) {
        return null;
    }

    return {
        productName: item.product.name,
        baseUnit: item.base_unit,
        units: item.units,
        shortage: shortageOf(item),
        countedPacks: props.opname.is_returns_check ? item.counted_packs : null,
        maxPacks: packsToDivideOf(item),
        isReturn: props.opname.is_returns_check,
        damagedGoodsSku: item.damage?.damaged_goods_sku ?? '',
        damagedGoodsProblem: item.damage?.damaged_goods_problem ?? null,
        existingName: item.damage?.existing?.name ?? null,
        existingSku: item.damage?.existing?.sku ?? null,
        existingPrice: item.damage?.existing?.price ?? null,
        originalCost: item.damage?.original_cost_price ?? null,
        originalPrice: item.damage?.original_selling_price ?? null,
    };
});

function openDamageDialog(item) {
    damageDialog.value = { isOpen: true, itemId: item.id };
}

/** Deciding where the damaged units go is the last thing a damaged item waits for, so a complete decision marks it reviewed. */
function saveDamageDecision(decision) {
    const item = props.items.data.find((candidate) => candidate.id === damageDialog.value.itemId);
    const row = reviews.value[item.id];

    Object.assign(row, decision);
    row.is_reviewed = isReviewable(item);
}

/**
 * A decided quantity (in the base unit) in the product's units, e.g. 130 as "1 ROL + 30 MTR"; `packs` is how many of it are
 * whole sealed packs, when the admin said.
 */
const decidedText = (item, quantity, packs = null) =>
    formatStock(Number(quantity), item.units, item.base_unit, packs === '' || packs === null || packs === undefined ? null : Number(packs));

const damageSummary = (item) => {
    const row = reviews.value[item.id];

    const normalLabel = props.opname.is_returns_check ? 'Normal' : 'Penuh';

    return isDamageDecided(item)
        ? `Dead stock ${decidedText(item, row.dead, row.deadPacks)} · DG ${decidedText(item, row.dg, row.dgPacks)} · ${normalLabel} ${decidedText(item, row.full, row.fullPacks)}`
        : 'Tentukan keputusan';
};

const uncountedCount = computed(() => props.summary.items_count - props.summary.counted_count);

const unreviewedCount = computed(() => props.summary.review_count - props.summary.reviewed_count);

function addPart(item) {
    const row = typedCounts.value[item.id];
    const unusedUnit = item.units.find((unit) => !row.parts.some((part) => part.unit_code === unit.code));

    row.parts.push({ unit_code: (unusedUnit ?? item.units[0]).code, quantity: '' });
}

function removePart(item, partIndex) {
    typedCounts.value[item.id].parts.splice(partIndex, 1);
}

/**
 * @param {() => void} [afterSaved] runs once the counts are stored
 */
function saveCounts(afterSaved) {
    const counts = dirtyItems.value.map((item) => ({
        item_id: item.id,
        parts: typedCounts.value[item.id].parts.map((part) => ({ unit_code: part.unit_code, quantity: part.quantity === '' ? null : part.quantity })),
        reason_id: typedCounts.value[item.id].reason_id,
        note: typedCounts.value[item.id].note || null,
    }));

    router.put(
        props.opname.urls.counts,
        { counts },
        {
            preserveScroll: true,
            onSuccess: () => afterSaved?.(),
            onError: (errors) => $q.notify({ type: 'negative', position: 'top', message: Object.values(errors)[0] ?? 'Hitungan gagal disimpan.' }),
        },
    );
}

/**
 * @param {() => void} [afterSaved] runs once the review is stored
 */
function saveReview(afterSaved) {
    const rows = dirtyReviews.value.map((item) => {
        const row = reviews.value[item.id];
        const isDamaged = isDamagedReason(item);

        return {
            item_id: item.id,
            reason_id: row.reason_id,
            note: row.note || null,
            is_reviewed: row.is_reviewed,
            dead_stock_quantity: isDamaged && row.dead !== '' ? row.dead : null,
            damaged_goods_quantity: isDamaged && row.dg !== '' ? row.dg : null,
            full_price_quantity: isDamaged && row.full !== '' ? row.full : null,
            damaged_goods_price: isDamaged && damageNumber(row.dg) > 0 && row.price !== '' ? row.price : null,
            dead_stock_packs: isDamaged && row.deadPacks !== '' ? row.deadPacks : null,
            damaged_goods_packs: isDamaged && row.dgPacks !== '' ? row.dgPacks : null,
            full_price_packs: isDamaged && row.fullPacks !== '' ? row.fullPacks : null,
        };
    });

    router.put(
        props.opname.urls.review,
        { rows },
        {
            preserveScroll: true,
            onSuccess: () => afterSaved?.(),
            onError: (errors) => $q.notify({ type: 'negative', position: 'top', message: Object.values(errors)[0] ?? 'Review gagal disimpan.' }),
        },
    );
}

/**
 * Runs the next step only after unsaved counts and reviews are stored, so moving on never throws typed work away.
 * @param {() => void} runNext
 */
function afterSavingCounts(runNext) {
    if (isDirty.value) {
        saveCounts(runNext);
    } else if (isReviewDirty.value) {
        saveReview(runNext);
    } else {
        runNext();
    }
}

function postAction(url, payload = {}) {
    router.post(url, payload, { preserveScroll: true });
}

function confirmDialog({ title, message, okLabel, okColor = 'primary' }, onOk) {
    $q.dialog({
        title,
        message,
        cancel: { label: 'Batal', flat: true, noCaps: true },
        ok: { label: okLabel, color: okColor, unelevated: true, noCaps: true },
        persistent: true,
    }).onOk(onOk);
}

/**
 * Counting what was not counted as zero empties its stock when posted, for packaged items every whole roll as well,
 * so it asks first.
 */
function zeroUncounted() {
    afterSavingCounts(() => {
        confirmDialog(
            {
                title: 'Anggap belum dihitung = 0?',
                message: `${uncountedCount.value} barang belum dihitung akan dicatat 0, jadi stoknya dikosongkan saat diposting (barang berkemasan termasuk semua rol utuhnya).`,
                okLabel: 'Ya, catat 0',
                okColor: 'negative',
            },
            () => postAction(props.opname.urls.zero_uncounted),
        );
    });
}

function finishCounting() {
    afterSavingCounts(() => {
        if (uncountedCount.value === 0) {
            postAction(props.opname.urls.finish);

            return;
        }

        confirmDialog(
            {
                title: 'Selesai menghitung?',
                message: `${uncountedCount.value} barang belum dihitung. Stoknya tidak berubah saat diposting.`,
                okLabel: 'Selesai hitung',
            },
            () => postAction(props.opname.urls.finish),
        );
    });
}

function postOpname() {
    afterSavingCounts(confirmPosting);
}

const isPostOpen = ref(false);

function confirmPosting() {
    isPostOpen.value = true;
}

function post() {
    isPostOpen.value = false;
    postAction(props.opname.urls.post);
}

/** An opname still being counted is erased for good; one in review is cancelled and hidden from the list but kept. */
function cancelOpname() {
    confirmDialog(
        props.opname.is_erased_on_cancel
            ? { title: 'Hapus opname?', message: 'Opname ini dihapus beserta hitungannya dan tidak disimpan. Stok tidak berubah.', okLabel: 'Hapus opname', okColor: 'negative' }
            : { title: 'Batalkan opname?', message: 'Stok tidak berubah. Opname disembunyikan dari daftar dan hanya bisa dilihat lewat filter status Dibatalkan.', okLabel: 'Batalkan opname', okColor: 'negative' },
        () => postAction(props.opname.urls.cancel),
    );
}

const isAddDialogOpen = ref(false);
const isAdding = ref(false);
const addDialog = ref(null);

/**
 * Adds the product the dialog picked together with its count, once the counts typed on the page are saved.
 * @param {{product_id: number, parts: {unit_code: string, quantity: string}[]}} payload
 */
function addProduct(payload) {
    isAdding.value = true;

    afterSavingCounts(() =>
        router.post(props.opname.urls.add_item, payload, {
            preserveScroll: true,
            onSuccess: () => addDialog.value?.reset(),
            onError: (errors) => $q.notify({ type: 'negative', position: 'top', message: Object.values(errors)[0] ?? 'Barang gagal ditambahkan.' }),
            onFinish: () => (isAdding.value = false),
        }),
    );
}

function removeProduct(item) {
    afterSavingCounts(() => router.delete(item.remove_url, { preserveScroll: true }));
}

function applyFilters(extra = {}) {
    afterSavingCounts(() =>
        router.get(page.url.split('?')[0], { search: search.value || undefined, filter: filter.value || undefined, ...extra }, { preserveState: true, replace: true, preserveScroll: true }),
    );
}

let searchTimer;

watch(search, () => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => applyFilters(), 300);
});

watch(filter, () => applyFilters());

/** A search typed just before leaving the page must not pull the admin back to it. */
onBeforeUnmount(() => clearTimeout(searchTimer));
</script>

<template>
    <StoreLayout :title="opname.number">
        <template #actions>
            <q-btn v-if="opname.can_cancel" flat no-caps color="negative" :label="opname.is_erased_on_cancel ? 'Hapus Opname' : 'Batalkan'" class="q-mr-sm" @click="cancelOpname" />
            <q-btn v-if="opname.can_count" outline no-caps color="primary" label="Simpan" :disable="!isDirty" class="q-mr-sm" @click="saveCounts()" />
            <q-btn v-if="opname.can_count" color="primary" unelevated no-caps label="Selesai Hitung" @click="finishCounting" />
            <q-btn v-if="opname.can_reopen" flat no-caps label="Hitung Ulang" class="q-mr-sm" @click="postAction(opname.urls.reopen)" />
            <q-btn v-if="isReviewing" outline no-caps color="primary" label="Simpan Review" :disable="!isReviewDirty" class="q-mr-sm" @click="saveReview()" />
            <q-btn v-if="opname.can_post" color="positive" unelevated no-caps label="Posting" @click="postOpname" />
        </template>

        <div v-if="opname.status === 'cancelled'" class="steps"><span class="chip chip--bad">Dibatalkan</span></div>
        <ol v-else class="steps">
            <li v-for="(step, index) in steps" :key="step.status" :class="{ 'steps__item--done': index < currentStepIndex, 'steps__item--current': index === currentStepIndex }">
                <q-icon v-if="index < currentStepIndex" name="check_circle" size="18px" />
                <span v-else class="steps__dot" />
                {{ step.label }}
            </li>
        </ol>

        <section class="meta">
            <div><small>Gudang</small><b>{{ opname.warehouse }}</b></div>
            <div>
                <small>Tanggal</small>
                <b>{{ dateFormat.format(new Date(opname.opname_date)) }}</b>
                <small v-if="opname.created_by">{{ opname.created_by }}</small>
            </div>
            <div><small>Cakupan</small><b>{{ scopeSummary }}</b></div>
            <div><small>Alasan</small><b>{{ opname.reason_label ?? '—' }}</b></div>
            <div v-if="opname.snapshot_at"><small>Snapshot stok</small><b>{{ dateTimeFormat.format(new Date(opname.snapshot_at)) }}</b></div>
            <div v-if="opname.posted_at"><small>Diposting</small><b>{{ dateTimeFormat.format(new Date(opname.posted_at)) }}</b></div>
        </section>

        <ServedOrdersNote :orders="served_orders" :is-expected="is_served_orders_expected" />

        <section v-if="summary.items_count > 0" class="kpis">
            <div class="kpi"><small>{{ opname.is_counting_arrivals ? 'Diisi' : 'Dihitung' }}</small><b>{{ summary.counted_count }} / {{ summary.items_count }}</b></div>
            <div v-if="opname.requires_review && opname.status !== 'counting'" class="kpi">
                <small>Selisih sudah direview</small>
                <b :class="{ 'kpi--bad': unreviewedCount > 0 }">{{ summary.reviewed_count }} / {{ summary.review_count }}</b>
            </div>
            <div class="kpi"><small>{{ opname.is_counting_arrivals ? 'Barang bertambah' : 'Barang ada selisih' }}</small><b>{{ summary.variance_count }}</b></div>
            <div class="kpi">
                <small>{{ opname.is_counting_arrivals ? 'Nilai penambahan (estimasi)' : 'Nilai selisih (estimasi)' }}</small>
                <b :class="{ 'kpi--bad': Number(summary.variance_value) < 0 }">{{ formatMoney(summary.variance_value) }}</b>
            </div>
        </section>

        <div class="filters">
            <q-btn v-if="opname.can_manage_products" color="primary" outline no-caps icon="add" label="Tambah Barang" @click="isAddDialogOpen = true" />
            <q-input v-model="search" outlined dense clearable placeholder="Cari barang" class="filters__search">
                <template #prepend><q-icon name="search" /></template>
            </q-input>
            <q-select v-model="filter" :options="filterOptions" option-value="value" option-label="label" emit-value map-options outlined dense class="filters__select" />
            <q-btn v-if="isReviewing" flat no-caps color="grey-8" icon="done_all" label="Tandai direview" @click="markAllReviewed">
                <q-tooltip>Tandai yang sudah lengkap di halaman ini.</q-tooltip>
            </q-btn>
            <q-btn
                v-if="opname.can_count && !opname.is_counting_arrivals && uncountedCount > 0"
                flat
                no-caps
                color="grey-8"
                label="Isi 0"
                @click="zeroUncounted"
            >
                <q-tooltip>Yang belum dihitung dicatat 0.</q-tooltip>
            </q-btn>
        </div>

        <div v-if="isBulkReasonAvailable" class="bulk-reason">
            <b>Alasan massal</b>
            <InfoTip>Hanya untuk selisih yang belum punya alasan. Alasan Rusak hanya untuk selisih kurang, keputusan barangnya tetap diisi per baris.</InfoTip>
            <q-select
                v-model="bulkReasonId"
                :options="bulkReasonOptions"
                emit-value
                map-options
                clearable
                outlined
                dense
                hide-bottom-space
                placeholder="Pilih alasan"
                class="bulk-reason__select"
                aria-label="Alasan untuk semua selisih"
            />
            <q-btn color="primary" unelevated no-caps label="Terapkan" :disable="bulkReasonId === null" @click="applyReasonToAll" />
        </div>

        <div class="lines">
            <table class="lines__table">
                <thead>
                    <tr>
                        <th>Barang</th>
                        <th class="lines__right">Stok sistem</th>
                        <th>
                            {{ opname.is_counting_arrivals ? 'Jumlah datang' : 'Hitung fisik' }}
                            <InfoTip v-if="opname.can_count && items.data.some((item) => item.units.some((unit) => unit.is_sealed_pack))">Hitung kemasan utuh dalam satuan kemasannya, sisa potongan dalam satuan yang lebih kecil.</InfoTip>
                        </th>
                        <th class="lines__right">{{ opname.is_counting_arrivals ? 'Bertambah' : 'Selisih' }}</th>
                        <th v-if="opname.is_counting_arrivals" class="lines__right">Stok setelah</th>
                        <th>{{ opname.is_returns_check ? 'Tujuan barang' : 'Alasan' }}</th>
                        <th>Catatan</th>
                        <th v-if="opname.requires_review && ['review', 'posted'].includes(opname.status)">Direview</th>
                        <th v-if="opname.can_manage_products"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="items.data.length === 0">
                        <td colspan="9" class="lines__empty">
                            <template v-if="opname.can_manage_products && summary.items_count === 0">Tambahkan barang yang akan dihitung.</template>
                            <template v-else>Tidak ada barang yang cocok.</template>
                        </td>
                    </tr>
                    <tr v-for="item in items.data" :key="item.id">
                        <td>
                            <a v-if="canOpenStockHistory" :href="historyUrlOf(item.product)" class="row-link" @click="visitUnlessNewTab($event, historyUrlOf(item.product))"><b>{{ item.product.name }}</b></a>
                            <b v-else>{{ item.product.name }}</b>
                            <small>{{ [item.product.brand, item.product.sku].filter(Boolean).join(' · ') }}</small>
                        </td>
                        <td class="lines__right">{{ formatStock(item.system_quantity, item.units, item.base_unit, item.system_intact_packs) }}</td>
                        <td>
                            <div v-if="opname.can_count" class="parts">
                                <div v-for="(part, partIndex) in typedCounts[item.id].parts" :key="partIndex" class="parts__row">
                                    <q-input
                                        v-model="part.quantity"
                                        type="number"
                                        min="0"
                                        step="any"
                                        outlined
                                        dense
                                        hide-bottom-space
                                        :placeholder="opname.is_counting_arrivals ? 'jumlah datang' : 'isi hitungan'"
                                        class="parts__quantity"
                                        :aria-label="`Jumlah ${item.product.name}`"
                                    />
                                    <q-select
                                        v-model="part.unit_code"
                                        :options="item.units.map((unit) => unit.code)"
                                        outlined
                                        dense
                                        hide-bottom-space
                                        class="parts__unit"
                                        :aria-label="`Satuan ${item.product.name}`"
                                    />
                                    <q-btn
                                        v-if="partIndex > 0"
                                        flat
                                        round
                                        dense
                                        size="sm"
                                        icon="close"
                                        color="grey-7"
                                        aria-label="Hapus satuan"
                                        @click="removePart(item, partIndex)"
                                    />
                                    <q-btn
                                        v-else-if="item.units.length > 1"
                                        flat
                                        round
                                        dense
                                        size="sm"
                                        icon="add"
                                        color="grey-7"
                                        aria-label="Tambah satuan lain"
                                        @click="addPart(item)"
                                    />
                                </div>
                                <small v-if="overwriteWarningOf(item)" class="lines__warn"><q-icon name="warning" size="14px" /> {{ overwriteWarningOf(item) }}</small>
                            </div>
                            <template v-else>
                                <span v-if="item.counted_quantity !== null">{{ formatStock(item.counted_quantity, item.units, item.base_unit, item.counted_packs) }}</span>
                                <span v-else class="lines__muted">Belum dihitung</span>
                            </template>
                        </td>
                        <td class="lines__right">
                            <template v-if="varianceOf(item) !== null">
                                <span class="chip" :class="varianceChipClassOf(item)">{{ varianceTextOf(item) }}</span>
                                <small v-if="!opname.can_count && Number(item.variance_value) !== 0" class="lines__muted">{{ formatMoney(item.variance_value) }}</small>
                            </template>
                            <span v-else class="lines__muted">—</span>
                        </td>
                        <td v-if="opname.is_counting_arrivals" class="lines__right">
                            <b v-if="stockAfter(item) !== null">{{ stockAfter(item) }}</b>
                            <span v-else class="lines__muted">—</span>
                        </td>
                        <td>
                            <div class="lines__reason-row">
                            <q-select
                                v-if="isReasonPickable(item)"
                                v-model="editableRow(item).reason_id"
                                :options="reasonOptionsOf(item)"
                                emit-value
                                map-options
                                clearable
                                outlined
                                dense
                                hide-bottom-space
                                placeholder="Pilih alasan"
                                class="lines__reason"
                                :aria-label="`Alasan ${item.product.name}`"
                                @update:model-value="isReviewing && changeReason(item)"
                            />
                            <span v-else>{{ item.reason_name ?? '' }}</span>
                            <q-btn
                                v-if="isReviewing && needsReview(item) && isDamagedReason(item)"
                                :unelevated="!isDamageDecided(item)"
                                :outline="isDamageDecided(item)"
                                no-caps
                                dense
                                :color="isDamageDecided(item) ? 'positive' : 'warning'"
                                :icon="isDamageDecided(item) ? 'check_circle' : 'edit_note'"
                                :label="damageSummary(item)"
                                class="lines__decision q-px-md"
                                @click="openDamageDialog(item)"
                            />
                            </div>
                            <small v-if="!isReviewing && item.is_goods_decision_needed && item.damage && item.damage.dead_stock_quantity !== null" class="lines__muted">
                                Dead stock {{ decidedText(item, item.damage.dead_stock_quantity, item.damage.dead_stock_packs) }} · DG {{ decidedText(item, item.damage.damaged_goods_quantity, item.damage.damaged_goods_packs) }} · {{ opname.is_returns_check ? 'Normal' : 'Penuh' }} {{ decidedText(item, item.damage.full_price_quantity, item.damage.full_price_packs) }}
                            </small>
                        </td>
                        <td>
                            <q-input
                                v-if="isReasonEditable(item)"
                                v-model="editableRow(item).note"
                                outlined
                                dense
                                hide-bottom-space
                                maxlength="255"
                                placeholder="mis. tumpah"
                                class="lines__note"
                                :aria-label="`Catatan ${item.product.name}`"
                            />
                            <span v-else>{{ item.note ?? '' }}</span>
                        </td>
                        <td v-if="opname.requires_review && ['review', 'posted'].includes(opname.status)">
                            <q-checkbox
                                v-if="isReviewing && needsReview(item)"
                                v-model="reviews[item.id].is_reviewed"
                                dense
                                :disable="!isReviewable(item)"
                                :aria-label="`Sudah direview ${item.product.name}`"
                            >
                                <q-tooltip v-if="!isReviewable(item)">
                                    <template v-if="opname.is_returns_check">Tentukan ke mana barang retur ini pergi dulu.</template>
                                    <template v-else>Pilih alasan{{ isDamagedReason(item) ? ' dan tentukan keputusan barang rusak' : '' }} dulu.</template>
                                </q-tooltip>
                            </q-checkbox>
                            <span v-else-if="item.is_reviewed" class="chip chip--ok">Sudah</span>
                            <span v-else class="lines__muted">—</span>
                        </td>
                        <td v-if="opname.can_manage_products" class="lines__right">
                            <q-btn flat round dense icon="delete_outline" color="negative" :aria-label="`Hapus ${item.product.name}`" @click="removeProduct(item)" />
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <OpnameAddProductDialog
            ref="addDialog"
            v-model="isAddDialogOpen"
            :search-url="opname.urls.product_search"
            :is-counting-arrivals="opname.is_counting_arrivals"
            :is-adding="isAdding"
            @add="addProduct"
        />

        <OpnamePostDialog
            v-model="isPostOpen"
            :opname="opname"
            :summary="summary"
            :damage-summary="goods_decision_summary"
            :sealed-pack-drops="sealed_pack_drops"
            @confirm="post"
        />

        <DamagedGoodsDialog
            v-model="damageDialog.isOpen"
            :item="damageDialogItem"
            :decision="damageDialog.itemId === null ? undefined : reviews[damageDialog.itemId]"
            @save="saveDamageDecision"
        />

        <div v-if="items.total > 0" class="pager">
            <span class="lines__muted">{{ items.from }}–{{ items.to }} dari {{ items.total }} barang</span>
            <q-pagination
                v-if="items.last_page > 1"
                :model-value="items.current_page"
                :max="items.last_page"
                :max-pages="7"
                direction-links
                boundary-links
                color="primary"
                @update:model-value="applyFilters({ page: $event })"
            />
        </div>

        <OpnameHistory :events="history" />
    </StoreLayout>
</template>

<style scoped>
.steps {
    display: flex;
    flex-wrap: wrap;
    gap: 8px 22px;
    margin: 0 0 14px;
    padding: 0;
    list-style: none;
}

.steps li {
    display: flex;
    align-items: center;
    gap: 6px;
    color: var(--app-mute);
    font-size: 13px;
    font-weight: 600;
}

.steps__dot {
    width: 10px;
    height: 10px;
    margin: 0 4px;
    border: 2px solid currentColor;
    border-radius: 50%;
}

.steps .steps__item--done {
    color: #059669;
}

.steps .steps__item--current {
    color: var(--app-brand);
}

.steps .steps__item--current .steps__dot {
    background: currentColor;
}

.meta {
    display: flex;
    flex-wrap: wrap;
    gap: 10px 32px;
    margin-bottom: 14px;
    padding: 14px 18px;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
    background: var(--app-surface);
}

.meta small,
.kpi small {
    display: block;
    color: var(--app-mute);
    font-size: 12px;
}

.kpis {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
    gap: 14px;
    margin-bottom: 14px;
}

.kpi {
    padding: 14px 18px;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
    background: var(--app-surface);
}

.kpi b {
    font-size: 20px;
}

.kpi .kpi--bad {
    color: #be123c;
}

.filters {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    margin-bottom: 14px;
}

.filters__search {
    flex: 2 1 260px;
}

.filters__select {
    flex: 1 1 170px;
}

.bulk-reason {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
    margin-bottom: 14px;
    padding: 12px 18px;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
    background: var(--app-surface);
}

.bulk-reason__select {
    flex: 0 1 240px;
}

.lines {
    overflow-x: auto;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
    background: var(--app-surface);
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

.lines__table td small,
.lines__muted {
    color: var(--app-mute);
    font-size: 12px;
}

.lines__table td small.lines__warn {
    margin-top: 4px;
    color: #c2710c;
}

.lines__table .lines__right {
    text-align: right;
    white-space: nowrap;
}

.lines__empty {
    padding: 28px 16px !important;
    color: var(--app-mute);
    text-align: center;
}

.parts {
    display: flex;
    flex-direction: column;
    gap: 6px;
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

.lines__reason {
    min-width: 170px;
}

.lines__note {
    min-width: 150px;
}

.lines__reason-row {
    display: flex;
    align-items: center;
    gap: 8px;
}

.lines__decision {
    flex: none;
    white-space: nowrap;
}

.pager {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    margin-top: 14px;
}

@media screen and (max-width: 640px) {
    .kpis {
        grid-template-columns: 1fr;
    }
}
</style>
