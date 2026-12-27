"use strict";

var SHELL_CACHE = "dona-lucia-shell-v4";
var API_CACHE = "dona-lucia-api-v4";
var SHELL_ASSETS = [
  "/",
  "/assets/css/style.css",
  "/assets/js/app.js",
  "/manifest.webmanifest",
  "/assets/icons/icon.svg",
  "/assets/icons/icon-192.png",
  "/assets/icons/icon-512.png",
  "/assets/icons/apple-touch-icon.png"
];

self.addEventListener("install", function (event) {
  event.waitUntil(
    caches.open(SHELL_CACHE).then(function (cache) {
      return cache.addAll(SHELL_ASSETS).catch(function () {
        return Promise.resolve();
      });
    }).then(function () {
      return self.skipWaiting();
    })
  );
});

self.addEventListener("activate", function (event) {
  event.waitUntil(
    caches.keys().then(function (keys) {
      return Promise.all(
        keys.map(function (key) {
          if (key !== SHELL_CACHE && key !== API_CACHE) {
            return caches.delete(key);
          }
          return Promise.resolve();
        })
      );
    }).then(function () {
      return self.clients.claim();
    })
  );
});

self.addEventListener("fetch", function (event) {
  var req = event.request;
  if (req.method !== "GET") {
    return;
  }

  var url;
  try {
    url = new URL(req.url);
  } catch (e) {
    return;
  }

  if (url.origin !== self.location.origin) {
    return;
  }

  // Nunca interceptar ingesta, exportaciones ni suscripciones push
  if (
    url.pathname.indexOf("/api/ingest.php") !== -1 ||
    url.pathname.indexOf("/api/export.php") !== -1 ||
    url.pathname.indexOf("/api/push-subscribe.php") !== -1
  ) {
    return;
  }

  // API pública: Network-First con fallback a última respuesta en caché
  if (url.pathname.indexOf("/api/public.php") !== -1) {
    event.respondWith(
      fetch(req).then(function (response) {
        if (response && response.ok) {
          var copy = response.clone();
          caches.open(API_CACHE).then(function (cache) {
            cache.put(req, copy);
          });
        }
        return response;
      }).catch(function () {
        return caches.match(req);
      })
    );
    return;
  }

  // App shell y navegación: Network-First revalidando caché HTTP (evita JS/CSS viejos)
  event.respondWith(
    fetch(req, { cache: "no-cache" }).then(function (response) {
      if (response && response.ok) {
        var copy = response.clone();
        caches.open(SHELL_CACHE).then(function (cache) {
          cache.put(req, copy);
        });
      }
      return response;
    }).catch(function () {
      return caches.match(req).then(function (cached) {
        if (cached) {
          return cached;
        }
        if (req.mode === "navigate") {
          return caches.match("/");
        }
        return undefined;
      });
    })
  );
});

// ---- Notificaciones Web Push públicas ----
self.addEventListener("push", function (event) {
  var data = {
    title: "Doña Lucía",
    body: "Actualización en el suministro eléctrico.",
    event: "info",
    url: "/",
    tag: "dona-lucia-event",
    timestamp: Date.now()
  };

  if (event.data) {
    try {
      var parsed = event.data.json();
      if (parsed && typeof parsed === "object") {
        if (parsed.title) data.title = String(parsed.title);
        if (parsed.body) data.body = String(parsed.body);
        if (parsed.event) data.event = String(parsed.event);
        if (parsed.url) data.url = String(parsed.url);
        if (parsed.tag) data.tag = String(parsed.tag);
        if (parsed.timestamp) data.timestamp = Number(parsed.timestamp) || Date.now();
      }
    } catch (e) {
      data.body = event.data.text() || data.body;
    }
  }

  var vibratePattern = data.event === "down"
    ? [250, 120, 250, 120, 400]
    : [140, 80, 140];

  event.waitUntil(
    self.registration.showNotification(data.title, {
      body: data.body,
      icon: "/assets/icons/icon-192.png",
      badge: "/assets/icons/icon-192.png",
      tag: data.tag,
      renotify: true,
      vibrate: vibratePattern,
      timestamp: data.timestamp,
      data: { url: data.url }
    })
  );
});

self.addEventListener("notificationclick", function (event) {
  event.notification.close();
  var targetUrl = (event.notification && event.notification.data && event.notification.data.url) || "/";

  event.waitUntil(
    self.clients.matchAll({ type: "window", includeUncontrolled: true }).then(function (clientList) {
      for (var i = 0; i < clientList.length; i++) {
        var client = clientList[i];
        if (client.url.indexOf(self.location.origin) === 0 && "focus" in client) {
          return client.focus();
        }
      }
      if (self.clients.openWindow) {
        return self.clients.openWindow(targetUrl);
      }
      return undefined;
    })
  );
});
