<script setup>
import { computed, ref, watch } from 'vue';
import { router, useForm, usePage } from '@inertiajs/vue3';
import { useQuasar } from 'quasar';
import ConversionCalculatorDialog from '../../../Components/ConversionCalculatorDialog.vue';
import InfoTip from '../../../Components/InfoTip.vue';
import PickOrCreateSelect from '../../../Components/PickOrCreateSelect.vue';
import UnitFormDialog from '../../../Components/UnitFormDialog.vue';
import UnitSelect from '../../../Components/UnitSelect.vue';
import { useConfirmDelete } from '../../../Composables/useConfirmDelete';
import { visitUnlessNewTab } from '../../../Composables/useVisitLink';
import { costFromBase, costWithoutVat, costWithVat, marginFromPrice, markupFromPrice, roundedPriceFromMarkup, roundUpToStep } from '../../../Composables/usePriceMargin';
import StoreLayout from '../../../Layouts/StoreLayout.vue';

const props = defineProps({
    product: { type: Object, default: null },
    suggested_sku: { type: String, default: '' },
    categories: { type: Array, required: true },
    brands: { type: Array, required: true },
    units: { type: Array, required: true },
    /** Rupiah; a price from a typed markup is rounded up to a multiple of it. 0 means no rounding. */
    selling_price_step: { type: Number, required: true },
    /** Percent; ticking "Modal + PPN" raises the modal by it. */
    vat_rate: { type: Number, required: true },
    /** The category whose items are not sold directly (bases and colorants of tinted paint). */
    tinting_category_name: { type: String, required: true },
    form_action: { type: Object, required: true },
});

const page = usePage();
const $q = useQuasar();
const deleteWithConfirmation = useConfirmDelete();

const isEditing = props.product !== null;
const isLocked = props.product?.is_locked ?? false;

/**
 * @param {boolean} isDefaultSale
 */
const emptyUnitRow = (isDefaultSale = false) => ({
    id: null,
    unit: null,
    conversion_factor: 1,
    is_sellable: true,
    cost_price: 0,
    cost_is_manual: false,
    selling_price: 0,
    markup_percent: '',
    margin_percent: '',
    is_default_sale: isDefaultSale,
    is_sealed_pack: false,
    was_unconfirmed: false,
});

/**
 * The server sends decimals as strings ("116600.00"); the inputs show them as plain numbers. A unit whose cost
 * differs from base cost times conversion was priced by hand, so it stops following the base cost. Markup and margin are
 * not stored: they are worked out from the cost and the selling price, and only live here (the markup to be typed into,
 * the margin to be read).
 * `was_unconfirmed` remembers that the unit came with a conversion nobody confirmed, so its row stays editable; it becomes
 * confirmed when it is saved with a conversion other than 1.
 */
const toNumericRow = (row, index, rows) => ({
    ...row,
    was_unconfirmed: row.is_conversion_confirmed === false,
    conversion_factor: Number(row.conversion_factor),
    cost_price: Number(row.cost_price),
    cost_is_manual: index > 0 && Math.abs(Number(row.cost_price) - costFromBase(rows[0].cost_price, row.conversion_factor)) > 0.005,
    selling_price: Number(row.selling_price),
    markup_percent: markupFromPrice(row.cost_price, row.selling_price) ?? '',
    margin_percent: marginFromPrice(row.cost_price, row.selling_price) ?? '',
});

/** Version is the save counter the form was opened with: a save from an older one is refused, so edits are never silently overwritten. */
const form = useForm({
    version: props.product?.version ?? null,
    name: props.product?.name ?? '',
    sku: props.product?.sku ?? props.suggested_sku,
    barcode: props.product?.barcode ?? '',
    category: props.product?.category ?? null,
    brand: props.product?.brand ?? null,
    min_stock: Number(props.product?.min_stock ?? 0),
    is_active: props.product?.is_active ?? true,
    is_cost_plus_vat: props.product?.is_cost_plus_vat ?? false,
    units: props.product?.units.map(toNumericRow) ?? [emptyUnitRow(true)],
});

/** Rows that already exist keep their unit once the product has stock or transactions, except a unit whose conversion is not confirmed yet. Their conversion stays editable (see `changedConversions`). */
const isRowLocked = (row) => isLocked && row.id !== null && !row.was_unconfirmed;

/** A product with history may still change its base unit while nothing is held in it (the server decides, see `can_change_base_unit`). */
const canChangeBaseUnit = props.product?.can_change_base_unit ?? true;

