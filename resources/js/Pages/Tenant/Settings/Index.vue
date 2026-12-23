<script setup>
import { computed, ref, watch } from 'vue';
import { router, useForm, usePage } from '@inertiajs/vue3';
import InfoTip from '../../../Components/InfoTip.vue';
import NamedListCard from '../../../Components/NamedListCard.vue';
import PrinterNameField from '../../../Components/PrinterNameField.vue';
import UnitFormDialog from '../../../Components/UnitFormDialog.vue';
import { useConfirmDelete } from '../../../Composables/useConfirmDelete';
import { listPrinters } from '../../../Composables/qzTray';
import { BARCODE_STOCK_STORAGE_KEY, loadSavedBarcodeOffset, loadSavedStock } from '../../../Composables/useLabelStock';
import StoreLayout from '../../../Layouts/StoreLayout.vue';

const props = defineProps({
    settings: { type: Object, required: true },
    /** What the store itself has, shown as the placeholder of the paper fields that were left blank. */
    store_letterhead: { type: Object, required: true },
    paper_widths: { type: Array, required: true },
    /** The command languages a label printer can be set to. @type {{value: string, label: string}[]} */
    label_printer_languages: { type: Array, required: true },
    /** The item the label printer's test prints, or null while the store has none to print. @type {{name: string, sku: string, barcode: string}|null} */
    label_test_sticker: { type: Object, default: null },
    /** One page of the units, with the paginator's from, to and total. */
    units: { type: Object, required: true },
    unit_filters: { type: Object, required: true },
    unit_per_page_options: { type: Array, required: true },
    /** The reasons an opname variance can be given. */
    opname_reasons: { type: Array, required: true },
    /** The drivers a delivery note can be shipped with. */
    drivers: { type: Array, required: true },
    urls: { type: Object, required: true },
});

const page = usePage();

/** Everything the single Save sends, as the server has it now. The units are not part of it: they are edited one at a time. */
const savedData = () => ({
    ...props.settings,
    opname_reasons: props.opname_reasons.map(({ id, name, is_system, is_active }) => ({ id, name, is_system, is_active })),
    drivers: props.drivers.map(({ id, name, is_active }) => ({ id, name, is_active })),
});

const form = useForm(savedData());

const deleteWithConfirmation = useConfirmDelete();

const isUnitDialogOpen = ref(false);
const editedUnit = ref(null);

/** The printers of this computer as QZ Tray listed them, to pick a printer's name from; null before QZ Tray was asked. @type {import('vue').Ref<string[]|null>} */
const detectedPrinters = ref(null);
const isCheckingQzTray = ref(false);
const qzTrayFailure = ref('');

/** The page of a delivery note, which is always the same continuous form, for its test print. */
const DELIVERY_NOTE_TEST_PAGE = { width_mm: 241.3, height_mm: 139.7, label: 'Form kontinu 9,5 x 5,5 inci' };

/** The label printer has no page of its own; its test prints a row of stickers on the stock last used for barcode stickers. */
const LABEL_TEST_PAGE = { width_mm: 0, height_mm: 0, label: 'Label barcode' };

/** The stickers of the label printer's test: an item of the store, on the stock and the sideways shift last set in the barcode print window. */
const labelTest = computed(() => ({
    language: form.label_printer_language,
    stock: { ...labelStockOf(loadSavedStock(BARCODE_STOCK_STORAGE_KEY)), offset_mm: loadSavedBarcodeOffset() },
    sticker: props.label_test_sticker,
}));

/** @param {{width: number, height: number, columns: number}} stock */
const labelStockOf = ({ width, height, columns }) => ({ width_mm: width, height_mm: height, columns });

/** Asks QZ Tray for the printers of this computer, so a printer can be named by picking it instead of typing its name. */
async function checkQzTray() {
    isCheckingQzTray.value = true;
    qzTrayFailure.value = '';

    try {
        detectedPrinters.value = await listPrinters();
    } catch (error) {
        detectedPrinters.value = null;
        qzTrayFailure.value = error?.message ?? String(error);
    } finally {
        isCheckingQzTray.value = false;
    }
}

/** Saves the paper, the opname rules, the reasons and the drivers together; rows added on the page get their ids from the answer. */
function save() {
    form.put(props.urls.update, {
        preserveScroll: true,
        onSuccess: () => {
            form.defaults(savedData());
            form.reset();
        },
    });
}

const unitSearch = ref(props.unit_filters.search);

