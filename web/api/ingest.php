<?php
declare(strict_types=1);

/**
 * Endpoint privado de ingesta para el NodeMCU ESP8266.
 * Método permitido: POST
 * Cabecera requerida: X-Device-Key
 */

require_once __DIR__ . '/../src/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    json_response(['ok' => false, 'error' => 'Método no permitido.'], 405);
}

$expectedKey = (string) ($config['security']['device_api_key'] ?? '');
$providedKey = get_request_header('X-Device-Key') ?? '';

if (
    $expectedKey === '' ||
    str_starts_with($expectedKey, 'CAMBIA_ESTA_CLAVE') ||
    $providedKey === '' ||
    !hash_equals($expectedKey, $providedKey)
) {
    json_response(['ok' => false, 'error' => 'No autorizado.'], 401);
}

$rawBody = file_get_contents('php://input', false, null, 0, 2049);
if ($rawBody === false || $rawBody === '' || strlen($rawBody) > 2048) {
    json_response(['ok' => false, 'error' => 'Payload inválido o demasiado grande.'], 400);
}

$payload = json_decode($rawBody, true);
if (!is_array($payload)) {
    json_response(['ok' => false, 'error' => 'JSON inválido.'], 400);
}

$bootId = trim((string) ($payload['boot_id'] ?? ''));
if ($bootId === '' || strlen($bootId) > 64 || !preg_match('/^[a-zA-Z0-9._-]+$/', $bootId)) {
    json_response(['ok' => false, 'error' => 'boot_id inválido.'], 400);
}

$eventType = (string) ($payload['event_type'] ?? 'ping');
if ($eventType !== 'boot' && $eventType !== 'ping') {
    json_response(['ok' => false, 'error' => 'event_type inválido.'], 400);
}

$uptimeSec = isset($payload['uptime_sec']) ? max(0, min(315360000, (int) $payload['uptime_sec'])) : 0;
$reconnectMs = isset($payload['reconnect_ms']) && $payload['reconnect_ms'] !== null
    ? max(0, min(3600000, (int) $payload['reconnect_ms']))
    : null;
$rssi = isset($payload['rssi']) && $payload['rssi'] !== null
    ? max(-127, min(20, (int) $payload['rssi']))
    : null;

$deviceTimeUtc = null;
if (!empty($payload['device_time_utc']) && is_string($payload['device_time_utc'])) {
    $parsedDeviceDt = parse_utc_datetime($payload['device_time_utc']);
    if ($parsedDeviceDt !== null && (int) $parsedDeviceDt->format('Y') >= 2024) {
        $deviceTimeUtc = $parsedDeviceDt->format('Y-m-d H:i:s');
    }
}

$app = $config['app'] ?? [];
$tzName = (string) ($app['timezone'] ?? 'UTC');
$minPingGapSec = max(1, (int) ($config['security']['min_ping_gap_sec'] ?? 5));
$microMaxSec = max(1, (int) ($app['micro_outage_max_sec'] ?? 90));
$bounceMergeSec = max(0, (int) ($app['bounce_merge_sec'] ?? 120));

$nowUtcStr = utc_now();
$nowUtcDt = parse_utc_datetime($nowUtcStr);
$nowTs = $nowUtcDt?->getTimestamp() ?? time();