const savedBaseUnitCode = props.product?.units[0]?.unit?.code ?? null;

/** Whether the item being edited was given another base unit: every conversion is then to be filled in again, so there is no "change" to confirm per unit. */
const isBaseUnitChanged = computed(() => isEditing && form.units[0].unit?.code !== savedBaseUnitCode);

/** The conversion and cost the form was opened with, by unit row id, to tell which unit the admin changed and what that did to its cost. */
const savedUnitById = new Map((props.product?.units ?? []).map((row) => [row.id, { conversion_factor: Number(row.conversion_factor), cost_price: Number(row.cost_price) }]));

/**
 * Saved units of a product with history whose conversion was edited. Receipts keep the conversion they were made with, so the
 * admin only confirms the change; a unit nobody confirmed yet is being filled in for the first time, which is no change.
 */
const changedConversions = computed(() =>
    form.units.filter(
        (row, index) => isLocked && !isBaseUnitChanged.value && index > 0 && row.id !== null && !row.was_unconfirmed && savedUnitById.get(row.id).conversion_factor !== Number(row.conversion_factor),
    ),
);

/** @param {string|number} amount */
const formatRupiah = (amount) => `Rp ${Number(amount).toLocaleString('id-ID')}`;

/** A product with history cannot take a unit it does not already have as its base: only its own units are offered. */
const baseUnitChoices = computed(() => (isLocked ? props.units.filter((unit) => form.units.some((row) => row.unit?.code === unit.code)) : props.units));

/**
 * Picking as the base a unit that another row holds puts that row first and the old base where it was: each unit keeps its
 * own row (and so its price and its history), and only the roles swap. Any other pick just changes the unit of the base row.
 * Prices typed per unit stay where they are, since the conversions are reset (see the watch on the base unit).
 *
 * @param {{code: string, name: string}|null} unit
 */
function chooseBaseUnit(unit) {
    const holderIndex = form.units.findIndex((row, index) => index > 0 && unit !== null && row.unit?.code === unit.code);

    if (holderIndex === -1) {
        form.units[0].unit = unit;

        return;
    }

    const [holder] = form.units.splice(holderIndex, 1, form.units[0]);

    form.units.splice(0, 1, holder);
    holder.is_sealed_pack = false;
    form.units.forEach((row, index) => {
        row.cost_is_manual = index > 0;
    });
}

/** An unconfirmed unit stays so until its conversion is filled in with something other than 1; the base unit is 1 by definition, so it is always valid. */
const isStillUnconfirmed = (row, index) => index > 0 && row.was_unconfirmed && Number(row.conversion_factor) === 1;

const hasUnconfirmedRow = computed(() => form.units.some(isStillUnconfirmed));

/** Which unit select asked for "Tambah satuan baru", so the new unit can be filled into that row. */
const unitDialog = ref({ isOpen: false, rowIndex: 0 });

function openUnitDialog(rowIndex) {
    unitDialog.value = { isOpen: true, rowIndex };
}

/**
 * The unit was created while this form stays open with everything already typed; pick it in the row that asked.
 * @param {string} code code of the unit that was just saved
 */
function selectCreatedUnit(code) {
    const created = props.units.find((unit) => unit.code === code);

    if (created) {
        form.units[unitDialog.value.rowIndex].unit = created;
    }
}

const baseUnitCode = computed(() => form.units[0].unit?.code ?? '');

const isBelowCost = (row) => row.is_sellable && Number(row.selling_price) < Number(row.cost_price || 0);

/**
 * A conversion says how many base units a unit holds, so it means nothing once the base unit is another one: choosing a
 * different base unit puts every other unit's conversion back to 1, to be filled in again. Picking the first base unit
 * of a new item changes nothing.
 */
watch(
    () => form.units[0].unit?.code,
    (newCode, previousCode) => {
        if (!newCode || !previousCode) {
            return;
        }

        const rowsToReset = form.units.slice(1).filter((row) => Number(row.conversion_factor) !== 1);

        rowsToReset.forEach((row) => (row.conversion_factor = 1));

        if (rowsToReset.length > 0) {
            $q.notify({ type: 'info', position: 'top', message: 'Satuan dasar diganti, jadi konversi satuan lain dikembalikan ke 1. Isi lagi konversinya.' });
        }
    },
);

/**
 * Units not priced by hand follow the base cost, so changing the base cost or a conversion updates them.
 */
