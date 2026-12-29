<script setup>
import { computed, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { postJson } from '../Composables/postJson';
import InfoTip from './InfoTip.vue';

const props = defineProps({
    modelValue: { type: Boolean, required: true },
    /** How many rows one file may hold. */
    maxRows: { type: Number, required: true },
    /** @type {{template: string, preview: string, store: string}} */
    urls: { type: Object, required: true },
});

const emit = defineEmits(['update:modelValue']);

/** @type {import('vue').Ref<File|null>} */
const file = ref(null);
/** What the server says the chosen file would do. @type {import('vue').Ref<object|null>} */
const preview = ref(null);
const error = ref(null);
const isPreviewing = ref(false);
const isImporting = ref(false);
/** Whether the items the store already has are updated from the file instead of skipped. */
const isUpdatingExisting = ref(false);

let previewRequest = 0;

/**
 * Asks the server what the file would do. An answer that arrives after another file was picked is dropped, so a slow
 * answer never shows over the file on screen.
 * @param {File} chosenFile
 */
async function loadPreview(chosenFile) {
    const requestNumber = ++previewRequest;

    isPreviewing.value = true;
    error.value = null;
    preview.value = null;

    try {
        const body = new FormData();

        body.append('file', chosenFile);
        body.append('update_existing', isUpdatingExisting.value ? '1' : '0');

        const result = await postJson(props.urls.preview, body);

        if (requestNumber === previewRequest) {
            preview.value = result;
        }
    } catch (previewError) {
        if (requestNumber === previewRequest) {
            error.value = previewError.message;
        }
    } finally {
        if (requestNumber === previewRequest) {
            isPreviewing.value = false;
        }
    }
}

watch(file, (chosenFile) => {
    if (chosenFile === null) {
        previewRequest++;
        preview.value = null;
        error.value = null;
        isPreviewing.value = false;

        return;
    }

    loadPreview(chosenFile);
});

/** The same file means something else once existing items are updated, so what it would do is worked out again. */
watch(isUpdatingExisting, () => {
    if (file.value !== null) {
        loadPreview(file.value);
    }
});

/** Every opening starts from a clean window, not from the file of the last time. */
watch(
    () => props.modelValue,
    (isOpen) => {
        if (isOpen) {
            file.value = null;
            isUpdatingExisting.value = false;
        }
    },
);

const workCount = computed(() => (preview.value?.ready_count ?? 0) + (preview.value?.update_count ?? 0));

const canImport = computed(() => workCount.value > 0 && !isImporting.value);

function runImport() {
    router.post(
        props.urls.store,
        { file: file.value, update_existing: isUpdatingExisting.value ? 1 : 0 },
        {
            forceFormData: true,
            preserveScroll: true,
            onStart: () => (isImporting.value = true),
            onFinish: () => (isImporting.value = false),
            onSuccess: () => emit('update:modelValue', false),
            onError: (errors) => (error.value = Object.values(errors)[0]),
        },
    );
}

const rowLimitFormat = new Intl.NumberFormat('id-ID');
</script>

<template>
    <q-dialog :model-value="modelValue" persistent @update:model-value="emit('update:modelValue', $event)">
        <q-card class="import">
            <q-card-section>
                <div class="import__title">Mass Insert Barang</div>
                <small class="import__hint">Satu baris = satu satuan. Maks {{ rowLimitFormat.format(maxRows) }} baris.</small>
            </q-card-section>

            <q-card-section class="import__body">
                <div class="import__pick">
                    <q-btn outline no-caps color="primary" icon="download" label="Unduh template" :href="urls.template" />
                    <q-file v-model="file" outlined dense clearable accept=".xlsx" label="File Excel (.xlsx)" class="import__file" :disable="isImporting">
                        <template #prepend><q-icon name="attach_file" /></template>
                    </q-file>
                </div>

                <div class="import__option">
                    <q-checkbox v-model="isUpdatingExisting" dense label="Perbarui barang yang sudah ada" :disable="isImporting" />
                    <InfoTip>
                        Tanpa ini, SKU yang sudah ada dilewati. Dengan ini, sel yang diisi dan berbeda mengubah nama, kategori, merek, barcode, stok min, status, serta Modal dan harga jual per satuan. Sel kosong tidak mengubah apa pun. Satuan, konversi, dan kolom Dijual tidak bisa diubah lewat Mass Insert.
                    </InfoTip>
                </div>

                <p v-if="isPreviewing" class="import__note"><q-spinner size="16px" class="q-mr-sm" />Memeriksa…</p>
                <p v-else-if="error" class="import__note import__note--bad">{{ error }}</p>

                <template v-else-if="preview">
                    <p class="import__summary">
                        <span class="chip chip--ok">{{ preview.ready_count }} siap</span>
                        <span v-if="preview.update_count > 0" class="chip chip--ok">{{ preview.update_count }} diperbarui</span>
                        <span v-if="preview.existing_count > 0" class="chip chip--off">{{ preview.existing_count }} sudah ada</span>
                        <span v-if="preview.invalid_count > 0" class="chip chip--bad">{{ preview.invalid_count }} bermasalah</span>
                    </p>

                    <p v-if="preview.new_categories.length > 0" class="import__note import__note--warn">
                        <q-icon name="warning" size="16px" /> Kategori baru: <b>{{ preview.new_categories.join(', ') }}</b>. Cek ejaan.
                    </p>
                    <p v-if="preview.new_brands.length > 0" class="import__note import__note--warn">
                        <q-icon name="warning" size="16px" /> Merek baru: <b>{{ preview.new_brands.join(', ') }}</b>. Cek ejaan.
                    </p>

                    <div v-if="preview.problems.length > 0" class="import__list">
                        <table class="import__table">
                            <thead>
                                <tr>
                                    <th>Baris</th>
                                    <th>SKU</th>
                                    <th>Masalah</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="(problem, index) in preview.problems" :key="index">
                                    <td>{{ problem.row }}</td>
                                    <td>{{ problem.sku || '—' }}</td>
                                    <td>{{ problem.message }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p v-if="preview.problems_count > preview.problems.length" class="import__note">
                        {{ preview.problems.length }} dari {{ preview.problems_count }} masalah ditampilkan.
                    </p>

                    <div v-if="preview.sample.length > 0" class="import__list">
                        <table class="import__table">
                            <thead>
                                <tr>
                                    <th>SKU</th>
                                    <th>Nama</th>
                                    <th>Kategori</th>
                                    <th>Satuan</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="item in preview.sample" :key="item.sku">
                                    <td>{{ item.sku }}</td>
                                    <td>{{ item.name }}</td>
                                    <td>{{ item.category }}</td>
                                    <td>{{ item.units }}</td>
                                </tr>
                            </tbody>
                        </table>
                        <p v-if="preview.ready_count > preview.sample.length" class="import__note">…dan {{ preview.ready_count - preview.sample.length }} barang lain.</p>
                    </div>

                    <div v-if="preview.update_sample.length > 0" class="import__list">
                        <table class="import__table">
                            <thead>
                                <tr>
                                    <th>SKU</th>
                                    <th>Nama</th>
                                    <th>Berubah</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="item in preview.update_sample" :key="item.sku">
                                    <td>{{ item.sku }}</td>
                                    <td>{{ item.name }}</td>
                                    <td>{{ item.changes }}</td>
                                </tr>
                            </tbody>
                        </table>
                        <p v-if="preview.update_count > preview.update_sample.length" class="import__note">…dan {{ preview.update_count - preview.update_sample.length }} barang lain.</p>
                    </div>
                </template>
            </q-card-section>

            <q-card-actions align="right">
                <q-btn flat no-caps label="Batal" :disable="isImporting" @click="emit('update:modelValue', false)" />
                <q-btn
                    color="primary"
                    unelevated
                    no-caps
                    :label="workCount > 0 ? `Simpan ${workCount} barang` : 'Simpan'"
                    :loading="isImporting"
                    :disable="!canImport"
                    @click="runImport"
                />
            </q-card-actions>
        </q-card>
    </q-dialog>
</template>

<style scoped>
.import {
    width: 760px;
    max-width: 96vw;
}

.import__title {
    font-size: 17px;
    font-weight: 700;
}

.import__hint {
    color: var(--app-mute);
}

.import__body {
    display: flex;
    flex-direction: column;
    gap: 12px;
    padding-top: 0;
}

.import__pick {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px;
}

.import__file {
    flex: 1 1 260px;
}

.import__option {
    display: flex;
    align-items: center;
    gap: 6px;
}

.import__summary {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    margin: 0;
}

.import__note {
    margin: 0;
    color: var(--app-mute);
    font-size: 12.5px;
}

.import__note--bad {
    color: #be123c;
}

.import__note--warn {
    color: #b45309;
}

.import__list {
    max-height: 220px;
    overflow: auto;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
}

.import__table {
    width: 100%;
    border-collapse: collapse;
    font-size: 12.5px;
}

.import__table th,
.import__table td {
    padding: 6px 10px;
    border-bottom: 1px solid var(--app-line);
    text-align: left;
}

.import__table th {
    position: sticky;
    top: 0;
    background: var(--app-surface);
    color: var(--app-mute);
    font-weight: 600;
}
</style>
