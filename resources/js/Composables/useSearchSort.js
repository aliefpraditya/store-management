import { computed, ref } from 'vue';

const STORAGE_KEY = 'cashier.search-sort';

/** The ways the results can be ordered; the server accepts exactly these keys. */
export const SORT_OPTIONS = [
    { key: 'name', label: 'Nama', ascendingHint: 'A-Z', descendingHint: 'Z-A' },
    { key: 'price', label: 'Harga', ascendingHint: 'termurah', descendingHint: 'termahal' },
];

/**
 * Reads the order the cashier chose last time, ignoring anything that is not a known key and direction.
 * @returns {{key: string, direction: 'asc'|'desc'}[]}
 */
function loadSavedSorts() {
    try {
        const saved = JSON.parse(localStorage.getItem(STORAGE_KEY) ?? '[]');

        return saved.filter((sort) => SORT_OPTIONS.some((option) => option.key === sort.key) && ['asc', 'desc'].includes(sort.direction));
    } catch {
        return [];
    }
}

/**
 * The order of the cashier's search results: any of name and price, each either way, the first chosen weighing most.
 * Nothing chosen leaves the order to the server (name, then the dearest first). The choice is kept in this browser.
 */
export function useSearchSort() {
    const sorts = ref(loadSavedSorts());

    /** The "key:direction,key:direction" text the lookup is asked with. */
    const sortParam = computed(() => sorts.value.map((sort) => `${sort.key}:${sort.direction}`).join(','));

    const directionOf = (key) => sorts.value.find((sort) => sort.key === key)?.direction ?? null;

    /** The weight of a key (1 for the one that weighs most), or null while it is not used. */
    const rankOf = (key) => {
        const index = sorts.value.findIndex((sort) => sort.key === key);

        return index === -1 ? null : index + 1;
    };

    /** Not used → ascending → descending → not used; a key that is added goes behind the ones already chosen. */
    function toggle(key) {
        const direction = directionOf(key);

        if (direction === null) {
            sorts.value = [...sorts.value, { key, direction: 'asc' }];
        } else if (direction === 'asc') {
            sorts.value = sorts.value.map((sort) => (sort.key === key ? { ...sort, direction: 'desc' } : sort));
        } else {
            sorts.value = sorts.value.filter((sort) => sort.key !== key);
        }

        try {
            localStorage.setItem(STORAGE_KEY, JSON.stringify(sorts.value));
        } catch {
            // A browser that refuses storage only forgets the choice on the next visit.
        }
    }

    return { sorts, sortParam, directionOf, rankOf, toggle };
}
