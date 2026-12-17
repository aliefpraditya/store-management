<script setup>
import { computed, ref } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import { useQuasar } from 'quasar';
import InfoTip from '../../../Components/InfoTip.vue';
import { dateTimeFormat } from '../../../Composables/dateTimeFormats';
import { formatRupiah } from '../../../Composables/useMoneyFormat';
import { visitUnlessNewTab } from '../../../Composables/useVisitLink';
import StoreLayout from '../../../Layouts/StoreLayout.vue';

const props = defineProps({
    /** The receipt number that was opened. */
    number: { type: String, required: true },
    /** Endpoint that answers `?q=` with `{ data: receipt[] }`, the receipts whose number contains it. */
    suggestions_url: { type: String, required: true },
    is_not_found: { type: Boolean, default: false },
    /** The receipt found, with its payments and what each can move to; null before a search or when nothing matched. */
    sale: { type: Object, default: null },
    /** The latest changes of the whole store, newest first. */
    recent: { type: Array, required: true },
});

const page = usePage();
const $q = useQuasar();

const suggestions = ref([]);
let latestSearchId = 0;

/** The receipt that is open, shown in the field once it is chosen. */
const openedReceipt = computed(() => (props.number === '' ? null : { number: props.number }));

/**
 * Looks receipts up as the number is typed; an answer that arrives after a newer search was started is dropped, so a
 * slow response cannot replace fresher suggestions.
 */
