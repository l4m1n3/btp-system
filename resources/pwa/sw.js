/*
 * BTP — service worker (servi par /sw.js, version injectée par PwaController).
 *  - assets (Vite, Livewire, icônes) : cache d'abord, mis en cache à l'installation ;
 *  - pages : réseau d'abord, copie gardée pour la consultation hors-ligne ;
 *  - saisies hors-ligne : envoyées par la synchronisation en arrière-plan (Background Sync) si dispo.
 */
const VERSION = '__VERSION__';
const CACHE_STATIQUE = 'btp-statique-' + VERSION;
const CACHE_PAGES = 'btp-pages';
const PAGE_HORS_LIGNE = '/offline.html';
const DELAI_RESEAU_MS = 6000;

importScripts('/pwa/offline-core.js?v=' + VERSION);

const A_PRECACHER = [
    PAGE_HORS_LIGNE,
    '/manifest.webmanifest',
    '/icons/icon-192.png',
    '/icons/icon-512.png',
    '/pwa/offline-core.js?v=' + VERSION,
];

// Jamais en cache : documents, exports, justificatifs, API, synchronisation, déconnexion.
const JAMAIS = [/^\/documents\//, /^\/depenses\/\d+\/justificatif/, /^\/api\//, /^\/hors-ligne\//, /^\/logout/, /^\/login/, /^\/sw\.js/, /^\/livewire\/(update|upload|preview)/];

self.addEventListener('install', (event) => {
    event.waitUntil((async () => {
        const cache = await caches.open(CACHE_STATIQUE);
        await cache.addAll(A_PRECACHER);
        try {
            const manifeste = await (await fetch('/build/manifest.json', { cache: 'no-store' })).json();
            const fichiers = new Set();
            Object.values(manifeste).forEach((e) => {
                if (e.file) fichiers.add('/build/' + e.file);
                (e.css || []).forEach((c) => fichiers.add('/build/' + c));
            });
            await cache.addAll([...fichiers]);
        } catch (e) { /* mode dev (vite) : pas de manifeste */ }
        await self.skipWaiting();
    })());
});

self.addEventListener('activate', (event) => {
    event.waitUntil((async () => {
        const noms = await caches.keys();
        await Promise.all(noms.filter((n) => n.startsWith('btp-statique-') && n !== CACHE_STATIQUE).map((n) => caches.delete(n)));
        await self.clients.claim();
    })());
});

function estPage(request) {
    return request.mode === 'navigate' || request.headers.get('X-Livewire-Navigate') !== null
        || (request.headers.get('Accept') || '').includes('text/html');
}

async function cacheDabord(request) {
    const cache = await caches.open(CACHE_STATIQUE);
    const enCache = await cache.match(request, { ignoreSearch: false });
    if (enCache) return enCache;
    const r = await fetch(request);
    if (r.ok) cache.put(request, r.clone());
    return r;
}

async function reseauDabord(request, url) {
    const cache = await caches.open(CACHE_PAGES);
    const cle = url.pathname + url.search;
    try {
        const r = await Promise.race([
            fetch(request),
            new Promise((_, rej) => setTimeout(() => rej(new Error('délai')), DELAI_RESEAU_MS)),
        ]);
        // On ne garde pas une redirection vers la connexion, ni une erreur.
        if (r.ok && !r.redirected && (r.headers.get('Content-Type') || '').includes('text/html')) {
            cache.put(cle, r.clone());
        }
        return r;
    } catch (e) {
        const enCache = await cache.match(cle) || await cache.match(url.pathname);
        if (enCache) return enCache;
        if (request.mode === 'navigate') return (await caches.match(PAGE_HORS_LIGNE)) || Response.error();
        return Response.error();
    }
}

self.addEventListener('fetch', (event) => {
    const request = event.request;
    if (request.method !== 'GET') return;
    const url = new URL(request.url);

    // Polices et autres ressources externes : en cache si possible (rafraîchies en arrière-plan).
    if (url.origin !== self.location.origin) {
        if (request.destination === 'font' || request.destination === 'style') {
            event.respondWith(caches.open(CACHE_STATIQUE).then(async (cache) => {
                const enCache = await cache.match(request);
                const reseau = fetch(request).then((r) => { if (r.ok || r.type === 'opaque') cache.put(request, r.clone()); return r; }).catch(() => enCache);
                return enCache || reseau;
            }));
        }
        return;
    }
    if (JAMAIS.some((re) => re.test(url.pathname))) return;

    if (url.pathname.startsWith('/build/') || url.pathname.startsWith('/icons/') || url.pathname.startsWith('/pwa/')
        || /^\/livewire\/livewire(\.min)?\.js/.test(url.pathname) || url.pathname === '/manifest.webmanifest' || url.pathname === '/favicon.ico') {
        event.respondWith(cacheDabord(request));
        return;
    }
    if (estPage(request)) {
        event.respondWith(reseauDabord(request, url));
    }
});

// Synchronisation en arrière-plan : le navigateur réveille le service worker quand le réseau revient.
self.addEventListener('sync', (event) => {
    if (event.tag === 'btp-sync') {
        event.waitUntil(self.BTPOffline.synchroniser().then((bilan) => {
            if (bilan.horsLigne || bilan.restant > 0) throw new Error('à réessayer'); // le navigateur relancera
        }));
    }
});

self.addEventListener('message', (event) => {
    const data = event.data || {};
    if (data.type === 'deconnexion') {
        // Les pages en cache contiennent des données de l'utilisateur : on les efface.
        event.waitUntil(caches.delete(CACHE_PAGES));
    }
    if (data.type === 'sync') event.waitUntil(self.BTPOffline.synchroniser());
    if (data.type === 'prechauffer') {
        // Demandé par une page connectée : garde en cache les pages utiles hors-ligne (ex. /terrain).
        // Jamais depuis la page de connexion : une requête concurrente écraserait la session en cours d'ouverture.
        // Une page après l'autre, pour ne pas surcharger le serveur ni une connexion faible.
        event.waitUntil(caches.open(CACHE_PAGES).then(async (cache) => {
            for (const url of data.urls || []) {
                try {
                    const r = await fetch(url, { credentials: 'same-origin', redirect: 'manual' });
                    if (r.ok && r.type === 'basic') await cache.put(url, r);
                } catch (e) { break; /* réseau perdu : on arrête */ }
            }
        }));
    }
    if (data.type === 'skip-waiting') self.skipWaiting();
});
