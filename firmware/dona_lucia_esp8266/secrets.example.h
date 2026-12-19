#pragma once

/**
 * Plantilla de credenciales para el NodeMCU ESP8266 (Doña Lucía).
 *
 * INSTRUCCIONES:
 * 1. Copia este archivo como `secrets.h` dentro de esta misma carpeta.
 * 2. Completa tus datos reales en `secrets.h`.
 * 3. `secrets.h` está en `.gitignore`, por lo que NUNCA se subirá a GitHub.
 */

// Red Wi-Fi (respaldada por tu mini UPS)
#define WIFI_SSID "TU_RED_WIFI"
#define WIFI_PASSWORD "TU_CONTRASENA_WIFI"

// URL completa de ping de Healthchecks.io (déjala vacía "" si no la usarás)
#define HEALTHCHECKS_URL "https://hc-ping.com/TU-UUID-AQUI"

// URL del endpoint de ingesta de tu webapp Doña Lucía
#define WEBAPP_INGEST_URL "https://tu-subdominio.com/api/ingest.php"

// Debe coincidir exactamente con `security.device_api_key` en web/config/config.php
#define DEVICE_API_KEY "CAMBIA_ESTA_CLAVE_POR_UNA_ALEATORIA_MUY_LARGA"

// Intervalo entre heartbeats en milisegundos (60000 ms = 1 minuto)
#define PING_INTERVAL_MS 60000UL

// 1 = permite TLS sin validar certificado (más simple en ESP8266 para pruebas / hosting compartido)
// 0 = validación estricta TLS (requiere cargar CA raíz / fingerprint con BearSSL)
#define ALLOW_INSECURE_TLS 1
