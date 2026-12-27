<?php
declare(strict_types=1);

/**
 * Arranque común para endpoints y vistas de Doña Lucía.
 */

if (!function_exists('json_response')) {
    function json_response(array $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}

if (!function_exists('get_request_header')) {
    function get_request_header(string $name): ?string
    {
        $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        if (isset($_SERVER[$serverKey]) && is_string($_SERVER[$serverKey])) {
            return trim($_SERVER[$serverKey]);
        }

        if (function_exists('getallheaders')) {
            $headers = getallheaders();
            if (is_array($headers)) {
                foreach ($headers as $key => $value) {
                    if (strcasecmp((string) $key, $name) === 0 && is_string($value)) {
                        return trim($value);
                    }
                }
            }
        }

        return null;
    }
}

if (!function_exists('utc_now')) {
    function utc_now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }
}

if (!function_exists('parse_utc_datetime')) {
    function parse_utc_datetime(?string $value): ?DateTimeImmutable
    {
        if ($value === null || trim($value) === '') {
            return null;
        }
        $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', trim($value), new DateTimeZone('UTC'));
        if ($dt instanceof DateTimeImmutable) {
            return $dt;
        }
        try {
            return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
        } catch (Throwable) {
            return null;
        }
    }
}

if (!function_exists('to_local_iso')) {
    function to_local_iso(?string $utcDatetime, string $timezone): ?string
    {
        $dt = parse_utc_datetime($utcDatetime);
        if ($dt === null) {
            return null;
        }
        return $dt->setTimezone(new DateTimeZone($timezone))->format(DateTimeInterface::ATOM);
    }
}

if (!function_exists('format_duration')) {
    function format_duration(int $seconds): string
    {
        $seconds = max(0, $seconds);
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $secs = $seconds % 60;

        if ($hours > 0) {
            return sprintf('%dh %dm', $hours, $minutes);
        }
        if ($minutes > 0) {
            return sprintf('%dm %ds', $minutes, $secs);
        }
        return sprintf('%ds', $secs);
    }
}

if (!function_exists('load_dona_lucia_env')) {
    /**
     * Busca un archivo `.env` en el directorio raíz del proyecto y hasta 4 niveles padre
     * (compatible con un `.env` global del hosting) y extrae únicamente variables `DONA_LUCIA_*`.
     */
    function load_dona_lucia_env(string $startDir): array
    {
        $prefix = 'DONA_LUCIA_';
        $vars = [];

        // Variables ya presentes en el entorno del servidor (menor prioridad que el .env encontrado?
        // Aquí las recogemos y luego dejamos que el primer .env con DONA_LUCIA_* las complemente o sobrescriba si falta).
        $sources = [];
        foreach ($_ENV as $k => $v) {
            if (is_string($k) && str_starts_with($k, $prefix) && (is_string($v) || is_numeric($v))) {
                $sources[$k] = (string) $v;
            }
        }
        $envAll = getenv();
        if (is_array($envAll)) {
            foreach ($envAll as $k => $v) {
                if (is_string($k) && str_starts_with($k, $prefix) && is_string($v) && !array_key_exists($k, $sources)) {
                    $sources[$k] = $v;
                }
            }
        }

        $dir = rtrim($startDir, '/\\');
        for ($depth = 0; $depth <= 4; $depth++) {
            $candidate = $dir . DIRECTORY_SEPARATOR . '.env';
            if (@is_file($candidate) && @is_readable($candidate)) {
                $lines = @file($candidate, FILE_IGNORE_NEW_LINES);
                if (is_array($lines)) {
                    $foundInFile = [];
                    foreach ($lines as $rawLine) {
                        $line = trim($rawLine);
                        if ($line === '' || str_starts_with($line, '#')) {
                            continue;
                        }
                        if (str_starts_with($line, 'export ')) {
                            $line = ltrim(substr($line, 7));
                        }
                        $eqPos = strpos($line, '=');
                        if ($eqPos === false) {
                            continue;
                        }
                        $key = trim(substr($line, 0, $eqPos));
                        if (!str_starts_with($key, $prefix)) {
                            continue;
                        }
                        $value = ltrim(substr($line, $eqPos + 1));
                        $len = strlen($value);
                        if ($len >= 2) {
                            $first = $value[0];
                            $last = $value[$len - 1];
                            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                                $value = substr($value, 1, -1);
                                if ($first === '"') {
                                    $value = str_replace(['\\"', '\\\\'], ['"', '\\'], $value);
                                }
                            } else {
                                $value = rtrim($value);
                            }
                        } else {
                            $value = rtrim($value);
                        }
                        $foundInFile[$key] = $value;
                    }
                    if (!empty($foundInFile)) {
                        $vars = $foundInFile;
                        break;
                    }
                }
            }

            $parent = dirname($dir);
            if ($parent === $dir || $parent === '') {
                break;
            }
            $dir = $parent;
        }

        // Combinar: el .env encontrado tiene prioridad sobre defaults, y getenv()/$_ENV aportan lo que falte
        foreach ($sources as $k => $v) {
            if (!array_key_exists($k, $vars)) {
                $vars[$k] = $v;
            }
        }

        return $vars;
    }
}

