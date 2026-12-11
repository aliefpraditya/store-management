import { ref } from 'vue';
import { useQuasar } from 'quasar';

/**
 * Fetches JSON for a list that follows what the person does (a search box, a window that opens): only the answer to the
 * newest request is kept, so a slow older answer can never replace a fresher one, and a failure is told once to the person
 * instead of being mistaken for "nothing found".
 *
 * @param {string} failureMessage what the person is told when a request fails
 * @returns {{isLoading: import('vue').Ref<boolean>, fetchLatest: (url: string) => Promise<object|null>, cancelPending: () => void}}
 */
export function useLatestFetch(failureMessage) {
    const $q = useQuasar();

    const isLoading = ref(false);
    let latestRequestId = 0;

    /** Drops the answer of any request still on its way, e.g. because what was asked for has changed meanwhile. */
    function cancelPending() {
        latestRequestId++;
        isLoading.value = false;
    }

    /** @returns {Promise<object|null>} the JSON body, or null when the request failed or a newer one took its place */
    async function fetchLatest(url) {
        const requestId = ++latestRequestId;
        isLoading.value = true;

        try {
            const response = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });

            if (!response.ok) {
                throw new Error('Lookup failed');
            }

            const body = await response.json();

            return requestId === latestRequestId ? body : null;
        } catch {
            if (requestId === latestRequestId) {
                $q.notify({ type: 'negative', position: 'top', message: failureMessage });
            }

            return null;
        } finally {
            if (requestId === latestRequestId) {
                isLoading.value = false;
            }
        }
    }

    return { isLoading, fetchLatest, cancelPending };
}
