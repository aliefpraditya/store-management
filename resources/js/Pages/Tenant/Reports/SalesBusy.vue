<script setup>
import { computed, ref } from 'vue';
import { Deferred } from '@inertiajs/vue3';
import HourHeatmap from '../../../Components/HourHeatmap.vue';
import InfoTip from '../../../Components/InfoTip.vue';
import ReportPeriodBar from '../../../Components/ReportPeriodBar.vue';
import SalesReportTabs from '../../../Components/SalesReportTabs.vue';
import { formatRupiah } from '../../../Composables/useMoneyFormat';
import StoreLayout from '../../../Layouts/StoreLayout.vue';

/**
 * `busy` is a deferred prop: the page shows at once and the charts fill in when the server has them, so it is undefined
 * until then and only read inside a `<Deferred>` that waits for it.
 */
const props = defineProps({
    period: { type: Object, required: true },
    busy: { type: Object, default: undefined },
    /** Whether the period asked for was longer than the report allows and was cut back from its start. */
    is_period_cut_back: { type: Boolean, required: true },
    max_days: { type: Number, required: true },
});

/** What the charts measure: how many receipts there are, which is where the page starts, or what they came to. */
const metric = ref('receipts');

const metricOptions = [
    { label: 'Jumlah nota', value: 'receipts' },
    { label: 'Penjualan kotor', value: 'sales' },
];

const WEEKDAYS = [
    { number: 1, full: 'Senin', short: 'Sen' },
    { number: 2, full: 'Selasa', short: 'Sel' },
    { number: 3, full: 'Rabu', short: 'Rab' },
    { number: 4, full: 'Kamis', short: 'Kam' },
    { number: 5, full: 'Jumat', short: 'Jum' },
    { number: 6, full: 'Sabtu', short: 'Sab' },
    { number: 7, full: 'Minggu', short: 'Min' },
];

const weekdayRows = WEEKDAYS.map((weekday) => ({ key: weekday.number, label: weekday.full }));

const pad = (hour) => String(hour).padStart(2, '0');
const hourSpan = (hour) => `${pad(hour)}.00–${pad(hour)}.59`;
const formatNumber = (value) => Number(value).toLocaleString('id-ID', { maximumFractionDigits: 1 });

const perDayKey = computed(() => (metric.value === 'sales' ? 'sales_per_day' : 'receipts_per_day'));

/** Writes an average per trading day as the chosen measure. */
const formatAverage = (value) => (metric.value === 'sales' ? formatRupiah(value) : `${formatNumber(value)} nota`);

const valueOf = (figures) => Number(figures[perDayKey.value]);

/**
 * What the dialog on hover says of a bucket: both averages whichever the chart shows, and the totals and days behind them.
 * @param {string} title
 * @param {{receipts: number, sales: string, days: number, receipts_per_day: string, sales_per_day: string}} figures
 * @param {string} weekdayName The weekday the figures are of, or empty when they are of every day, as the day rows name them.
 */
const detailsOf = (title, figures, weekdayName) => {
    const days = weekdayName === '' ? 'Hari' : `Hari ${weekdayName}`;

    return {
        title,
        rows: [
            { label: 'Nota per hari', value: `${formatNumber(figures.receipts_per_day)} nota` },
            { label: 'Penjualan kotor per hari', value: formatRupiah(figures.sales_per_day) },
            { label: 'Total nota', value: `${figures.receipts} nota` },
            { label: 'Total penjualan kotor', value: formatRupiah(figures.sales) },
            { label: `${days} ada nota`, value: `${figures.days} hari` },
            { label: `${days} tanpa nota`, value: `${figures.days_without_receipts} hari` },
        ],
    };
};

/** The hours the chart covers: from the first hour that had a receipt to the last, the quiet ones between included. */
const hourRange = computed(() => {
    const busyHours = (props.busy?.hours ?? []).filter((hour) => hour.receipts > 0).map((hour) => hour.hour);

    return busyHours.length === 0 ? [] : Array.from({ length: Math.max(...busyHours) - Math.min(...busyHours) + 1 }, (unused, index) => Math.min(...busyHours) + index);
});

const heatmapCells = computed(() =>
    (props.busy?.cells ?? []).map((cell) => ({
        row: cell.weekday,
        hour: cell.hour,
        value: valueOf(cell),
        details: detailsOf(`${WEEKDAYS[cell.weekday - 1].full} ${hourSpan(cell.hour)}`, cell, WEEKDAYS[cell.weekday - 1].full),
    })),
);