if (!function_exists('env_to_bool')) {
    function env_to_bool(string $value): bool
    {
        return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on', 'si', 'sí'], true);
    }
}

$config = [
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'name' => '',
        'user' => '',
        'pass' => '',
        'charset' => 'utf8mb4',
    ],
    'security' => [
        'device_api_key' => '',
        'cron_secret' => '',
        'min_ping_gap_sec' => 5,
    ],
    'app' => [
        'site_name' => 'Doña Lucía',
        'timezone' => 'America/Caracas',
        'outage_threshold_sec' => 150,
        'micro_outage_max_sec' => 90,
        'bounce_merge_sec' => 120,
        'min_days_for_patterns' => 7,
        'prealert_risk_threshold' => 50,
        'heartbeat_retention_days' => 30,
    ],
    'telegram' => [
        'enabled' => false,
        'bot_token' => '',
        'chat_id' => '',
    ],
    'pushover' => [
        'enabled' => false,
        'app_token' => '',
        'user_key' => '',
        'device' => '',
        'sound_down' => 'se_fue_dona_lucia',
        'sound_up' => 'regreso_dona_lucia',
        'priority_down' => 1,
        'priority_up' => 0,
        'subscribe_url' => '',
        'app_url' => 'https://donalucia.leandrus.net/',
    ],
    'webpush' => [
        'enabled' => false,
        'subject' => 'mailto:admin@localhost',
        'public_key' => '',
        'private_key' => '',
        'max_subscriptions' => 500,
    ],
];

$configPath = __DIR__ . '/../config/config.php';
$hasConfigFile = is_file($configPath);
if ($hasConfigFile) {
    $fileConfig = require $configPath;
    if (!is_array($fileConfig)) {
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, "El archivo de configuración debe retornar un array PHP válido.\n");
            exit(1);
        }
        json_response(['ok' => false, 'error' => 'Configuración inválida.'], 500);
    }
    $config = array_replace_recursive($config, $fileConfig);
}

