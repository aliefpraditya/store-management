<script setup>
import { computed } from 'vue';

const props = defineProps({
    /** The address of the file, without a query. */
    url: { type: String, required: true },
    /** What the screen is narrowed to and ordered by; empty values are left out. The page and its size are the server's to ignore, since the file holds every page. */
    query: { type: Object, default: () => ({}) },
});

/** A plain link, so the browser saves the file and the page stays where it is. */
const href = computed(() => {
    const params = new URLSearchParams();

    for (const [name, value] of Object.entries(props.query)) {
        if (value !== undefined && value !== null && value !== '') {
            params.set(name, value);
        }
    }

    const queryString = params.toString();

    return queryString === '' ? props.url : `${props.url}?${queryString}`;
});
</script>

<template>
    <q-btn outline no-caps icon="table_view" label="Excel" :href="href" download>
        <q-tooltip>Unduh sebagai file Excel: semua halaman, sesuai filter dan urutan yang tampil.</q-tooltip>
    </q-btn>
</template>