/** The one with the biggest value, the first of them when they tie; `null` when there is nothing. */
const peakOf = (entries, valueFor) => entries.reduce((peak, entry) => (valueFor(entry) > (peak === null ? 0 : valueFor(peak)) ? entry : peak), null);

const busiestHour = computed(() => peakOf(props.busy?.hours ?? [], valueOf));
const busiestWeekday = computed(() => peakOf(props.busy?.weekdays ?? [], valueOf));
const busiestSlot = computed(() => peakOf(props.busy?.cells ?? [], valueOf));
</script>

<template>
    <StoreLayout title="Laporan Penjualan">
        <SalesReportTabs current="busy" />

        <ReportPeriodBar :period="period" :is-cut-back="is_period_cut_back" :max-days="max_days" />

        <section class="measure">
            <small>Keramaian berdasarkan <InfoTip>Angka adalah rata-rata per hari yang ada nota, bukan jumlah seluruh periode, supaya hari yang kebetulan lebih sering muncul tidak mengubah perbandingan. Hari tanpa nota tidak ikut dirata-rata. Penjualan kotor adalah total nota sebelum retur; nota void tidak dihitung.</InfoTip></small>
            <q-btn-toggle v-model="metric" :options="metricOptions" no-caps unelevated toggle-color="primary" color="grey-3" text-color="grey-8" />
        </section>

        <Deferred data="busy">
            <template #fallback>
                <div class="kpis">
                    <q-skeleton v-for="placeholder in 4" :key="placeholder" height="86px" />
                </div>
                <q-skeleton height="260px" class="skeleton-card" />
            </template>

            <p v-if="busy.receipts === 0" class="card empty">Tidak ada nota pada periode ini.</p>
            <template v-else>
                <div class="kpis">
                    <div class="kpi">
                        <small>Jam tersibuk</small>
                        <b>{{ busiestHour ? hourSpan(busiestHour.hour) : '-' }}</b>
                        <em v-if="busiestHour">rata-rata {{ formatAverage(valueOf(busiestHour)) }}</em>
                    </div>
                    <div class="kpi">
                        <small>Hari tersibuk</small>
                        <b>{{ busiestWeekday ? WEEKDAYS[busiestWeekday.weekday - 1].full : '-' }}</b>
                        <em v-if="busiestWeekday">rata-rata {{ formatAverage(valueOf(busiestWeekday)) }}</em>
                    </div>
                    <div class="kpi">
                        <small>Waktu tersibuk</small>
                        <b>{{ busiestSlot ? `${WEEKDAYS[busiestSlot.weekday - 1].full} ${hourSpan(busiestSlot.hour)}` : '-' }}</b>
                        <em v-if="busiestSlot">rata-rata {{ formatAverage(valueOf(busiestSlot)) }}</em>
                    </div>
                    <div class="kpi">
                        <small>Hari ada nota <InfoTip>Hari tanpa nota bisa libur atau tidak ada yang laku, keduanya tidak bisa dibedakan dari data. Hari ini tidak dihitung selagi belum ada nota.</InfoTip></small>
                        <b>{{ busy.days }}</b>
                        <em>{{ busy.receipts }} nota, {{ formatRupiah(busy.sales) }}</em>
                        <em>{{ busy.days_without_receipts }} hari tanpa nota</em>
                    </div>
                </div>

                <section class="card">
                    <h2>Jam dan hari <InfoTip>Jam adalah saat nota dibuat; hari adalah hari buku nota, jadi nota yang dibuat lewat tengah malam dalam shift yang dibuka kemarin masuk ke hari kemarin.</InfoTip></h2>
                    <HourHeatmap :rows="weekdayRows" :hours="hourRange" :cells="heatmapCells" :format-value="formatAverage" label="Keramaian per jam dan hari" />
                    <p class="note">Makin gelap makin ramai. Arahkan kursor ke kotak untuk melihat rinciannya.</p>
                </section>
            </template>
        </Deferred>
    </StoreLayout>
</template>

<style scoped>
.measure {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    margin-bottom: 16px;
    padding: 10px 16px;
    border: 1px solid var(--app-line);
    border-left: 5px solid var(--q-primary);
    border-radius: var(--app-radius);
    background: var(--app-surface);
}

.measure small {
    color: var(--app-mute);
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

.card.empty {
    color: var(--app-mute);
}

.skeleton-card {
    margin-bottom: 16px;
}

.note {
    margin: 10px 0 0;
    color: var(--app-mute);
    font-size: 12px;
}

</style>
