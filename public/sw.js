/**
 * Mursal Offline-First Service Worker v2
 * Supports Desktop & Mobile PWA (App Shell + Dynamic Pages + JSON Data + Background Sync)
 */

const SHELL_CACHE = 'morsal-shell-v2';
const PAGES_CACHE = 'morsal-pages-v2';
const DATA_CACHE = 'morsal-data-v2';
const VALID_CACHES = [SHELL_CACHE, PAGES_CACHE, DATA_CACHE];

const OFFLINE_URL = '/offline.html';

const PRECACHE_SHELL_ASSETS = [
    '/offline.html',
    '/manifest.json',
    '/favicon.ico',
    '/assets/favicons/favicon.ico',
    '/assets/favicons/site.webmanifest',
    '/assets/css/offline-fonts.css',
    '/assets/js/cdn.min.js',
    '/assets/js/cdn.tailwindcss.js',
    '/assets/js/html5-qrcode.min.js',
    '/assets/js/qrcode.min.js',
    '/assets/js/mursal-offline-db.js',
    '/assets/js/mursal-offline-receipt.js',
    '/assets/js/mursal-sync-engine.js',
    '/assets/image/icon-192.png',
    '/assets/image/icon-512.png',
    '/assets/image/icon_without_bg.png',
    '/assets/favicons/favicon-96x96.png'
];

let isWarmingPages = false;

/**
 * Helper: Fetch with AbortController timeout
 */
function fetchWithTimeout(requestOrUrl, options = {}, timeoutMs = 5000) {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), timeoutMs);

    const fetchPromise = (requestOrUrl instanceof Request)
        ? fetch(requestOrUrl, { signal: controller.signal })
        : fetch(requestOrUrl, Object.assign({}, options, { signal: controller.signal }));

    return fetchPromise.finally(() => clearTimeout(timer));
}

/**
 * Helper: Broadcast message to all window clients
 */
async function broadcastToClients(payload) {
    try {
        const allClients = await self.clients.matchAll({
            type: 'window',
            includeUncontrolled: true
        });
        for (const client of allClients) {
            client.postMessage(payload);
        }
    } catch (_) {
        // Ignore client broadcast errors
    }
}

/**
 * Helper: Check if response redirected to /login
 */
function isRedirectedToLogin(response, originalPathname) {
    if (!response || !response.url) return false;
    try {
        const resUrl = new URL(response.url);
        return resUrl.pathname.startsWith('/login') && !originalPathname.startsWith('/login');
    } catch (_) {
        return response.url.includes('/login') && !originalPathname.startsWith('/login');
    }
}

/**
 * Helper: Classify static assets for App Shell Cache-First
 */
function isStaticAsset(url) {
    const p = url.pathname;
    if (p === '/livewire/update' || p === '/offline-sync/csrf' || p === '/offline-sync/bootstrap') {
        return false;
    }
    if (
        p === '/manifest.json' ||
        p === '/favicon.ico' ||
        p.startsWith('/assets/') ||
        p.startsWith('/js/') ||
        p.startsWith('/css/') ||
        p.startsWith('/images/') ||
        p.startsWith('/livewire/') ||
        p.startsWith('/vendor/') ||
        p.startsWith('/build/')
    ) {
        return true;
    }
    return /\.(?:woff2?|ttf|otf|eot|png|jpe?g|gif|webp|svg|ico|css|js|webmanifest)$/i.test(p);
}

/**
 * Helper: Classify JSON / Bootstrap data endpoints for Network-First (4s)
 */
function isDataEndpoint(url, request) {
    const p = url.pathname;
    if (p === '/offline-sync/csrf' || p === '/livewire/update') {
        return false;
    }
    if (
        p === '/offline-sync/bootstrap' ||
        p === '/customers/search' ||
        p.startsWith('/api/') ||
        (p.startsWith('/finance/cash-ledger/') && p.endsWith('/details'))
    ) {
        return true;
    }
    const accept = request.headers.get('Accept') || '';
    const xrw = request.headers.get('X-Requested-With') || '';
    if (accept.includes('application/json') && !accept.includes('text/html') && xrw === 'XMLHttpRequest') {
        return true;
    }
    return false;
}

