import { computed } from 'vue';
import { usePage } from '@inertiajs/vue3';

/**
 * Where a product named in a report leads: its edit form in the item list. Only those who may manage items can open it, so
 * the name stays plain text for everyone else (the server refuses the page anyway; this just does not offer a dead link).
 *
 * @returns {{canOpenProducts: import('vue').ComputedRef<boolean>, productUrl: (productId: number) => string}}
 */
export function useProductLink() {
    const page = usePage();

    const canOpenProducts = computed(() => page.props.auth.permissions.includes('products.manage'));
    const productUrl = (productId) => `${page.props.store.products_url}/${productId}/edit`;

    return { canOpenProducts, productUrl };
}