/**
 * Asks the server for another look at the unit list (a page, a sort, a search, a page size). Only the unit props are
 * fetched, so what is typed in the rest of the page stays as it is.
 *
 * @param {Record<string, string|number|undefined>} change what is different from the list as it is now
 */
function loadUnits(change = {}) {
    router.get(
        page.url.split('?')[0],
        {
            unit_search: unitSearch.value || undefined,
            unit_sort: props.unit_filters.sort,
            unit_direction: props.unit_filters.direction,
            unit_per_page: props.unit_filters.per_page,
            ...change,
        },
        { preserveState: true, preserveScroll: true, replace: true, only: ['units', 'unit_filters'] },
    );
}

let unitSearchTimer;

watch(unitSearch, () => {
    clearTimeout(unitSearchTimer);
    unitSearchTimer = setTimeout(() => loadUnits({ unit_page: undefined }), 300);
});

/** A click on a column heading sorts by it; a second click turns the order around. */
function sortUnitsBy(column) {
    const isSameColumn = props.unit_filters.sort === column;

    loadUnits({ unit_sort: column, unit_direction: isSameColumn && props.unit_filters.direction === 'asc' ? 'desc' : 'asc', unit_page: undefined });
}

const sortIcon = (column) => (props.unit_filters.sort === column ? (props.unit_filters.direction === 'asc' ? 'arrow_upward' : 'arrow_downward') : null);

function openUnitDialog(unit = null) {
    editedUnit.value = unit;
    isUnitDialogOpen.value = true;
}

function confirmDeleteUnit(unit) {
    deleteWithConfirmation(unit.delete_url, {
        title: 'Hapus satuan?',
        message: `Satuan ${unit.code} akan dihapus. Satuan yang masih dipakai barang tidak bisa dihapus.`,
    });
}
</script>

