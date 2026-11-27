// App del técnico y Portal del cliente instalable (PWA): guarda las pantallas /campo y /portal
// y los archivos de la web la primera vez que se abre con conexión, para poder abrirla después sin señal.
// HU-POR-PWA (meta 04/12)
const CACHE = "erp-pwa-v2";

self.addEventListener("install", () => self.skipWaiting());

self.addEventListener("activate", (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) =>
        Promise.all(
          keys
            .filter((key) => (key.startsWith("erp-campo-") || key.startsWith("erp-pwa-")) && key !== CACHE)
            .map((key) => caches.delete(key))
        )
      )
      .then(() => self.clients.claim()),
  );
});

self.addEventListener("fetch", (event) => {
  const request = event.request;
  if (request.method !== "GET") return;
  const url = new URL(request.url);
  if (url.origin !== self.location.origin || url.pathname.startsWith("/api/")) return;

  // Las pantallas PWA (app del técnico y portal del cliente): primero la red (siempre la versión al día); sin señal, la guardada.
  if (request.mode === "navigate") {
    if (url.pathname.startsWith("/campo") || url.pathname.startsWith("/portal")) {
      const cacheKey = url.pathname.startsWith("/portal") ? "/portal" : "/campo";
      event.respondWith(
        fetch(request)
          .then((response) => {
            if (response.ok) {
              const copy = response.clone();
              caches.open(CACHE).then((cache) => cache.put(cacheKey, copy));
            }
            return response;
          })
          .catch(() => caches.match(cacheKey).then((cached) => cached || Response.error())),
      );
      return;
    }
  }

  // Archivos de la web con nombre único por versión (JS, CSS, fuentes, íconos): primero lo guardado.
  if (url.pathname.startsWith("/_next/static/") || url.pathname.startsWith("/fonts/") || url.pathname.startsWith("/icons/")) {
    event.respondWith(
      caches.match(request).then((cached) => cached || fetch(request).then((response) => {
        if (response.ok) {
          const copy = response.clone();
          caches.open(CACHE).then((cache) => cache.put(request, copy));
        }
        return response;
      })),
    );
  }
});
