<script setup>
import { computed, ref } from 'vue';
import { Head, router, usePage } from '@inertiajs/vue3';
import { useQuasar } from 'quasar';
import AppFooter from '../Components/AppFooter.vue';
import ChangePasswordDialog from '../Components/ChangePasswordDialog.vue';
import ReportExportPanel from '../Components/ReportExportPanel.vue';
import { useFlashMessages } from '../Composables/useFlashMessages';
import { visitUnlessNewTab } from '../Composables/useVisitLink';

const props = defineProps({
    title: { type: String, required: true },
    /**
     * Sidebar groups. An item without `href` is planned but not built yet.
     * @type {{label: string|null, items: {label: string, icon: string, href?: string, isExact?: boolean}[]}[]}
     */
    menuGroups: { type: Array, required: true },
    brand: { type: Object, required: true },
    roleLabel: { type: String, required: true },
    /**
     * The one feature the sidebar keeps in reach at all times, shown as a large button in the pinned top section.
     * @type {{label: string, icon: string, href: string}|null}
     */
    primaryAction: { type: Object, default: null },
    /**
     * A way out of the current area (e.g. a super admin back to the central dashboard), pinned under the primary action.
     * @type {{label: string, icon: string, href: string}|null}
     */
    backAction: { type: Object, default: null },
});

const page = usePage();
const $q = useQuasar();

const user = computed(() => page.props.auth.user);
const userInitial = computed(() => user.value.name.charAt(0).toUpperCase());

/** Whoever may start an Excel file may see the window with the files made for them; the server checks the same permissions. */
const EXPORT_PERMISSIONS = ['products.manage', 'reports.view', 'purchase_reports.view', 'expense_reports.view'];

const isExportPanelShown = computed(() => Boolean(page.props.store) && EXPORT_PERMISSIONS.some((permission) => page.props.auth.permissions.includes(permission)));

const isDrawerOpen = ref(false);
const isPasswordDialogOpen = ref(false);

const MINI_STORAGE_KEY = 'mitra.sidebar.mini';

/** Below this width (a tablet in landscape) the sidebar starts as an icon rail until the user opens it. */
const WIDE_SCREEN_MIN_WIDTH = 1280;

/**
 * The remembered choice, or null when there is none or the browser blocks storage.
 * @returns {boolean|null}
 */
function readStoredMini() {
    try {
        const stored = window.localStorage.getItem(MINI_STORAGE_KEY);

        return stored === null ? null : stored === '1';
    } catch {
        return null;
    }
}

const isMini = ref(readStoredMini() ?? window.innerWidth < WIDE_SCREEN_MIN_WIDTH);

/**
 * Mini mode only exists next to the page; on a phone the drawer is an overlay and always full width. The labels
 * are switched with this flag rather than Quasar's `q-mini-drawer-hide`, which also hides them in the overlay.
 */
const isMiniActive = computed(() => isMini.value && $q.screen.gt.sm);

/**
 * One button for both layouts: it slides the overlay drawer in and out on small screens, and shrinks or
 * widens the sidebar on tablets and desktops.
 */
function toggleSidebar() {
    if ($q.screen.lt.md) {
        isDrawerOpen.value = !isDrawerOpen.value;

        return;
    }

    isMini.value = !isMini.value;

    try {
        window.localStorage.setItem(MINI_STORAGE_KEY, isMini.value ? '1' : '0');
    } catch {
        // Storage can be blocked; the sidebar then just forgets its state on reload.
    }
}

/** An entry is lit for its own page and the pages below it (a query string does not count), or only its own page when it is `isExact`. */
const isActive = (item) => {
    if (!item.href) {
        return false;
    }

    const path = new URL(item.href).pathname;

    if (item.isExact) {
        return page.url === path;
    }

    return page.url === path || page.url.startsWith(`${path}/`) || page.url.startsWith(`${path}?`);
};

useFlashMessages();

/**
 * Signs out after a confirmation. While a shift is still running the server refuses to sign out, so the button
 * explains that instead and offers the way to the till, where the shift is closed.
 */
function signOut() {
    if (page.props.has_open_shift && page.props.store) {
        $q.dialog({
            title: 'Shift masih berjalan',
            message: 'Tutup shift dulu sebelum keluar. Shift ditutup dari layar kasir.',
            cancel: { label: 'Kembali', flat: true, noCaps: true },
            ok: { label: 'Ke Kasir', color: 'primary', unelevated: true, noCaps: true },
        }).onOk(() => router.visit(page.props.store.cashier_url));

        return;
    }

    $q.dialog({
        title: 'Keluar?',
        message: 'Anda akan keluar dari akun ini.',
        cancel: { label: 'Batal', flat: true, noCaps: true },
        ok: { label: 'Keluar', color: 'negative', unelevated: true, noCaps: true },
        persistent: true,
    }).onOk(() => router.post(page.props.app_urls.logout));
}
</script>

