<script setup>
import { ref, watch } from 'vue';
import { router, usePage } from '@inertiajs/vue3';
import DateInput from './DateInput.vue';
import InfoTip from './InfoTip.vue';

const props = defineProps({
    /** The period on screen, `{from, to}` as `Y-m-d`, as the server made it. */
    period: { type: Object, required: true },
    /** Whether the period asked for was longer than the report allows and was cut back from its start. */
    isCutBack: { type: Boolean, default: false },
    /** The longest period the report gives, in days. */
    maxDays: { type: Number, required: true },
    /**
     * The address query to ask for when the period changes, given the new `from` and `to`. A report that keeps more than the period
     * in its address (a sort, a page size) returns that too, and sets the page numbers to undefined, so a new period starts at page 1.
     * @type {(from: string, to: string) => Record<string, unknown>}
     */
    queryFor: { type: Function, default: (from, to) => ({ from, to }) },
});

const page = usePage();

const from = ref(props.period.from);
const to = ref(props.period.to);

/**
 * Asks for the period typed. Skipped when it is the period on screen already, which is also what the server answers when it
 * swapped the dates or cut the period back and the fields were set to that answer.
 */
function applyPeriod() {
    if (from.value && to.value && (from.value !== props.period.from || to.value !== props.period.to)) {
        router.get(page.url.split('?')[0], props.queryFor(from.value, to.value), { preserveState: true, replace: true, preserveScroll: true });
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
</script>

<template>
    <div class="period">
        <DateInput v-model="from" label="Dari" outlined dense :error="!from" error-message="Wajib diisi" class="period__date" />
        <DateInput v-model="to" label="Sampai" outlined dense :error="!to" error-message="Wajib diisi" class="period__date" />
    </div>
    <p v-if="isCutBack" class="period__notice">Periode dipotong ke {{ maxDays }} hari terakhir. <InfoTip>Periode terlalu panjang. Pilih periode yang lebih pendek untuk melihat data yang lebih awal.</InfoTip></p>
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

.period__notice {
    margin: 0 0 14px;
    padding: 10px 12px;
    border-radius: 8px;
    background: #fff8e6;
    font-size: 13px;
}
</style>