watch(
    () => form.units[0].cost_price + '|' + form.units.map((row) => row.conversion_factor).join(','),
    () => {
        form.units.forEach((row, index) => {
            if (index > 0 && !row.cost_is_manual) {
                row.cost_price = costFromBase(form.units[0].cost_price, row.conversion_factor);
                showPercentsOfPrice(row);
            }
        });
    },
);

/**
 * Markup and margin as the cost and the selling price give them.
 * @param {object} row
 * @param {string|number} cost
 * @param {string|number} price
 */
function showPercentsOfPrice(row, cost = row.cost_price, price = row.selling_price) {
    row.markup_percent = markupFromPrice(cost, price) ?? '';
    row.margin_percent = marginFromPrice(cost, price) ?? '';
}

/** @param {number} amount rupiah */
const toSen = (amount) => Math.round(amount * 100) / 100;

/**
 * Ticking "Modal + PPN" raises the modal by the store's PPN rate (10.000 becomes 11.100) and the selling price by the same
 * amount, rounded up to the store's step; unticking takes both back by that amount (not rounded, like a price the person typed).
 * A unit that follows the base cost gets its modal from the new base modal, the way the watch above does.
 */
watch(
    () => form.is_cost_plus_vat,
    (isCostPlusVat) => {
        const changeCostByVat = isCostPlusVat ? costWithVat : costWithoutVat;

        form.units.forEach((row, index) => {
            const oldCost = Number(row.cost_price) || 0;
            const newCost = index > 0 && !row.cost_is_manual ? costFromBase(form.units[0].cost_price, row.conversion_factor) : changeCostByVat(oldCost, props.vat_rate);
            const priceChange = toSen(newCost - oldCost);

            row.cost_price = newCost;

            if (row.is_sellable && Number(row.selling_price) > 0) {
                const changedPrice = Math.max(0, toSen(Number(row.selling_price) + priceChange));

                row.selling_price = isCostPlusVat ? roundUpToStep(changedPrice, props.selling_price_step) : changedPrice;
            }

            showPercentsOfPrice(row);
        });
    },
);

/**
 * A typed cost keeps the selling price where it is, so markup and margin are what move.
 * @param {object} row
 * @param {number} index
 * @param {string|number} typedCost
 */
function changeCost(row, index, typedCost) {
    row.cost_is_manual = index > 0;
    showPercentsOfPrice(row, typedCost);
}

/**
 * A typed selling price decides markup and margin.
 * @param {object} row
 * @param {string|number} typedPrice
 */
function changeSellingPrice(row, typedPrice) {
    showPercentsOfPrice(row, row.cost_price, typedPrice);
}

/**
 * A typed markup (share of the cost) decides the selling price, rounded up to a multiple of the store's rounding step,
 * and the read-only margin follows the price. The markup box keeps what was typed while typing, so the number does not
 * jump under the cursor; it is corrected to the markup the rounded price really gives once the box is left (see
 * showMarkupOfPrice).
 * @param {object} row
 * @param {string|number} typedMarkup
 */
function changeMarkup(row, typedMarkup) {
    const price = roundedPriceFromMarkup(row.cost_price, typedMarkup, props.selling_price_step);

    if (price !== null) {
        row.selling_price = price;
        row.margin_percent = marginFromPrice(row.cost_price, price) ?? '';
    }
}

/**
 * Leaving the markup box shows the markup the (rounded up) selling price gives, e.g. a typed 60% that became
 * Rp 26.000 on a cost of Rp 15.952 reads 62,98%. A markup that gave no price (empty, or -100 or less) is left as typed.
 * @param {object} row
 */
function showMarkupOfPrice(row) {
    row.markup_percent = markupFromPrice(row.cost_price, row.selling_price) ?? row.markup_percent;
}

const markupRoundingHint = computed(() =>
    props.selling_price_step > 0
        ? `Harga dari markup dibulatkan ke atas ke kelipatan Rp ${props.selling_price_step.toLocaleString('id-ID')} (markup ikut menyesuaikan); harga yang Anda ketik tidak dibulatkan.`
        : 'Harga dari markup tidak dibulatkan (diatur di Pengaturan Toko).',
);

/** The unit being worked out in the conversion calculator. */
const calculator = ref({ isOpen: false, rowIndex: 0 });

function openCalculator(rowIndex) {
    calculator.value = { isOpen: true, rowIndex };
}

/** @param {number} conversion */
function applyCalculatedConversion(conversion) {
    form.units[calculator.value.rowIndex].conversion_factor = conversion;
}

const defaultRowIndex = computed(() => form.units.findIndex((row) => row.is_default_sale));