<template>
    <Head :title="props.title" />

    <q-layout view="lHh LpR lFf">
        <ReportExportPanel v-if="isExportPanelShown" />

        <q-header bordered class="shell__header">
            <q-toolbar class="shell__toolbar">
                <q-btn flat round dense icon="menu" :aria-label="isMiniActive ? 'Lebarkan menu' : 'Ciutkan menu'" @click="toggleSidebar" />
                <slot name="back" />
                <q-toolbar-title class="shell__title">{{ props.title }}</q-toolbar-title>
                <q-btn
                    v-if="page.props.has_open_shift && page.props.store"
                    color="positive"
                    unelevated
                    no-caps
                    dense
                    icon="shopping_cart"
                    label="Kembali ke Kasir"
                    class="q-mr-sm"
                    :href="page.props.store.cashier_url"
                    @click="visitUnlessNewTab($event, page.props.store.cashier_url)"
                />
                <slot name="actions" />
            </q-toolbar>
        </q-header>

        <q-drawer v-model="isDrawerOpen" show-if-above :width="248" :mini="isMiniActive" :mini-width="68" class="shell__drawer">
            <div class="shell__nav">
                <div class="shell__top">
                    <div class="shell__brand">
                        <div class="shell__logo">{{ brand.initial }}</div>
                        <div v-if="!isMiniActive">
                            <b>{{ brand.name }}</b>
                            <small>{{ brand.sub }}</small>
                        </div>
                    </div>

                    <q-btn
                        v-if="primaryAction"
                        color="positive"
                        unelevated
                        no-caps
                        :icon="primaryAction.icon"
                        :label="isMiniActive ? undefined : primaryAction.label"
                        :aria-label="primaryAction.label"
                        class="shell__primary"
                        :href="primaryAction.href"
                        @click="visitUnlessNewTab($event, primaryAction.href)"
                    >
                        <q-tooltip v-if="isMiniActive" anchor="center right" self="center left" :offset="[10, 0]">{{ primaryAction.label }}</q-tooltip>
                    </q-btn>

                    <q-item v-if="backAction" clickable :href="backAction.href" class="shell__item" @click="visitUnlessNewTab($event, backAction.href)">
                        <q-item-section avatar class="shell__item-icon">
                            <q-icon :name="backAction.icon" size="20px" />
                        </q-item-section>
                        <q-item-section v-if="!isMiniActive">{{ backAction.label }}</q-item-section>
                        <q-tooltip v-if="isMiniActive" anchor="center right" self="center left" :offset="[10, 0]">{{ backAction.label }}</q-tooltip>
                    </q-item>
                </div>

                <template v-for="group in menuGroups" :key="group.label ?? 'main'">
                    <div v-if="group.label && !isMiniActive" class="shell__group">{{ group.label }}</div>
                    <div v-if="group.label && isMiniActive" class="shell__divider" />

                    <q-item
                        v-for="item in group.items"
                        :key="item.label"
                        :clickable="!!item.href"
                        :disable="!item.href"
                        :href="item.href"
                        :active="isActive(item)"
                        active-class="shell__item--on"
                        class="shell__item"
                        @click="item.href && visitUnlessNewTab($event, item.href)"
                    >
                        <q-item-section avatar class="shell__item-icon">
                            <q-icon :name="item.icon" size="20px" />
                        </q-item-section>
                        <q-item-section v-if="!isMiniActive">{{ item.label }}</q-item-section>
                        <q-item-section v-if="item.badge > 0 && !isMiniActive" side>
                            <q-badge color="negative" :label="item.badge" :aria-label="`${item.badge} ${item.badgeHint ?? ''}`" />
                        </q-item-section>
                        <q-badge v-if="item.badge > 0 && isMiniActive" floating rounded color="negative" />
                        <q-item-section v-if="!item.href && !group.label && !isMiniActive" side>
                            <span class="shell__soon">Segera</span>
                        </q-item-section>
                        <q-tooltip v-if="isMiniActive" anchor="center right" self="center left" :offset="[10, 0]">{{ item.label }}</q-tooltip>
                    </q-item>
                </template>

                <div class="shell__me">
                    <div class="shell__avatar">{{ userInitial }}</div>
                    <div v-if="!isMiniActive" class="shell__me-text">
                        <b>{{ user.name }}</b>
                        <small>{{ roleLabel }}</small>
                    </div>
                    <q-btn v-if="!isMiniActive" flat round dense icon="key" color="grey-5" aria-label="Ganti password" @click="isPasswordDialogOpen = true">
                        <q-tooltip>Ganti password</q-tooltip>
                    </q-btn>
                    <q-btn flat round dense icon="logout" color="grey-5" aria-label="Keluar" @click="signOut">
                        <q-tooltip>Keluar</q-tooltip>
                    </q-btn>
                </div>
            </div>
        </q-drawer>

        <q-page-container>
            <q-page class="shell__page">
                <div class="shell__content">
                    <slot />
                </div>
                <AppFooter />
            </q-page>
        </q-page-container>

        <ChangePasswordDialog v-model="isPasswordDialogOpen" />
    </q-layout>
