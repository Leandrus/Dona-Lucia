<?php
declare(strict_types=1);

/**
 * Despachador unificado de notificaciones 100% gratuitas de Doña Lucía:
 *   - Telegram con 1 o 2 canales (permite tonos MP3 personalizados en Android)
 *   - ntfy (https://ntfy.sh) con 2 tópicos (permite tonos MP3 personalizados en Android)
 *   - Web Push público para visitantes de la PWA (sin instalar apps externas)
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
        $title = 'Se fue Doña Lucía';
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
        $tgChatOverride = (string) ($config['telegram']['chat_id_down'] ?? '');
        $ntfyTopic = (string) ($config['ntfy']['topic_down'] ?? '');
        $ntfyPriority = 4;
        $ntfyTags = 'zap';
    } else {
        $title = 'Regresó Doña Lucía';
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
        $tgChatOverride = (string) ($config['telegram']['chat_id_up'] ?? '');
        $ntfyTopic = (string) ($config['ntfy']['topic_up'] ?? '');
        $ntfyPriority = 3;
        $ntfyTags = 'bulb';
    }

    $results = [
        'telegram' => null,
        'ntfy' => null,
        'webpush' => null,
    ];

    // 1. Telegram (1 o 2 canales gratuitos)
    if (!empty($config['telegram']['enabled'])) {
        try {
            $ok = telegram_send($config, $tgMessage, $tgChatOverride);
            $results['telegram'] = $ok;
            alert_log_insert($pdo, $isDown ? 'down' : 'up', $windowSuffix, $tgMessage, $ok);
        } catch (Throwable) {
            $results['telegram'] = false;
        }
    }

    // 2. ntfy (gratuito, open-source, 2 tópicos con tonos personalizados en Android)
    if (!empty($config['ntfy']['enabled']) && trim($ntfyTopic) !== '') {
        try {
            $ok = ntfy_send($config, $ntfyTopic, $title, $plainBody, $ntfyPriority, $ntfyTags);
            $results['ntfy'] = $ok;
            alert_log_insert($pdo, $isDown ? 'down' : 'up', 'ntfy:' . $windowSuffix, $title . ' — ' . $plainBody, $ok);
        } catch (Throwable) {
            $results['ntfy'] = false;
        }
    }

    // 3. Web Push público (visitantes PWA)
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

    return $results;
}