function makeDefault(index) {
    form.units.forEach((row, rowIndex) => {
        row.is_default_sale = rowIndex === index;
    });
}

/**
 * An item in the tinting category is not sold on its own: its units are out of sale and none is the cashier's default
 * (the server does the same on saving). Moving it out of the category puts the base unit back on sale.
 */
const isNotSoldDirectly = computed(() => (form.category?.name ?? '').trim().toLowerCase() === props.tinting_category_name.toLowerCase());

watch(isNotSoldDirectly, (isNowNotSold) => {
    if (isNowNotSold) {
        form.units.forEach((row) => {
            row.is_sellable = false;
            row.is_default_sale = false;
            row.is_sealed_pack = false;
        });

        return;
    }

    form.units[0].is_sellable = true;
    makeDefault(0);
});

/**
 * The cashier default must be a sellable unit, so it moves to the first other sellable unit when needed.
 */
function ensureDefaultIsSellable() {
    const current = form.units[defaultRowIndex.value];

    if (current?.is_sellable) {
        return;
    }

    const replacementIndex = form.units.findIndex((row) => row.is_sellable);

    if (replacementIndex !== -1) {
        makeDefault(replacementIndex);
    }
}

/**
 * Only one unit can be the sealed pack (the roll that cannot be put back together once cut), so choosing one clears the others.
 * An item that already has stock or transactions has its whole-pack count worked out from the quantity, a guess that cannot
 * tell rolls from loose leftovers, so the admin confirms first and is pointed to a stock opname to correct it.
 * @param {number} index
 * @param {boolean} isSealedPack
 */
function chooseSealedPack(index, isSealedPack) {
    const applyChoice = () => {
        form.units.forEach((row, rowIndex) => {
            row.is_sealed_pack = isSealedPack && rowIndex === index;
        });
    };

    if (!isLocked) {
        applyChoice();

        return;
    }

    $q.dialog({
        title: 'Ubah kemasan utuh?',
        message: 'Barang ini sudah punya stok atau transaksi. Jumlah kemasan utuh (mis. ROL) akan diperkirakan dari stok yang ada dan belum tentu sama dengan yang ada di rak. Setelah disimpan, lakukan stok opname untuk mencocokkannya.',
        cancel: { label: 'Batal', flat: true, noCaps: true },
        ok: { label: 'Ubah', color: 'primary', unelevated: true, noCaps: true },
        persistent: true,
    }).onOk(applyChoice);
}

function addUnit() {
    form.units.push(emptyUnitRow());
}

function removeUnit(index) {
    form.units.splice(index, 1);
    ensureDefaultIsSellable();
}

/**
 * @param {number} index
 * @returns {string|undefined} first validation message for any field of the row
 */
function rowError(index) {
    return Object.entries(form.errors).find(([key]) => key.startsWith(`units.${index}.`))?.[1];
}

function confirmDelete() {
    deleteWithConfirmation(props.product.delete_url, {
        title: 'Hapus barang?',
        message: `${props.product.name} akan dihapus permanen.`,
    });
}

function send() {
    form.transform((submittedForm) => ({
        ...submittedForm,
        units: submittedForm.units.map(({ cost_is_manual, markup_percent, margin_percent, ...row }) => row),
    }))[props.form_action.method](props.form_action.url);
}

/**
 * Another base unit changes what every quantity of the item means (the minimum stock is kept in the base unit and is not
 * converted), so it is saved only after the person confirms it. The old base unit stays as an ordinary unit.
 * @param {Function} next runs when the base unit is unchanged or the change is confirmed
 */
function confirmBaseUnitChange(next) {
    if (!isBaseUnitChanged.value) {
        next();

        return;
    }

    const newBaseCode = baseUnitCode.value;
    const minimumStockNote = Number(form.min_stock) > 0 ? ` Min. stok (${form.min_stock}) sekarang dalam ${newBaseCode}, isi ulang bila perlu.` : '';

    $q.dialog({
        title: 'Ganti satuan dasar?',
        message: `${savedBaseUnitCode} diganti ${newBaseCode}. ${savedBaseUnitCode} tetap ada sebagai satuan biasa, dan penjualan lama tetap memakai satuannya.${minimumStockNote}`,
        cancel: { label: 'Periksa lagi', flat: true, noCaps: true },
        ok: { label: 'Ganti satuan dasar', color: 'primary', unelevated: true, noCaps: true },
        persistent: true,
    }).onOk(next);
}

