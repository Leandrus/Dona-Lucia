/**
 * Doña Lucía — Firmware para NodeMCU ESP8266 (ESP-12E / ESP-12F + CP2102)
 *
 * Función:
 *   1. Conectarse al Wi-Fi (respaldado por mini UPS) y medir el tiempo de reconexión.
 *   2. Sincronizar hora UTC mediante NTP.
 *   3. Enviar heartbeat GET a healthchecks.io (si está configurado).
 *   4. Enviar POST JSON a la webapp Doña Lucía con cabecera X-Device-Key.
 *   5. Mantener una cola corta en RAM (hasta 5 eventos) por si el hosting no responde.
 *   6. Usar el LED integrado (LED_BUILTIN) como testigo visual.
 *
 * Placa recomendada en Arduino IDE: NodeMCU 1.0 (ESP-12E Module)
 * Velocidad de monitor serie: 115200 baudios
 */

#include <ESP8266WiFi.h>
#include <ESP8266HTTPClient.h>
#include <WiFiClient.h>
#include <WiFiClientSecureBearSSL.h>
#include <time.h>

#if __has_include("secrets.h")
  #include "secrets.h"
#else
  #error "Falta secrets.h. Copia secrets.example.h a secrets.h y coloca tus credenciales reales."
#endif

// ---- Configuración interna ----
static const unsigned long WIFI_RETRY_DELAY_MS   = 5000UL;
static const unsigned long WIFI_RESTART_AFTER_MS = 300000UL; // 5 min sin Wi-Fi -> reiniciar
static const unsigned long NTP_WAIT_TIMEOUT_MS   = 12000UL;
static const uint16_t      HTTP_TIMEOUT_MS       = 8000;
static const uint8_t       MAX_PENDING_EVENTS    = 5;

struct PendingEvent {
  char payload[280];
};

static PendingEvent eventQueue[MAX_PENDING_EVENTS];
static uint8_t queueCount = 0;

static char bootId[40];
static unsigned long initialReconnectMs = 0;
static unsigned long lastPingMs = 0;
static unsigned long wifiLostSinceMs = 0;
static bool bootEventSent = false;

// ---- LED integrado (en ESP8266 suele ser activo en LOW) ----
static void ledSet(bool on) {
  digitalWrite(LED_BUILTIN, on ? LOW : HIGH);
}

static void ledBlink(uint8_t times, uint16_t onMs, uint16_t offMs) {
  for (uint8_t i = 0; i < times; i++) {
    ledSet(true);
    delay(onMs);
    ledSet(false);
    if (i + 1 < times) {
      delay(offMs);
    }
  }
}

// ---- Generador de boot_id único por arranque ----
static void generateBootId() {
  uint32_t chip = ESP.getChipId();
  uint32_t rnd1 = ESP.random();
  uint32_t rnd2 = ESP.random();
  snprintf(bootId, sizeof(bootId), "%06lX-%08lX-%04lX",
           (unsigned long)(chip & 0xFFFFFF),
           (unsigned long)rnd1,
           (unsigned long)(rnd2 & 0xFFFF));
}

// ---- Sincronización NTP (UTC) ----
static bool syncNtp(unsigned long timeoutMs) {
  configTime(0, 0, "pool.ntp.org", "time.google.com", "time.nist.gov");
  unsigned long start = millis();
  time_t now = time(nullptr);
  while (now < 1704067200 && (millis() - start) < timeoutMs) {
    delay(250);
    now = time(nullptr);
  }
  return now >= 1704067200;
}

static bool getUtcTimestamp(char* out, size_t outLen) {
  time_t now = time(nullptr);
  if (now < 1704067200) {
    out[0] = '\0';
    return false;
  }
  struct tm utcTm;
  gmtime_r(&now, &utcTm);
  strftime(out, outLen, "%Y-%m-%d %H:%M:%S", &utcTm);
  return true;
}

