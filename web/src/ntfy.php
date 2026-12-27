<?php
declare(strict_types=1);

/**
 * Envío de notificaciones gratuitas vía ntfy (https://ntfy.sh o servidor propio).
 * Permite usar dos tópicos distintos en Android y asignar un audio MP3 personalizado a cada uno.
 */

function ntfy_send(
    array $config,
    string $topic,
    string $title,
    string $message,
    int $priority = 3,
    string $tags = ''
): bool {
    $ntfy = $config['ntfy'] ?? [];
    if (empty($ntfy['enabled']) || !function_exists('curl_init')) {
        return false;
    }

    $topic = trim($topic);
    if ($topic === '' || !preg_match('/^[a-zA-Z0-9_-]{1,64}$/', $topic)) {
        return false;
    }

    $server = rtrim(trim((string) ($ntfy['server'] ?? 'https://ntfy.sh')), '/');
    if ($server === '' || !filter_var($server, FILTER_VALIDATE_URL)) {
        return false;
    }
    $parts = parse_url($server);
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    if ($scheme !== 'https' && $scheme !== 'http') {
        return false;
    }

    $priority = max(1, min(5, $priority));
    $headers = [
        'Content-Type: text/plain; charset=utf-8',
        'Title: ' . str_replace(["\r", "\n"], ' ', $title),
        'Priority: ' . $priority,
    ];

    $tags = trim(str_replace(["\r", "\n"], '', $tags));
    if ($tags !== '') {
        $headers[] = 'Tags: ' . $tags;
    }

    $appUrl = trim((string) ($config['app']['app_url'] ?? ''));
    if ($appUrl !== '' && filter_var($appUrl, FILTER_VALIDATE_URL)) {
        $headers[] = 'Click: ' . $appUrl;
    }

    $token = trim((string) ($ntfy['token'] ?? ''));
    if ($token !== '') {
        $headers[] = 'Authorization: Bearer ' . $token;
    }

    $ch = curl_init($server . '/' . rawurlencode($topic));
    if ($ch === false) {
        return false;
    }

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $message,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 4,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);

    curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return $httpCode >= 200 && $httpCode < 300;
}
