<script setup>
import { Link, router } from '@inertiajs/vue3';
import InfoTip from '../../Components/InfoTip.vue';
import CentralLayout from '../../Layouts/CentralLayout.vue';

defineProps({
    stores: { type: Array, required: true },
    create_store_url: { type: String, required: true },
});
</script>

<template>
    <CentralLayout title="Dashboard">
        <template #actions>
            <q-btn color="primary" unelevated no-caps icon="add" label="Tambah Toko" @click="router.visit(create_store_url)" />
        </template>

        <div class="stores">
            <article v-for="store in stores" :key="store.id" class="store">
                <header class="store__head">
                    <div class="store__icon"><q-icon name="storefront" size="20px" /></div>
                    <div class="store__name">
                        <b>{{ store.name }}</b>
                        <small>{{ store.receipt_prefix }} · {{ store.code }}</small>
                    </div>
                    <span class="store__status" :class="`store__status--${store.status.value}`">
                        <i></i>{{ store.status.label }}
                    </span>
                </header>

                <div v-if="store.pending_shift_differences > 0" class="store__alert">
                    <Link :href="store.pending_shifts_url" class="store__alert-link">
                        <q-icon name="warning_amber" size="18px" />
                        {{ store.pending_shift_differences }} selisih kas menunggu
                    </Link>
                    <InfoTip>Registernya tidak bisa dibuka dan kasirnya tidak bisa keluar sampai selisih ini diputuskan.</InfoTip>
                </div>

                <q-btn
                    color="primary"
                    unelevated
                    no-caps
                    icon-right="arrow_forward"
                    label="Masuk ke toko"
                    class="full-width"
                    :disable="!store.is_enterable"
                    @click="router.visit(store.url)"
                />
            </article>

            <article class="store store--new" role="button" tabindex="0" @click="router.visit(create_store_url)" @keyup.enter="router.visit(create_store_url)">
                <q-icon name="add" size="26px" />
                <span>Toko baru</span>
            </article>
        </div>
    </CentralLayout>
</template>

<style scoped>
.stores {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
    gap: 14px;
}

.store {
    display: flex;
    flex-direction: column;
    gap: 18px;
    padding: 16px;
    border: 1px solid var(--app-line);
    border-radius: var(--app-radius);
    background: var(--app-surface);
}

.store__head {
    display: flex;
    align-items: center;
    gap: 12px;
}

.store__icon {
    display: grid;
    flex: none;
    place-items: center;
    width: 38px;
    height: 38px;
    border-radius: 50%;
    background: var(--app-brand-soft);
    color: var(--app-brand);
}

.store__name {
    flex: 1;
    min-width: 0;
}

.store__name b,
.store__name small {
    display: block;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.store__name small {
    color: var(--app-mute);
    font-size: 12px;
}

.store__status {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 2px 10px;
    border-radius: 99px;
    background: #f2f3f5;
    color: var(--app-ink-soft);
    font-size: 12px;
    font-weight: 600;
}

.store__status i {
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: currentColor;
}

.store__status--active {
    background: #e7f8f1;
    color: #059669;
}

.store__status--provisioning {
    background: #e8f0fe;
    color: #2563eb;
}

.store__status--failed {
    background: #fde8ee;
    color: #be123c;
}

.store__alert {
    display: flex;
    align-items: center;
    gap: 6px;
    margin-top: -6px;
}

.store__alert-link {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 2px 10px;
    border-radius: 99px;
    background: #fdf1e0;
    color: #c2710c;
    font-size: 12px;
    font-weight: 600;
    text-decoration: none;
}

.store__alert-link:hover {
    background: #fbe5c4;
}

.store--new {
    cursor: pointer;
    align-items: center;
    justify-content: center;
    gap: 4px;
    min-height: 130px;
    border-style: dashed;
    background: transparent;
    color: var(--app-mute);
}

.store--new small {
    font-size: 12px;
}
</style>
