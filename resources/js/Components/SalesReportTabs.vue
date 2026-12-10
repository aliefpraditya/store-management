<script setup>
import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { urlForRange } from '../Composables/reportRange';
import ReportTabs from './ReportTabs.vue';

defineProps({
    /** Which of the sales report's tabs the page is: `summary`, `receipts`, `products`, `busy`, `returns`, `net-profit` or `cash-differences`. */
    current: { type: String, required: true },
});

const page = usePage();

/** A tab opens on the period the page is showing, so moving between tabs does not ask for the period again. */
const withPeriod = (href) => (page.props.period ? urlForRange(href, page.props.period.from, page.props.period.to) : href);

/** The expense list is the page of the Pengeluaran menu, so its tab is only for those who may open it. */
const canOpenExpenses = computed(() => page.props.auth.permissions.includes('expenses.manage'));

const tabs = computed(() => [
    { key: 'summary', label: 'Ringkasan', icon: 'pie_chart', href: withPeriod(page.props.store.reports_url) },
    { key: 'receipts', label: 'Daftar nota', icon: 'receipt_long', href: withPeriod(page.props.store.sales_receipts_url) },
    ...(canOpenExpenses.value ? [{ key: 'expenses', label: 'Pengeluaran', icon: 'remove_circle_outline', href: withPeriod(page.props.store.expenses_url) }] : []),
    { key: 'products', label: 'Barang & kategori', icon: 'category', href: withPeriod(page.props.store.sales_products_url) },
    { key: 'busy', label: 'Jam & hari ramai', icon: 'schedule', href: withPeriod(page.props.store.sales_busy_url) },
    { key: 'returns', label: 'Retur & void', icon: 'assignment_return', href: withPeriod(page.props.store.sales_returns_url) },
    { key: 'net-profit', label: 'Laba bersih', icon: 'savings', href: withPeriod(page.props.store.sales_net_profit_url) },
    { key: 'cash-differences', label: 'Selisih kas', icon: 'balance', href: withPeriod(page.props.store.sales_cash_differences_url) },
]);
</script>

<template>
    <ReportTabs :tabs="tabs" :current="current" label="Laporan penjualan" />
</template>
