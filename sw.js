const SHELL = 'pos-shell-v23';
const IMGS = 'pos-img-v2';
const IMG_LIMIT = 400; // ~a few hundred photos max on the device
const BASE = new URL('./', self.location).href;

self.addEventListener('install', e => {
    e.waitUntil(caches.open(SHELL).then(c => c.addAll([
        new URL('manifest.json', BASE).href,
        new URL('assets/icon-192.png', BASE).href,
        new URL('assets/icon-512.png', BASE).href,
        new URL('assets/icon-192-maskable.png', BASE).href,
        new URL('assets/icon-512-maskable.png', BASE).href,
        new URL('assets/default-logo.png', BASE).href,
        new URL('assets/default-product.png', BASE).href
    ]).catch(() => { })));
    self.skipWaiting();
});

self.addEventListener('activate', e => {
    e.waitUntil(
        caches.keys()
            .then(keys => Promise.all(keys.filter(k => k !== SHELL && k !== IMGS).map(k => caches.delete(k))))
            .then(() => self.clients.claim())
    );
});

self.addEventListener('message', e => {
    if (e.data === 'skipWaiting') {
        self.skipWaiting();
    }
    if (e.data === 'clearUserCache') {
        caches.delete(SHELL);
    }
});

function isImageRequest(url, req) {
    if (req.method !== 'GET') return false;
    if (url.pathname.includes('get_product_image')) return true;
    if (url.pathname.includes('/assets/') && (url.pathname.endsWith('.png') || url.pathname.endsWith('.webp') || url.pathname.endsWith('.jpg') || url.pathname.endsWith('.jpeg'))) return true;
    if (url.hostname.endsWith('.supabase.co') && url.pathname.includes('/storage/v1/object/public/')) return true;
    if (url.hostname.endsWith('.cloudinary.com') && url.pathname.includes('/image/upload/')) return true;
    return false;
}

function isStaticAssetRequest(url, req) {
    if (req.method !== 'GET') return false;
    if (url.hostname !== location.hostname) return false;
    return url.pathname.includes('/assets/') && (url.pathname.endsWith('.css') || url.pathname.endsWith('.js'));
}

async function trimCache(cacheName, max) {
    const cache = await caches.open(cacheName);
    const keys = await cache.keys();
    while (keys.length > max) {
        await cache.delete(keys[0]);
        keys.shift();
    }
}

self.addEventListener('fetch', e => {
    const req = e.request;
    const url = new URL(req.url);

    // State-changing calls (form POSTs, login, logout, API mutations) — NEVER intercept! Always direct to native browser network stack
    if (req.method !== 'GET') {
        return;
    }

    // Dynamic API requests (?api=...) — always live network, never cached by SW.
    if (url.searchParams.has('api')) {
        return; // pass straight through to network
    }

    // Never intercept auth/session transitions (login, logout, signup, forgot, reset)
    const pageParam = url.searchParams.get('page');
    if (pageParam === 'logout' || pageParam === 'login' || pageParam === 'signup' || pageParam === 'forgot' || pageParam === 'reset') {
        return;
    }

    // ── VERSIONED STATIC ASSETS (CSS/JS under /assets/): cache-first ──
    if (isStaticAssetRequest(url, req)) {
        e.respondWith((async () => {
            const cache = await caches.open(SHELL);
            const hit = await cache.match(req);
            if (hit) return hit;
            try {
                const resp = await fetch(req);
                if (resp && resp.status === 200) {
                    await cache.put(req, resp.clone());
                }
                return resp;
            } catch (err) {
                return hit || Response.error();
            }
        })());
        return;
    }

    // ── IMAGES: cache-first (instant after first view, works offline) ──
    if (isImageRequest(url, req)) {
        e.respondWith((async () => {
            const cache = await caches.open(IMGS);
            const hit = await cache.match(req);
            if (hit) return hit;
            try {
                const resp = await fetch(req);
                if (resp && (resp.status === 200 || resp.type === 'opaque')) {
                    await cache.put(req, resp.clone());
                    trimCache(IMGS, IMG_LIMIT);
                }
                return resp;
            } catch (err) {
                return Response.error();
            }
        })());
        return;
    }

    // ── APP HTML NAVIGATION: Always live network (fresh user session) with clean offline screen fallback ──
    if (req.mode === 'navigate') {
        e.respondWith((async () => {
            try {
                // Direct live network request — ensures account switches, logins, and session state are 100% instant
                return await fetch(req);
            } catch (err) {
                // If offline or network disconnected, show the clean offline screen
                const dashUrl = new URL('./?page=dashboard', self.location).href;
                return new Response(`<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Offline — ProCast</title>
<style>
body{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;background:#0a1628;color:#f8fafc;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0;padding:20px;text-align:center;box-sizing:border-box;}
.box{background:#112240;padding:36px 24px;border-radius:16px;max-width:440px;width:100%;border:1.5px solid rgba(255,255,255,0.1);box-shadow:0 20px 40px rgba(0,0,0,0.5);}
.icon{font-size:3rem;margin-bottom:12px;}
h1{font-size:1.35rem;margin:0 0 10px;color:#38bdf8;}
p{color:#94a3b8;font-size:0.92rem;line-height:1.5;margin-bottom:24px;}
.btn{display:block;width:100%;box-sizing:border-box;padding:12px;border-radius:10px;font-weight:700;font-size:.95rem;text-decoration:none;cursor:pointer;margin-bottom:10px;border:none;}
.btn-primary{background:#2563eb;color:#fff;}
.btn-secondary{background:rgba(255,255,255,0.08);color:#f8fafc;border:1px solid rgba(255,255,255,0.15);}
</style>
</head>
<body>
<div class="box">
<div class="icon" style="display:flex;justify-content:center;margin-bottom:12px;"><svg viewBox="0 0 24 24" width="48" height="48" fill="none" stroke="#38bdf8" stroke-width="2"><line x1="1" y1="1" x2="23" y2="23"/><path d="M16.72 11.06A10.94 10.94 0 0 1 19 12.55"/><path d="M5 12.55a10.94 10.94 0 0 1 5.17-2.39"/><path d="M10.71 5.05A16 16 0 0 1 22.58 9"/><path d="M1.42 9a15.91 15.91 0 0 1 4.7-2.88"/><path d="M8.53 16.11a6 6 0 0 1 6.95 0"/><line x1="12" y1="20" x2="12.01" y2="20"/></svg></div>
<h1>Device Offline</h1>
<p>You are currently offline. Please check your network connection and reload.</p>
<button class="btn btn-primary" onclick="location.reload()">Retry Connection</button>
<a href="${dashUrl}" class="btn btn-secondary">Back to Dashboard</a>
</div>
</body>
</html>`, { headers: { 'Content-Type': 'text/html; charset=utf-8' } });
            }
        })());
        return;
    }

    // ── CDN libraries: cache-first (immutable) ──
    if (url.hostname !== location.hostname) {
        e.respondWith((async () => {
            const cache = await caches.open(SHELL);
            const hit = await cache.match(req);
            if (hit) return hit;
            try {
                const resp = await fetch(req);
                if (resp && resp.status === 200) await cache.put(req, resp.clone());
                return resp;
            } catch (err) {
                return hit || Response.error();
            }
        })());
        return;
    }
});