// ---- Conexión / reconexión Wi-Fi ----
static bool ensureWifiConnected(bool isBoot) {
  if (WiFi.status() == WL_CONNECTED) {
    wifiLostSinceMs = 0;
    return true;
  }

  unsigned long connectStart = millis();
  if (wifiLostSinceMs == 0) {
    wifiLostSinceMs = connectStart;
  }

  Serial.print(F("[WiFi] Conectando a red..."));
  WiFi.mode(WIFI_STA);
  WiFi.setAutoReconnect(true);
  WiFi.persistent(false);
  WiFi.begin(WIFI_SSID, WIFI_PASSWORD);

  unsigned long attemptStart = millis();
  while (WiFi.status() != WL_CONNECTED && (millis() - attemptStart) < 25000UL) {
    ledSet(true);
    delay(150);
    ledSet(false);
    delay(350);
    Serial.print('.');
  }
  Serial.println();

  if (WiFi.status() == WL_CONNECTED) {
    unsigned long elapsed = millis() - connectStart;
    if (isBoot && initialReconnectMs == 0) {
      initialReconnectMs = elapsed;
    }
    wifiLostSinceMs = 0;
    Serial.print(F("[WiFi] Conectado. IP local: "));
    Serial.print(WiFi.localIP());
    Serial.print(F(" | RSSI: "));
    Serial.print(WiFi.RSSI());
    Serial.println(F(" dBm"));
    return true;
  }

  Serial.println(F("[WiFi] No se pudo conectar en este intento."));
  if ((millis() - wifiLostSinceMs) >= WIFI_RESTART_AFTER_MS) {
    Serial.println(F("[WiFi] Tiempo límite alcanzado. Reiniciando ESP8266..."));
    delay(200);
    ESP.restart();
  }
  return false;
}

// ---- Utilidad HTTP GET/POST con soporte HTTP y HTTPS ----
static int performHttpGet(const char* url) {
  if (url == nullptr || url[0] == '\0') {
    return -1;
  }
  bool isHttps = (strncmp(url, "https://", 8) == 0);
  HTTPClient http;
  http.setTimeout(HTTP_TIMEOUT_MS);

  if (isHttps) {
    std::unique_ptr<BearSSL::WiFiClientSecure> client(new BearSSL::WiFiClientSecure);
#if ALLOW_INSECURE_TLS
    client->setInsecure();
#endif
    if (!http.begin(*client, url)) {
      return -1;
    }
    int code = http.GET();
    http.end();
    return code;
  }

  WiFiClient plainClient;
  if (!http.begin(plainClient, url)) {
    return -1;
  }
  int code = http.GET();
  http.end();
  return code;
}

static int performIngestPost(const char* url, const char* jsonPayload) {
  if (url == nullptr || url[0] == '\0') {
    return -1;
  }
  bool isHttps = (strncmp(url, "https://", 8) == 0);
  HTTPClient http;
  http.setTimeout(HTTP_TIMEOUT_MS);

  if (isHttps) {
    std::unique_ptr<BearSSL::WiFiClientSecure> client(new BearSSL::WiFiClientSecure);
#if ALLOW_INSECURE_TLS
    client->setInsecure();
#endif
    if (!http.begin(*client, url)) {
      return -1;
    }
    http.addHeader("Content-Type", "application/json");
    http.addHeader("X-Device-Key", DEVICE_API_KEY);
    int code = http.POST(jsonPayload);
    http.end();
    return code;
  }

  WiFiClient plainClient;
  if (!http.begin(plainClient, url)) {
    return -1;
  }
  http.addHeader("Content-Type", "application/json");
  http.addHeader("X-Device-Key", DEVICE_API_KEY);
  int code = http.POST(jsonPayload);
  http.end();
  return code;
}

// ---- Cola corta en RAM ----
static void enqueueEvent(const char* payload) {
  if (queueCount < MAX_PENDING_EVENTS) {
    strncpy(eventQueue[queueCount].payload, payload, sizeof(eventQueue[queueCount].payload) - 1);
    eventQueue[queueCount].payload[sizeof(eventQueue[queueCount].payload) - 1] = '\0';
    queueCount++;
    return;
  }
  // Descartar el más antiguo para priorizar los eventos recientes
  for (uint8_t i = 1; i < MAX_PENDING_EVENTS; i++) {
    memcpy(&eventQueue[i - 1], &eventQueue[i], sizeof(PendingEvent));
  }
  strncpy(eventQueue[MAX_PENDING_EVENTS - 1].payload, payload, sizeof(eventQueue[0].payload) - 1);
  eventQueue[MAX_PENDING_EVENTS - 1].payload[sizeof(eventQueue[0].payload) - 1] = '\0';
}

static void flushQueue() {
  uint8_t sent = 0;
  while (sent < queueCount) {
    int code = performIngestPost(WEBAPP_INGEST_URL, eventQueue[sent].payload);
    if (code >= 200 && code < 300) {
      Serial.print(F("[Webapp] Evento pendiente enviado. HTTP "));
      Serial.println(code);
      sent++;
    } else {
      Serial.print(F("[Webapp] Error reenviando pendiente. HTTP "));
      Serial.println(code);
      break;
    }
  }
  if (sent > 0) {
    for (uint8_t i = sent; i < queueCount; i++) {
      memcpy(&eventQueue[i - sent], &eventQueue[i], sizeof(PendingEvent));
    }
    queueCount -= sent;
  }
}

