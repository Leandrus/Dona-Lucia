<?php
declare(strict_types=1);

/**
 * Despachador de notificaciones de Doña Lucía:
 *   - Web Push estándar para Android / navegadores / PWA (principal, público y gratuito)
 *   - Telegram básico (opcional)
 */

function notify_power_event(PDO $pdo, array $config, string $event, array $details): array
{
    $isDown = ($event === 'down');
    $outageId = isset($details['outage_id']) ? (int) $details['outage_id'] : 0;
    $windowSuffix = $outageId > 0 ? 'outage:' . $outageId : 'test:' . gmdate('YmdHis');

    $appUrl = trim((string) ($config['app']['app_url'] ?? 'https://donalucia.leandrus.net/'));
    if ($appUrl === '' || !filter_var($appUrl, FILTER_VALIDATE_URL)) {
        $appUrl = 'https://donalucia.leandrus.net/';
    }

    if ($isDown) {
        $title = '🔴Doña Lucía se fue';
        $localTime = (string) ($details['last_signal_local'] ?? '');
        $elapsedLabel = (string) ($details['elapsed_label'] ?? '');
        $plainBody = $elapsedLabel !== ''
            ? sprintf('Sin señal desde %s (hace %s).', $localTime, $elapsedLabel)
            : 'Se detectó un corte en el suministro eléctrico.';
        $tgMessage = sprintf(
            "<b>⚡ %s</b>\nÚltimo ping: %s\nSin respuesta hace: <b>%s</b>",
            $title,
            htmlspecialchars($localTime, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($elapsedLabel, ENT_QUOTES, 'UTF-8')
        );
    } else {
        $title = '🟢Doña Lucía Regresó';
        $kindText = (string) ($details['kind_label'] ?? 'Apagón');
        $durationLabel = (string) ($details['duration_label'] ?? '');
        $localTime = (string) ($details['local_time'] ?? '');
        $plainBody = $durationLabel !== ''
            ? sprintf('%s · Duración: %s · %s', $kindText, $durationLabel, $localTime)
            : 'El suministro eléctrico volvió a la normalidad.';
        $tgMessage = sprintf(
            "<b>💡 %s</b>\nTipo: %s\nDuración: <b>%s</b>\nHora: %s",
            $title,
            htmlspecialchars($kindText, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($durationLabel, ENT_QUOTES, 'UTF-8'),
            htmlspecialchars($localTime, ENT_QUOTES, 'UTF-8')
        );
    }

    $results = [
        'webpush' => null,
        'telegram' => null,
    ];

    // 1. Web Push estándar (Android / PWA, gratuito y público)
    if (webpush_is_configured($config)) {
        try {
            $wpPayload = [
                'title' => $title,
                'body' => $plainBody,
                'event' => $isDown ? 'down' : 'up',
                'url' => $appUrl,
                'tag' => 'dona-lucia-' . ($isDown ? 'down' : 'up') . ($outageId > 0 ? '-' . $outageId : ''),
                'timestamp' => time() * 1000,
            ];
            $stats = webpush_broadcast($pdo, $config, $wpPayload, $isDown ? 'high' : 'normal');
            $results['webpush'] = $stats;
            $delivered = ($stats['sent'] ?? 0) > 0;
            $logMsg = sprintf(
                '%s — %s (enviados: %d, fallidos: %d, depurados: %d)',
                $title,
                $plainBody,
                $stats['sent'],
                $stats['failed'],
                $stats['pruned']
            );
            alert_log_insert($pdo, $isDown ? 'down' : 'up', 'webpush:' . $windowSuffix, $logMsg, $delivered);
        } catch (Throwable) {
            $results['webpush'] = ['sent' => 0, 'failed' => 1, 'pruned' => 0];
        }
    }

    // 2. Telegram básico (opcional)
    if (!empty($config['telegram']['enabled'])) {
        try {
            $ok = telegram_send($config, $tgMessage);
            $results['telegram'] = $ok;
            alert_log_insert($pdo, $isDown ? 'down' : 'up', $windowSuffix, $tgMessage, $ok);
        } catch (Throwable) {
            $results['telegram'] = false;
        }
    }

    return $results;
}