/**
 * One line of the confirmation: the new conversion, what happened to the unit's cost (a cost not typed by hand follows the base
 * cost times the conversion) and the selling price, which does not follow either.
 * @param {object} row a saved unit whose conversion was edited
 * @returns {string}
 */
function describeConversionChange(row) {
    const saved = savedUnitById.get(row.id);
    const cost = Number(row.cost_price) === saved.cost_price ? `modal ${formatRupiah(saved.cost_price)}` : `modal ${formatRupiah(saved.cost_price)} → ${formatRupiah(row.cost_price)}`;

    return `1 ${row.unit?.code ?? 'satuan'}: ${saved.conversion_factor} → ${row.conversion_factor} ${baseUnitCode.value}, ${cost}, harga jual tetap ${formatRupiah(row.selling_price)}`;
}

/**
 * A changed conversion of a unit with history is saved only after the person confirms it.
 * @param {Function} next runs when there is nothing to confirm or the change is confirmed
 */
function confirmConversionChange(next) {
    if (changedConversions.value.length === 0) {
        next();

        return;
    }

    $q.dialog({
        title: 'Ubah konversi?',
        message: `${changedConversions.value.map(describeConversionChange).join('; ')}. Penjualan dan retur lama tetap memakai konversi saat itu. Periksa lagi harga jualnya.`,
        cancel: { label: 'Periksa lagi', flat: true, noCaps: true },
        ok: { label: 'Ubah konversi', color: 'primary', unelevated: true, noCaps: true },
        persistent: true,
    }).onOk(next);
}

/**
 * Selling under cost is allowed, but only after the person confirms it.
 * @param {Function} next runs when no unit is under cost or the person confirms it
 */
function confirmBelowCost(next) {
    const belowCostUnitCodes = form.units.filter(isBelowCost).map((row) => row.unit?.code ?? 'satuan');

    if (belowCostUnitCodes.length === 0) {
        next();

        return;
    }

    $q.dialog({
        title: 'Harga jual di bawah modal',
        message: `Harga jual ${belowCostUnitCodes.join(', ')} lebih rendah dari modalnya. Tetap simpan?`,
        cancel: { label: 'Periksa lagi', flat: true, noCaps: true },
        ok: { label: 'Tetap simpan', color: 'primary', unelevated: true, noCaps: true },
        persistent: true,
    }).onOk(next);
}

function submit() {
    confirmBaseUnitChange(() => confirmConversionChange(() => confirmBelowCost(send)));
}
</script>

