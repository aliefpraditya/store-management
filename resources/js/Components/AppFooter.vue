<script setup>
import { usePage } from '@inertiajs/vue3';

const page = usePage();
</script>

<template>
    <footer class="app-footer">© 2026 Alief Praditya · v{{ page.props.app_version }}</footer>
</template>

<style scoped>
.app-footer {
    padding: 16px 0 4px;
    color: var(--app-mute);
    font-size: 12px;
    text-align: center;
}
</style>
