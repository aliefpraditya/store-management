<script setup>
defineEmits(['close']);
</script>

<template>
    <q-btn flat round dense icon="close" color="grey-7" tabindex="-1" aria-label="Tutup" class="dialog-close" @click="$emit('close')">
        <q-tooltip>Tutup</q-tooltip>
    </q-btn>
</template>

<style scoped>
/* Sits in the top right corner of the dialog's q-card (a q-card is positioned), above whatever the first section holds. */
.dialog-close {
    position: absolute;
    top: 6px;
    right: 6px;
    z-index: 2;
}
</style>
