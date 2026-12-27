<?php
declare(strict_types=1);

/**
 * Envío opcional de alertas y resúmenes por Telegram.
 */

function telegram_send(array $config, string $text, ?string $chatIdOverride = null): bool
{
    $tg = $config['telegram'] ?? [];
    if (empty($tg['enabled'])) {
        return false;
    }

    $token = trim((string) ($tg['bot_token'] ?? ''));
    $override = $chatIdOverride !== null ? trim($chatIdOverride) : '';
    $chatId = $override !== '' ? $override : trim((string) ($tg['chat_id'] ?? ''));
    if ($token === '' || $chatId === '' || !function_exists('curl_init')) {
        return false;
    }

    $url = 'https://api.telegram.org/bot' . $token . '/sendMessage';
    $payload = http_build_query([
        'chat_id' => $chatId,
        'text' => $text,
        'parse_mode' => 'HTML',
        'disable_web_page_preview' => 'true',
    ]);

    $ch = curl_init($url);
    if ($ch === false) {
        return false;
    }

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 5,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);

    $response = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($response === false || $httpCode < 200 || $httpCode >= 300) {
        return false;
    }

    $decoded = json_decode((string) $response, true);
    return is_array($decoded) && !empty($decoded['ok']);
}

function telegram_safe_public_url(array $config): ?string
{
    $raw = trim((string) ($config['telegram']['public_url'] ?? ''));
    if ($raw === '' || !filter_var($raw, FILTER_VALIDATE_URL)) {
        return null;
    }
    $parts = parse_url($raw);
    if (!is_array($parts)) {
        return null;
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = strtolower((string) ($parts['host'] ?? ''));
    if ($scheme !== 'https' || $host !== 't.me') {
        return null;
    }
    return $raw;
}

function alert_log_insert(PDO $pdo, string $alertType, string $windowKey, string $message, bool $delivered): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO `alerts_log` (`alert_type`, `window_key`, `message`, `delivered`, `created_at`)
         VALUES (:type, :window_key, :message, :delivered, :created_at)'
    );
    $stmt->execute([
        ':type' => $alertType,
        ':window_key' => $windowKey,
        ':message' => $message,
        ':delivered' => $delivered ? 1 : 0,
        ':created_at' => utc_now(),
    ]);
}