function suggestReceipts(typed, update, abort) {
    const term = typed.trim();

    if (term === '') {
        abort();

        return;
    }

    const searchId = ++latestSearchId;

    fetch(`${props.suggestions_url}?q=${encodeURIComponent(term)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
        .then((response) => {
            if (!response.ok) {
                throw new Error('Lookup failed');
            }

            return response.json();
        })
        .then(({ data }) => (searchId === latestSearchId ? update(() => (suggestions.value = data)) : abort()))
        .catch(() => {
            abort();
            $q.notify({ type: 'negative', position: 'top', message: 'Pencarian nota gagal. Periksa koneksi atau masuk ulang, lalu coba lagi.' });
        });
}

/** Opens the chosen receipt; clearing the field closes it. */
function openReceipt(receipt) {
    router.get(page.url.split('?')[0], { number: receipt?.number || undefined }, { preserveState: true, replace: true, preserveScroll: true });
}

const isDialogOpen = ref(false);
const target = ref(null);
const newMethod = ref(null);
const reason = ref('');
const isSaving = ref(false);

const methodToggleOptions = computed(() => (target.value?.options ?? []).map((option) => ({ label: option.label, value: option.value, disable: option.blocker !== null })));

const blockedOptions = computed(() => (target.value?.options ?? []).filter((option) => option.blocker !== null));

const isReady = computed(() => newMethod.value !== null && reason.value.trim() !== '');

/** The first method that can be chosen is preselected, so the common case (one wrong method) is a reason and a click. */
function openDialog(payment) {
    target.value = payment;
    newMethod.value = payment.options.find((option) => option.blocker === null)?.value ?? null;
    reason.value = '';
    isDialogOpen.value = true;
}

function submit() {
    router.post(props.sale.correct_url, { payment_id: target.value.id, method: newMethod.value, reason: reason.value.trim() }, {
        preserveScroll: true,
        onStart: () => (isSaving.value = true),
        onFinish: () => (isSaving.value = false),
        onSuccess: () => (isDialogOpen.value = false),
    });
}
</script>

<template>
    <StoreLayout title="Ganti Metode Bayar">
        <div class="search">
            <q-select
                :model-value="openedReceipt"
                :options="suggestions"
                option-label="number"
                option-value="number"
                label="Cari nomor nota"
                outlined
                dense
                clearable
                use-input
                hide-selected
                fill-input
                input-debounce="250"
                class="search__input"
                @filter="suggestReceipts"
                @update:model-value="openReceipt"
            >
                <template #prepend><q-icon name="search" /></template>
                <template #option="{ itemProps, opt }">
                    <q-item v-bind="itemProps">
                        <q-item-section>
                            <q-item-label>{{ opt.number }}</q-item-label>
                            <q-item-label caption>{{ [dateTimeFormat.format(new Date(opt.sold_at)), opt.cashier_name, opt.methods.join(', ')].join(' · ') }}</q-item-label>
                        </q-item-section>
                        <q-item-section side>
                            <q-item-label class="text-weight-medium">{{ formatRupiah(opt.total) }}</q-item-label>
                            <q-item-label v-if="opt.status !== 'completed'" caption class="text-negative">{{ opt.status_label }}</q-item-label>
                        </q-item-section>
                    </q-item>
                </template>
                <template #no-option>
                    <q-item><q-item-section class="text-grey">Ketik sebagian nomor nota</q-item-section></q-item>
                </template>
            </q-select>
            <InfoTip>Untuk nota yang salah memilih metode bayar di kasir (misalnya Transfer padahal QRIS). Hanya metodenya yang berubah; jumlah bayar, total nota, dan stok tetap. Setiap perubahan tercatat dengan alasan dan nama Anda. Cukup ketik sebagian nomor, lalu pilih notanya.</InfoTip>
        </div>

        <p v-if="is_not_found" class="notice notice--bad">Nota {{ number }} tidak ditemukan. Cek nomornya, termasuk awalan toko.</p>

        <article v-if="sale" class="card">
            <header class="card__head">
                <div>
                    <h2 class="card__title">{{ sale.number }}</h2>
                    <small class="card__sub">
                        {{ dateTimeFormat.format(new Date(sale.sold_at)) }} · {{ sale.cashier_name }} · {{ sale.customer_name ?? 'Umum' }}
                    </small>
                    <small class="card__sub">{{ sale.shift_label }}</small>
                </div>
                <div class="card__side">
                    <b class="card__total">{{ formatRupiah(sale.total) }}</b>
                    <span class="chip" :class="sale.status === 'completed' ? 'chip--ok' : 'chip--bad'">{{ sale.status_label }}</span>
                    <a v-if="sale.show_url" :href="sale.show_url" class="card__link" @click="visitUnlessNewTab($event, sale.show_url)">Lihat nota</a>
                </div>
            </header>

            <p v-if="sale.blocker" class="notice notice--bad">{{ sale.blocker }}</p>

            <table class="payments">
                <thead>
                    <tr>
                        <th>Metode</th>
                        <th class="payments__right">Jumlah</th>
                        <th>Referensi</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="payment in sale.payments" :key="payment.id">
                        <td><b>{{ payment.method_label }}</b></td>
                        <td class="payments__right">{{ formatRupiah(payment.amount) }}</td>
                        <td>{{ payment.reference ?? '—' }}</td>
                        <td class="payments__right">
                            <q-btn outline no-caps dense color="primary" icon="swap_horiz" label="Ganti" :disable="sale.blocker !== null || payment.options.every((option) => option.blocker !== null)" @click="openDialog(payment)">
                                <q-tooltip v-if="sale.blocker === null && payment.options.every((option) => option.blocker !== null)">{{ payment.options[0].blocker }}</q-tooltip>
                            </q-btn>
                        </td>
                    </tr>
                </tbody>
            </table>

            <section v-if="sale.history.length > 0" class="history">
                <h3 class="history__title">Perubahan pada nota ini</h3>
                <p v-for="row in sale.history" :key="row.id" class="history__row">
                    {{ dateTimeFormat.format(new Date(row.corrected_at)) }} · {{ row.from_label }} → <b>{{ row.to_label }}</b> ({{ formatRupiah(row.amount) }}) oleh {{ row.corrected_by_name }}: {{ row.reason }}
                </p>
            </section>
        </article>

        <section class="recent">
            <h3 class="recent__title">Perubahan terakhir di toko ini</h3>
            <p v-if="recent.length === 0" class="recent__empty">Belum ada.</p>
            <table v-else class="payments">
                <thead>
                    <tr>
                        <th>Waktu</th>
                        <th>Nota</th>
                        <th>Perubahan</th>
                        <th class="payments__right">Jumlah</th>
                        <th>Oleh</th>
                        <th>Alasan</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in recent" :key="row.id">
                        <td>{{ dateTimeFormat.format(new Date(row.corrected_at)) }}</td>
                        <td><b>{{ row.sale_number }}</b></td>
                        <td>{{ row.from_label }} → <b>{{ row.to_label }}</b></td>
                        <td class="payments__right">{{ formatRupiah(row.amount) }}</td>
                        <td>{{ row.corrected_by_name }}</td>
                        <td>{{ row.reason }}</td>
                    </tr>
                </tbody>
            </table>
        </section>

        <q-dialog v-model="isDialogOpen" persistent>
            <q-card v-if="target" class="dialog">
                <q-card-section>
                    <div class="dialog__title">Ganti metode bayar {{ sale.number }}</div>
                    <small class="dialog__hint">{{ target.method_label }} {{ formatRupiah(target.amount) }} diganti menjadi:</small>
                </q-card-section>

                <q-card-section class="dialog__fields">
                    <q-btn-toggle v-model="newMethod" :options="methodToggleOptions" no-caps unelevated toggle-color="primary" color="white" text-color="grey-8" spread />
                    <p v-for="option in blockedOptions" :key="option.value" class="dialog__blocked"><b>{{ option.label }}</b> tidak bisa: {{ option.blocker }}</p>
                    <q-input v-model="reason" outlined dense maxlength="255" label="Alasan" placeholder="Contoh: kasir salah pilih Transfer, pelanggan bayar QRIS" />
                </q-card-section>

                <q-card-actions align="right">
                    <q-btn flat no-caps label="Kembali" :disable="isSaving" @click="isDialogOpen = false" />
                    <q-btn color="primary" unelevated no-caps label="Ganti Metode" :loading="isSaving" :disable="!isReady" @click="submit" />
                </q-card-actions>
            </q-card>
        </q-dialog>
    </StoreLayout>
</template>

<style scoped>
.search {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: 14px;
}

.search__input {
    flex: 0 1 360px;
}

.notice {
    margin: 0 0 14px;
    padding: 10px 14px;
    border-radius: 10px;
    font-size: 13.5px;
}

.notice--bad {
    background: var(--app-brand-soft);
    color: #9b1c1c;
}

.card {
    max-width: 760px;
    margin-bottom: 22px;
    padding: 20px;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
    background: var(--app-surface);
}

.card__head {
    display: flex;
    flex-wrap: wrap;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 14px;
}

.card__title {
    margin: 0 0 4px;
    font-size: 20px;
}

.card__sub {
    display: block;
    color: var(--app-mute);
}

.card__side {
    display: flex;
    flex-direction: column;
    align-items: flex-end;
    gap: 4px;
}

.card__total {
    font-size: 20px;
}

.card__link {
    font-size: 12.5px;
}

.payments {
    width: 100%;
    border-collapse: collapse;
}

.payments th {
    padding: 10px 12px;
    border-bottom: 1px solid var(--app-line);
    color: var(--app-mute);
    font-size: 12px;
    font-weight: 600;
    text-align: left;
    white-space: nowrap;
}

.payments td {
    padding: 10px 12px;
    border-bottom: 1px solid var(--app-line);
    vertical-align: middle;
}

.payments tr:last-child td {
    border-bottom: 0;
}

.payments .payments__right {
    text-align: right;
    white-space: nowrap;
}

.history {
    margin-top: 16px;
    padding-top: 14px;
    border-top: 1px solid var(--app-line);
}

.history__title,
.recent__title {
    margin: 0 0 8px;
    font-size: 14px;
}

.history__row {
    margin: 0 0 4px;
    color: var(--app-ink-soft);
    font-size: 13px;
}

.recent {
    max-width: 980px;
}

.recent__empty {
    color: var(--app-mute);
}

.recent .payments {
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
    background: var(--app-surface);
}

.dialog {
    width: 460px;
    max-width: 94vw;
}

.dialog__title {
    font-size: 17px;
    font-weight: 700;
}

.dialog__hint {
    color: var(--app-mute);
}

.dialog__fields {
    display: flex;
    flex-direction: column;
    gap: 12px;
}

.dialog__blocked {
    margin: 0;
    color: #9b1c1c;
    font-size: 12.5px;
}
</style>
