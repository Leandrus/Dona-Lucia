"use strict";

var SHELL_CACHE = "dona-lucia-shell-v1";
var API_CACHE = "dona-lucia-api-v1";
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
        // No bloquear la instalación si un recurso puntual falla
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

  // Nunca interceptar ingesta ni exportaciones
  if (url.pathname.indexOf("/api/ingest.php") !== -1 || url.pathname.indexOf("/api/export.php") !== -1) {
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

  // App shell y navegación: Network-First para reflejar actualizaciones rápido
  event.respondWith(
    fetch(req).then(function (response) {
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
