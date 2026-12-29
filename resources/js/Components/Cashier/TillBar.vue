<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { timeFormat } from '../../Composables/dateTimeFormats';

const props = defineProps({
    storeName: { type: String, required: true },
    shift: { type: Object, default: null },
    isAwaitingReview: { type: Boolean, required: true },
    isTillWorking: { type: Boolean, required: true },
    pendingDeliveryCount: { type: Number, required: true },
    pendingReturnCount: { type: Number, required: true },
    codCounts: { type: Object, required: true },
    orderCounts: { type: Object, required: true },
    canLeaveToDashboard: { type: Boolean, required: true },
    dashboardUrl: { type: String, default: null },
});

const emit = defineEmits(['receipts', 'returns', 'cod', 'orders', 'expense', 'close-shift', 'password', 'sign-out']);

const shiftSince = computed(() => (props.shift ? timeFormat.format(new Date(props.shift.opened_at)) : ''));

/** The clock the running time of the shift is read from; it moves every half minute, which is enough for minutes. */
const now = ref(Date.now());
let clockTimer;

const shiftRunningFor = computed(() => {
    if (!props.shift) {
        return '';
    }

    const minutes = Math.max(0, Math.floor((now.value - new Date(props.shift.opened_at).getTime()) / 60000));
    const hours = Math.floor(minutes / 60);

    return hours > 0 ? `${hours} jam ${minutes % 60} menit` : `${minutes} menit`;
});

const codWaitingCount = computed(() => props.codCounts.undelivered + props.codCounts.unreceived);

onMounted(() => (clockTimer = setInterval(() => (now.value = Date.now()), 30000)));
onBeforeUnmount(() => clearInterval(clockTimer));
</script>

<template>
    <header class="till__bar">
        <div class="till__who">
            <b>{{ storeName }}</b>
            <small v-if="shift">{{ isAwaitingReview ? `Menunggu review ${shift.reviewer_label} · ` : '' }}{{ shift.register.code }} · {{ shift.register.name }} · {{ shift.cashier_name }} · shift sejak {{ shiftSince }}, berjalan {{ shiftRunningFor }}</small>
            <small v-else>Belum ada shift</small>
        </div>
        <div class="till__bar-actions">
            <q-btn v-if="isTillWorking" flat no-caps dense icon="receipt_long" label="Riwayat Nota" @click="emit('receipts')">
                <q-badge v-if="pendingDeliveryCount > 0" color="warning" floating :label="pendingDeliveryCount" />
                <q-tooltip v-if="pendingDeliveryCount > 0">{{ pendingDeliveryCount }} nota shift ini belum diantar</q-tooltip>
            </q-btn>
            <q-btn v-if="isTillWorking" flat no-caps dense icon="undo" label="Retur" @click="emit('returns')">
                <q-badge v-if="pendingReturnCount > 0" color="negative" floating :label="pendingReturnCount" />
                <q-tooltip v-if="pendingReturnCount > 0">{{ pendingReturnCount }} retur shift ini menunggu persetujuan Admin. Shift belum bisa ditutup sebelum itu.</q-tooltip>
            </q-btn>
            <q-btn v-if="isTillWorking" flat no-caps dense icon="local_shipping" label="Surat Jalan" @click="emit('cod')">
                <q-badge v-if="codWaitingCount > 0" :color="codCounts.unreceived > 0 ? 'negative' : 'warning'" floating :label="codWaitingCount" />
                <q-tooltip v-if="codWaitingCount > 0">
                    <div v-if="codCounts.undelivered > 0">{{ codCounts.undelivered }} nota belum diantar</div>
                    <div v-if="codCounts.unreceived > 0">{{ codCounts.unreceived }} nota COD uangnya belum diterima</div>
                </q-tooltip>
            </q-btn>
            <q-btn v-if="isTillWorking" flat no-caps dense icon="assignment" @click="emit('orders')">
                <span>Inden</span><kbd class="till__key">F7</kbd>
                <q-badge v-if="orderCounts.ready > 0" color="positive" floating :label="orderCounts.ready" />
                <q-badge v-else-if="orderCounts.open > 0" color="grey-6" floating :label="orderCounts.open" />
                <q-tooltip>
                    <div>Inden pelanggan: {{ orderCounts.open }} terbuka</div>
                    <div v-if="orderCounts.ready > 0">{{ orderCounts.ready }} siap diambil pelanggan</div>
                </q-tooltip>
            </q-btn>
            <q-btn v-if="isTillWorking" flat no-caps dense icon="remove_circle_outline" label="Pengeluaran" @click="emit('expense')" />
            <q-btn v-if="isTillWorking" flat no-caps dense color="negative" icon="lock_clock" label="Tutup Shift" @click="emit('close-shift')">
                <q-tooltip>Tutup shift dulu untuk keluar</q-tooltip>
            </q-btn>
            <q-btn v-if="canLeaveToDashboard" flat no-caps dense icon="space_dashboard" label="Dashboard" @click="router.visit(dashboardUrl)" />
            <q-btn v-if="!shift" flat no-caps dense icon="key" aria-label="Ganti password" @click="emit('password')">
                <q-tooltip>Ganti password</q-tooltip>
            </q-btn>
            <q-btn v-if="!shift" flat no-caps dense icon="logout" label="Keluar" @click="emit('sign-out')" />
        </div>
    </header>
</template>

<style scoped>
.till__bar {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
    padding: 8px 20px;
    border-bottom: 1px solid var(--app-line);
    background: var(--app-surface);
}

.till__who b,
.till__who small {
    display: block;
}

.till__who small {
    color: var(--app-mute);
    font-size: 12px;
}

.till__bar-actions {
    display: flex;
    flex-wrap: wrap;
    justify-content: flex-end;
    gap: 6px 20px;
}

.till__bar-actions :deep(.q-btn) {
    padding: 4px 10px;
}

.till__key {
    margin-left: 6px;
    padding: 1px 5px;
    border: 1px solid var(--app-line);
    border-radius: 4px;
    background: #f3f4f6;
    color: var(--app-ink-soft);
    font-family: inherit;
    font-size: 11px;
}
</style>
