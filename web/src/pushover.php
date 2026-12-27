<?php
declare(strict_types=1);

/**
 * Envío de notificaciones Pushover con sonidos de voz personalizados (Android/iOS).
 */

function pushover_send(array $config, string $title, string $message, string $sound = '', int $priority = 0): bool
{
    $po = $config['pushover'] ?? [];
    if (empty($po['enabled'])) {
        return false;
    }

    $token = trim((string) ($po['app_token'] ?? ''));
    $userKey = trim((string) ($po['user_key'] ?? ''));
    if ($token === '' || $userKey === '' || !function_exists('curl_init')) {
        return false;
    }

    $priority = max(-2, min(2, $priority));
    // Pushover exige retry y expire si priority === 2; evitamos fallos bajando a 1 si faltan
    if ($priority === 2) {
        $priority = 1;
    }

    $fields = [
        'token' => $token,
        'user' => $userKey,
        'title' => $title,
        'message' => $message,
        'priority' => $priority,
    ];

    $sound = trim($sound);
    if ($sound !== '') {
        $fields['sound'] = $sound;
    }

    $device = trim((string) ($po['device'] ?? ''));
    if ($device !== '') {
        $fields['device'] = $device;
    }

    $appUrl = trim((string) ($po['app_url'] ?? ''));
    if ($appUrl !== '' && filter_var($appUrl, FILTER_VALIDATE_URL)) {
        $fields['url'] = $appUrl;
        $fields['url_title'] = 'Ver panel Doña Lucía';
    }

    $ch = curl_init('https://api.pushover.net/1/messages.json');
    if ($ch === false) {
        return false;
    }

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query($fields),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 4,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);

    $response = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false || $httpCode < 200 || $httpCode >= 300) {
        return false;
    }

    $decoded = json_decode((string) $response, true);
    return is_array($decoded) && (int) ($decoded['status'] ?? 0) === 1;
}

function pushover_safe_subscribe_url(array $config): ?string
{
    $raw = trim((string) ($config['pushover']['subscribe_url'] ?? ''));
    if ($raw === '') {
        return null;
    }
    if (!filter_var($raw, FILTER_VALIDATE_URL)) {
        return null;
    }
    $parts = parse_url($raw);
    if (!is_array($parts)) {
        return null;
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = strtolower((string) ($parts['host'] ?? ''));
    if ($scheme !== 'https' || ($host !== 'pushover.net' && !str_ends_with($host, '.pushover.net'))) {
        return null;
    }
    return $raw;
}
