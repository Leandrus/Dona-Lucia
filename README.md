# Doña Lucía (`Dona-Lucia`)

Monitor automático de suministro eléctrico basado en un **NodeMCU ESP8266** (enchufado a la red eléctrica **sin** UPS, mientras el router Wi-Fi sí cuenta con mini UPS) y una **webapp pública de solo lectura** en PHP + MySQL/MariaDB.

> El nombre del directorio evita la `ñ` por compatibilidad con rutas y herramientas, pero el proyecto es **Doña Lucía**. Nació como un guiño simpático a la electricidad (*Lucía = luz*) y, por coincidencia etimológica, es literal: [Lucía](https://es.wikipedia.org/wiki/Luc%C3%ADa) proviene del latín *lux, lucis* («luz») y significa *«la que lleva la luz»* o *«nacida con las primeras luces del día»*.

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

- `.env` (si usas un `.env` global o local con variables `DONA_LUCIA_*`)
- `web/config/config.php` (alternativa si prefieres configurar mediante archivo PHP)
- `firmware/dona_lucia_esp8266/secrets.h` (tu clave Wi-Fi, URL de Healthchecks, `DEVICE_API_KEY`)
- `.env.*`, `*.pdf`, logs y respaldos locales

En su lugar se suben las plantillas seguras `.env.example`, `config.example.php` y `secrets.example.h`, que no contienen datos privados. Así cualquier persona puede ver cómo funciona el proyecto sin poder entrar a tu base de datos, falsificar pings ni leer tu Wi-Fi.

## Estructura del proyecto

```text
Dona-Lucia/
├── .htaccess                      (enruta la raíz hacia /web/ y bloquea carpetas internas)
├── .env.example                   (plantilla de variables DONA_LUCIA_* para .env global)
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
2. Importa [`sql/schema.sql`](sql/schema.sql) **una sola vez** en esa base de datos (vía phpMyAdmin o CLI). Usa `CREATE TABLE IF NOT EXISTS`, por lo que no se duplica si algún día se vuelve a correr.
3. Conecta el repositorio de GitHub a la raíz de tu subdominio (por ejemplo `subdomain_donalucia/`) **o** sube el contenido de `web/` si despliegas manualmente.
   - Si despliegas el repositorio completo desde GitHub, el archivo [`.htaccess`](.htaccess) de la raíz se encarga automáticamente de servir `web/` en `https://tu-subdominio.com/` (sin mostrar `/web/` en la URL) y de bloquear el acceso HTTP a `sql/`, `firmware/`, `web/config/`, `web/src/`, `web/cron/` y archivos ocultos.
4. Configura tus credenciales usando **una** de estas dos opciones (ninguna se sobrescribe al sincronizar GitHub):
   - **Opción A (recomendada con `.env` global)**: añade las variables con prefijo `DONA_LUCIA_` de [`.env.example`](.env.example) a tu archivo `.env` global (la app lo busca automáticamente en la raíz del proyecto y hasta 4 carpetas padre, por ejemplo `domains/leandrus.net/.env` o `/home/usuario/.env`):
     - `DONA_LUCIA_DB_HOST`, `DONA_LUCIA_DB_PORT`, `DONA_LUCIA_DB_NAME`, `DONA_LUCIA_DB_USER`, `DONA_LUCIA_DB_PASS`
     - `DONA_LUCIA_DEVICE_API_KEY` (clave larga aleatoria)
     - `DONA_LUCIA_SITE_NAME`, `DONA_LUCIA_TIMEZONE`
     - `DONA_LUCIA_TELEGRAM_ENABLED`, `DONA_LUCIA_TELEGRAM_BOT_TOKEN`, `DONA_LUCIA_TELEGRAM_CHAT_ID` (opcional)
   - **Opción B (`config.php`)**: copia `web/config/config.example.php` a `web/config/config.php` y completa tus credenciales allí.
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

## Notificaciones móviles gratuitas («Se fue Doña Lucía» / «Regresó Doña Lucía»)

Las 3 opciones incluidas son **100% gratuitas**:

### Opción 1: Telegram con 2 canales (tonos MP3 de voz en Android)
1. Crea un bot con `@BotFather` y copia su `bot_token`.
2. Crea **2 canales** en Telegram y agrega tu bot como administrador en ambos:
   - Canal de cortes → *«Se fue Doña Lucía»*
   - Canal de regreso → *«Regresó Doña Lucía»*
3. En Telegram (Android), abre cada canal → **Notificaciones → Personalizar → Sonido → Subir sonido** y carga tus 2 audios MP3 de voz.
4. Añade estas variables a tu `.env`:
   ```env
   DONA_LUCIA_TELEGRAM_ENABLED=true
   DONA_LUCIA_TELEGRAM_BOT_TOKEN=tu_bot_token
   DONA_LUCIA_TELEGRAM_CHAT_ID=-100...
   DONA_LUCIA_TELEGRAM_CHAT_ID_DOWN=-100...
   DONA_LUCIA_TELEGRAM_CHAT_ID_UP=-100...
   # Opcional: si lo pones, aparece el botón "Canal Telegram" en la web
   DONA_LUCIA_TELEGRAM_PUBLIC_URL=https://t.me/tu_canal
   ```

### Opción 2: `ntfy.sh` con 2 tópicos (open-source, tonos MP3 en Android)
1. Instala **ntfy** en tu Android (Play Store / F-Droid, gratis y sin cuenta obligatoria).
2. Elige 2 nombres de tópico difíciles de adivinar (ej. `donalucia-corte-x9k2` y `donalucia-luz-x9k2`) y suscríbete a ambos en la app.
3. En Android, mantén presionada la app **ntfy → Notificaciones** (o dentro de la configuración de cada tópico) y asigna un tono MP3 distinto a cada uno: *«Se fue Doña Lucía»* y *«Regresó Doña Lucía»*.
4. Añade estas variables a tu `.env`:
   ```env
   DONA_LUCIA_NTFY_ENABLED=true
   DONA_LUCIA_NTFY_SERVER=https://ntfy.sh
   DONA_LUCIA_NTFY_TOPIC_DOWN=donalucia-corte-x9k2
   DONA_LUCIA_NTFY_TOPIC_UP=donalucia-luz-x9k2
   ```

### Opción 3: Web Push público desde la PWA (sin instalar apps externas)
Permite que cualquier visitante pulse **Activar alertas** en la web/PWA y reciba notificaciones nativas (con el tono estándar del navegador/móvil):

1. Importa [`sql/migration_002_push.sql`](sql/migration_002_push.sql) en tu base de datos MySQL (una sola vez).
2. Genera tu par de claves VAPID por CLI:
   ```bash
   php web/cron/generate-vapid.php
   ```
3. Copia las 4 líneas `DONA_LUCIA_WEBPUSH_*` / `DONA_LUCIA_VAPID_*` a tu `.env` (no se suben a GitHub).

### Probar las notificaciones sin desconectar el ESP8266
```bash
php web/cron/test-notifications.php down
php web/cron/test-notifications.php up
```

## Notas sobre pre-alertas
Las pre-alertas de **Doña Lucía** son **estimaciones probabilísticas** basadas en el historial de cortes por franja horaria. Solo se activan después de alcanzar `min_days_for_patterns` días observados (por defecto 7) y nunca garantizan que vaya a ocurrir un corte.