static void buildEventJson(char* out, size_t outLen, const char* eventType, bool includeReconnect) {
  unsigned long uptimeSec = millis() / 1000UL;
  int rssi = WiFi.RSSI();
  char utcBuf[24];
  bool hasUtc = getUtcTimestamp(utcBuf, sizeof(utcBuf));

  if (includeReconnect && hasUtc) {
    snprintf(out, outLen,
             "{\"boot_id\":\"%s\",\"event_type\":\"%s\",\"uptime_sec\":%lu,\"reconnect_ms\":%lu,\"rssi\":%d,\"device_time_utc\":\"%s\"}",
             bootId, eventType, uptimeSec, initialReconnectMs, rssi, utcBuf);
  } else if (includeReconnect) {
    snprintf(out, outLen,
             "{\"boot_id\":\"%s\",\"event_type\":\"%s\",\"uptime_sec\":%lu,\"reconnect_ms\":%lu,\"rssi\":%d,\"device_time_utc\":null}",
             bootId, eventType, uptimeSec, initialReconnectMs, rssi);
  } else if (hasUtc) {
    snprintf(out, outLen,
             "{\"boot_id\":\"%s\",\"event_type\":\"%s\",\"uptime_sec\":%lu,\"reconnect_ms\":null,\"rssi\":%d,\"device_time_utc\":\"%s\"}",
             bootId, eventType, uptimeSec, rssi, utcBuf);
  } else {
    snprintf(out, outLen,
             "{\"boot_id\":\"%s\",\"event_type\":\"%s\",\"uptime_sec\":%lu,\"reconnect_ms\":null,\"rssi\":%d,\"device_time_utc\":null}",
             bootId, eventType, uptimeSec, rssi);
  }
}

static void sendHeartbeat(bool isBoot) {
  bool anyError = false;

  // 1. Ping a Healthchecks.io (opcional)
  if (HEALTHCHECKS_URL[0] != '\0') {
    int hcCode = performHttpGet(HEALTHCHECKS_URL);
    if (hcCode >= 200 && hcCode < 300) {
      Serial.print(F("[HC] Ping OK. HTTP "));
      Serial.println(hcCode);
    } else {
      Serial.print(F("[HC] Error en ping. HTTP "));
      Serial.println(hcCode);
      anyError = true;
    }
  }

  // 2. Vaciar eventos pendientes en cola (si existen)
  if (queueCount > 0) {
    flushQueue();
  }

  // 3. Enviar evento actual a la webapp Doña Lucía
  char payload[280];
  buildEventJson(payload, sizeof(payload), isBoot ? "boot" : "ping", isBoot);

  int webCode = performIngestPost(WEBAPP_INGEST_URL, payload);
  if (webCode >= 200 && webCode < 300) {
    Serial.print(F("[Webapp] Reporte OK ("));
    Serial.print(isBoot ? F("boot") : F("ping"));
    Serial.print(F("). HTTP "));
    Serial.println(webCode);
    if (isBoot) {
      bootEventSent = true;
    }
  } else {
    Serial.print(F("[Webapp] Fallo al reportar. HTTP "));
    Serial.println(webCode);
    enqueueEvent(payload);
    anyError = true;
  }

  // Testigo visual: 1 destello corto = todo OK, 3 rápidos = hubo error
  if (anyError) {
    ledBlink(3, 80, 80);
  } else {
    ledBlink(1, 120, 0);
  }
}

void setup() {
  pinMode(LED_BUILTIN, OUTPUT);
  ledSet(false);

  Serial.begin(115200);
  delay(200);
  Serial.println();
  Serial.println(F("=== Doña Lucía (ESP8266 NodeMCU) ==="));

  generateBootId();
  Serial.print(F("[Boot] ID: "));
  Serial.println(bootId);

  if (ensureWifiConnected(true)) {
    if (syncNtp(NTP_WAIT_TIMEOUT_MS)) {
      char utcBuf[24];
      getUtcTimestamp(utcBuf, sizeof(utcBuf));
      Serial.print(F("[NTP] Hora sincronizada UTC: "));
      Serial.println(utcBuf);
    } else {
      Serial.println(F("[NTP] No sincronizado todavía; el servidor usará su hora UTC."));
    }
    sendHeartbeat(true);
  }

  lastPingMs = millis();
}

void loop() {
  unsigned long now = millis();

  if (WiFi.status() != WL_CONNECTED) {
    delay(WIFI_RETRY_DELAY_MS);
    if (ensureWifiConnected(!bootEventSent)) {
      syncNtp(5000UL);
      sendHeartbeat(!bootEventSent);
      lastPingMs = millis();
    }
    return;
  }

  if ((now - lastPingMs) >= PING_INTERVAL_MS) {
    lastPingMs = now;
    if (time(nullptr) < 1704067200) {
      syncNtp(3000UL);
    }
    sendHeartbeat(!bootEventSent);
  }

  delay(200);
}
