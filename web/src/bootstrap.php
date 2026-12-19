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

$configPath = __DIR__ . '/../config/config.php';
if (!is_file($configPath)) {
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "Configuración no encontrada. Copia web/config/config.example.php a web/config/config.php.\n");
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

/** @var array $config */
$config = require $configPath;

if (!is_array($config)) {
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "El archivo de configuración debe retornar un array PHP válido.\n");
        exit(1);
    }
    json_response(['ok' => false, 'error' => 'Configuración inválida.'], 500);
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
require_once __DIR__ . '/analytics.php';
