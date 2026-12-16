<script setup>
import { useReportExports } from '../Composables/useReportExports';

defineProps({
    /** One file of the list. */
    item: { type: Object, required: true },
});

const { remove, markDownloaded } = useReportExports();

const ICONS = { pending: 'hourglass_top', running: 'hourglass_top', completed: 'table_view', failed: 'error_outline' };

/** @param {string} isoTime */
function formatTime(isoTime) {
    return new Date(isoTime).toLocaleString('id-ID', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
}

/** @param {object} item one file of the list */
function describe(item) {
    if (item.status === 'failed') {
        return item.error_message;
    }

    if (item.is_active) {
        return item.rows_written > 0 ? `${item.sheet_name} · ${item.rows_written.toLocaleString('id-ID')} baris` : item.status_label;
    }

    return `${formatTime(item.finished_at ?? item.created_at)} · ${item.rows_written.toLocaleString('id-ID')} baris`;
}
</script>

<template>
    <q-item>
        <q-item-section avatar>
            <q-icon :name="ICONS[item.status]" :color="item.status === 'failed' ? 'negative' : item.status === 'completed' ? 'positive' : 'grey-7'" />
        </q-item-section>
        <q-item-section>
            <q-item-label>{{ item.title }}</q-item-label>
            <q-item-label caption :class="{ 'text-negative': item.status === 'failed' }">{{ describe(item) }}</q-item-label>
            <q-linear-progress v-if="item.is_active" indeterminate rounded class="q-mt-xs" />
        </q-item-section>
        <q-item-section side>
            <div class="row no-wrap">
                <q-btn v-if="item.download_url" flat round dense color="primary" icon="download" :href="item.download_url" download @click="markDownloaded(item)">
                    <q-tooltip>Unduh (file lalu dihapus)</q-tooltip>
                </q-btn>
                <q-btn v-if="!item.is_active" flat round dense icon="close" @click="remove(item)">
                    <q-tooltip>Hapus</q-tooltip>
                </q-btn>
            </div>
        </q-item-section>
    </q-item>
</template>