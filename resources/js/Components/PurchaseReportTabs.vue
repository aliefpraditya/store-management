<script setup>
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { urlForRange } from '../Composables/reportRange';
import ReportTabs from './ReportTabs.vue';

defineProps({
    /** Which of the purchase reports the page is: `suppliers` or `receiving`. */
    current: { type: String, required: true },
});

const page = usePage();

/** A tab opens on the period the page is showing, so moving between tabs does not ask for the period again. */
const withPeriod = (href) => (page.props.period ? urlForRange(href, page.props.period.from, page.props.period.to) : href);

const tabs = computed(() => [
    { key: 'suppliers', label: 'Per supplier', icon: 'request_quote', href: withPeriod(page.props.store.purchase_report_url) },
    { key: 'receiving', label: 'Penerimaan', icon: 'move_to_inbox', href: withPeriod(page.props.store.purchase_receiving_report_url) },
]);
</script>

<template>
    <ReportTabs :tabs="tabs" :current="current" label="Laporan pembelian" />
</template>