<template>
    <StoreLayout title="Pengaturan Toko">
        <template #actions>
            <q-btn color="primary" unelevated no-caps label="Simpan" :loading="form.processing" :disable="!form.isDirty" @click="save" />
        </template>

        <div class="settings">
            <section class="card">
                <h2>Nota dan cetakan<InfoTip>Dipakai di nota, surat jalan, bukti retur, dan laporan. Yang dikosongkan memakai data toko.</InfoTip></h2>

                <q-input v-model="form.receipt_name" outlined dense maxlength="255" label="Nama di nota" :placeholder="store_letterhead.name" :error="!!form.errors.receipt_name" :error-message="form.errors.receipt_name" />
                <q-input v-model="form.receipt_address" outlined dense maxlength="500" label="Alamat" :placeholder="store_letterhead.address ?? ''" :error="!!form.errors.receipt_address" :error-message="form.errors.receipt_address" />
                <q-input v-model="form.receipt_phone" outlined dense maxlength="100" label="Telepon" :placeholder="store_letterhead.phone ?? ''" :error="!!form.errors.receipt_phone" :error-message="form.errors.receipt_phone" />
                <q-input v-model="form.receipt_footer" outlined dense type="textarea" autogrow maxlength="1000" label="Teks penutup nota" :error="!!form.errors.receipt_footer" :error-message="form.errors.receipt_footer">
                    <template #append><InfoTip>Satu baris per baris teks. Nomor nota selalu dicetak di bawahnya.</InfoTip></template>
                </q-input>

                <div class="field">
                    <span>Lebar kertas nota</span>
                    <q-btn-toggle v-model="form.paper_width" :options="paper_widths.map((width) => ({ label: `${width} mm`, value: width }))" no-caps unelevated toggle-color="primary" color="grey-3" text-color="grey-8" />
                    <small v-if="form.errors.paper_width" class="error">{{ form.errors.paper_width }}</small>
                </div>

                <div class="toggle-row">
                    <q-toggle v-model="form.auto_print_receipt" label="Cetak nota otomatis setelah bayar" />
                    <InfoTip>Nota langsung terbuka untuk dicetak begitu transaksi selesai.</InfoTip>
                </div>
            </section>

            <section class="card">
                <h2>Printer<InfoTip>Printer struk, surat jalan, dan label barcode. Dengan QZ Tray, semuanya langsung dicetak tanpa dialog cetak.</InfoTip></h2>

                <div class="toggle-row">
                    <q-toggle v-model="form.is_qz_tray_enabled" label="Cetak langsung lewat QZ Tray" />
                    <InfoTip>Perlu QZ Tray berjalan di komputer kasir. Saat pertama, pilih Allow dan centang Remember. Tanpa QZ Tray atau bila gagal, dialog cetak browser dipakai.</InfoTip>
                </div>

                <div class="qz-bar">
                    <q-btn outline no-caps color="primary" icon="power" label="Cek QZ Tray" :loading="isCheckingQzTray" @click="checkQzTray" />
                    <span v-if="detectedPrinters !== null" class="qz-bar__ok">Tersambung. {{ detectedPrinters.length }} printer ditemukan.</span>
                    <span v-else-if="qzTrayFailure" class="qz-bar__fail">Belum tersambung: {{ qzTrayFailure }}</span>
                </div>

                <PrinterNameField
                    v-model="form.receipt_printer"
                    label="Printer struk"
                    hint="Nama persis seperti di Windows, mis. EPSON TM-U220 Receipt. Kertas mengikuti lebar nota. Kertas 76 mm dicetak sebagai teks printer, lebar lain dari halaman."
                    :detected-printers="detectedPrinters"
                    :is-qz-enabled="form.is_qz_tray_enabled"
                    :page="{ width_mm: form.paper_width, height_mm: null, label: `Roll ${form.paper_width} mm` }"
                    :error="form.errors.receipt_printer"
                />
                <PrinterNameField
                    v-model="form.delivery_note_printer"
                    label="Printer surat jalan"
                    hint="Nama persis seperti di Windows, mis. EPSON LX-310. Form kontinu 9,5 x 5,5 inci."
                    :detected-printers="detectedPrinters"
                    :is-qz-enabled="form.is_qz_tray_enabled"
                    :page="DELIVERY_NOTE_TEST_PAGE"
                    :error="form.errors.delivery_note_printer"
                />
                <PrinterNameField
                    v-model="form.label_printer"
                    label="Printer label barcode"
                    hint="Nama persis seperti di Windows, mis. Argox CP-2140M PPLB."
                    :detected-printers="detectedPrinters"
                    :is-qz-enabled="form.is_qz_tray_enabled"
                    :page="LABEL_TEST_PAGE"
                    :label-test="labelTest"
                    :error="form.errors.label_printer"
                />
                <div class="field">
                    <span class="field__label">Bahasa printer label<InfoTip>Samakan dengan bahasa aktif di printer. Tes kosong? Coba yang lain.</InfoTip></span>
                    <q-btn-toggle v-model="form.label_printer_language" :options="label_printer_languages.map(({ value, label }) => ({ value, label }))" no-caps unelevated toggle-color="primary" color="grey-3" text-color="grey-8" />
                    <small v-if="form.errors.label_printer_language" class="error">{{ form.errors.label_printer_language }}</small>
                </div>
            </section>

            <section class="card">
                <h2>Harga jual</h2>

                <q-input
                    v-model.number="form.selling_price_step"
                    type="number"
                    min="0"
                    step="1"
                    outlined
                    dense
                    prefix="Rp"
                    label="Kelipatan pembulatan harga jual"
                    :error="!!form.errors.selling_price_step"
                    :error-message="form.errors.selling_price_step"
                >
                    <template #append>
                        <InfoTip>
                            Harga hasil hitungan dibulatkan ke atas ke kelipatan ini: margin di form barang, serta persen dan margin di Ubah Harga Massal. Subtotal baris berjumlah desimal di kasir (mis. 0,37 kg)
                            juga dibulatkan, dan angka bulatnya yang tercatat. Total nota ikut dibulatkan ke atas (mis. 26.800 menjadi 27.000): nota hanya mencetak total bulatnya, selisihnya dicatat
                            diam-diam dan dihitung sebagai laba. Retur tidak mengembalikan selisih itu. Isi 0 untuk tanpa pembulatan. Harga yang diketik sendiri tidak dibulatkan.
                        </InfoTip>
                    </template>
                </q-input>

                <q-input
                    v-model.number="form.vat_rate"
                    type="number"
                    min="0"
                    max="100"
                    step="any"
                    outlined
                    dense
                    suffix="%"
                    label="Tarif PPN"
                    :error="!!form.errors.vat_rate"
                    :error-message="form.errors.vat_rate"
                >
                    <template #append>
                        <InfoTip>
                            Dipakai kotak "Modal + PPN" di form barang. Kosong: 11%.
                        </InfoTip>
                    </template>
                </q-input>

                <q-input
                    v-model="form.fixed_drawer_left_cash"
                    type="number"
                    min="0"
                    step="1"
                    outlined
                    dense
                    prefix="Rp"
                    label="Kas tersisa di laci (tetap)"
                    hint="Kosong: kasir mengisi saat tutup shift"
                    :error="!!form.errors.fixed_drawer_left_cash"
                    :error-message="form.errors.fixed_drawer_left_cash"
                >
                    <template #append>
                        <InfoTip>
                            Uang yang ditinggal di laci untuk shift berikutnya. Bila diisi, kolom di jendela tutup shift langsung terisi angka ini, dan kasir masih bisa mengubahnya.
                            Bila tunai yang dihitung kurang dari angka ini, yang terisi sebesar tunai yang dihitung.
                        </InfoTip>
                    </template>
                </q-input>
            </section>

            <section class="card">
                <h2>Tutup hari</h2>

                <div class="toggle-row">
                    <q-toggle v-model="form.is_auto_close_day_enabled" label="Tutup hari otomatis" />
                    <InfoTip>
                        Setelah jam di bawah, hari yang semua pemeriksaan "Sebelum menutup" sudah terpenuhi (semua shift ditutup, selisih kas diputuskan, tidak ada retur atau COD
                        menunggu) ditutup sistem. Hari yang masih ada yang belum beres tetap menunggu admin. Setelah ditutup, kasir tidak bisa membuka shift di hari itu sampai
                        Super Admin membukanya kembali.
                    </InfoTip>
                </div>

                <q-input
                    v-model="form.auto_close_day_time"
                    type="time"
                    outlined
                    dense
                    label="Jam tutup otomatis"
                    :disable="!form.is_auto_close_day_enabled"
                    :error="!!form.errors.auto_close_day_time"
                    :error-message="form.errors.auto_close_day_time"
                />
            </section>

            <section class="card">
                <h2>Stok opname</h2>

                <q-input
                    v-model="form.large_variance_threshold"
                    type="number"
                    min="1"
                    step="1"
                    outlined
                    dense
                    prefix="Rp"
                    label="Ambang selisih besar"
                    :error="!!form.errors.large_variance_threshold"
                    :error-message="form.errors.large_variance_threshold"
                >
                    <template #append><InfoTip>Selisih di atas nilai ini wajib diberi catatan saat opname diposting (kecuali stok awal dan penambahan). Kosongkan untuk tanpa batas.</InfoTip></template>
                </q-input>

                <div class="toggle-row">
                    <q-toggle v-model="form.lock_sales_during_opname" label="Kunci penjualan barang yang sedang dihitung opname" />
                    <InfoTip>Barang di opname berstatus Menghitung atau Review tidak bisa dijual di kasir sampai opname selesai.</InfoTip>
                </div>
            </section>
        </div>

        <div class="settings">
            <NamedListCard
                v-model="form.opname_reasons"
                title="Alasan selisih opname"
                hint="Dipilih di tiap barang yang selisih saat opname. Alasan tidak dihapus, hanya dinonaktifkan. Rusak meminta keputusan barang rusak; alasan tambahan hanya dicatat."
                add-label="Alasan baru"
                error-key="opname_reasons"
                :errors="form.errors"
            />

            <NamedListCard
                v-model="form.drivers"
                title="Sopir"
                hint="Dipilih saat surat jalan ditandai dikirim. Sopir tidak dihapus, hanya dinonaktifkan."
                add-label="Nama sopir baru"
                empty-text="Belum ada sopir."
                error-key="drivers"
                :errors="form.errors"
            />
        </div>

        <p class="hint save-hint">Satuan di bawah disimpan satu per satu, tidak lewat tombol Simpan.</p>

        <section class="card units">
            <div class="units__head">
                <h2>Satuan<InfoTip>Kode dan nama satuan barang. Satuan yang sudah dipakai barang tidak bisa dihapus.</InfoTip></h2>
                <q-btn color="primary" unelevated no-caps icon="add" label="Tambah Satuan" @click="openUnitDialog()" />
            </div>

            <q-input v-model="unitSearch" outlined dense clearable placeholder="Cari kode atau nama satuan" class="units__search">
                <template #prepend><q-icon name="search" /></template>
            </q-input>

            <div class="units__table-wrap">
                <table class="units__table">
                    <thead>
                        <tr>
                            <th v-for="column in [{ key: 'code', label: 'Kode' }, { key: 'name', label: 'Nama' }, { key: 'products_count', label: 'Dipakai' }]" :key="column.key" class="units__sortable" @click="sortUnitsBy(column.key)">
                                {{ column.label }}<q-icon v-if="sortIcon(column.key)" :name="sortIcon(column.key)" size="14px" class="units__sort-icon" />
                            </th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="units.data.length === 0">
                            <td colspan="4" class="units__empty">{{ unit_filters.search ? 'Tidak ada satuan yang cocok.' : 'Belum ada satuan. Tambahkan satuan pertama.' }}</td>
                        </tr>
                        <tr v-for="unit in units.data" :key="unit.code">
                            <td><b>{{ unit.code }}</b></td>
                            <td>{{ unit.name }}</td>
                            <td>
                                <span v-if="unit.products_count > 0">{{ unit.products_count }} barang</span>
                                <span v-else class="hint">Belum dipakai</span>
                            </td>
                            <td class="units__actions">
                                <q-btn flat round dense icon="edit" color="grey-7" :aria-label="`Ubah ${unit.code}`" @click="openUnitDialog(unit)" />
                                <q-btn v-if="unit.can_delete" flat round dense icon="delete_outline" color="negative" :aria-label="`Hapus ${unit.code}`" @click="confirmDeleteUnit(unit)" />
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div v-if="units.total > 0" class="units__pager">
                <span class="hint">{{ units.from }}–{{ units.to }} dari {{ units.total }} satuan</span>
                <div class="units__pager-controls">
                    <q-select
                        :model-value="unit_filters.per_page"
                        :options="unit_per_page_options"
                        outlined
                        dense
                        behavior="menu"
                        :option-label="(option) => `${option} per halaman`"
                        class="units__per-page"
                        aria-label="Jumlah satuan per halaman"
                        @update:model-value="loadUnits({ unit_per_page: $event, unit_page: undefined })"
                    />
                    <q-pagination
                        v-if="units.last_page > 1"
                        :model-value="units.current_page"
                        :max="units.last_page"
                        :max-pages="5"
                        direction-links
                        boundary-links
                        color="primary"
                        @update:model-value="loadUnits({ unit_page: $event })"
                    />
                </div>
            </div>
        </section>

        <UnitFormDialog v-model="isUnitDialogOpen" :unit="editedUnit" :create-url="urls.unit_create" />
    </StoreLayout>
