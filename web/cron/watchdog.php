<?php
declare(strict_types=1);

/**
 * Watchdog automático y pre-alertas probabilísticas para Doña Lucía.
 *
 * Ejecución recomendada (Cron CLI cada 1 minuto):
 *   php /ruta/a/web/cron/watchdog.php
 *
 * Si no es CLI, solo permite ejecución HTTP si `security.cron_secret` está definido
 * y coincide con la cabecera `X-Cron-Secret`.
 */

require_once __DIR__ . '/../src/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    $cronSecret = (string) ($config['security']['cron_secret'] ?? '');
    $providedSecret = get_request_header('X-Cron-Secret') ?? '';
    if ($cronSecret === '' || $providedSecret === '' || !hash_equals($cronSecret, $providedSecret)) {
        json_response(['ok' => false, 'error' => 'Acceso restringido.'], 403);
    }
}

$app = $config['app'] ?? [];
$tzName = (string) ($app['timezone'] ?? 'UTC');
$localTz = new DateTimeZone($tzName);
$nowUtcStr = utc_now();
$nowUtcDt = parse_utc_datetime($nowUtcStr) ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
$nowLocal = $nowUtcDt->setTimezone($localTz);
$nowTs = $nowUtcDt->getTimestamp();

$thresholdSec = max(30, (int) ($app['outage_threshold_sec'] ?? 150));
$minDaysPatterns = max(1, (int) ($app['min_days_for_patterns'] ?? 7));
$prealertThreshold = max(1, min(100, (int) ($app['prealert_risk_threshold'] ?? 50)));
$retentionDays = max(7, (int) ($app['heartbeat_retention_days'] ?? 30));

$summary = [
    'ok' => true,
    'outage_opened' => false,
    'pre_alert_sent' => false,
    'heartbeats_pruned' => 0,
];

try {
    $pdo = get_db($config);

    // 1. Detectar corte si se superó el umbral sin señal
    $lastHbRaw = state_get($pdo, 'last_heartbeat_at');
    $lastHbDt = parse_utc_datetime($lastHbRaw);

    if ($lastHbDt !== null) {
        $elapsed = max(0, $nowTs - $lastHbDt->getTimestamp());
        if ($elapsed > $thresholdSec) {
            $openId = $pdo->query('SELECT `id` FROM `outages` WHERE `ended_at` IS NULL LIMIT 1')->fetchColumn();
            if ($openId === false) {
                $ins = $pdo->prepare(
                    'INSERT INTO `outages`
                        (`started_at`, `ended_at`, `duration_sec`, `kind`, `boot_count`, `source`, `notified_down`, `notified_up`, `created_at`, `updated_at`)
                     VALUES
                        (:started_at, NULL, NULL, :kind, 1, :source, 0, 0, :created_at, :updated_at)'
                );
                $ins->execute([
                    ':started_at' => $lastHbDt->format('Y-m-d H:i:s'),
                    ':kind' => 'outage',
                    ':source' => 'watchdog',
                    ':created_at' => $nowUtcStr,
                    ':updated_at' => $nowUtcStr,
                ]);
                $newOutageId = (int) $pdo->lastInsertId();
                $summary['outage_opened'] = true;

                $localStart = $lastHbDt->setTimezone($localTz)->format('d/m/Y H:i');
                $notifyResults = notify_power_event($pdo, $config, 'down', [
                    'outage_id' => $newOutageId,
                    'last_signal_local' => $localStart,
                    'elapsed_label' => format_duration($elapsed),
                ]);
                $anyDelivered = (
                    $notifyResults['pushover'] === true ||
                    $notifyResults['telegram'] === true ||
                    (is_array($notifyResults['webpush']) && ($notifyResults['webpush']['sent'] ?? 0) > 0)
                );
                if ($anyDelivered) {
                    $pdo->prepare('UPDATE `outages` SET `notified_down` = 1 WHERE `id` = :id')
                        ->execute([':id' => $newOutageId]);
                }
            }
        }
    }

    // 2. Evaluar pre-alerta probabilística para la próxima hora (una sola vez por ventana/día)
    if (!empty($config['telegram']['enabled'])) {
        $dashboard = get_public_dashboard_data($pdo, $config);
        $risk = $dashboard['risk'] ?? [];
        $daysObserved = (int) ($risk['days_observed'] ?? 0);
        $riskPct = $risk['risk_pct'] ?? null;

        if ($daysObserved >= $minDaysPatterns && is_int($riskPct) && $riskPct >= $prealertThreshold) {
            $nextHourDt = $nowLocal->modify('+1 hour');
            $windowKey = $nextHourDt->format('Y-m-d-H');

            $checkStmt = $pdo->prepare(
                'SELECT 1 FROM `alerts_log` WHERE `alert_type` = :type AND `window_key` = :window_key LIMIT 1'
            );
            $checkStmt->execute([
                ':type' => 'pre_alert',
                ':window_key' => $windowKey,
            ]);

            if ($checkStmt->fetchColumn() === false) {
                $msg = sprintf(
                    "<b>🔔 Ventana de riesgo eléctrico (%s)</b>\nProbabilidad histórica estimada: <b>%d%%</b>\n%s\n<i>Nota: estimación estadística, no garantiza un corte.</i>",
                    (string) ($risk['window_label'] ?? ''),
                    $riskPct,
                    (string) ($risk['detail'] ?? '')
                );
                $delivered = telegram_send($config, $msg);
                alert_log_insert($pdo, 'pre_alert', $windowKey, $msg, $delivered);
                $summary['pre_alert_sent'] = $delivered;
            }
        }
    }

    // 3. Limpieza ligera de heartbeats antiguos
    $cutoffUtc = $nowUtcDt->modify("-{$retentionDays} days")->format('Y-m-d H:i:s');
    $delStmt = $pdo->prepare('DELETE FROM `heartbeats` WHERE `received_at` < :cutoff LIMIT 5000');
    $delStmt->execute([':cutoff' => $cutoffUtc]);
    $summary['heartbeats_pruned'] = $delStmt->rowCount();

    state_set($pdo, 'last_cron_run_at', $nowUtcStr);

    if (PHP_SAPI === 'cli') {
        echo json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        exit(0);
    }
    json_response($summary, 200);
} catch (Throwable) {
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "Error ejecutando watchdog de Doña Lucía.\n");
        exit(1);
    }
    json_response(['ok' => false, 'error' => 'Error ejecutando watchdog.'], 500);
}
