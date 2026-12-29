import { computed, nextTick, onScopeDispose, ref, watch } from 'vue';
import { useQuasar } from 'quasar';
import { defaultUnitOf } from './catalogItem';
import { splitQuantityPrefix } from './useQuantityPrefix';
import { useSearchSort } from './useSearchSort';

const SEARCH_DELAY_MS = 200;
const LOOKUP_FAILED_MESSAGE = 'Pencarian barang gagal. Periksa koneksi, lalu coba lagi.';
const LOOKUP_FAILED_NOTIFY_GROUP = 'lookup-failed';

/**
 * The item search of the till: what is typed, the pages of results the server answers with, and the result and unit the
 * arrow keys stand on.
 *
 * @param {() => string} productsUrl
 */
export function useProductSearch(productsUrl) {
    const $q = useQuasar();

    const searchTerm = ref('');

    /** The box may start with "12*", the quantity of what is added next; everything looked up is the part after it. */
    const searchParts = computed(() => splitQuantityPrefix(searchTerm.value));
    const lookupTerm = computed(() => searchParts.value.lookupTerm.trim());
    const searchResults = ref([]);
    const searchSort = useSearchSort();

    /** Whether the term in the box has not been answered yet, so "no match" is not told while the lookup is still on its way. */
    const isLookupPending = ref(false);

    /** Whether the server has more results than the pages shown so far, and the last page that was loaded. */
    const hasMoreResults = ref(false);
    const isLoadingMore = ref(false);
    let loadedPage = 1;
    let latestSearchId = 0;
    let searchTimer;

    /** The result the arrow keys stand on (-1 for none), and which of its units Enter adds. */
    const highlightedResultIndex = ref(-1);
    const highlightedUnitIndex = ref(0);

    /**
     * Looks items up on the server. An answer that arrives after a newer search was started is dropped, so slow
     * responses cannot replace fresher results. A failed lookup is told to the cashier and leaves the results as they
     * were, so it is never mistaken for "no such item".
     * @param {string} term
     * @param {number} [page] 1 for the first results, 2 and on for what "show more" asks for
     * @param {boolean} [isLatestOnly] false for a scanned code, which must be answered even when the next scan has already started
     * @returns {Promise<{data: object[], has_more: boolean}|null>} null when the answer is stale or the lookup failed
     */
    async function fetchResults(term, page = 1, isLatestOnly = true) {
        const searchId = isLatestOnly ? ++latestSearchId : latestSearchId;
        const isCurrent = () => !isLatestOnly || searchId === latestSearchId;

        try {
            const response = await fetch(`${productsUrl()}?q=${encodeURIComponent(term)}&page=${page}&sort=${encodeURIComponent(searchSort.sortParam.value)}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });

            if (!isCurrent()) {
                return null;
            }

            if (!response.ok) {
                const failure = await response.json().catch(() => ({}));

                if (isCurrent()) {
                    notifyLookupFailed(failure.code ? failure.message : LOOKUP_FAILED_MESSAGE);
                }

                return null;
            }

            return await response.json();
        } catch {
            if (isCurrent()) {
                notifyLookupFailed(LOOKUP_FAILED_MESSAGE);
            }

            return null;
        }
    }

    /**
     * One toast for a failing lookup, however many searches fail in a row while the cashier keeps typing.
     * @param {string} message
     */
    function notifyLookupFailed(message) {
        $q.notify({ type: 'negative', message, position: 'top', group: LOOKUP_FAILED_NOTIFY_GROUP });
    }

    /** Shows the first page of an answer; the results of an older term are gone the moment the term changes. */
    function showFoundResults(found) {
        searchResults.value = found.data;
        hasMoreResults.value = found.has_more;
        loadedPage = 1;
    }

    /** Adds the next page below the results on screen (an item already shown is not listed twice). */
    async function loadMoreResults() {
        const term = lookupTerm.value;

        if (!hasMoreResults.value || isLoadingMore.value || term === '') {
            return;
        }

        isLoadingMore.value = true;
        const found = await fetchResults(term, loadedPage + 1);
        isLoadingMore.value = false;

        if (found === null || term !== lookupTerm.value) {
            return;
        }

        const shownIds = new Set(searchResults.value.map((item) => item.id));

        searchResults.value = [...searchResults.value, ...found.data.filter((item) => !shownIds.has(item.id))];
        hasMoreResults.value = found.has_more;
        loadedPage++;
    }

    /** A new term, or another order of the same term, starts the lookup again. */
    watch([lookupTerm, searchSort.sortParam], ([term]) => {
        clearTimeout(searchTimer);
        highlightedResultIndex.value = -1;
        hasMoreResults.value = false;
        isLoadingMore.value = false;

        if (term === '') {
            latestSearchId++;
            searchResults.value = [];
            isLookupPending.value = false;

            return;
        }

        isLookupPending.value = true;

        searchTimer = setTimeout(async () => {
            const found = await fetchResults(term);

            if (found !== null) {
                showFoundResults(found);
            }

            if (term === lookupTerm.value) {
                isLookupPending.value = false;
            }
        }, SEARCH_DELAY_MS);
    });

    /** Drops a lookup that has not been sent yet. */
    const cancelPendingSearch = () => clearTimeout(searchTimer);

    function clearSearch() {
        searchTerm.value = '';
        searchResults.value = [];
        hasMoreResults.value = false;
    }

    /**
     * Arrow up and down move through the results; the unit chosen on an item starts at its default. Arrow down on the last
     * result loads the next page first, so the cashier can keep going without reaching for the mouse.
     */
    async function moveHighlight(step) {
        if (step > 0 && highlightedResultIndex.value === searchResults.value.length - 1) {
            await loadMoreResults();
        }

        const lastIndex = searchResults.value.length - 1;
        const nextIndex = Math.min(Math.max(highlightedResultIndex.value + step, 0), lastIndex);

        highlightedResultIndex.value = nextIndex;
        highlightedUnitIndex.value = Math.max(searchResults.value[nextIndex].units.indexOf(defaultUnitOf(searchResults.value[nextIndex])), 0);

        nextTick(() => document.querySelector('.item--highlight')?.scrollIntoView({ block: 'nearest' }));
    }

    /** Arrow left and right choose the unit of the highlighted result that Enter will add. */
    function moveHighlightedUnit(step) {
        const unitCount = searchResults.value[highlightedResultIndex.value].units.length;

        highlightedUnitIndex.value = Math.min(Math.max(highlightedUnitIndex.value + step, 0), unitCount - 1);
    }

    onScopeDispose(cancelPendingSearch);

    return {
        searchSort,
        searchTerm,
        searchParts,
        lookupTerm,
        searchResults,
        isLookupPending,
        hasMoreResults,
        isLoadingMore,
        highlightedResultIndex,
        highlightedUnitIndex,
        fetchResults,
        showFoundResults,
        loadMoreResults,
        moveHighlight,
        moveHighlightedUnit,
        cancelPendingSearch,
        clearSearch,
    };
}
