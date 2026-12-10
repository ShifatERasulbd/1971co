import { getProductSlug, getItemPrice, sumValue } from './dataLayer';
import { hasConsent } from './consent'; // CONSENT

let isInitialized = false;

// Events sent before the Pixel has loaded its config (e.g. a fresh load of /checkout) wait here
// and go out right after init, in the order they were sent.
const MAX_QUEUED_EVENTS = 50;
let queuedEvents = [];

// Which product field the Meta catalog uses as its item ID ("Content ID" in Commerce Manager).
// Comes from FACEBOOK_CONTENT_ID_FIELD via /api/public/facebook-pixel-config.
const CONTENT_ID_FIELDS = ['slug', 'sku', 'id'];
let contentIdField = 'slug';

function injectPixelScript() {
    if (typeof window === 'undefined' || window.fbq) {
        return;
    }

    /* eslint-disable */
    !(function (f, b, e, v, n, t, s) {
        if (f.fbq) return;
        n = f.fbq = function () {
            n.callMethod ? n.callMethod.apply(n, arguments) : n.queue.push(arguments);
        };
        if (!f._fbq) f._fbq = n;
        n.push = n;
        n.loaded = !0;
        n.version = '2.0';
        n.queue = [];
        t = b.createElement(e);
        t.async = !0;
        t.src = v;
        s = b.getElementsByTagName(e)[0];
        s.parentNode.insertBefore(t, s);
    })(window, document, 'script', 'https://connect.facebook.net/en_US/fbevents.js');
    /* eslint-enable */
}

export function setPixelContentIdField(field) {
    const next = String(field || '').trim().toLowerCase();
    if (CONTENT_ID_FIELDS.includes(next)) {
        contentIdField = next;
    }
}

// The item's ID in the Meta product catalog.
// Must match FacebookConversionsApiService::contentId() on the server.
export function getMetaContentId(item = {}) {
    if (contentIdField === 'id') {
        return String(item.productId || item.id || '');
    }
    if (contentIdField === 'sku') {
        return String(item.productSku || item.sku || '');
    }
    return getProductSlug(item);
}

export function initializeFacebookPixel(pixelId) {
    if (!pixelId || typeof pixelId !== 'string') {
        return false;
    }

    if (isInitialized) {
        return true;
    }

    try {
        injectPixelScript();
        // The app sends PageView itself on every route change, so the Pixel must not add its own
        // on history changes (that would double every PageView).
        window.fbq.disablePushState = true;
        // CONSENT: Meta requires the consent state to be set BEFORE init
        window.fbq('consent', hasConsent('social') ? 'grant' : 'revoke');
        window.fbq('set', 'autoConfig', false, pixelId);
        window.fbq('init', pixelId);
        isInitialized = true;
        flushQueuedEvents();
        return true;
    } catch (error) {
        console.error('Facebook Pixel: Failed to initialize', error);
        return false;
    }
}

// params can be a function, so product IDs are worked out when the event is really sent
// (after the config has set which catalog field to use).
export function trackPixelEvent(eventName, params = {}, eventId) {
    if (typeof window === 'undefined') {
        return;
    }

    // CONSENT: covers every caller, including direct trackPixelEvent calls
    if (!hasConsent('social')) {
        return;
    }

    if (!isInitialized || !window.fbq) {
        queueEvent(eventName, params, eventId);
        return;
    }

    try {
        const payload = typeof params === 'function' ? params() : params;
        const options = eventId ? { eventID: String(eventId) } : undefined;
        window.fbq('track', eventName, payload, options);
    } catch (error) {
        console.error('Facebook Pixel: Failed to track event', eventName, error);
    }
}

function queueEvent(eventName, params, eventId) {
    // Only the latest PageView matters: the Pixel reads the page URL when it sends
    if (eventName === 'PageView') {
        queuedEvents = queuedEvents.filter(([name]) => name !== 'PageView');
    }
    if (queuedEvents.length < MAX_QUEUED_EVENTS) {
        queuedEvents.push([eventName, params, eventId]);
    }
}

function flushQueuedEvents() {
    const pending = queuedEvents;
    queuedEvents = [];
    pending.forEach(([eventName, params, eventId]) => trackPixelEvent(eventName, params, eventId));
}

export function trackPixelPageView() {
    trackPixelEvent('PageView');
}