<template>
    <StoreLayout :title="isEditing ? 'Edit Barang' : 'Tambah Barang'">
        <template #actions>
            <q-btn v-if="isEditing" flat no-caps color="primary" icon="history" label="Histori Harga" class="q-mr-sm" :href="product.price_history_url" @click="visitUnlessNewTab($event, product.price_history_url)" />
            <q-btn v-if="isEditing && !isLocked" flat no-caps color="negative" icon="delete_outline" label="Hapus" class="q-mr-sm" @click="confirmDelete" />
            <q-btn flat no-caps label="Batal" class="q-mr-sm" @click="router.visit(page.props.store.products_url)" />
            <q-btn color="primary" unelevated no-caps label="Simpan" :loading="form.processing" @click="submit" />
        </template>

        <q-form class="product-form" @submit.prevent="submit">
            <section class="card">
                <h2>Info barang</h2>

                <div class="grid grid--info">
                    <q-input v-model="form.sku" label="SKU" outlined :error="!!form.errors.sku" :error-message="form.errors.sku" />
                    <q-input
                        v-model="form.barcode"
                        label="Barcode kemasan (opsional)"
                        outlined
                        stack-label
                        :placeholder="form.sku"
                        :error="!!form.errors.barcode"
                        :error-message="form.errors.barcode"
                    >
                        <template #append>
                            <q-icon name="info_outline" size="20px" tabindex="0" aria-label="Tentang barcode kemasan">
                                <q-tooltip>Isi bila kemasan sudah ber-barcode. Kosong: pakai SKU.</q-tooltip>
                            </q-icon>
                        </template>
                    </q-input>
                    <q-input v-model="form.name" label="Nama" outlined :error="!!form.errors.name" :error-message="form.errors.name" autofocus />
                </div>

                <div class="grid grid--four">
                    <PickOrCreateSelect
                        v-model="form.category"
                        :options="categories"
                        label="Kategori"
                        record-name="kategori"
                        hint="Ketik untuk menambah baru"
                        :error="form.errors.category || form.errors['category.name']"
                    />
                    <PickOrCreateSelect v-model="form.brand" :options="brands" label="Merek (opsional)" record-name="merek" clearable :error="form.errors['brand.name']" />
                    <q-input
                        v-model.number="form.min_stock"
                        type="number"
                        step="any"
                        min="0"
                        label="Stok minimum"
                        :suffix="baseUnitCode"
                        outlined
                        :error="!!form.errors.min_stock"
                        :error-message="form.errors.min_stock"
                    />
                    <div class="toggle">
                        <span>Aktif</span>
                        <q-toggle v-model="form.is_active" color="positive" />
                    </div>
                </div>
            </section>

            <section class="card">
                <h2>Satuan &amp; harga</h2>

                <p v-if="isLocked" class="note">
                    Satuan terkunci karena barang ini sudah punya stok atau transaksi. Konversi dan satuan baru tetap bisa diubah.
                    <InfoTip>
                        Penjualan dan retur lama tetap memakai konversi saat itu. Konversi tidak bisa diubah selama barang ada di opname yang berjalan atau di pesanan
                        pelanggan yang belum selesai, dan konversi satuan kemasan utuh tidak bisa diubah selama masih ada stok. <template v-if="canChangeBaseUnit">Satuan dasar masih bisa diganti ke satuan lain barang ini karena stoknya kosong; konversinya lalu diisi lagi.</template>
                    </InfoTip>
                </p>

                <p v-if="isNotSoldDirectly" class="note">Bahan tinting (base atau pewarna), tidak dijual langsung. Hanya modal yang dipakai.</p>

                <p v-if="hasUnconfirmedRow" class="note note--warn">
                    Satuan bertanda kuning dibawa dari sistem lama dengan konversi yang belum diperiksa. Isi konversi yang benar lalu simpan: selama isinya bukan 1,
                    satuan itu bisa dijual dan dipakai saat opname.
                </p>

                <div class="grid grid--base">
                    <UnitSelect
                        :model-value="form.units[0].unit"
                        :units="baseUnitChoices"
                        label="Satuan dasar"
                        :disable="isRowLocked(form.units[0]) && !canChangeBaseUnit"
                        :error="form.errors['units.0.unit'] || form.errors['units.0.unit.code']"
                        @update:model-value="chooseBaseUnit"
                        @create="openUnitDialog(0)"
                    />
                    <div class="price-options">
                        <q-toggle v-model="form.is_cost_plus_vat" color="primary" :label="`Modal + PPN ${vat_rate.toLocaleString('id-ID')}%`" />
                        <InfoTip>
                            Modal dan harga jual naik sebesar PPN (mis. modal 10.000 jadi 11.100), harga jual dibulatkan ke atas. Lepas centang untuk mengurangi lagi.
                        </InfoTip>
                        <q-icon name="info_outline" size="22px" class="price-info" aria-label="Cara harga dihitung" tabindex="0">
                            <q-tooltip max-width="420px" class="price-info__tooltip">
                                Modal adalah harga beli per satuan, jadi tiap satuan bisa berbeda. Satuan lain otomatis mengikuti modal satuan dasar × konversi sampai
                                modalnya Anda isi sendiri. Markup (untung dari modal) dan harga jual saling menghitung: isi salah satunya, yang lain mengikuti. Margin
                                (untung dari harga jual) hanya ditampilkan. {{ markupRoundingHint }} Mengubah modal menjaga harga jual dan menggeser markup dan margin. Mengganti satuan dasar mengembalikan konversi satuan lain ke 1; isi lagi konversinya.
                            </q-tooltip>
                        </q-icon>
                    </div>
                </div>

                <div class="table-wrap">
                    <table class="units">
                        <thead>
                            <tr>
                                <th>Satuan</th>
                                <th>Konversi</th>
                                <th>Modal</th>
                                <th>Markup (%)</th>
                                <th>Margin (%)</th>
                                <th>Harga jual</th>
                                <th class="units__center">Dijual</th>
                                <th class="units__center">Default</th>
                                <th class="units__center" title="Kemasan yang tidak bisa disambung lagi setelah dipotong, mis. rol kawat">Utuh</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <template v-for="(row, index) in form.units" :key="index">
                                <tr :class="{ 'units__row--unconfirmed': isStillUnconfirmed(row, index) }">
                                    <td class="units__unit">
                                        <template v-if="index === 0">
                                            <b>{{ row.unit?.code ?? '—' }}</b>
                                            <span class="tag">dasar</span>
                                        </template>
                                        <template v-else>
                                            <UnitSelect
                                                v-model="row.unit"
                                                :units="units"
                                                label="Satuan"
                                                dense
                                                :disable="isRowLocked(row)"
                                                @create="openUnitDialog(index)"
                                            />
                                        </template>
                                    </td>
                                    <td class="units__narrow">
                                        <span v-if="index === 0">1</span>
                                        <div v-else class="conversion">
                                            <q-input
                                                v-model.number="row.conversion_factor"
                                                type="number"
                                                step="any"
                                                min="0"
                                                dense
                                                outlined
                                                class="conversion__input"
                                                :aria-label="`Konversi ${row.unit?.code ?? ''}`"
                                            >
                                                <template v-if="isStillUnconfirmed(row, index)" #append>
                                                    <q-icon name="warning_amber" color="warning" size="20px" aria-label="Satuan tidak valid">
                                                        <q-tooltip>Satuan tidak valid: isinya belum dipastikan, belum bisa dijual atau diopname.</q-tooltip>
                                                    </q-icon>
                                                </template>
                                            </q-input>
                                            <q-btn
                                                outline
                                                dense
                                                no-caps
                                                color="primary"
                                                icon="calculate"
                                                label="Hitung"
                                                class="q-px-sm"
                                                :disable="!row.unit || !form.units[0].unit"
                                                :aria-label="`Hitung konversi ${row.unit?.code ?? ''}`"
                                                @click="openCalculator(index)"
                                            />
                                        </div>
                                    </td>
                                    <td class="units__price">
                                        <q-input
                                            v-model.number="row.cost_price"
                                            type="number"
                                            step="any"
                                            min="0"
                                            dense
                                            outlined
                                            hide-bottom-space
                                            :error="!!form.errors['units.' + index + '.cost_price']"
                                            @update:model-value="changeCost(row, index, $event)"
                                        />
                                    </td>
                                    <td class="units__margin">
                                        <q-input
                                            v-model.number="row.markup_percent"
                                            type="number"
                                            step="any"
                                            dense
                                            outlined
                                            suffix="%"
                                            hide-bottom-space
                                            :disable="isNotSoldDirectly"
                                            :aria-label="`Markup ${row.unit?.code ?? ''}`"
                                            @update:model-value="changeMarkup(row, $event)"
                                            @blur="showMarkupOfPrice(row)"
                                        />
                                    </td>
                                    <td class="units__margin units__margin--readonly" :aria-label="`Margin ${row.unit?.code ?? ''}`">
                                        {{ row.margin_percent === '' ? '—' : `${row.margin_percent.toLocaleString('id-ID')} %` }}
                                    </td>
                                    <td class="units__price">
                                        <q-input
                                            v-model.number="row.selling_price"
                                            type="number"
                                            step="any"
                                            min="0"
                                            dense
                                            outlined
                                            :disable="isNotSoldDirectly"
                                            :class="{ 'below-cost': isBelowCost(row) }"
                                            @update:model-value="changeSellingPrice(row, $event)"
                                        />
                                    </td>
                                    <td class="units__center">
                                        <q-checkbox v-model="row.is_sellable" dense :disable="isNotSoldDirectly" @update:model-value="ensureDefaultIsSellable" />
                                    </td>
                                    <td class="units__center">
                                        <q-radio :model-value="defaultRowIndex" :val="index" dense :disable="isNotSoldDirectly || !row.is_sellable || isStillUnconfirmed(row, index)" @update:model-value="makeDefault(index)" />
                                    </td>
                                    <td class="units__center">
                                        <q-checkbox
                                            v-if="index > 0"
                                            :model-value="row.is_sealed_pack"
                                            dense
                                            :disable="!row.is_sellable"
                                            :aria-label="`${row.unit?.code ?? 'Satuan'} adalah kemasan utuh`"
                                            @update:model-value="chooseSealedPack(index, $event)"
                                        />
                                    </td>
                                    <td class="units__center">
                                        <q-btn
                                            v-if="index > 0 && !isRowLocked(row)"
                                            flat
                                            round
                                            dense
                                            icon="delete_outline"
                                            color="negative"
                                            :aria-label="`Hapus satuan ${row.unit?.code ?? ''}`"
                                            @click="removeUnit(index)"
                                        />
                                    </td>
                                </tr>
                                <tr v-if="rowError(index)">
                                    <td colspan="10" class="units__error">{{ rowError(index) }}</td>
                                </tr>
                            </template>
                        </tbody>
                    </table>
                </div>

                <p v-if="form.errors.units" class="units__error">{{ form.errors.units }}</p>

                <div class="units__footer">
                    <q-btn outline no-caps dense icon="add" label="Tambah satuan" color="primary" class="q-px-sm" @click="addUnit" />
                    <span class="tip">Harga di bawah modal meminta konfirmasi</span>
                    <span class="tip">Utuh: kemasan yang tidak bisa disambung lagi setelah dipotong (mis. rol, kain, dll).</span>
                </div>
            </section>
        </q-form>

        <UnitFormDialog v-model="unitDialog.isOpen" :create-url="page.props.store.unit_create_url" @saved="selectCreatedUnit" />
        <ConversionCalculatorDialog
            v-if="form.units[calculator.rowIndex]?.unit && form.units[0].unit"
            v-model="calculator.isOpen"
            :unit-code="form.units[calculator.rowIndex].unit.code"
            :base-unit-code="form.units[0].unit.code"
            @apply="applyCalculatedConversion"
        />
    </StoreLayout>