/**
 * Helper: Classify never-cache sensitive routes
 */
function isNeverCachePath(pathname) {
    return (
        pathname === '/offline-sync/csrf' ||
        pathname === '/logout' ||
        pathname === '/livewire/update' ||
        pathname.startsWith('/sanctum/')
    );
}

// ============================================================================
// 1. INSTALL — Precache App Shell safely with Promise.allSettled
// ============================================================================
self.addEventListener('install', (event) => {
    event.waitUntil(
        (async () => {
            const shellCache = await caches.open(SHELL_CACHE);

            await Promise.allSettled(
                PRECACHE_SHELL_ASSETS.map(async (assetUrl) => {
                    try {
                        const response = await fetch(assetUrl, {
                            cache: 'reload',
                            credentials: 'same-origin'
                        });
                        if (response && response.ok) {
                            await shellCache.put(assetUrl, response.clone());
                        }
                    } catch (_) {
                        // Optional asset missing or temporarily unreachable — never abort SW install
                    }
                })
            );

            await self.skipWaiting();
        })()
    );
});

// ============================================================================
// 2. ACTIVATE — Purge outdated caches & claim clients immediately
// ============================================================================
self.addEventListener('activate', (event) => {
    event.waitUntil(
        (async () => {
            const keys = await caches.keys();
            await Promise.all(
                keys.map((key) => {
                    if (!VALID_CACHES.includes(key)) {
                        return caches.delete(key);
                    }
                    return Promise.resolve();
                })
            );
            await self.clients.claim();
        })()
    );
});

// ============================================================================
// 3. FETCH — Multi-tier Offline-First Strategy
// ============================================================================
self.addEventListener('fetch', (event) => {
    const { request } = event;

    // Ignore non-GET requests (POST/PUT/PATCH/DELETE handled by mursal-sync-engine.js)
    if (request.method !== 'GET') {
        return;
    }

    // Ignore non-http(s) schemes (chrome-extension://, data:, blob:, etc.)
    if (!request.url.startsWith('http://') && !request.url.startsWith('https://')) {
        return;
    }

    let url;
    try {
        url = new URL(request.url);
    } catch (_) {
        return;
    }

    // Ignore cross-origin analytics/extensions except Google Fonts if cached
    if (url.origin !== self.location.origin) {
        if (url.hostname.includes('fonts.googleapis.com') || url.hostname.includes('fonts.gstatic.com')) {
            event.respondWith(handleStaticAsset(request, event));
        }
        return;
    }

    // Never cache CSRF check, logout, or Livewire update
    if (isNeverCachePath(url.pathname)) {
        return;
    }

    // Tier A: Static Assets -> Cache-First (with background revalidate) in morsal-shell-v2
    if (isStaticAsset(url)) {
        event.respondWith(handleStaticAsset(request, event));
        return;
    }

    // Tier B: JSON / Bootstrap Data -> Network-First (4s timeout) in morsal-data-v2
    if (isDataEndpoint(url, request)) {
        event.respondWith(handleDataRequest(request, url));
        return;
    }

    // Tier C: HTML Navigation -> Network-First (5s timeout) in morsal-pages-v2
    const acceptHeader = request.headers.get('Accept') || '';
    if (request.mode === 'navigate' || acceptHeader.includes('text/html')) {
        event.respondWith(handleNavigationRequest(request, url));
        return;
    }
});

/**
 * Tier A: Cache-First with Stale-While-Revalidate background refresh
 */
