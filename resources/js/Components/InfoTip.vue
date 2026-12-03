<template>
    <q-icon name="info" size="18px" color="grey-6" class="info-tip" tabindex="0" role="img" aria-label="Keterangan">
        <q-tooltip anchor="top middle" self="bottom middle" max-width="320px" class="info-tip__text"><slot /></q-tooltip>
    </q-icon>
</template>

<style scoped>
.info-tip {
    flex: none;
    cursor: help;
}

.info-tip:hover,
.info-tip:focus-visible {
    color: var(--q-primary);
}
</style>

<style>
.info-tip__text {
    font-size: 12.5px;
    line-height: 1.4;
}
</style>