</template>

<style scoped>
.settings {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(360px, 1fr));
    gap: 16px;
    align-items: start;
    margin-bottom: 16px;
}

.card {
    display: flex;
    flex-direction: column;
    gap: 12px;
    padding: 16px 18px;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
    background: var(--app-surface);
}

.card h2 {
    display: flex;
    align-items: center;
    gap: 6px;
    margin: 0;
    font-size: 16px;
}

.toggle-row {
    display: flex;
    align-items: center;
    gap: 6px;
}

.field__label {
    display: flex;
    align-items: center;
    gap: 6px;
}

.hint {
    margin: 0;
    color: var(--app-mute);
    font-size: 12.5px;
}

.field {
    display: flex;
    flex-direction: column;
    gap: 6px;
}

.qz-bar {
    display: flex;
    align-items: center;
    gap: 12px;
}

.qz-bar__ok {
    color: #2e7d32;
    font-size: 13px;
}

.qz-bar__fail {
    color: #c62828;
    font-size: 13px;
}

.field > span {
    color: var(--app-ink-soft);
    font-size: 13px;
}

.error {
    color: #be123c;
}

.save-hint {
    margin-bottom: 16px;
}

.units__head {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-start;
    justify-content: space-between;
    gap: 12px;
}

.units__search {
    max-width: 360px;
}

.units__sortable {
    cursor: pointer;
    user-select: none;
    white-space: nowrap;
}

.units__sort-icon {
    margin-left: 4px;
    vertical-align: -2px;
}

.units__pager {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
}

.units__pager-controls {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
}

.units__per-page {
    width: 170px;
}

.units__table-wrap {
    overflow-x: auto;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
}

.units__table {
    width: 100%;
    border-collapse: collapse;
}

.units__table th {
    padding: 10px 14px;
    border-bottom: 1px solid var(--app-line);
    color: var(--app-mute);
    font-size: 12px;
    font-weight: 600;
    text-align: left;
}

.units__table td {
    padding: 10px 14px;
    border-bottom: 1px solid var(--app-line);
    vertical-align: middle;
}

.units__table tr:last-child td {
    border-bottom: 0;
}

.units__actions {
    min-width: 92px;
    text-align: right;
    white-space: nowrap;
}

.units__empty {
    padding: 24px 14px !important;
    color: var(--app-mute);
    text-align: center;
}
</style>
