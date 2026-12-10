<script setup>
import { ref, watch } from 'vue';
import { Deferred, router, usePage } from '@inertiajs/vue3';
import DateInput from '../../../Components/DateInput.vue';
import InfoTip from '../../../Components/InfoTip.vue';
import SalesReportTabs from '../../../Components/SalesReportTabs.vue';
import { formatRupiah } from '../../../Composables/useMoneyFormat';
import StoreLayout from '../../../Layouts/StoreLayout.vue';

/**
 * `summary` and `shifts` are deferred props in one group: the page shows at once and they fill in when the server has them, so
 * they are undefined until then and only read inside a `<Deferred>` that waits for them.
 */
const props = defineProps({
    period: { type: Object, required: true },
    summary: { type: Object, default: undefined },
    shifts: { type: Object, default: undefined },
    /** Whether the period asked for was longer than the report allows and was cut back from its start. */
    is_period_cut_back: { type: Boolean, required: true },
    max_days: { type: Number, required: true },
});

const page = usePage();

const from = ref(props.period.from);
const to = ref(props.period.to);

const dateFormat = new Intl.DateTimeFormat('id-ID', { dateStyle: 'medium' });

/** The day of a shift as people read it, from the `Y-m-d` the server sends. */
const formatDay = (isoDay) => dateFormat.format(new Date(`${isoDay}T00:00:00`));

/** A difference with its sign, so cash missing and cash found read apart: "−Rp 5.000" and "+Rp 5.000". */
const formatDifference = (amount) => `${Number(amount) > 0 ? '+' : Number(amount) < 0 ? '−' : ''}${formatRupiah(Math.abs(Number(amount)))}`;

/**
 * Asks for the period typed. Skipped when it is the period on screen already, which is also what the server answers when it
 * swapped the dates or cut the period back and the fields were set to that answer.
 */
function applyPeriod() {
    if (from.value && to.value && (from.value !== props.period.from || to.value !== props.period.to)) {
        router.get(page.url.split('?')[0], { from: from.value, to: to.value }, { preserveState: true, replace: true, preserveScroll: true });
    }
}

watch([from, to], applyPeriod);

watch(
    () => [props.period.from, props.period.to],
    ([periodFrom, periodTo]) => {
        from.value = periodFrom;
        to.value = periodTo;
    },
);

/** Turning the list of shifts asks the server for that list only, so the figures above it are not worked out again. */
const showShiftsPage = (shiftsPage) =>
    router.get(page.url.split('?')[0], { from: props.period.from, to: props.period.to, shifts_page: shiftsPage }, { only: ['shifts'], preserveState: true, replace: true, preserveScroll: true });

const STATUS_COLORS = { pending_approval: 'warning', approved: 'grey-6', rejected: 'negative', none: 'grey-6' };
</script>

