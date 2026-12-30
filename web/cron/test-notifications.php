<?php
declare(strict_types=1);

/**
 * Prueba CLI de notificaciones ("Se fue Doña Lucía" / "Regresó Doña Lucía").
 * Uso:
 *   php web/cron/test-notifications.php down
 *   php web/cron/test-notifications.php up
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Acceso solo por CLI.';
    exit;
}

require_once __DIR__ . '/../src/bootstrap.php';

$event = strtolower((string) ($argv[1] ?? 'down'));
if ($event !== 'down' && $event !== 'up') {
    fwrite(STDERR, "Uso: php web/cron/test-notifications.php [down|up]\n");
    exit(1);
}

$tzName = (string) ($config['app']['timezone'] ?? 'UTC');
$localNow = format_local_datetime_12h(
    (new DateTimeImmutable('now', new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone($tzName))
);

try {
    $pdo = get_db($config);
    $details = $event === 'down'
        ? [
            'outage_id' => 0,
            'last_signal_local' => $localNow,
            'elapsed_label' => 'prueba manual',
        ]
        : [
            'outage_id' => 0,
            'kind_label' => 'Prueba manual',
            'duration_label' => '3m 0s',
            'local_time' => $localNow,
        ];

    $res = notify_power_event($pdo, $config, $event, $details);
    echo json_encode(['ok' => true, 'event' => $event, 'results' => $res], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, "Error enviando prueba: " . $e->getMessage() . "\n");
    exit(1);
}
