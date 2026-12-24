// The app itself is kept here. Data never is: that is in IndexedDB, and what belongs to a patient is not kept at all.
const NAME = 'app-__VERSION__'
const FILES = __FILES__
const BASE = '__BASE__'

self.addEventListener('install', (e) => e.waitUntil(caches.open(NAME).then((c) => c.addAll([...FILES, BASE + '/'])).then(() => self.skipWaiting())))
self.addEventListener('activate', (e) => e.waitUntil(caches.keys().then((all) => Promise.all(all.filter((k) => k.startsWith('app-') && k !== NAME).map((k) => caches.delete(k)))).then(() => self.clients.claim())))
self.addEventListener('fetch', (e) => {
  const url = new URL(e.request.url)
  if (e.request.method !== 'GET' || url.origin !== location.origin || !url.pathname.startsWith(BASE + '/')) return
  const path = url.pathname.slice(BASE.length)
  if (/^\/(api|site|login|sso|l|o|admin|up)(\/|$)/.test(path)) return
  if (e.request.mode === 'navigate') {
    e.respondWith(fetch(e.request, { signal: AbortSignal.timeout(6000) }).then((r) => { if (r.ok) { const copy = r.clone(); caches.open(NAME).then((c) => c.put(BASE + '/', copy)) } return r.status >= 502 ? caches.match(BASE + '/').then((k) => k ?? r) : r }).catch(() => caches.match(BASE + '/')))
    return
  }
  if (path.startsWith('/build/') || path.startsWith('/brand/')) e.respondWith(caches.match(e.request).then((k) => k ?? fetch(e.request).then((r) => { if (r.ok) { const copy = r.clone(); caches.open(NAME).then((c) => c.put(e.request, copy)) } return r })))
})