$envVars = load_dona_lucia_env(dirname(__DIR__, 2));
if (!empty($envVars)) {
    $envStringMap = [
        'DONA_LUCIA_DB_HOST' => ['db', 'host'],
        'DONA_LUCIA_DB_NAME' => ['db', 'name'],
        'DONA_LUCIA_DB_USER' => ['db', 'user'],
        'DONA_LUCIA_DB_PASS' => ['db', 'pass'],
        'DONA_LUCIA_DB_CHARSET' => ['db', 'charset'],
        'DONA_LUCIA_DEVICE_API_KEY' => ['security', 'device_api_key'],
        'DONA_LUCIA_CRON_SECRET' => ['security', 'cron_secret'],
        'DONA_LUCIA_SITE_NAME' => ['app', 'site_name'],
        'DONA_LUCIA_TIMEZONE' => ['app', 'timezone'],
        'DONA_LUCIA_TELEGRAM_BOT_TOKEN' => ['telegram', 'bot_token'],
        'DONA_LUCIA_TELEGRAM_CHAT_ID' => ['telegram', 'chat_id'],
        'DONA_LUCIA_PUSHOVER_APP_TOKEN' => ['pushover', 'app_token'],
        'DONA_LUCIA_PUSHOVER_USER_KEY' => ['pushover', 'user_key'],
        'DONA_LUCIA_PUSHOVER_DEVICE' => ['pushover', 'device'],
        'DONA_LUCIA_PUSHOVER_SOUND_DOWN' => ['pushover', 'sound_down'],
        'DONA_LUCIA_PUSHOVER_SOUND_UP' => ['pushover', 'sound_up'],
        'DONA_LUCIA_PUSHOVER_SUBSCRIBE_URL' => ['pushover', 'subscribe_url'],
        'DONA_LUCIA_APP_URL' => ['pushover', 'app_url'],
        'DONA_LUCIA_VAPID_SUBJECT' => ['webpush', 'subject'],
        'DONA_LUCIA_VAPID_PUBLIC_KEY' => ['webpush', 'public_key'],
        'DONA_LUCIA_VAPID_PRIVATE_KEY' => ['webpush', 'private_key'],
    ];
    foreach ($envStringMap as $envKey => [$section, $field]) {
        if (array_key_exists($envKey, $envVars)) {
            $config[$section][$field] = $envVars[$envKey];
        }
    }

    $envIntMap = [
        'DONA_LUCIA_DB_PORT' => ['db', 'port'],
        'DONA_LUCIA_MIN_PING_GAP_SEC' => ['security', 'min_ping_gap_sec'],
        'DONA_LUCIA_OUTAGE_THRESHOLD_SEC' => ['app', 'outage_threshold_sec'],
        'DONA_LUCIA_MICRO_OUTAGE_MAX_SEC' => ['app', 'micro_outage_max_sec'],
        'DONA_LUCIA_BOUNCE_MERGE_SEC' => ['app', 'bounce_merge_sec'],
        'DONA_LUCIA_MIN_DAYS_FOR_PATTERNS' => ['app', 'min_days_for_patterns'],
        'DONA_LUCIA_PREALERT_RISK_THRESHOLD' => ['app', 'prealert_risk_threshold'],
        'DONA_LUCIA_HEARTBEAT_RETENTION_DAYS' => ['app', 'heartbeat_retention_days'],
        'DONA_LUCIA_PUSHOVER_PRIORITY_DOWN' => ['pushover', 'priority_down'],
        'DONA_LUCIA_PUSHOVER_PRIORITY_UP' => ['pushover', 'priority_up'],
        'DONA_LUCIA_WEBPUSH_MAX_SUBS' => ['webpush', 'max_subscriptions'],
    ];
    foreach ($envIntMap as $envKey => [$section, $field]) {
        if (array_key_exists($envKey, $envVars) && trim($envVars[$envKey]) !== '') {
            $config[$section][$field] = (int) $envVars[$envKey];
        }
    }

    $envBoolMap = [
        'DONA_LUCIA_TELEGRAM_ENABLED' => ['telegram', 'enabled'],
        'DONA_LUCIA_PUSHOVER_ENABLED' => ['pushover', 'enabled'],
        'DONA_LUCIA_WEBPUSH_ENABLED' => ['webpush', 'enabled'],
    ];
    foreach ($envBoolMap as $envKey => [$section, $field]) {
        if (array_key_exists($envKey, $envVars) && trim($envVars[$envKey]) !== '') {
            $config[$section][$field] = env_to_bool($envVars[$envKey]);
        }
    }
}

$isConfigured = (
    trim((string) ($config['db']['name'] ?? '')) !== '' &&
    trim((string) ($config['db']['user'] ?? '')) !== '' &&
    trim((string) ($config['security']['device_api_key'] ?? '')) !== ''
);

if (!$hasConfigFile && !$isConfigured) {
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "Configuración no encontrada. Define variables DONA_LUCIA_* en tu .env o copia web/config/config.example.php a web/config/config.php.\n");
        exit(1);
    }
    $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
    if (str_contains($script, '/api/')) {
        json_response([
            'ok' => false,
            'error' => 'Servicio pendiente de configuración.',
        ], 503);
    }
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Doña Lucía aún está pendiente de configuración inicial.';
    exit;
}

if (!$isConfigured) {
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "Configuración incompleta. Revisa DB_NAME, DB_USER y DEVICE_API_KEY en tu .env o config.php.\n");
        exit(1);
    }
    $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
    if (str_contains($script, '/api/')) {
        json_response([
            'ok' => false,
            'error' => 'Configuración incompleta.',
        ], 503);
    }
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Doña Lucía tiene una configuración inicial incompleta.';
    exit;
}

$tz = (string) ($config['app']['timezone'] ?? 'UTC');
try {
    new DateTimeZone($tz);
} catch (Throwable) {
    $tz = 'UTC';
    $config['app']['timezone'] = $tz;
}
date_default_timezone_set('UTC');

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/telegram.php';
require_once __DIR__ . '/pushover.php';
require_once __DIR__ . '/webpush.php';
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/analytics.php';
