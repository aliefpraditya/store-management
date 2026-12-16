<script setup>
import { onMounted } from 'vue';
import { useReportExports } from '../Composables/useReportExports';
import InfoTip from './InfoTip.vue';
import ReportExportRow from './ReportExportRow.vue';

const { activeCount, readyCount, pendingItems, isPanelMinimized, loadOnce } = useReportExports();

onMounted(loadOnce);
</script>

<template>
    <div v-if="pendingItems.length > 0" class="export-panel">
        <q-btn v-if="isPanelMinimized" unelevated no-caps color="dark" class="export-panel__tab" :icon="activeCount > 0 ? 'downloading' : 'download_done'" icon-right="expand_less" :label="activeCount > 0 ? `${activeCount} laporan disiapkan` : `${readyCount} laporan siap diunduh`" @click="isPanelMinimized = false">
            <q-tooltip>Buka daftar unduhan</q-tooltip>
        </q-btn>

        <q-card v-else class="export-panel__card">
            <div class="export-panel__head">
                <b>Unduhan Excel</b>
                <InfoTip>File dibuat di latar belakang dan dihapus begitu diunduh; yang belum diunduh disimpan 3 hari. Halaman boleh ditinggalkan selama file disiapkan.</InfoTip>
                <q-space />
                <q-btn flat round dense size="sm" icon="remove" aria-label="Kecilkan" @click="isPanelMinimized = true">
                    <q-tooltip>Kecilkan</q-tooltip>
                </q-btn>
            </div>
            <q-list class="export-panel__list">
                <ReportExportRow v-for="item in pendingItems" :key="item.id" :item="item" />
            </q-list>
        </q-card>
    </div>
</template>

<style scoped>
.export-panel {
    position: fixed;
    right: 16px;
    bottom: 16px;
    z-index: 6000;
}

.export-panel__card {
    width: 360px;
    max-width: calc(100vw - 32px);
    box-shadow: 0 8px 28px rgba(0, 0, 0, 0.22);
}

.export-panel__head {
    display: flex;
    align-items: center;
    padding: 8px 8px 4px 16px;
}

.export-panel__list {
    max-height: 50vh;
    overflow-y: auto;
}

.export-panel__tab {
    border-radius: 99px;
    box-shadow: 0 6px 20px rgba(0, 0, 0, 0.25);
}
</style>