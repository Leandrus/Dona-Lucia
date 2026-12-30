(function () {
  "use strict";

  var API_URL = "api/public.php";
  var PUSH_SUBSCRIBE_URL = "api/push-subscribe.php";
  var REFRESH_MS = 30000;
  var lastData = null;
  var deferredInstallPrompt = null;
  var vapidPublicKey = null;
  var pushBusy = false;

  function formatDuration(sec) {
    if (sec === null || sec === undefined || isNaN(sec)) {
      return "—";
    }
    var s = Math.max(0, Math.floor(sec));
    var d = Math.floor(s / 86400);
    var h = Math.floor((s % 86400) / 3600);
    var m = Math.floor((s % 3600) / 60);
    var r = s % 60;
    if (d > 0) return d + "d " + h + "h";
    if (h > 0) return h + "h " + m + "m";
    if (m > 0) return m + "m " + r + "s";
    return r + "s";
  }

  function formatDateTime(iso, tz) {
    if (!iso) return "—";
    try {
      var date = new Date(iso);
      return new Intl.DateTimeFormat("es-VE", {
        timeZone: tz || undefined,
        day: "2-digit",
        month: "2-digit",
        year: "numeric",
        hour: "2-digit",
        minute: "2-digit",
        hour12: true
      }).format(date);
    } catch (e) {
      return iso;
    }
  }

  function setText(id, text) {
    var el = document.getElementById(id);
    if (el) el.textContent = text;
  }

  function showError(msg) {
    var banner = document.getElementById("error-banner");
    if (!banner) return;
    if (!msg) {
      banner.classList.add("hidden");
      banner.textContent = "";
      return;
    }
    banner.textContent = msg;
    banner.classList.remove("hidden");
  }

  function computeNiceScale(rawMax, steps, maxIntervals, defaultTop, defaultStep) {
    if (!rawMax || rawMax <= 0) {
      var defStep = defaultStep || 1;
      var defTop = defaultTop || defStep * 4;
      return {
        max: defTop,
        step: defStep,
        ticks: Math.max(1, Math.round(defTop / defStep))
      };
    }

    var limit = Math.max(2, maxIntervals || 5);
    var chosen = null;
    if (steps && steps.length) {
      for (var i = 0; i < steps.length; i++) {
        if (Math.ceil((rawMax - 1e-9) / steps[i]) <= limit) {
          chosen = steps[i];
          break;
        }
      }
    }
    if (chosen === null) {
      chosen = Math.ceil(rawMax / limit);
    }

    var tickCount = Math.max(1, Math.ceil((rawMax - 1e-9) / chosen));
    return {
      max: tickCount * chosen,
      step: chosen,
      ticks: tickCount
    };
  }

  function formatTickValue(val, useCleanDecimal) {
    if (useCleanDecimal) {
      return String(Number(val.toFixed(2)));
    }
    return String(Math.round(val));
  }

  function renderBars(canvasId, labels, values, options) {
    var canvas = document.getElementById(canvasId);
    if (!canvas) return;
    var parent = canvas.parentElement;
    var rect = parent ? parent.getBoundingClientRect() : { width: 320, height: 200 };
    var width = Math.max(120, Math.floor(rect.width));
    var height = Math.max(120, Math.floor(rect.height));
    var dpr = Math.min(window.devicePixelRatio || 1, 3);

    // No fijamos style.width/style.height inline: el CSS width:100%/height:100% manda
    canvas.width = Math.max(1, Math.floor(width * dpr));
    canvas.height = Math.max(1, Math.floor(height * dpr));

    var ctx = canvas.getContext("2d");
    if (!ctx) return;
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    ctx.clearRect(0, 0, width, height);

    var isCompact = width < 360;
    var rawMax = 0;
    for (var i = 0; i < values.length; i++) {
      if (values[i] > rawMax) rawMax = values[i];
    }

    var fontSize = isCompact ? 10 : 11;
    ctx.font = fontSize + "px -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif";

    var scale;
    var useCleanDecimal = !!(options && options.decimals);
    if (options && options.ySteps) {
      scale = computeNiceScale(
        rawMax,
        options.ySteps,
        options.maxIntervals || (isCompact ? 5 : 6),
        options.defaultTop,
        options.defaultStep
      );
    } else {
      var fallbackMax = rawMax > 0 ? rawMax : 1;
      var fallbackTicks = isCompact ? 3 : 4;
      scale = {
        max: fallbackMax,
        step: fallbackMax / fallbackTicks,
        ticks: fallbackTicks
      };
    }

    var maxVal = scale.max;
    var ticks = scale.ticks;
    var tickLabels = [];
    var maxLabelWidth = 0;
    for (var tl = 0; tl <= ticks; tl++) {
      var labelText = formatTickValue(tl * scale.step, useCleanDecimal);
      tickLabels.push(labelText);
      var measured = ctx.measureText(labelText).width;
      if (measured > maxLabelWidth) maxLabelWidth = measured;
    }

    var padLeft = Math.max(isCompact ? 30 : 36, Math.ceil(maxLabelWidth) + 12);
    var padRight = 8;
    var padTop = 14;
    var padBottom = isCompact ? 26 : 30;
    var chartW = Math.max(10, width - padLeft - padRight);
    var chartH = Math.max(10, height - padTop - padBottom);

    ctx.strokeStyle = "#262c38";
    ctx.lineWidth = 1;
    ctx.fillStyle = "#98a2b3";
    ctx.textAlign = "right";
    ctx.textBaseline = "middle";

    for (var t = 0; t <= ticks; t++) {
      var y = padTop + chartH - (chartH * t) / ticks;
      ctx.beginPath();
      ctx.moveTo(padLeft, y);
      ctx.lineTo(padLeft + chartW, y);
      ctx.stroke();

      ctx.fillText(tickLabels[t], padLeft - 6, y);
    }

    var count = Math.max(1, values.length);
    var slotW = chartW / count;
    var barW = Math.max(3, Math.min(24, slotW * 0.66));
    var color = (options && options.color) || "#38bdf8";
    var labelStep = (options && (isCompact && options.compactLabelStep ? options.compactLabelStep : options.labelStep)) || 1;

    ctx.textAlign = "center";
    ctx.textBaseline = "top";

    for (var j = 0; j < values.length; j++) {
      var val = values[j];
      var h = (val / maxVal) * chartH;
      var x = padLeft + j * slotW + (slotW - barW) / 2;
      var yBar = padTop + chartH - h;

      if (val > 0) {
        ctx.fillStyle = color;
        ctx.beginPath();
        var r = Math.min(4, barW / 2, h);
        ctx.moveTo(x, padTop + chartH);
        ctx.lineTo(x, yBar + r);
        ctx.quadraticCurveTo(x, yBar, x + r, yBar);
        ctx.lineTo(x + barW - r, yBar);
        ctx.quadraticCurveTo(x + barW, yBar, x + barW, yBar + r);
        ctx.lineTo(x + barW, padTop + chartH);
        ctx.closePath();
        ctx.fill();
      } else {
        ctx.fillStyle = "#222733";
        ctx.fillRect(x, padTop + chartH - 2, barW, 2);
      }

      if (j % labelStep === 0 || (j === values.length - 1 && (j % labelStep) > Math.floor(labelStep / 2))) {
        ctx.fillStyle = "#98a2b3";
        ctx.fillText(labels[j], padLeft + j * slotW + slotW / 2, padTop + chartH + 8);
      }
    }

    var sum = 0;
    for (var k = 0; k < values.length; k++) sum += values[k];
    if (sum === 0) {
      ctx.fillStyle = "rgba(152, 162, 179, 0.85)";
      ctx.textAlign = "center";
      ctx.textBaseline = "middle";
      ctx.font = (isCompact ? 11 : 12) + "px -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif";
      ctx.fillText("Sin apagones registrados", padLeft + chartW / 2, padTop + chartH / 2);
    }
  }

  function makeCell(label, text) {
    var td = document.createElement("td");
    td.setAttribute("data-label", label);
    td.textContent = text;
    return td;
  }

  function renderEvents(events, tz) {
    var tbody = document.getElementById("events-body");
    if (!tbody) return;
    tbody.innerHTML = "";

    if (!events || events.length === 0) {
      var emptyTr = document.createElement("tr");
      var emptyTd = document.createElement("td");
      emptyTd.colSpan = 5;
      emptyTd.className = "empty-cell";
      emptyTd.textContent = "Aún no hay cortes eléctricos registrados.";
      emptyTr.appendChild(emptyTd);
      tbody.appendChild(emptyTr);
      return;
    }

    for (var i = 0; i < events.length; i++) {
      var ev = events[i];
      var tr = document.createElement("tr");

      var tdType = document.createElement("td");
      tdType.setAttribute("data-label", "Tipo");
      var typeWrap = document.createElement("span");
      typeWrap.className = "type-cell-wrap";

      var badge = document.createElement("span");
      badge.className = "badge " + (ev.kind === "micro_outage" ? "pill-micro" : "pill-outage");
      badge.textContent = ev.kind === "micro_outage" ? "Microcorte" : "Apagón";
      typeWrap.appendChild(badge);

      if (ev.active) {
        var activeBadge = document.createElement("span");
        activeBadge.className = "badge pill-active";
        activeBadge.textContent = "En curso";
        typeWrap.appendChild(activeBadge);
      }
      tdType.appendChild(typeWrap);

      tr.appendChild(tdType);
      tr.appendChild(makeCell("Inicio", formatDateTime(ev.started_at, tz)));
      tr.appendChild(makeCell("Fin", ev.active ? "En curso…" : formatDateTime(ev.ended_at, tz)));
      tr.appendChild(makeCell("Duración", ev.duration_label || formatDuration(ev.duration_sec)));
      tr.appendChild(makeCell("Rebotes", String(ev.boot_count || 1)));
      tbody.appendChild(tr);
    }
  }

  function renderCharts(data) {
    var byHour = (data.charts && data.charts.by_hour) || [];
    var hourLabels = [];
    for (var h = 0; h < 24; h++) {
      var h12 = h % 12 === 0 ? 12 : h % 12;
      hourLabels.push(h12 + (h < 12 ? "a" : "p"));
    }
    renderBars("chart-by-hour", hourLabels, byHour, {
      color: "#ef4444",
      labelStep: 3,
      compactLabelStep: 4,
      decimals: false,
      ySteps: [1, 2, 5, 10, 20, 50],
      maxIntervals: 5,
      defaultStep: 1,
      defaultTop: 4
    });

    var daily = (data.charts && data.charts.daily_14d) || [];
    var dailyLabels = [];
    var dailyValues = [];
    for (var i = 0; i < daily.length; i++) {
      dailyLabels.push(daily[i].label || "");
      dailyValues.push(Number(daily[i].minutes || 0) / 60);
    }
    renderBars("chart-daily", dailyLabels, dailyValues, {
      color: "#38bdf8",
      labelStep: 2,
      compactLabelStep: 3,
      decimals: true,
      ySteps: [0.25, 0.5, 1, 1.5, 2, 3, 4, 6],
      maxIntervals: 6,
      defaultStep: 0.5,
      defaultTop: 2
    });
  }

  function renderRiskSlot(prefix, slotData, hideDetail) {
    var slot = document.getElementById("risk-" + prefix + "-slot");
    var data = slotData || {};
    if (slot) {
      slot.setAttribute("data-risk", data.level || "collecting");
    }
    setText(
      "risk-" + prefix + "-badge",
      data.risk_pct !== null && data.risk_pct !== undefined
        ? data.risk_pct + "% histórico"
        : "En recolección"
    );
    setText("risk-" + prefix + "-window", data.window_label || "—");
    setText("risk-" + prefix + "-label", data.label || "Recopilando historial");

    var detailEl = document.getElementById("risk-" + prefix + "-detail");
    if (detailEl) {
      if (hideDetail || !data.detail) {
        detailEl.textContent = "";
        detailEl.classList.add("hidden");
      } else {
        detailEl.textContent = data.detail;
        detailEl.classList.remove("hidden");
      }
    }
  }

  function renderDashboard(data) {
    lastData = data;
    var tz = data.timezone || undefined;
    var st = data.status || {};
    var risk = data.risk || {};
    var kpi30 = data.kpi_30d || {};
    var kpi7 = data.kpi_7d || {};

    var statusCard = document.getElementById("status-card");
    if (statusCard) {
      statusCard.setAttribute("data-status", st.code || "waiting");
    }
    setText("status-label", st.label || "Sin datos");

    if (st.code === "online") {
      setText(
        "status-duration",
        st.current_duration_label ? "Continuo desde hace " + st.current_duration_label : "Recibiendo señal normal"
      );
    } else if (st.code === "offline") {
      setText(
        "status-duration",
        st.current_duration_label ? "Sin luz desde hace " + st.current_duration_label : "Interrupción detectada"
      );
    } else {
      setText("status-duration", "En espera del primer reporte del ESP8266");
    }

    if (st.last_signal_at) {
      var ago = st.seconds_since_last_signal !== null ? " (hace " + formatDuration(st.seconds_since_last_signal) + ")" : "";
      setText("status-last-signal", "Última señal: " + formatDateTime(st.last_signal_at, tz) + ago);
    } else {
      setText("status-last-signal", "Última señal: ninguna registrada aún");
    }

    var currentRisk = risk.current || risk;
    var nextRisk = risk.next || risk;
    var bothCollecting = (currentRisk.level === "collecting" && nextRisk.level === "collecting");

    renderRiskSlot("current", currentRisk, bothCollecting);
    renderRiskSlot("next", nextRisk, bothCollecting);

    var noteEl = document.getElementById("risk-collecting-note");
    if (noteEl) {
      if (bothCollecting && currentRisk.detail) {
        noteEl.textContent = currentRisk.detail;
        noteEl.classList.remove("hidden");
      } else {
        noteEl.classList.add("hidden");
      }
    }

    setText("kpi-outages", String(kpi30.outages ?? 0));
    setText("kpi-outages-7d", "Últimos 7 días: " + String(kpi7.outages ?? 0));
    setText("kpi-micro", String(kpi30.micro_outages ?? 0));
    setText("kpi-micro-7d", "Últimos 7 días: " + String(kpi7.micro_outages ?? 0));
    setText("kpi-downtime", formatDuration(kpi30.total_downtime_sec ?? 0));
    setText("kpi-avg", "Promedio por apagón: " + formatDuration(kpi30.avg_outage_sec ?? 0));
    setText(
      "kpi-uptime",
      kpi30.uptime_pct !== undefined ? Number(kpi30.uptime_pct).toFixed(2) + "%" : "—"
    );

    configureNotificationControls(data.notifications || {});
    renderCharts(data);
    renderEvents(data.events || [], tz);
  }

  function loadData() {
    fetch(API_URL, { cache: "no-store" })
      .then(function (res) {
        if (!res.ok) {
          throw new Error("HTTP " + res.status);
        }
        return res.json();
      })
      .then(function (json) {
        if (!json || !json.ok) {
          throw new Error((json && json.error) || "Respuesta inválida");
        }
        showError("");
        renderDashboard(json);
      })
      .catch(function (err) {
        showError("No se pudieron cargar los datos en vivo (" + err.message + "). Reintentando automáticamente…");
      });
  }

  // ---- Redimensionado fluido de gráficos ----
  var resizeTimer = null;
  function scheduleChartRedraw() {
    if (!lastData) return;
    if (resizeTimer) clearTimeout(resizeTimer);
    resizeTimer = setTimeout(function () {
      renderCharts(lastData);
    }, 80);
  }

  if (typeof ResizeObserver === "function") {
    var ro = new ResizeObserver(scheduleChartRedraw);
    var wraps = document.querySelectorAll(".canvas-wrap");
    for (var w = 0; w < wraps.length; w++) {
      ro.observe(wraps[w]);
    }
  } else {
    window.addEventListener("resize", scheduleChartRedraw);
    window.addEventListener("orientationchange", scheduleChartRedraw);
  }

  // ---- PWA: Service Worker e instalación ----
  function isStandaloneMode() {
    return (
      (window.matchMedia && window.matchMedia("(display-mode: standalone)").matches) ||
      window.navigator.standalone === true
    );
  }

  function isIosSafari() {
    var ua = window.navigator.userAgent || "";
    var isIos = /iPad|iPhone|iPod/.test(ua) && !window.MSStream;
    var isSafari = /Safari/.test(ua) && !/CriOS|FxiOS|EdgiOS|OPiOS/.test(ua);
    return isIos && isSafari;
  }

  function setupPwa() {
    if ("serviceWorker" in navigator) {
      window.addEventListener("load", function () {
        navigator.serviceWorker.register("sw.js").then(function (reg) {
          if (reg && typeof reg.update === "function") {
            reg.update().catch(function () {});
          }
        }).catch(function () {
          // Registro silencioso: no interrumpir el panel si el navegador lo restringe
        });
      });
    }

    var installBtn = document.getElementById("install-app-btn");
    var iosHint = document.getElementById("ios-install-hint");
    var iosHintClose = document.getElementById("ios-hint-close");

    if (iosHintClose && iosHint) {
      iosHintClose.addEventListener("click", function () {
        iosHint.classList.add("hidden");
      });
    }

    if (!installBtn || isStandaloneMode()) {
      return;
    }

    if (isIosSafari()) {
      installBtn.classList.remove("hidden");
      installBtn.addEventListener("click", function () {
        if (iosHint) {
          iosHint.classList.toggle("hidden");
        }
      });
    }

    window.addEventListener("beforeinstallprompt", function (event) {
      event.preventDefault();
      deferredInstallPrompt = event;
      installBtn.classList.remove("hidden");
    });

    installBtn.addEventListener("click", function () {
      if (!deferredInstallPrompt) {
        return;
      }
      var promptEvent = deferredInstallPrompt;
      deferredInstallPrompt = null;
      promptEvent.prompt();
      promptEvent.userChoice.then(function () {
        installBtn.classList.add("hidden");
      }).catch(function () {
        // Ignorar si el usuario cancela
      });
    });

    window.addEventListener("appinstalled", function () {
      deferredInstallPrompt = null;
      installBtn.classList.add("hidden");
      if (iosHint) {
        iosHint.classList.add("hidden");
      }
    });
  }

  // ---- Notificaciones públicas: Web Push (PWA) ----
  function urlBase64ToUint8Array(base64String) {
    var padding = "=".repeat((4 - (base64String.length % 4)) % 4);
    var base64 = (base64String + padding).replace(/-/g, "+").replace(/_/g, "/");
    var rawData = window.atob(base64);
    var outputArray = new Uint8Array(rawData.length);
    for (var i = 0; i < rawData.length; i++) {
      outputArray[i] = rawData.charCodeAt(i);
    }
    return outputArray;
  }

  function updatePushButtonUi(subscribed) {
    var btn = document.getElementById("push-toggle-btn");
    if (!btn) return;
    btn.classList.toggle("is-subscribed", !!subscribed);
    btn.textContent = subscribed ? "Alertas activas" : "Activar alertas";
  }

  function syncPushSubscriptionState() {
    if (!("serviceWorker" in navigator) || !("PushManager" in window)) {
      return;
    }
    navigator.serviceWorker.ready.then(function (reg) {
      return reg.pushManager.getSubscription();
    }).then(function (sub) {
      updatePushButtonUi(!!sub);
    }).catch(function () {
      // Ignorar errores de estado inicial
    });
  }

  function configureNotificationControls(notif) {
    var pushBtn = document.getElementById("push-toggle-btn");
    if (!pushBtn) return;

    var supported = (
      "serviceWorker" in navigator &&
      "PushManager" in window &&
      "Notification" in window
    );
    if (notif.webpush_enabled && notif.vapid_public_key && supported) {
      vapidPublicKey = notif.vapid_public_key;
      pushBtn.classList.remove("hidden");
      syncPushSubscriptionState();
    } else {
      vapidPublicKey = null;
      pushBtn.classList.add("hidden");
    }
  }

  function toggleWebPush() {
    if (pushBusy || !vapidPublicKey) return;
    var btn = document.getElementById("push-toggle-btn");
    if (!btn) return;

    pushBusy = true;
    btn.disabled = true;

    navigator.serviceWorker.ready.then(function (reg) {
      return reg.pushManager.getSubscription().then(function (existing) {
        if (existing) {
          var endpoint = existing.endpoint;
          return fetch(PUSH_SUBSCRIBE_URL, {
            method: "POST",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify({ action: "unsubscribe", endpoint: endpoint })
          }).then(function () {
            return existing.unsubscribe();
          }).then(function () {
            updatePushButtonUi(false);
          });
        }

        return Notification.requestPermission().then(function (permission) {
          if (permission !== "granted") {
            throw new Error("Permiso de notificaciones denegado en el navegador.");
          }
          return reg.pushManager.subscribe({
            userVisibleOnly: true,
            applicationServerKey: urlBase64ToUint8Array(vapidPublicKey)
          });
        }).then(function (sub) {
          var json = sub.toJSON();
          return fetch(PUSH_SUBSCRIBE_URL, {
            method: "POST",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify({
              action: "subscribe",
              endpoint: json.endpoint,
              keys: json.keys
            })
          }).then(function (res) {
            return res.json().then(function (data) {
              if (!res.ok || !data || !data.ok) {
                throw new Error((data && data.error) || "No se pudo guardar la suscripción.");
              }
              updatePushButtonUi(true);
            });
          });
        });
      });
    }).catch(function (err) {
      showError(err && err.message ? err.message : "No se pudieron configurar las alertas.");
    }).finally(function () {
      pushBusy = false;
      btn.disabled = false;
    });
  }

  // Recargar rápido al volver a abrir la app o recuperar conexión
  var pushToggleBtn = document.getElementById("push-toggle-btn");
  if (pushToggleBtn) {
    pushToggleBtn.addEventListener("click", toggleWebPush);
  }
  document.addEventListener("visibilitychange", function () {
    if (document.visibilityState === "visible") {
      loadData();
    }
  });
  window.addEventListener("online", loadData);

  setupPwa();
  loadData();
  setInterval(loadData, REFRESH_MS);
})();
