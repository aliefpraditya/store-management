<script setup>
import InfoTip from './InfoTip.vue';

defineProps({
    /** The customer orders this document set goods aside for: `{number, customer_name, url, lines}`. */
    orders: { type: Array, required: true },
    /** Whether the document is not posted yet, so this is what would be set aside rather than what was. */
    isExpected: { type: Boolean, default: false },
});
</script>

<template>
    <section v-if="orders.length > 0" class="served">
        <b>{{ isExpected ? 'Sebagian barang akan dipakai untuk inden pelanggan' : 'Sebagian barang dipakai untuk inden pelanggan' }}</b>
        <InfoTip v-if="isExpected">Perkiraan dari jumlah yang diisi sekarang. Barang disisihkan setelah dokumen ini diposting, dimulai dari inden yang paling lama.</InfoTip>
        <ul>
            <li v-for="order in orders" :key="order.number">
                <a v-if="order.url" :href="order.url" target="_blank" rel="noopener">{{ order.number }}</a>
                <template v-else>{{ order.number }}</template>
                · {{ order.customer_name }}: {{ order.lines.join(', ') }}
            </li>
        </ul>
    </section>
</template>

<style scoped>
.served {
    margin-bottom: 14px;
    padding: 10px 14px;
    border: 1px solid var(--app-line);
    border-left: 4px solid #047857;
    border-radius: 6px;
    background: #f0fdf4;
    font-size: 13px;
}

.served ul {
    margin: 4px 0 0;
    padding-left: 18px;
}

.served a {
    color: var(--q-primary, #c62828);
    font-weight: 600;
    text-decoration: underline;
}
</style>
