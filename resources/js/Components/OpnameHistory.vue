<script setup>
import { dateTimeFormat } from '../Composables/dateTimeFormats';

defineProps({
    /** What happened to the opname, oldest first, as { label, at, by }. */
    events: { type: Array, required: true },
});
</script>

<template>
    <section class="opname-history">
        <h2>Riwayat</h2>
        <ol>
            <li v-for="(event, index) in events" :key="index">
                <b>{{ event.label }}</b>
                <span>{{ event.by ?? '—' }} · {{ dateTimeFormat.format(new Date(event.at)) }}</span>
            </li>
        </ol>
    </section>
</template>

<style scoped>
.opname-history {
    margin-top: 16px;
    padding: 14px 18px;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
    background: var(--app-surface);
}

.opname-history h2 {
    margin: 0 0 10px;
    font-size: 15px;
    font-weight: 700;
}

.opname-history ol {
    display: flex;
    flex-direction: column;
    gap: 8px;
    margin: 0;
    padding: 0;
    list-style: none;
}

.opname-history li {
    display: flex;
    flex-wrap: wrap;
    gap: 4px 12px;
}

.opname-history li b {
    min-width: 160px;
}

.opname-history li span {
    color: var(--app-mute);
}
</style>
