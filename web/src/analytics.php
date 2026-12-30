<?php
declare(strict_types=1);

/**
 * Cálculos estadísticos y datos públicos de solo lectura para Doña Lucía.
 * Nunca incluye direcciones IP, credenciales, tokens ni datos privados del dispositivo.
 */

function compute_observation_days(PDO $pdo, DateTimeImmutable $nowUtc): int
{
    $earliestHb = $pdo->query('SELECT MIN(`received_at`) AS first_at FROM `heartbeats`')->fetchColumn();
    $earliestOutage = $pdo->query('SELECT MIN(`started_at`) AS first_at FROM `outages`')->fetchColumn();

    $candidates = [];
    if (is_string($earliestHb) && $earliestHb !== '') {
        $dt = parse_utc_datetime($earliestHb);
        if ($dt !== null) {
            $candidates[] = $dt;
        }
    }
    if (is_string($earliestOutage) && $earliestOutage !== '') {
        $dt = parse_utc_datetime($earliestOutage);
        if ($dt !== null) {
            $candidates[] = $dt;
        }
    }

    if (empty($candidates)) {
        return 0;
    }

    usort($candidates, static fn(DateTimeImmutable $a, DateTimeImmutable $b): int => $a <=> $b);
    $diffSeconds = max(0, $nowUtc->getTimestamp() - $candidates[0]->getTimestamp());
    return (int) floor($diffSeconds / 86400) + 1;
}

function build_hour_risk(int $hour24, array $hourDaysWithOutage, int $daysObserved, int $minDaysPatterns): array
{
    $h = (($hour24 % 24) + 24) % 24;
    $windowLabel = format_hour_window_12h($h);
    $denominatorDays = max(1, min(30, $daysObserved));
    $daysHit = isset($hourDaysWithOutage[$h]) && is_array($hourDaysWithOutage[$h])
        ? count($hourDaysWithOutage[$h])
        : 0;
    $riskPct = (int) min(100, round(($daysHit / $denominatorDays) * 100));

    if ($daysObserved < $minDaysPatterns) {
        return [
            'level' => 'collecting',
            'risk_pct' => null,
            'window_label' => $windowLabel,
            'days_observed' => $daysObserved,
            'min_days_required' => $minDaysPatterns,
            'label' => 'Recopilando historial',
            'detail' => sprintf(
                'Se necesitan al menos %d días de datos para estimar patrones (día %d/%d).',
                $minDaysPatterns,
                $daysObserved,
                $minDaysPatterns
            ),
        ];
    }

    if ($riskPct >= 50) {
        return [
            'level' => 'high',
            'risk_pct' => $riskPct,
            'window_label' => $windowLabel,
            'days_observed' => $daysObserved,
            'min_days_required' => $minDaysPatterns,
            'label' => 'Riesgo histórico alto',
            'detail' => sprintf('En %d de los últimos %d días hubo corte cerca de %s.', $daysHit, $denominatorDays, $windowLabel),
        ];
    }

    if ($riskPct >= 20) {
        return [
            'level' => 'medium',
            'risk_pct' => $riskPct,
            'window_label' => $windowLabel,
            'days_observed' => $daysObserved,
            'min_days_required' => $minDaysPatterns,
            'label' => 'Riesgo histórico moderado',
            'detail' => sprintf('En %d de los últimos %d días hubo corte cerca de %s.', $daysHit, $denominatorDays, $windowLabel),
        ];
    }

    return [
        'level' => 'low',
        'risk_pct' => $riskPct,
        'window_label' => $windowLabel,
        'days_observed' => $daysObserved,
        'min_days_required' => $minDaysPatterns,
        'label' => 'Riesgo histórico bajo',
        'detail' => sprintf('Pocos o ningún corte registrado cerca de %s en los últimos %d días.', $windowLabel, $denominatorDays),
    ];
}