</template>

<style scoped>
.product-form {
    display: flex;
    flex-direction: column;
    gap: 14px;
    max-width: 1160px;
}

.card {
    padding: 20px;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
    background: var(--app-surface);
}

.card h2 {
    margin: 0 0 14px;
    font-size: 15px;
    font-weight: 700;
    letter-spacing: normal;
    line-height: 1.4;
}

.grid {
    display: grid;
    gap: 14px;
    margin-bottom: 14px;
}

.grid--info {
    grid-template-columns: 1fr 1.3fr 2fr;
}

.grid--four {
    grid-template-columns: repeat(4, 1fr);
}

.grid--base {
    grid-template-columns: 1fr 1fr;
}

.toggle {
    display: flex;
    flex-direction: column;
    gap: 2px;
    color: var(--app-ink-soft);
    font-size: 12.5px;
}

.price-options {
    display: flex;
    align-items: center;
    gap: 8px;
}

.price-info {
    align-self: center;
    justify-self: start;
    color: var(--app-mute);
    cursor: help;
}

.price-info__tooltip {
    font-size: 12.5px;
    line-height: 1.5;
}

.note {
    margin: 0 0 14px;
    padding: 8px 12px;
    border-radius: 10px;
    background: #fdf1e0;
    color: #c2710c;
    font-size: 13px;
}

