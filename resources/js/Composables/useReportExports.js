import { computed, ref } from 'vue';
import { Notify } from 'quasar';
import { usePage } from '@inertiajs/vue3';
import { postJson } from './postJson';

const POLL_INTERVAL_MS = 2500;

/** How long a file that failed stays in the corner window; the list in the sidebar keeps it longer. */
const FAILURE_SHOWN_MINUTES = 10;

/** The files of the user, newest first; shared by the sidebar entry, the corner window and every button that starts one. */
const exports = ref([]);
const isLoaded = ref(false);

/** Whether the corner window is folded into its small tab. Outside any component, so it stays as it is across pages. */
const isPanelMinimized = ref(false);

let pollTimer = null;

const activeCount = computed(() => exports.value.filter((item) => item.is_active).length);

const readyCount = computed(() => exports.value.filter((item) => item.status === 'completed').length);

/** What the corner window shows: files being made, files waiting to be taken, and a failure for a while. */
const pendingItems = computed(() =>
    exports.value.filter((item) => item.status !== 'failed' || Date.now() - new Date(item.finished_at ?? item.created_at).getTime() < FAILURE_SHOWN_MINUTES * 60_000),
);

/**
 * Keeps the list and the progress of the files being made up to date. The page a button sits on is of no concern to it: the
 * state lives outside any component, so the progress survives a move to another page.
 */
export function useReportExports() {
    const page = usePage();

    const listUrl = () => page.props.store?.report_exports_url;

    /** Fetches the list; while a file is being made it asks again soon, otherwise it leaves the server alone. */
    async function refresh() {
        const url = listUrl();

        if (!url) {
            return;
        }

        try {
            const response = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });

            if (!response.ok) {
                return;
            }

            exports.value = (await response.json()).data;
            isLoaded.value = true;
        } catch {
            // A failed poll is tried again below; a dropped connection is not worth a message.
        }

        clearTimeout(pollTimer);
        pollTimer = activeCount.value > 0 ? setTimeout(refresh, POLL_INTERVAL_MS) : null;
    }

    /** Loads the list once per visit to the app; later pages reuse it. */
    function loadOnce() {
        if (!isLoaded.value) {
            refresh();
        }
    }

    /**
     * Asks the server to make a file; the file itself is written after the answer is sent. The corner window opens to show it.
     * @param {string} url where the file is requested
     * @param {Object<string, string|number|null|undefined>} query the filters of the screen; empty values are left out
     * @returns {Promise<void>}
     */
    async function start(url, query = {}) {
        const params = new URLSearchParams();

        for (const [name, value] of Object.entries(query)) {
            if (value !== undefined && value !== null && value !== '') {
                params.set(name, value);
            }
        }

        const queryString = params.toString();

        try {
            const item = await postJson(queryString === '' ? url : `${url}?${queryString}`);

            exports.value = [item, ...exports.value];
            isPanelMinimized.value = false;
            clearTimeout(pollTimer);
            pollTimer = setTimeout(refresh, POLL_INTERVAL_MS);
        } catch (error) {
            Notify.create({ type: 'negative', position: 'bottom-right', message: error.message });
        }
    }

    /** @param {object} item one file of the list */
    async function remove(item) {
        try {
            await postJson(item.delete_url, null, 'DELETE');
            exports.value = exports.value.filter((other) => other.id !== item.id);
        } catch (error) {
            Notify.create({ type: 'negative', position: 'bottom-right', message: error.message });
        }
    }

    /**
     * The server deletes a file once it is downloaded, so it leaves the list as soon as the browser has asked for it.
     * @param {object} item one file of the list
     */
    function markDownloaded(item) {
        exports.value = exports.value.filter((other) => other.id !== item.id);
    }

    return { exports, activeCount, readyCount, pendingItems, isPanelMinimized, refresh, loadOnce, start, remove, markDownloaded };
}