</template>

<style scoped>
.shell__header {
    background: var(--app-surface);
    color: var(--app-ink);
}

.shell__toolbar {
    min-height: 60px;
    padding: 0 22px;
}

.shell__title {
    font-size: 17px;
    font-weight: 700;
    letter-spacing: -0.01em;
}

.shell__drawer :deep(.q-drawer) {
    background: var(--app-dark);
}

.shell__nav {
    display: flex;
    flex-direction: column;
    gap: 2px;
    min-height: 100%;
    padding: 16px 12px;
    color: #b4b8c2;
    background: var(--app-dark);
}

.shell__brand {
    display: flex;
    align-items: center;
    gap: 10px;
    padding: 2px 8px 12px;
}

.shell__brand b {
    display: block;
    line-height: 1.1;
    color: #fff;
}

.shell__brand small {
    color: #8a8f9a;
    font-size: 11.5px;
}

.shell__logo {
    display: grid;
    flex: none;
    place-items: center;
    width: 32px;
    height: 32px;
    border-radius: 10px;
    background: var(--app-brand);
    color: #fff;
    font-size: 12px;
    font-weight: 800;
}

.shell__group {
    margin: 12px 10px 3px;
    color: #6b7280;
    font-size: 10.5px;
    font-weight: 600;
    letter-spacing: 0.08em;
    text-transform: uppercase;
}

.shell__item {
    min-height: 38px;
    border-radius: 10px;
    color: #b4b8c2;
}

.shell__item-icon {
    min-width: 0;
    padding-right: 10px;
    color: inherit;
}

.shell__item.shell__item--on {
    background: rgba(224, 42, 42, 0.18);
    box-shadow: inset 3px 0 0 var(--app-brand);
    color: #fff;
    font-weight: 600;
}

.shell__item.shell__item--on .shell__item-icon {
    color: #ff6b6b;
}

.shell__soon {
    padding: 0 7px;
    border-radius: 99px;
    background: var(--app-dark-line);
    color: #9ca3af;
    font-size: 9.5px;
    font-weight: 700;
}

.shell__top {
    position: sticky;
    top: 0;
    z-index: 1;
    margin: -16px -12px 0;
    padding: 16px 12px 10px;
    border-bottom: 1px solid var(--app-dark-line);
    background: var(--app-dark);
}

.shell__primary {
    width: 100%;
    min-height: 56px;
    margin-bottom: 6px;
    border-radius: 14px;
    font-size: 17px;
    font-weight: 700;
}

.shell__primary :deep(.q-icon) {
    font-size: 26px;
}

.shell__me {
    position: sticky;
    bottom: 0;
    display: flex;
    align-items: center;
    gap: 9px;
    margin: auto -12px -16px;
    padding: 12px 20px;
    border-top: 1px solid var(--app-dark-line);
    background: var(--app-dark);
}

.shell__avatar {
    display: grid;
    flex: none;
    place-items: center;
    width: 30px;
    height: 30px;
    border-radius: 50%;
    background: var(--app-dark-line);
    color: #fff;
    font-size: 12px;
    font-weight: 700;
}

.shell__me-text {
    flex: 1;
    min-width: 0;
}

.shell__me-text b {
    display: block;
    overflow: hidden;
    color: #fff;
    text-overflow: ellipsis;
    white-space: nowrap;
}

.shell__me-text small {
    color: var(--app-mute);
    font-size: 11.5px;
}

.shell__divider {
    margin: 8px 12px 6px;
    border-top: 1px solid var(--app-dark-line);
}

.q-drawer--mini .shell__brand {
    justify-content: center;
    padding: 2px 0 12px;
}

.q-drawer--mini .shell__item {
    justify-content: center;
    padding: 0;
}

.q-drawer--mini .shell__item-icon {
    padding-right: 0;
}

.q-drawer--mini .shell__item.shell__item--on {
    box-shadow: inset 3px 0 0 var(--app-brand);
}

.q-drawer--mini .shell__top {
    display: flex;
    flex-direction: column;
}

.q-drawer--mini .shell__primary {
    flex: none;
    align-self: center;
    width: 44px;
    min-width: 0;
    min-height: 44px;
    padding: 0;
}

.q-drawer--mini .shell__me {
    flex-direction: column;
    padding: 12px 0;
}

.shell__page {
    display: flex;
    flex-direction: column;
    padding: 22px;
}

.shell__content {
    flex: 1;
}
</style>