.note--warn {
    border: 1px solid #f0c78a;
}

.units__row--unconfirmed td {
    background: #fff8ee;
}

.table-wrap {
    overflow-x: auto;
}

.units {
    width: 100%;
    min-width: 1080px;
    border-collapse: collapse;
}

.units th {
    padding: 8px 8px;
    border-bottom: 1px solid var(--app-line);
    color: var(--app-mute);
    font-size: 12px;
    font-weight: 600;
    text-align: left;
}

.units td {
    padding: 8px;
    border-bottom: 1px solid var(--app-line);
    vertical-align: middle;
}

.units__center {
    text-align: center !important;
}

.units__unit {
    min-width: 160px;
}

.units__narrow {
    width: 220px;
}

.units__price {
    width: 140px;
}

.units__margin {
    width: 130px;
}

.units__margin--readonly {
    color: #555;
}

.conversion {
    display: flex;
    align-items: center;
    gap: 8px;
}

.conversion__input {
    flex: 1;
    min-width: 90px;
}

/* Prices, markups and conversions are typed, not nudged: the up/down arrows only take room from the number. */
.product-form :deep(input[type='number']) {
    appearance: textfield;
    -moz-appearance: textfield;
}

.product-form :deep(input[type='number']::-webkit-outer-spin-button),
.product-form :deep(input[type='number']::-webkit-inner-spin-button) {
    margin: 0;
    appearance: none;
    -webkit-appearance: none;
}

.tag {
    margin-left: 6px;
    padding: 1px 8px;
    border-radius: 99px;
    background: var(--app-brand-soft);
    color: var(--app-brand);
    font-size: 11px;
    font-weight: 700;
}

.units__footer {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    margin-top: 12px;
}

.tip {
    color: var(--app-mute);
    font-size: 12px;
}

.units__error {
    padding: 4px 8px;
    color: var(--q-negative);
    font-size: 12px;
}

.below-cost :deep(.q-field__control) {
    background: #fdf1e0;
}

@media (max-width: 900px) {
    .grid--info,
    .grid--four,
    .grid--base {
        grid-template-columns: 1fr;
    }
}
</style>
