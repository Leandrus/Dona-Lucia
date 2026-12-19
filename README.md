# Doña Lucía (`Dona-Lucia`)

Monitor automático de suministro eléctrico basado en un **NodeMCU ESP8266** (enchufado a la red eléctrica **sin** UPS, mientras el router Wi-Fi sí cuenta con mini UPS) y una **webapp pública de solo lectura** en PHP + MySQL/MariaDB.

> El nombre del directorio evita la `ñ` por compatibilidad con rutas y herramientas, pero el proyecto es **Doña Lucía** (referencia humorística a *Lucía = luz = electricidad*).

## Arquitectura

1. **NodeMCU ESP8266 (`firmware/dona_lucia_esp8266/`)**:
   - Cuando hay luz, se conecta al Wi-Fi, sincroniza hora por NTP y envía cada minuto:
     - Un ping `GET` a **Healthchecks.io** (opcional) para alertas instantáneas.
     - Un reporte `POST` JSON a `/api/ingest.php` autenticado con `X-Device-Key`.
   - Cuando se va la luz, el ESP8266 se apaga y deja de reportar.
2. **Backend PHP + MySQL (`web/`, `sql/`)**:
   - Registra heartbeats, detecta cortes (mediante cron `watchdog.php` y brechas de reinicio `boot_gap`), distingue microcortes de apagones reales, agrupa rebotes rápidos y calcula patrones históricos por franja horaria.
   - Opcionalmente envía resúmenes de corte/recuperación y pre-alertas estadísticas a **Telegram**.
3. **Webapp pública de solo lectura (`web/index.php`)**:
   - Cualquiera puede ver el estado actual (`CON LUZ` / `SIN LUZ`), KPIs, gráficos e historial y descargar CSV/JSON.
   - **No** hay formularios ni acciones para editar o crear registros desde la web.

## Seguridad para repositorio público en GitHub

Todo el código fuente, la estructura de la base de datos y las **plantillas** de configuración sí se guardan en GitHub.  
Lo único que queda **fuera de Git** (protegido por `.gitignore`) son tus archivos con **contraseñas y tokens reales**:

- `web/config/config.php` (tu clave MySQL, `device_api_key`, token de Telegram)
- `firmware/dona_lucia_esp8266/secrets.h` (tu clave Wi-Fi, URL de Healthchecks, `DEVICE_API_KEY`)
- `.env`, `.env.*`, `*.pdf`, logs y respaldos locales

En su lugar se suben las plantillas seguras `config.example.php` y `secrets.example.h`, que no contienen datos privados. Así cualquier persona puede ver cómo funciona el proyecto sin poder entrar a tu base de datos, falsificar pings ni leer tu Wi-Fi.

## Estructura del proyecto

```text
Dona-Lucia/
├── .gitignore
├── README.md
├── sql/
│   └── schema.sql
├── web/
│   ├── .htaccess
│   ├── index.php
│   ├── config/
│   │   └── config.example.php     (copiar a config.php en el hosting)
│   ├── src/
│   │   ├── bootstrap.php
│   │   ├── db.php
│   │   ├── telegram.php
│   │   └── analytics.php
│   ├── api/
│   │   ├── ingest.php             (POST autenticado con X-Device-Key)
│   │   ├── public.php             (GET público)
│   │   └── export.php             (GET CSV/JSON público)
│   ├── cron/
│   │   └── watchdog.php           (ejecutar cada 1 min vía CLI)
│   └── assets/
│       ├── css/style.css
│       └── js/app.js
└── firmware/
    └── dona_lucia_esp8266/
        ├── dona_lucia_esp8266.ino
        └── secrets.example.h      (copiar a secrets.h en tu PC)
```

## Despliegue de la Webapp (Hosting PHP + MySQL)

1. Crea una base de datos MySQL/MariaDB y su usuario en tu panel de hosting.
2. Importa [`sql/schema.sql`](sql/schema.sql) en esa base de datos (vía phpMyAdmin o CLI).
3. Sube el contenido de la carpeta `web/` a la raíz pública de tu subdominio (por ejemplo `public_html/`).
4. En el servidor, copia `config/config.example.php` a `config/config.php` y completa:
   - Credenciales de MySQL (`db.host`, `db.name`, `db.user`, `db.pass`).
   - `security.device_api_key`: una clave larga aleatoria (mín. 48 caracteres).
   - `app.timezone`: tu zona horaria (por defecto `America/Caracas`).
   - `telegram`: opcional (`enabled => true`, `bot_token`, `chat_id`).
5. Configura un **Cron Job** cada minuto ejecutando por CLI:
   ```bash
   php /ruta/completa/a/tu/web/cron/watchdog.php
   ```
   (Las carpetas `config/`, `src/` y `cron/` ya están bloqueadas por `.htaccess` para que nadie pueda abrirlas desde el navegador).

## Carga del Firmware (NodeMCU ESP8266 en Arduino IDE)

1. Instala el driver USB-serial **CP2102** (Silicon Labs) en tu PC si Windows no lo detecta.
2. En Arduino IDE, ve a **Preferencias → URLs adicionales de Gestor de Tarjetas** y agrega:
   ```text
   https://arduino.esp8266.com/stable/package_esp8266com_index.json
   ```
3. Instala el paquete **esp8266** desde el Gestor de Tarjetas.
4. Selecciona la placa **NodeMCU 1.0 (ESP-12E Module)**.
5. Copia `firmware/dona_lucia_esp8266/secrets.example.h` a `secrets.h` en la misma carpeta y rellena:
   - `WIFI_SSID` y `WIFI_PASSWORD`
   - `HEALTHCHECKS_URL` (opcional; déjalo `""` si no lo usas)
   - `WEBAPP_INGEST_URL` (ejemplo: `https://tu-subdominio.com/api/ingest.php`)
   - `DEVICE_API_KEY` (exactamente igual a `security.device_api_key` en `config.php`)
6. Conecta el NodeMCU con un **cable Micro-USB de datos** y presiona **Subir**.
7. Abre el Monitor Serie a **115200 baudios** para confirmar conexión Wi-Fi, sincronización NTP y respuestas `HTTP 200`.

### Testigo LED integrado
- **Parpadeo lento al inicio**: buscando Wi-Fi.
- **1 destello corto**: ping y reporte enviados correctamente.
- **3 destellos rápidos**: fallo temporal en Healthchecks o en la webapp (se reintenta en el próximo ciclo y los eventos fallidos se guardan en cola corta en RAM).

## Notas sobre pre-alertas
Las pre-alertas de **Doña Lucía** son **estimaciones probabilísticas** basadas en el historial de cortes por franja horaria. Solo se activan después de alcanzar `min_days_for_patterns` días observados (por defecto 7) y nunca garantizan que vaya a ocurrir un corte.