<template>
    <StoreLayout title="Laporan Penjualan">
        <SalesReportTabs current="cash-differences" />

        <div class="period">
            <DateInput v-model="from" label="Dari" outlined dense :error="!from" error-message="Wajib diisi" class="period__date" />
            <DateInput v-model="to" label="Sampai" outlined dense :error="!to" error-message="Wajib diisi" class="period__date" />
        </div>
        <p v-if="is_period_cut_back" class="notice">Periode terlalu panjang, jadi laporan hanya memuat {{ max_days }} hari terakhir sampai tanggal akhir. Pilih periode yang lebih pendek untuk melihat yang lebih awal.</p>

        <Deferred :data="['summary', 'shifts']">
            <template #fallback>
                <div class="kpis">
                    <q-skeleton v-for="placeholder in 4" :key="placeholder" height="86px" />
                </div>
                <q-skeleton height="200px" class="skeleton-card" />
            </template>

            <p v-if="summary.shift_count === 0" class="card empty">Belum ada shift yang dihitung pada periode ini.</p>
            <template v-else>
                <div class="kpis">
                    <div class="kpi">
                        <small>Shift dihitung</small>
                        <b>{{ summary.shift_count }}</b>
                        <em>{{ summary.difference_count }} ada selisih</em>
                    </div>
                    <div class="kpi" :class="{ 'kpi--loss': Number(summary.shortage_total) > 0 }">
                        <small>Kas kurang <InfoTip>Selisih kas dihitung dari uang yang dihitung kasir dikurangi uang yang seharusnya ada di laci. Kurang dan lebih dijumlahkan terpisah supaya kekurangan di satu shift tidak tertutup kelebihan di shift lain.</InfoTip></small>
                        <b>{{ formatRupiah(summary.shortage_total) }}</b>
                    </div>
                    <div class="kpi">
                        <small>Kas lebih</small>
                        <b>{{ formatRupiah(summary.surplus_total) }}</b>
                        <em>bersih {{ formatDifference(summary.net_difference) }}</em>
                    </div>
                    <div class="kpi">
                        <small>Menunggu keputusan <InfoTip>Selisih yang belum disetujui atau ditolak admin di Rekap Shift.</InfoTip></small>
                        <b>{{ summary.pending_count }}</b>
                        <em>shift</em>
                    </div>
                </div>

                <section class="card">
                    <h2>Per kasir <small>(kas kurang terbanyak dulu)</small></h2>
                    <div class="table-scroll">
                        <table class="table">
                            <thead>
                                <tr>
                                    <th>Kasir</th>
                                    <th class="table__right">Shift</th>
                                    <th class="table__right">Ada selisih</th>
                                    <th class="table__right">Kurang</th>
                                    <th class="table__right">Lebih</th>
                                    <th class="table__right">Bersih</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="cashier in summary.cashiers" :key="cashier.cashier_id">
                                    <td>{{ cashier.cashier_name }}</td>
                                    <td class="table__right">{{ cashier.shift_count }}</td>
                                    <td class="table__right">{{ cashier.difference_count }}</td>
                                    <td class="table__right" :class="{ table__loss: Number(cashier.shortage_total) > 0 }">{{ formatRupiah(cashier.shortage_total) }}</td>
                                    <td class="table__right">{{ formatRupiah(cashier.surplus_total) }}</td>
                                    <td class="table__right"><b>{{ formatDifference(cashier.net_difference) }}</b></td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <section class="card">
                    <h2>Shift yang selisih <small>(terbaru dulu)</small></h2>
                    <p v-if="shifts.total === 0" class="empty">Tidak ada shift yang selisih pada periode ini.</p>
                    <template v-else>
                        <div class="table-scroll">
                            <table class="table">
                                <thead>
                                    <tr>
                                        <th>Shift</th>
                                        <th>Kasir</th>
                                        <th class="table__right">Seharusnya</th>
                                        <th class="table__right">Dihitung</th>
                                        <th class="table__right">Selisih</th>
                                        <th>Keputusan</th>
                                        <th>Catatan</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <tr v-for="shift in shifts.data" :key="shift.id">
                                        <td>
                                            <b>{{ shift.label }}</b>
                                            <div class="table__muted">{{ formatDay(shift.business_date) }}<template v-if="shift.register_name"> · {{ shift.register_name }}</template></div>
                                        </td>
                                        <td>{{ shift.cashier_name }}</td>
                                        <td class="table__right">{{ formatRupiah(shift.expected_cash) }}</td>
                                        <td class="table__right">{{ formatRupiah(shift.counted_cash) }}</td>
                                        <td class="table__right" :class="{ table__loss: Number(shift.cash_difference) < 0 }"><b>{{ formatDifference(shift.cash_difference) }}</b></td>
                                        <td><q-badge :color="STATUS_COLORS[shift.difference_status]" :label="shift.difference_status_label" /></td>
                                        <td class="table__note">{{ shift.closing_note }}</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                        <div class="pager">
                            <span class="pager__range">{{ shifts.from }}–{{ shifts.to }} dari {{ shifts.total }} shift</span>
                            <q-pagination v-if="shifts.last_page > 1" :model-value="shifts.current_page" :max="shifts.last_page" :max-pages="7" direction-links boundary-links color="primary" @update:model-value="showShiftsPage" />
                        </div>
                    </template>
                </section>
            </template>
        </Deferred>
    </StoreLayout>
</template>

<style scoped>
.period {
    display: flex;
    flex-wrap: wrap;
    gap: 10px;
    margin-bottom: 14px;
}

.period__date {
    width: 170px;
}

.notice {
    margin: 0 0 14px;
    padding: 10px 12px;
    border-radius: 8px;
    background: #fff8e6;
    font-size: 13px;
}

.kpis {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
    gap: 12px;
    margin-bottom: 16px;
}

.kpi {
    padding: 14px 16px;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
    background: var(--app-surface);
}

.kpi small,
.kpi b,
.kpi em {
    display: block;
}

.kpi small {
    color: var(--app-mute);
    font-size: 12px;
}

.kpi b {
    font-size: 20px;
}

.kpi em {
    color: var(--app-mute);
    font-size: 12px;
    font-style: normal;
}

.kpi--loss {
    border-color: var(--q-negative);
}

.kpi--loss b {
    color: var(--q-negative);
}

.card {
    margin-bottom: 16px;
    padding: 16px 18px;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
    background: var(--app-surface);
}

.card h2 {
    margin: 0 0 12px;
    font-size: 15px;
}

.card h2 small {
    color: var(--app-mute);
    font-weight: 400;
}

.card.empty,
.empty {
    margin: 0;
    color: var(--app-mute);
}

.card.empty {
    margin-bottom: 16px;
}

.skeleton-card {
    margin-bottom: 16px;
}

.table-scroll {
    overflow-x: auto;
}

.table {
    width: 100%;
    border-collapse: collapse;
}

.table th {
    padding: 8px 6px;
    border-bottom: 1px solid var(--app-line);
    color: var(--app-mute);
    font-size: 12px;
    font-weight: 600;
    text-align: left;
    white-space: nowrap;
}

.table td {
    padding: 8px 6px;
    border-bottom: 1px solid var(--app-line);
}

.table .table__right {
    text-align: right;
    white-space: nowrap;
}

.table .table__loss {
    color: var(--q-negative);
}

.table__muted {
    color: var(--app-mute);
    font-size: 12px;
}

.table__note {
    max-width: 260px;
    color: var(--app-mute);
    font-size: 12px;
}

.pager {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    margin-top: 14px;
}

.pager__range {
    color: var(--app-mute);
    font-size: 12px;
}
</style>