/* IntraHT Service Worker
   - Nur statische Dateien werden zwischengespeichert.
   - API-Antworten und HTML-Seiten (enthalten Nutzerdaten) werden NIE gecacht.
   - Offline: freundliche Hinweisseite statt Browserfehler. */
const VERSION = "intraht-v4";
const STATIC = [
  "offline.html",
  "assets/css/app.css",
  "assets/js/intraht.js",
  "assets/icons/icon-192.png",
  "assets/icons/icon-512.png",
  "manifest.webmanifest"
];

self.addEventListener("install", (e) => {
  e.waitUntil(caches.open(VERSION).then((c) => c.addAll(STATIC)).then(() => self.skipWaiting()));
});

self.addEventListener("activate", (e) => {
  e.waitUntil(
    caches.keys().then((keys) => Promise.all(keys.filter((k) => k !== VERSION).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener("fetch", (e) => {
  const req = e.request;
  const url = new URL(req.url);
  if (req.method !== "GET" || url.origin !== location.origin) return;
  if (url.pathname.includes("/api/")) return; // immer live

  if (req.mode === "navigate") {
    e.respondWith(fetch(req).catch(() => caches.match("offline.html")));
    return;
  }
  if (/\.(?:css|js|png|woff2|webmanifest)$/.test(url.pathname)) {
    // Netzwerk zuerst, damit Updates sofort greifen; Cache nur als Offline-Rückfall.
    e.respondWith(
      fetch(req)
        .then((res) => {
          if (res.ok) { const copy = res.clone(); caches.open(VERSION).then((c) => c.put(req, copy)); }
          return res;
        })
        .catch(() => caches.match(req, { ignoreSearch: true }))
    );
  }
});
