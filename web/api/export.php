<?php
declare(strict_types=1);

/**
 * Exportación pública de solo lectura del historial de cortes (CSV o JSON).
 * Método permitido: GET
 * Parámetros opcionales: format=csv|json, days=1..365
 */

require_once __DIR__ . '/../src/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    json_response(['ok' => false, 'error' => 'Método no permitido.'], 405);
}

$format = strtolower((string) ($_GET['format'] ?? 'csv'));
if ($format !== 'csv' && $format !== 'json') {
    $format = 'csv';
}

$days = isset($_GET['days']) ? (int) $_GET['days'] : 30;
$days = max(1, min(365, $days));

$tzName = (string) ($config['app']['timezone'] ?? 'UTC');
$nowUtc = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$sinceUtc = $nowUtc->modify("-{$days} days")->format('Y-m-d H:i:s');

function csv_safe_cell(string $value): string
{
    if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        return "'" . $value;
    }
    return $value;
}

try {
    $pdo = get_db($config);
    $stmt = $pdo->prepare(
        'SELECT `id`, `started_at`, `ended_at`, `duration_sec`, `kind`, `boot_count`
         FROM `outages`
         WHERE `started_at` >= :since OR `ended_at` IS NULL
         ORDER BY `started_at` DESC'
    );
    $stmt->execute([':since' => $sinceUtc]);
    $rows = $stmt->fetchAll();

    $events = [];
    foreach ($rows as $row) {
        $isActive = ($row['ended_at'] === null);
        $startDt = parse_utc_datetime((string) $row['started_at']);
        $durSec = $isActive && $startDt !== null
            ? max(0, $nowUtc->getTimestamp() - $startDt->getTimestamp())
            : max(0, (int) ($row['duration_sec'] ?? 0));

        $events[] = [
            'id' => (int) $row['id'],
            'started_at' => to_local_iso((string) $row['started_at'], $tzName) ?? '',
            'ended_at' => $isActive ? '' : (to_local_iso((string) $row['ended_at'], $tzName) ?? ''),
            'duration_sec' => $durSec,
            'kind' => (string) $row['kind'],
            'boot_count' => (int) $row['boot_count'],
            'active' => $isActive ? 'true' : 'false',
        ];
    }

    $filenameDate = $nowUtc->setTimezone(new DateTimeZone($tzName))->format('Y-m-d');

    if ($format === 'json') {
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="dona-lucia-cortes-' . $filenameDate . '.json"');
        header('X-Content-Type-Options: nosniff');
        echo json_encode([
            'site_name' => (string) ($config['app']['site_name'] ?? 'Doña Lucía'),
            'timezone' => $tzName,
            'days' => $days,
            'exported_at' => $nowUtc->setTimezone(new DateTimeZone($tzName))->format(DateTimeInterface::ATOM),
            'events' => $events,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        exit;
    }

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="dona-lucia-cortes-' . $filenameDate . '.csv"');
    header('X-Content-Type-Options: nosniff');

    $out = fopen('php://output', 'wb');
    if ($out === false) {
        http_response_code(500);
        exit;
    }
    // BOM UTF-8 para abrir bien en Excel
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['id', 'inicio', 'fin', 'duracion_seg', 'tipo', 'rebotes', 'activo']);
    foreach ($events as $ev) {
        fputcsv($out, [
            $ev['id'],
            csv_safe_cell($ev['started_at']),
            csv_safe_cell($ev['ended_at']),
            $ev['duration_sec'],
            csv_safe_cell($ev['kind']),
            $ev['boot_count'],
            csv_safe_cell($ev['active']),
        ]);
    }
    fclose($out);
    exit;
} catch (Throwable) {
    json_response(['ok' => false, 'error' => 'No se pudo generar la exportación.'], 500);
}
