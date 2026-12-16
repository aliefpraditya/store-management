/**
 * Posts to a JSON endpoint without leaving the page, with the CSRF token Laravel keeps in a cookie.
 *
 * @param {string} url
 * @param {object|FormData|null} [body] sent as JSON when given; a FormData (a file upload) is sent as it is
 * @param {string} [method] "POST" unless the endpoint answers to another verb (a deletion)
 * @returns {Promise<object>} the `data` of the answer
 * @throws {Error} when the server answers with an error status; the message is the server's, in Indonesian (for a
 *   rejected form, the first of its messages)
 */
export async function postJson(url, body = null, method = 'POST') {
    const token = decodeURIComponent((document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/) ?? [])[1] ?? '');

    const isForm = body instanceof FormData;

    // A form's Content-Type must be left to the browser: it carries the boundary the parts are cut by.
    const response = await fetch(url, {
        method,
        headers: { Accept: 'application/json', 'X-XSRF-TOKEN': token, ...(body === null || isForm ? {} : { 'Content-Type': 'application/json' }) },
        credentials: 'same-origin',
        body: body === null || isForm ? (body ?? undefined) : JSON.stringify(body),
    });

    if (!response.ok) {
        const answer = await response.json().catch(() => ({}));

        throw new Error(Object.values(answer.errors ?? {})[0]?.[0] ?? answer.message ?? 'Permintaan gagal.');
    }

    return (await response.json()).data;
}
