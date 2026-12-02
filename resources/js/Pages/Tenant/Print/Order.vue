<script setup>
import { Head } from '@inertiajs/vue3';
import OrderSheet from '../../../Components/OrderSheet.vue';
import PrintPage from '../../../Components/PrintPage.vue';
import { orderEscPosOf } from '../../../Composables/receiptEscPos';

const props = defineProps({
    order: { type: Object, required: true },
});

/** The slip as text, for QZ Tray; null for a roll whose width has no known columns, so the page is printed instead. */
const escposText = orderEscPosOf(props.order);
</script>

<template>
    <Head :title="`Inden ${order.number}`" />

    <PrintPage :paper-width="`${order.paper_width}mm`" printer-kind="receipt" :escpos-text="escposText">
        <OrderSheet :order="order" />
    </PrintPage>
</template>
