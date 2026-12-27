<?php
declare(strict_types=1);

/**
 * Plantilla de configuración para Doña Lucía.
 *
 * INSTRUCCIONES:
 * 1. Copia este archivo como `config.php` en esta misma carpeta.
 * 2. Rellena tus credenciales reales en `config.php`.
 * 3. `config.php` está en `.gitignore`, por lo que NUNCA se subirá a GitHub.
 */

return [
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => 'TU_BASE_DE_DATOS',
        'user' => 'TU_USUARIO_MYSQL',
        'pass' => 'TU_CONTRASENA_MYSQL',
        'charset' => 'utf8mb4',
    ],

    'security' => [
        // Genera una clave larga y aleatoria (ej. 48+ caracteres hexadecimales).
        // Debe coincidir con DEVICE_API_KEY en el firmware del ESP8266.
        'device_api_key' => 'CAMBIA_ESTA_CLAVE_POR_UNA_ALEATORIA_MUY_LARGA',

        // Opcional: solo necesario si ejecutas cron/watchdog.php vía HTTP en lugar de CLI.
        // Déjalo vacío ('') para permitir únicamente ejecución por CLI.
        'cron_secret' => '',

        // Mínimo de segundos entre pings consecutivos del mismo boot_id.
        'min_ping_gap_sec' => 5,
    ],

    'app' => [
        'site_name' => 'Doña Lucía',
        'timezone' => 'America/Caracas',

        // Segundos sin recibir señal antes de abrir un corte eléctrico.
        'outage_threshold_sec' => 150,

        // Cortes con duración menor o igual a este valor se clasifican como microcortes.
        'micro_outage_max_sec' => 90,

        // Si llega un reinicio dentro de esta ventana tras cerrar un corte, se cuenta como rebote.
        'bounce_merge_sec' => 120,

        // Días mínimos observados antes de emitir estimaciones de patrón / pre-alertas.
        'min_days_for_patterns' => 7,

        // Porcentaje histórico mínimo (0-100) para enviar una pre-alerta por Telegram.
        'prealert_risk_threshold' => 50,

        // Días que se conservan los registros crudos de la tabla heartbeats.
        'heartbeat_retention_days' => 30,
    ],

    'telegram' => [
        // Cambia a true si quieres resúmenes de corte/regreso y pre-alertas desde la webapp.
        'enabled' => false,
        'bot_token' => '',
        'chat_id' => '',
    ],

    'pushover' => [
        // Pushover permite elegir un sonido personalizado distinto para corte y regreso.
        'enabled' => false,
        'app_token' => '',
        // Acepta User Key personal o Delivery Group Key.
        'user_key' => '',
        'device' => '',
        'sound_down' => 'se_fue_dona_lucia',
        'sound_up' => 'regreso_dona_lucia',
        'priority_down' => 1,
        'priority_up' => 0,
        // Opcional: URL pública de suscripción del Delivery Group en Pushover.
        'subscribe_url' => '',
        'app_url' => 'https://donalucia.leandrus.net/',
    ],

    'webpush' => [
        // Web Push público para visitantes de la PWA (requiere sql/migration_002_push.sql y claves VAPID).
        'enabled' => false,
        'subject' => 'mailto:admin@tu-dominio.com',
        'public_key' => '',
        'private_key' => '',
        'max_subscriptions' => 500,
    ],
];
