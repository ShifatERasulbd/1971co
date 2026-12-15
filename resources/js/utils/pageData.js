/**
 * The server puts the public API responses a page requests into the page, from its cache
 * (App\Support\StorefrontPageData, in <script type="application/json" id="page-data">).
 * Requests for those exact URLs are answered from there, so sections render without waiting
 * on the network. Any other request, and any request once the page has been open for a while,
 * goes to the server as usual.
 */

// After this, responses come from the server again, so a page left open sees changes
const MAX_AGE_MS = 5 * 60 * 1000;

function readPageData() {
    const element = document.getElementById('page-data');
    if (!element) {
        return null;
    }

    try {
        const data = JSON.parse(element.textContent || 'null');
        return data && typeof data === 'object' && !Array.isArray(data) ? data : null;
    } catch {
        return null;
    }
}

// The page-data key a request reads: a plain same-origin GET of an URL the page carries
function pageDataKey(data, input, init) {
    const request = typeof Request !== 'undefined' && input instanceof Request ? input : null;
    const method = String(init?.method || request?.method || 'GET').toUpperCase();

    if (method !== 'GET' || init?.signal?.aborted || request?.signal?.aborted) {
        return null;
    }

    let url;
    try {
        url = new URL(request ? request.url : String(input), window.location.href);
    } catch {
        return null;
    }

    const key = url.pathname + url.search;
    return url.origin === window.location.origin && Object.prototype.hasOwnProperty.call(data, key) ? key : null;
}

export function installPageData() {
    if (typeof window === 'undefined' || typeof window.fetch !== 'function' || window.__pageDataInstalled) {
        return;
    }

    const data = readPageData();
    if (!data) {
        return;
    }

    window.__pageDataInstalled = true;
    const loadedAt = Date.now();
    const networkFetch = window.fetch.bind(window);

    window.fetch = function fetchWithPageData(input, init) {
        const key = Date.now() - loadedAt <= MAX_AGE_MS ? pageDataKey(data, input, init) : null;

        if (key === null) {
            return networkFetch(input, init);
        }

        return Promise.resolve(new Response(JSON.stringify(data[key]), {
            status: 200,
            headers: { 'Content-Type': 'application/json' },
        }));
    };
}

installPageData();
