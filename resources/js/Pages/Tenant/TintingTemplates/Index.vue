<script setup>
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { useQuasar } from 'quasar';
import TintingTemplateDialog from '../../../Components/TintingTemplateDialog.vue';
import { formatRupiah } from '../../../Composables/useMoneyFormat';
import { formatQuantity } from '../../../Composables/useQuantityFormat';
import StoreLayout from '../../../Layouts/StoreLayout.vue';

const props = defineProps({
    /** Every saved mix with how often it was sold, the ones never sold (or sold longest ago) first. */
    templates: { type: Array, required: true },
    /** Where the window that changes a mix looks items up. */
    products_url: { type: String, required: true },
});

const $q = useQuasar();

const search = ref('');
const isEditOpen = ref(false);
const editedTemplate = ref(null);

function openEdit(template) {
    editedTemplate.value = template;
    isEditOpen.value = true;
}

const dateFormat = new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium' });

const shownTemplates = computed(() => {
    const term = search.value.trim().toLowerCase();

    return term === '' ? props.templates : props.templates.filter((template) => `${template.color_code} ${template.color_name} ${template.base.name}`.toLowerCase().includes(term));
});

const neverSoldCount = computed(() => props.templates.filter((template) => template.sold_count === 0).length);

const colorantsText = (template) => template.components.map((component) => `${component.name} ${formatQuantity(component.quantity)} ${component.unit}`).join(', ');

/** Deleting a template never touches a receipt: it only takes the mix off the list the till offers. */
function confirmDelete(template) {
    $q.dialog({
        title: `Hapus template ${template.color_code} ${template.color_name}?`,
        message: template.sold_count > 0 ? `Warna ini sudah terjual ${template.sold_count} kaleng. Nota yang sudah ada tidak berubah; kasir hanya tidak bisa memilih campuran ini lagi.` : 'Campuran ini belum pernah terjual. Kasir tidak bisa memilihnya lagi.',
        cancel: { label: 'Batal', flat: true, noCaps: true },
        ok: { label: 'Hapus', color: 'negative', unelevated: true, noCaps: true },
        persistent: true,
    }).onOk(() => router.delete(template.delete_url, { preserveScroll: true }));
}
</script>

<template>
    <StoreLayout title="Template Tinting">
        <div class="head">
            <q-input v-model="search" outlined dense clearable placeholder="Cari kode, nama warna, atau base" class="head__search">
                <template #prepend><q-icon name="search" /></template>
            </q-input>
            <span class="head__count">{{ templates.length }} template<template v-if="neverSoldCount > 0"> · {{ neverSoldCount }} belum pernah terjual</template></span>
        </div>

        <div class="templates">
            <table class="templates__table">
                <thead>
                    <tr>
                        <th>Warna</th>
                        <th>Base</th>
                        <th>Pewarna</th>
                        <th class="templates__right">Harga terakhir</th>
                        <th class="templates__right">Terjual</th>
                        <th>Terakhir terjual</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-if="shownTemplates.length === 0">
                        <td colspan="7" class="templates__empty">{{ templates.length === 0 ? 'Belum ada template. Template dibuat dari jendela Tinting di kasir.' : 'Tidak ada template yang cocok.' }}</td>
                    </tr>
                    <tr v-for="template in shownTemplates" :key="template.id">
                        <td>
                            <b>{{ template.color_code }}</b>
                            <small class="templates__muted">{{ template.color_name }}</small>
                        </td>
                        <td>
                            {{ template.base.name }}
                            <small class="templates__muted">{{ formatQuantity(template.base.quantity) }} {{ template.base.unit }}</small>
                        </td>
                        <td class="templates__colorants">{{ colorantsText(template) || '—' }}</td>
                        <td class="templates__right">{{ template.last_price === null ? '—' : formatRupiah(template.last_price) }}</td>
                        <td class="templates__right">
                            <span v-if="template.sold_count === 0" class="chip chip--warn">Belum pernah</span>
                            <template v-else>{{ template.sold_count }} kaleng</template>
                        </td>
                        <td>{{ template.last_sold_at ? dateFormat.format(new Date(template.last_sold_at)) : '—' }}</td>
                        <td class="templates__right">
                            <q-btn flat round dense icon="edit" :aria-label="`Ubah template ${template.color_code} ${template.color_name}`" @click="openEdit(template)">
                                <q-tooltip>Ubah</q-tooltip>
                            </q-btn>
                            <q-btn flat round dense icon="delete_outline" color="negative" :aria-label="`Hapus template ${template.color_code} ${template.color_name}`" @click="confirmDelete(template)">
                                <q-tooltip>Hapus</q-tooltip>
                            </q-btn>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p class="templates__note">Terjual dihitung dari nota selesai dengan kode warna, base, dan ukuran yang sama. Mulai dari yang belum pernah terjual, lalu yang paling lama tidak terjual.</p>

        <TintingTemplateDialog v-model="isEditOpen" :template="editedTemplate" :products-url="products_url" />
    </StoreLayout>
</template>

<style scoped>
.head {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px 16px;
    margin-bottom: 12px;
}

.head__search {
    flex: 1 1 280px;
    max-width: 420px;
}

.head__count {
    color: var(--app-ink-soft);
    font-size: 13px;
}

.templates {
    overflow-x: auto;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
    background: var(--app-surface);
}

.templates__table {
    width: 100%;
    border-collapse: collapse;
}

.templates__table th {
    padding: 12px 16px;
    border-bottom: 1px solid var(--app-line);
    color: var(--app-mute);
    font-size: 12px;
    font-weight: 600;
    text-align: left;
    white-space: nowrap;
}

.templates__table td {
    padding: 11px 16px;
    border-bottom: 1px solid var(--app-line);
    vertical-align: middle;
}

.templates__table tr:last-child td {
    border-bottom: 0;
}

.templates__table .templates__right {
    text-align: right;
    white-space: nowrap;
}

.templates__muted {
    display: block;
    color: var(--app-mute);
}

.templates__colorants {
    max-width: 320px;
    color: var(--app-ink-soft);
    font-size: 13px;
}

.templates__empty {
    color: var(--app-mute);
    text-align: center;
}

.templates__note {
    margin: 12px 0 0;
    color: var(--app-mute);
    font-size: 12px;
}
</style>