function get_public_dashboard_data(PDO $pdo, array $config): array
{
    $app = $config['app'] ?? [];
    $tzName = (string) ($app['timezone'] ?? 'UTC');
    $localTz = new DateTimeZone($tzName);
    $utcTz = new DateTimeZone('UTC');
    $nowUtc = new DateTimeImmutable('now', $utcTz);
    $nowLocal = $nowUtc->setTimezone($localTz);

    $thresholdSec = max(30, (int) ($app['outage_threshold_sec'] ?? 150));
    $minDaysPatterns = max(1, (int) ($app['min_days_for_patterns'] ?? 7));

    $lastHbRaw = state_get($pdo, 'last_heartbeat_at');
    $lastHbUtc = parse_utc_datetime($lastHbRaw);
    $lastCronRaw = state_get($pdo, 'last_cron_run_at');

    // Corte activo (si existe)
    $openStmt = $pdo->query(
        'SELECT `id`, `started_at`, `kind`, `boot_count`
         FROM `outages`
         WHERE `ended_at` IS NULL
         ORDER BY `started_at` DESC
         LIMIT 1'
    );
    $openOutage = $openStmt->fetch() ?: null;

    // Último corte cerrado
    $lastClosedStmt = $pdo->query(
        'SELECT `ended_at`
         FROM `outages`
         WHERE `ended_at` IS NOT NULL
         ORDER BY `ended_at` DESC
         LIMIT 1'
    );
    $lastClosedEndRaw = $lastClosedStmt->fetchColumn();
    $lastClosedEndUtc = is_string($lastClosedEndRaw) ? parse_utc_datetime($lastClosedEndRaw) : null;

    // Determinación de estado público
    $status = 'waiting';
    $statusLabel = 'Esperando primera señal';
    $secondsSinceLastSignal = null;
    $currentStateDurationSec = null;

    if ($lastHbUtc !== null) {
        $secondsSinceLastSignal = max(0, $nowUtc->getTimestamp() - $lastHbUtc->getTimestamp());
        if ($openOutage !== null) {
            $status = 'offline';
            $statusLabel = 'Sin luz';
            $startDt = parse_utc_datetime((string) $openOutage['started_at']);
            if ($startDt !== null) {
                $currentStateDurationSec = max(0, $nowUtc->getTimestamp() - $startDt->getTimestamp());
            }
        } elseif ($secondsSinceLastSignal > $thresholdSec) {
            $status = 'offline';
            $statusLabel = 'Sin señal / posible corte';
            $currentStateDurationSec = $secondsSinceLastSignal;
        } else {
            $status = 'online';
            $statusLabel = 'Con luz';
            if ($lastClosedEndUtc !== null) {
                $currentStateDurationSec = max(0, $nowUtc->getTimestamp() - $lastClosedEndUtc->getTimestamp());
            } else {
                $earliestHbRaw = $pdo->query('SELECT MIN(`received_at`) FROM `heartbeats`')->fetchColumn();
                $earliestDt = is_string($earliestHbRaw) ? parse_utc_datetime($earliestHbRaw) : null;
                if ($earliestDt !== null) {
                    $currentStateDurationSec = max(0, $nowUtc->getTimestamp() - $earliestDt->getTimestamp());
                }
            }
        }
    }

    // Días observados
    $daysObserved = compute_observation_days($pdo, $nowUtc);

    // Eventos de los últimos 30 días (más cualquier corte aún abierto)
    $since30Utc = $nowUtc->modify('-30 days')->format('Y-m-d H:i:s');
    $since7Ts = $nowUtc->modify('-7 days')->getTimestamp();
    $window30StartTs = $nowUtc->modify('-30 days')->getTimestamp();
    $nowTs = $nowUtc->getTimestamp();

    $outagesStmt = $pdo->prepare(
        'SELECT `id`, `started_at`, `ended_at`, `duration_sec`, `kind`, `boot_count`
         FROM `outages`
         WHERE `started_at` >= :since30 OR `ended_at` IS NULL
         ORDER BY `started_at` DESC'
    );
    $outagesStmt->execute([':since30' => $since30Utc]);
    $rows30 = $outagesStmt->fetchAll();

    $kpi30 = [
        'outages' => 0,
        'micro_outages' => 0,
        'total_downtime_sec' => 0,
        'avg_outage_sec' => 0,
        'uptime_pct' => 100.0,
    ];
    $kpi7 = [
        'outages' => 0,
        'micro_outages' => 0,
        'total_downtime_sec' => 0,
    ];

    $byHour = array_fill(0, 24, 0);
    $byWeekday = array_fill(0, 7, 0); // 0 = Lun .. 6 = Dom

    // Serie diaria últimos 14 días en zona horaria local
    $dailyMap = [];
    for ($i = 13; $i >= 0; $i--) {
        $day = $nowLocal->modify("-{$i} days");
        $key = $day->format('Y-m-d');
        $dailyMap[$key] = [
            'date' => $key,
            'label' => $day->format('d/m'),
            'minutes' => 0.0,
            'count' => 0,
        ];
    }

    // Para estimar probabilidad histórica en la próxima franja horaria (por día único con evento en esa hora)
    $hourDaysWithOutage = array_fill(0, 24, []);
    $totalOutageDurSum = 0;

    foreach ($rows30 as $row) {
        $startUtc = parse_utc_datetime((string) $row['started_at']);
        if ($startUtc === null) {
            continue;
        }
        $endUtc = isset($row['ended_at']) && $row['ended_at'] !== null
            ? parse_utc_datetime((string) $row['ended_at'])
            : $nowUtc;
        if ($endUtc === null) {
            $endUtc = $nowUtc;
        }

        $dur = isset($row['duration_sec']) && $row['duration_sec'] !== null && $row['ended_at'] !== null
            ? max(0, (int) $row['duration_sec'])
            : max(0, $endUtc->getTimestamp() - $startUtc->getTimestamp());

        $isMicro = ($row['kind'] === 'micro_outage');
        $overlapStart = max($window30StartTs, $startUtc->getTimestamp());
        $overlapEnd = min($nowTs, $endUtc->getTimestamp());
        $overlapDur = max(0, $overlapEnd - $overlapStart);

        if ($startUtc->getTimestamp() >= $window30StartTs) {
            if ($isMicro) {
                $kpi30['micro_outages']++;
            } else {
                $kpi30['outages']++;
                $totalOutageDurSum += $dur;
            }
        }
        $kpi30['total_downtime_sec'] += $overlapDur;

        if ($startUtc->getTimestamp() >= $since7Ts) {
            if ($isMicro) {
                $kpi7['micro_outages']++;
            } else {
                $kpi7['outages']++;
            }
            $kpi7['total_downtime_sec'] += $overlapDur;
        }

        $startLocal = $startUtc->setTimezone($localTz);
        $hour = (int) $startLocal->format('G');
        $weekday = (int) $startLocal->format('N') - 1; // 0 = Lun .. 6 = Dom
        $dayKey = $startLocal->format('Y-m-d');

        if (!$isMicro) {
            $byHour[$hour]++;
            $byWeekday[$weekday]++;
            $hourDaysWithOutage[$hour][$dayKey] = true;
        }

        if (isset($dailyMap[$dayKey])) {
            $dailyMap[$dayKey]['minutes'] = round($dailyMap[$dayKey]['minutes'] + ($dur / 60), 1);
            if (!$isMicro) {
                $dailyMap[$dayKey]['count']++;
            }
        }
    }

    if ($kpi30['outages'] > 0) {
        $kpi30['avg_outage_sec'] = (int) round($totalOutageDurSum / $kpi30['outages']);
    }

    // Disponibilidad basada en el tiempo efectivamente monitoreado (máx 30 días)
    $monitoredSeconds = 0;
    if ($daysObserved > 0) {
        $earliestHbRaw = $pdo->query('SELECT MIN(`received_at`) FROM `heartbeats`')->fetchColumn();
        $earliestOutRaw = $pdo->query('SELECT MIN(`started_at`) FROM `outages`')->fetchColumn();
        $startPoints = [];
        if (is_string($earliestHbRaw) && ($d = parse_utc_datetime($earliestHbRaw)) !== null) {
            $startPoints[] = $d->getTimestamp();
        }
        if (is_string($earliestOutRaw) && ($d = parse_utc_datetime($earliestOutRaw)) !== null) {
            $startPoints[] = $d->getTimestamp();
        }
        if (!empty($startPoints)) {
            $effectiveStart = max($window30StartTs, min($startPoints));
            $monitoredSeconds = max(1, $nowTs - $effectiveStart);
            $uptime = (($monitoredSeconds - min($monitoredSeconds, $kpi30['total_downtime_sec'])) / $monitoredSeconds) * 100;
            $kpi30['uptime_pct'] = round(max(0.0, min(100.0, $uptime)), 2);
        }
    }

    // Evaluación de riesgo histórico estimado para la hora actual y la próxima hora
    $currentHour = (int) $nowLocal->format('G');
    $nextHour = (int) $nowLocal->modify('+1 hour')->format('G');
    $currentRisk = build_hour_risk($currentHour, $hourDaysWithOutage, $daysObserved, $minDaysPatterns);
    $nextRisk = build_hour_risk($nextHour, $hourDaysWithOutage, $daysObserved, $minDaysPatterns);

    // Mantiene los campos de la próxima hora en el nivel raíz para compatibilidad con watchdog.php
    $risk = $nextRisk;
    $risk['current'] = $currentRisk;
    $risk['next'] = $nextRisk;

    // Lista pública de los últimos 50 eventos
    $recentStmt = $pdo->query(
        'SELECT `id`, `started_at`, `ended_at`, `duration_sec`, `kind`, `boot_count`
         FROM `outages`
         ORDER BY `started_at` DESC
         LIMIT 50'
    );
    $recentRows = $recentStmt->fetchAll();
    $events = [];
    foreach ($recentRows as $r) {
        $isActive = ($r['ended_at'] === null);
        $startDt = parse_utc_datetime((string) $r['started_at']);
        $durSec = $isActive && $startDt !== null
            ? max(0, $nowTs - $startDt->getTimestamp())
            : max(0, (int) ($r['duration_sec'] ?? 0));

        $events[] = [
            'id' => (int) $r['id'],
            'started_at' => to_local_iso((string) $r['started_at'], $tzName),
            'ended_at' => $isActive ? null : to_local_iso((string) $r['ended_at'], $tzName),
            'duration_sec' => $durSec,
            'duration_label' => format_duration($durSec),
            'kind' => (string) $r['kind'],
            'boot_count' => (int) $r['boot_count'],
            'active' => $isActive,
        ];
    }

    $webpushEnabled = webpush_is_configured($config);

    return [
        'ok' => true,
        'site_name' => (string) ($app['site_name'] ?? 'Doña Lucía'),
        'timezone' => $tzName,
        'generated_at' => $nowLocal->format(DateTimeInterface::ATOM),
        'notifications' => [
            'webpush_enabled' => $webpushEnabled,
            'vapid_public_key' => $webpushEnabled ? trim((string) ($config['webpush']['public_key'] ?? '')) : null,
        ],
        'status' => [
            'code' => $status,
            'label' => $statusLabel,
            'last_signal_at' => to_local_iso($lastHbRaw, $tzName),
            'seconds_since_last_signal' => $secondsSinceLastSignal,
            'current_duration_sec' => $currentStateDurationSec,
            'current_duration_label' => $currentStateDurationSec !== null ? format_duration($currentStateDurationSec) : null,
            'last_cron_at' => to_local_iso($lastCronRaw, $tzName),
        ],
        'kpi_30d' => $kpi30,
        'kpi_7d' => $kpi7,
        'risk' => $risk,
        'charts' => [
            'by_hour' => array_values($byHour),
            'by_weekday' => array_values($byWeekday),
            'daily_14d' => array_values($dailyMap),
        ],
        'events' => $events,
    ];
}
