<script setup>
import { Head } from '@inertiajs/vue3';
import DeliveryNoteSheet from '../../../Components/DeliveryNoteSheet.vue';
import PrintPage from '../../../Components/PrintPage.vue';
import { deliveryNoteEscPOf } from '../../../Composables/deliveryNoteEscP';
import { deliveryNoteOf, requestNoteOf } from '../../../Composables/stockTransferNotes';

const props = defineProps({
    transfer: { type: Object, required: true },
    /** `request` (what the requester asked for) or `delivery` (what the giver sent). */
    kind: { type: String, required: true },
});

const isRequest = props.kind === 'request';
const note = isRequest ? requestNoteOf(props.transfer) : deliveryNoteOf(props.transfer);

/** The note as text for the form printer, which QZ Tray sends instead of the page. */
const escposText = deliveryNoteEscPOf(note);
</script>

<template>
    <Head :title="`${isRequest ? 'Permintaan' : 'Surat Jalan'} ${transfer.number}`" />

    <PrintPage paper-width="9.5in" printer-kind="delivery_note" :escpos-text="escposText">
        <DeliveryNoteSheet :note="note" />
    </PrintPage>
</template>
