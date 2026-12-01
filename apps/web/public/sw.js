// App del técnico y Portal del cliente instalable (PWA): guarda las pantallas /campo y /portal
// y los archivos de la web la primera vez que se abre con conexión, para poder abrirla después sin señal.
// HU-POR-PWA (meta 04/12)
const CACHE = "erp-pwa-v4";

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
  // El portal guarda cada página con su propia ruta: sin señal se abre la que se pidió (o el inicio
  // si nunca se abrió), no la última visitada. Activar el acceso no se guarda: lleva un enlace de un solo uso.
  if (request.mode === "navigate") {
    const portal = url.pathname.startsWith("/portal");
    if ((url.pathname.startsWith("/campo") || portal) && !url.pathname.startsWith("/portal/activate")) {
      const cacheKey = portal ? url.pathname.replace(/\/+$/, "") || "/portal" : "/campo";
      event.respondWith(
        fetch(request)
          .then((response) => {
            if (response.ok && !response.redirected) {
              const copy = response.clone();
              caches.open(CACHE).then((cache) => cache.put(cacheKey, copy));
            }
            return response;
          })
          .catch(() => caches.match(cacheKey)
            .then((cached) => cached || (portal ? caches.match("/portal") : undefined))
            .then((cached) => cached || Response.error())),
      );
      return;
    }
  }

  // Archivos de la web con nombre único por versión (JS, CSS, fuentes, íconos): primero lo guardado.
  if (url.pathname.startsWith("/_next/static/") || url.pathname.startsWith("/fonts/") || url.pathname.startsWith("/icons/") || url.pathname.startsWith("/brand/")) {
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

// Avisos al celular del portal (Web Push, HU-POR-PWA): título, texto y la página del portal que abre.
self.addEventListener("push", (event) => {
  let data = {};
  try { data = event.data ? event.data.json() : {}; } catch (e) { data = { body: event.data ? event.data.text() : "" }; }
  const title = data.title || "IntelectaERP";
  event.waitUntil(
    self.registration.showNotification(title, {
      body: data.body || "",
      tag: data.tag || undefined,
      renotify: Boolean(data.tag),
      icon: "/brand/intelectaerp-app-192.png",
      badge: "/brand/intelectaerp-app-192.png",
      data: { url: typeof data.url === "string" && data.url.startsWith("/portal") ? data.url : "/portal" },
    }),
  );
});

self.addEventListener("notificationclick", (event) => {
  event.notification.close();
  const target = new URL(event.notification.data?.url || "/portal", self.location.origin).href;
  event.waitUntil(
    self.clients.matchAll({ type: "window", includeUncontrolled: true }).then((windows) => {
      const open = windows.find((w) => w.url.startsWith(self.location.origin + "/portal"));
      if (open) return open.navigate(target).then((w) => (w || open).focus());
      return self.clients.openWindow(target);
    }),
  );
});