export function grantFacebookPixel() {
    if (!isInitialized || typeof window === 'undefined' || !window.fbq) {
        return;
    }

    window.fbq('consent', 'grant');
}

export function revokeFacebookPixel() {
    if (!isInitialized || typeof window === 'undefined' || !window.fbq) {
        return;
    }

    window.fbq('consent', 'revoke');
}

// --- Ecommerce helpers: content_ids / contents[].id are ALWAYS getMetaContentId() ---

function toPixelContent(item = {}) {
    return {
        id: getMetaContentId(item),
        quantity: Number(item.quantity) || 1,
        item_price: getItemPrice(item),
    };
}

// One ID per product, even when the cart has it in several colours or sizes
function toContentIds(items = []) {
    return [...new Set(items.map(getMetaContentId).filter(Boolean))];
}

function countUnits(items = []) {
    return items.reduce((n, i) => n + (Number(i.quantity) || 1), 0);
}

export function trackPixelViewContent(product, eventId) {
    if (!product) {
        return;
    }

    trackPixelEvent(
        'ViewContent',
        () => ({
            content_type: 'product',
            content_ids: toContentIds([product]),
            content_name: String(product.name || ''),
            contents: [toPixelContent({ ...product, quantity: 1 })],
            value: getItemPrice(product),
            currency: 'USD',
        }),
        eventId
    );
}

export function trackPixelAddToCart(item, eventId) {
    if (!item) {
        return;
    }

    trackPixelEvent(
        'AddToCart',
        () => ({
            content_type: 'product',
            content_ids: toContentIds([item]),
            content_name: String(item.name || ''),
            contents: [toPixelContent(item)],
            value: getItemPrice(item) * (Number(item.quantity) || 1),
            currency: 'USD',
        }),
        eventId
    );
}

export function trackPixelInitiateCheckout(items = [], value, eventId) {
    trackPixelEvent(
        'InitiateCheckout',
        () => ({
            content_type: 'product',
            content_ids: toContentIds(items),
            contents: items.map(toPixelContent),
            num_items: countUnits(items),
            value: Number.isFinite(Number(value)) ? Number(value) : sumValue(items),
            currency: 'USD',
        }),
        eventId
    );
}

// purchase = the meta_purchase object returned by POST /api/public/orders: the exact data the server
// sends to the Conversions API, with event_id = the order number, so Meta keeps only one of the two.
export function trackPixelPurchase(purchase) {
    if (!purchase?.event_id) {
        return;
    }

    trackPixelEvent(
        'Purchase',
        {
            content_type: 'product',
            content_ids: Array.isArray(purchase.content_ids) ? purchase.content_ids : [],
            contents: Array.isArray(purchase.contents) ? purchase.contents : [],
            num_items: Number(purchase.num_items) || 0,
            value: Number(purchase.value) || 0,
            currency: String(purchase.currency || 'USD'),
        },
        purchase.event_id
    );
}

// Purchase is sent once, right after payment: checkout leaves the paid order here, and the order
// confirmation page sends it and removes it. A refresh, or a visit from the email link, sends nothing.
const PENDING_PURCHASE_KEY = 'meta_pending_purchase';

export function savePendingPixelPurchase(purchase) {
    if (!purchase?.event_id) {
        return;
    }

    try {
        window.sessionStorage.setItem(PENDING_PURCHASE_KEY, JSON.stringify(purchase));
    } catch {
        // Ignore storage failures: the server-side Purchase is still sent.
    }
}

export function trackPendingPixelPurchase(orderNumber) {
    let purchase = null;
    try {
        purchase = JSON.parse(window.sessionStorage.getItem(PENDING_PURCHASE_KEY) || 'null');
    } catch {
        purchase = null;
    }

    if (!purchase?.event_id || String(purchase.event_id) !== String(orderNumber || '')) {
        return;
    }

    try {
        window.sessionStorage.removeItem(PENDING_PURCHASE_KEY);
    } catch {
        // Ignore storage failures.
    }

    trackPixelPurchase(purchase);
}

export function isFacebookPixelInitialized() {
    return isInitialized;
}

export function getFacebookBrowserId() {
    return readCookie('_fbp');
}

export function getFacebookClickId() {
    return readCookie('_fbc');
}

function readCookie(name) {
    if (typeof document === 'undefined') {
        return '';
    }

    const match = document.cookie.match(new RegExp(`(?:^|; )${name}=([^;]*)`));
    return match ? decodeURIComponent(match[1]) : '';
}