async function handleStaticAsset(request, event) {
    const cache = await caches.open(SHELL_CACHE);

    let cached = await cache.match(request);
    if (!cached) {
        cached = await cache.match(request, { ignoreSearch: true });
    }

    const networkUpdatePromise = fetch(request)
        .then(async (networkRes) => {
            if (networkRes && (networkRes.ok || networkRes.type === 'opaque')) {
                try {
                    await cache.put(request, networkRes.clone());
                } catch (_) {
                    // Quota or opaque put error — ignore
                }
            }
            return networkRes;
        })
        .catch(() => null);

    if (cached) {
        if (event && typeof event.waitUntil === 'function') {
            event.waitUntil(networkUpdatePromise);
        }
        return cached;
    }

    const fresh = await networkUpdatePromise;
    if (fresh) {
        return fresh;
    }

    return new Response('', { status: 504, statusText: 'Offline Asset Unavailable' });
}

/**
 * Tier B: Network-First (4s timeout) for JSON / Bootstrap Data
 */
async function handleDataRequest(request, url) {
    const cache = await caches.open(DATA_CACHE);
    const cleanUrl = url.origin + url.pathname;

    try {
        const response = await fetchWithTimeout(request, {}, 4000);

        if (response && response.status === 200 && !isRedirectedToLogin(response, url.pathname)) {
            const contentType = response.headers.get('Content-Type') || '';
            if (contentType.includes('application/json')) {
                await cache.put(request.url, response.clone());
                if (url.pathname === '/offline-sync/bootstrap') {
                    await cache.put(cleanUrl, response.clone());
                }
            }
            return response;
        }

        if (response) {
            return response;
        }
    } catch (_) {
        // Network timed out or offline — fall through to cache
    }

    let cached = await cache.match(request.url);
    if (!cached) {
        cached = await cache.match(cleanUrl);
    }
    if (cached) {
        return cached;
    }

    return new Response(
        JSON.stringify({
            success: false,
            offline: true,
            data: [],
            message: 'أنت تعمل في وضع عدم الاتصال بالإنترنت'
        }),
        {
            status: 503,
            headers: { 'Content-Type': 'application/json; charset=utf-8' }
        }
    );
}

/**
 * Tier C: Network-First (5s timeout) for HTML Navigations
 */
async function handleNavigationRequest(request, url) {
    const pagesCache = await caches.open(PAGES_CACHE);
    const cleanUrl = url.origin + url.pathname;
    const normalizedCleanUrl = cleanUrl.length > url.origin.length + 1
        ? cleanUrl.replace(/\/+$/, '')
        : cleanUrl;

    // Do not cache /login or /register pages as offline app pages
    const isAuthPage = (
        url.pathname.startsWith('/login') ||
        url.pathname.startsWith('/register') ||
        url.pathname.startsWith('/verify-otp') ||
        url.pathname.startsWith('/password/')
    );

    try {
        const response = await fetchWithTimeout(request, {}, 5000);

        if (response && response.ok && !isAuthPage && !isRedirectedToLogin(response, url.pathname)) {
            const contentType = response.headers.get('Content-Type') || '';
            if (contentType.includes('text/html')) {
                await pagesCache.put(request.url, response.clone());
                await pagesCache.put(cleanUrl, response.clone());
                if (normalizedCleanUrl !== cleanUrl) {
                    await pagesCache.put(normalizedCleanUrl, response.clone());
                }
            }
        }

        if (response) {
            return response;
        }
    } catch (_) {
        // Offline or network timed out — fall back to cached pages
    }

    // 1. Exact URL match (including query parameters)
    let cachedPage = await pagesCache.match(request.url);
    if (cachedPage) return cachedPage;

    // 2. Clean origin + pathname match (without query string)
    cachedPage = await pagesCache.match(cleanUrl);
    if (cachedPage) return cachedPage;

    if (normalizedCleanUrl !== cleanUrl) {
        cachedPage = await pagesCache.match(normalizedCleanUrl);
        if (cachedPage) return cachedPage;
    }

    // Also check /index alias for shipmentpackage routes
    if (url.pathname === '/shipmentpackage/outgoing') {
        cachedPage = await pagesCache.match(url.origin + '/shipmentpackage/outgoing/index');
        if (cachedPage) return cachedPage;
    }

    // 3. Fallback to Offline Hub (/offline.html)
    const shellCache = await caches.open(SHELL_CACHE);
    const offlineFallback = (await shellCache.match(OFFLINE_URL)) || (await caches.match(OFFLINE_URL));
    if (offlineFallback) {
        return offlineFallback;
    }

    // Emergency inline RTL HTML if all caches were cleared while offline
    return new Response(
        '<!DOCTYPE html><html lang="ar" dir="rtl"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>وضع عدم الاتصال - مرسل</title></head><body style="font-family:system-ui,sans-serif;text-align:center;padding:48px 20px;background:#f8fafc;color:#0f172a;"><h2>انقطع الاتصال بالإنترنت</h2><p>هذه الصفحة غير محفوظة محلياً بعد.</p><p><a href="/dashboard" style="color:#f97316;font-weight:bold;">الانتقال للرئيسية</a></p></body></html>',
        {
            status: 200,
            headers: { 'Content-Type': 'text/html; charset=utf-8' }
        }
    );
}