try {
    $pdo = get_db($config);
    $pdo->beginTransaction();

    $lastHbStr = state_get($pdo, 'last_heartbeat_at');
    $lastBootId = state_get($pdo, 'last_boot_id');
    $lastHbDt = parse_utc_datetime($lastHbStr);

    // Rate limit básico para pings idénticos muy seguidos
    if ($eventType === 'ping' && $lastBootId === $bootId && $lastHbDt !== null) {
        $gapSinceLast = $nowTs - $lastHbDt->getTimestamp();
        if ($gapSinceLast >= 0 && $gapSinceLast < $minPingGapSec) {
            $pdo->rollBack();
            json_response(['ok' => false, 'error' => 'Demasiadas peticiones.'], 429);
        }
    }

    // 1. Guardar heartbeat
    $hbStmt = $pdo->prepare(
        'INSERT INTO `heartbeats` (`boot_id`, `event_type`, `uptime_sec`, `reconnect_ms`, `rssi`, `device_time_utc`, `received_at`)
         VALUES (:boot_id, :event_type, :uptime_sec, :reconnect_ms, :rssi, :device_time_utc, :received_at)'
    );
    $hbStmt->execute([
        ':boot_id' => $bootId,
        ':event_type' => $eventType,
        ':uptime_sec' => $uptimeSec,
        ':reconnect_ms' => $reconnectMs,
        ':rssi' => $rssi,
        ':device_time_utc' => $deviceTimeUtc,
        ':received_at' => $nowUtcStr,
    ]);

    // 2. Revisar si existe un corte abierto por watchdog
    $openStmt = $pdo->query(
        'SELECT `id`, `started_at`, `boot_count`, `notified_up`
         FROM `outages`
         WHERE `ended_at` IS NULL
         ORDER BY `started_at` DESC
         LIMIT 1
         FOR UPDATE'
    );
    $openOutage = $openStmt->fetch() ?: null;

    $notifyUpDetails = null;

    if ($openOutage !== null) {
        $startDt = parse_utc_datetime((string) $openOutage['started_at']);
        $durationSec = $startDt !== null ? max(0, $nowTs - $startDt->getTimestamp()) : 0;
        $kind = $durationSec <= $microMaxSec ? 'micro_outage' : 'outage';

        $closeStmt = $pdo->prepare(
            'UPDATE `outages`
             SET `ended_at` = :ended_at,
                 `duration_sec` = :duration_sec,
                 `kind` = :kind,
                 `reconnect_ms` = COALESCE(:reconnect_ms, `reconnect_ms`),
                 `notified_up` = 1,
                 `updated_at` = :updated_at
             WHERE `id` = :id'
        );
        $closeStmt->execute([
            ':ended_at' => $nowUtcStr,
            ':duration_sec' => $durationSec,
            ':kind' => $kind,
            ':reconnect_ms' => $reconnectMs,
            ':updated_at' => $nowUtcStr,
            ':id' => (int) $openOutage['id'],
        ]);

        if (empty($openOutage['notified_up'])) {
            $localNow = format_local_datetime_12h(
                (new DateTimeImmutable('now', new DateTimeZone('UTC')))
                    ->setTimezone(new DateTimeZone($tzName))
            );
            $kindText = $kind === 'micro_outage' ? 'Microcorte' : 'Apagón';
            $notifyUpDetails = [
                'outage_id' => (int) $openOutage['id'],
                'kind_label' => $kindText,
                'duration_label' => format_duration($durationSec),
                'local_time' => $localNow,
            ];
        }
    } elseif ($eventType === 'boot' && $lastBootId !== null && $bootId !== $lastBootId && $lastHbDt !== null) {
        // El equipo se reinició entre dos ejecuciones del cron (corte corto o rebote)
        $lastClosedStmt = $pdo->query(
            'SELECT `id`, `ended_at`, `boot_count`
             FROM `outages`
             WHERE `ended_at` IS NOT NULL
             ORDER BY `ended_at` DESC
             LIMIT 1
             FOR UPDATE'
        );
        $lastClosed = $lastClosedStmt->fetch() ?: null;
        $mergedAsBounce = false;

        if ($lastClosed !== null) {
            $lastClosedEndDt = parse_utc_datetime((string) $lastClosed['ended_at']);
            if ($lastClosedEndDt !== null) {
                $sinceClose = max(0, $nowTs - $lastClosedEndDt->getTimestamp());
                if ($sinceClose <= $bounceMergeSec) {
                    $bumpStmt = $pdo->prepare(
                        'UPDATE `outages`
                         SET `boot_count` = `boot_count` + 1,
                             `updated_at` = :updated_at
                         WHERE `id` = :id'
                    );
                    $bumpStmt->execute([
                        ':updated_at' => $nowUtcStr,
                        ':id' => (int) $lastClosed['id'],
                    ]);
                    $mergedAsBounce = true;
                }
            }
        }

        if (!$mergedAsBounce) {
            $gapSec = max(0, $nowTs - $lastHbDt->getTimestamp());
            if ($gapSec >= 5) {
                $kind = $gapSec <= $microMaxSec ? 'micro_outage' : 'outage';
                $insOutage = $pdo->prepare(
                    'INSERT INTO `outages`
                        (`started_at`, `ended_at`, `duration_sec`, `kind`, `boot_count`, `reconnect_ms`, `source`, `notified_down`, `notified_up`, `created_at`, `updated_at`)
                     VALUES
                        (:started_at, :ended_at, :duration_sec, :kind, 1, :reconnect_ms, :source, 0, 1, :created_at, :updated_at)'
                );
                $insOutage->execute([
                    ':started_at' => $lastHbDt->format('Y-m-d H:i:s'),
                    ':ended_at' => $nowUtcStr,
                    ':duration_sec' => $gapSec,
                    ':kind' => $kind,
                    ':reconnect_ms' => $reconnectMs,
                    ':source' => 'boot_gap',
                    ':created_at' => $nowUtcStr,
                    ':updated_at' => $nowUtcStr,
                ]);
            }
        }
    }

    // 3. Actualizar estado global
    state_set($pdo, 'last_heartbeat_at', $nowUtcStr);
    state_set($pdo, 'last_boot_id', $bootId);

    $pdo->commit();

    // Si hay notificaciones pendientes y el servidor permite cerrar la respuesta HTTP primero,
    // el ESP8266 recibe 200 OK inmediato sin esperar la latencia de Web Push/Telegram.
    if ($notifyUpDetails !== null) {
        $canFinishEarly = function_exists('litespeed_finish_request') || function_exists('fastcgi_finish_request');
        if ($canFinishEarly) {
            ignore_user_abort(true);
            http_response_code(200);
            header('Content-Type: application/json; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            echo json_encode([
                'ok' => true,
                'server_time_utc' => $nowUtcStr,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (function_exists('litespeed_finish_request')) {
                litespeed_finish_request();
            } else {
                fastcgi_finish_request();
            }
            notify_power_event($pdo, $config, 'up', $notifyUpDetails);
            exit;
        }
        notify_power_event($pdo, $config, 'up', $notifyUpDetails);
    }

    json_response([
        'ok' => true,
        'server_time_utc' => $nowUtcStr,
    ]);
} catch (Throwable) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    json_response(['ok' => false, 'error' => 'Error interno al registrar el evento.'], 500);
}