// ============================================================================
// 4. MESSAGE LISTENER — Page Cache Warming & Skip Waiting
// ============================================================================
self.addEventListener('message', (event) => {
    const data = event.data;
    if (!data || typeof data !== 'object') return;

    if (data.type === 'SKIP_WAITING') {
        self.skipWaiting();
        return;
    }

    if (data.type === 'WARM_PAGES_CACHE' && Array.isArray(data.urls)) {
        if (isWarmingPages) return;
        event.waitUntil(warmPagesCache(data.urls));
    }
});

async function warmPagesCache(rawUrls) {
    isWarmingPages = true;
    try {
        const uniqueUrls = Array.from(
            new Set(
                rawUrls
                    .filter((u) => typeof u === 'string' && u.trim().length > 0)
                    .map((u) => {
                        try {
                            return new URL(u, self.location.origin).href;
                        } catch (_) {
                            return null;
                        }
                    })
                    .filter(Boolean)
            )
        );

        const total = uniqueUrls.length;
        if (total === 0) {
            await broadcastToClients({ type: 'WARM_COMPLETE', total: 0, cached: 0 });
            return;
        }

        const pagesCache = await caches.open(PAGES_CACHE);
        let done = 0;
        let cachedCount = 0;

        for (const fullUrl of uniqueUrls) {
            try {
                const parsed = new URL(fullUrl);
                const cleanUrl = parsed.origin + parsed.pathname;

                const response = await fetchWithTimeout(
                    fullUrl,
                    {
                        method: 'GET',
                        credentials: 'same-origin',
                        headers: {
                            'Accept': 'text/html,application/xhtml+xml',
                            'X-Mursal-Prefetch': '1'
                        }
                    },
                    8000
                );

                if (response && response.status === 200 && !isRedirectedToLogin(response, parsed.pathname)) {
                    const contentType = response.headers.get('Content-Type') || '';
                    if (contentType.includes('text/html')) {
                        await pagesCache.put(fullUrl, response.clone());
                        if (cleanUrl !== fullUrl) {
                            await pagesCache.put(cleanUrl, response.clone());
                        }
                        cachedCount++;
                    }
                }
            } catch (_) {
                // Continue warming remaining URLs even if one fails
            }

            done++;
            await broadcastToClients({
                type: 'WARM_PROGRESS',
                done,
                total,
                cached: cachedCount
            });

            // Small pacing delay so we never spike the server
            if (done < total) {
                await new Promise((resolve) => setTimeout(resolve, 160));
            }
        }

        await broadcastToClients({
            type: 'WARM_COMPLETE',
            total,
            cached: cachedCount
        });
    } finally {
        isWarmingPages = false;
    }
}

// ============================================================================
// 5. BACKGROUND SYNC — Trigger Outbox Sync on Connectivity Recovery
// ============================================================================
self.addEventListener('sync', (event) => {
    if (event.tag === 'mursal-outbox-sync') {
        event.waitUntil(
            broadcastToClients({ type: 'TRIGGER_OUTBOX_SYNC' })
        );
    }
});
