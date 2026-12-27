<?php
declare(strict_types=1);

/**
 * Endpoint público para suscribirse/desuscribirse a notificaciones Web Push de la PWA.
 * Método permitido: POST
 */

require_once __DIR__ . '/../src/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    json_response(['ok' => false, 'error' => 'Método no permitido.'], 405);
}

if (!webpush_is_configured($config)) {
    json_response(['ok' => false, 'error' => 'Las notificaciones Web Push no están habilitadas en este servidor.'], 503);
}

$rawBody = file_get_contents('php://input', false, null, 0, 2049);
if ($rawBody === false || $rawBody === '' || strlen($rawBody) > 2048) {
    json_response(['ok' => false, 'error' => 'Solicitud inválida o demasiado grande.'], 400);
}

$payload = json_decode($rawBody, true);
if (!is_array($payload)) {
    json_response(['ok' => false, 'error' => 'JSON inválido.'], 400);
}

$action = strtolower(trim((string) ($payload['action'] ?? 'subscribe')));
if ($action !== 'subscribe' && $action !== 'unsubscribe') {
    json_response(['ok' => false, 'error' => 'Acción inválida.'], 400);
}

$endpoint = trim((string) ($payload['endpoint'] ?? ''));
if ($endpoint === '' || strlen($endpoint) > 1000 || !filter_var($endpoint, FILTER_VALIDATE_URL)) {
    json_response(['ok' => false, 'error' => 'Endpoint inválido.'], 400);
}

$parts = parse_url($endpoint);
$scheme = strtolower((string) ($parts['scheme'] ?? ''));
$host = strtolower((string) ($parts['host'] ?? ''));
if ($scheme !== 'https' || $host === '' || $host === 'localhost' || str_ends_with($host, '.local')) {
    json_response(['ok' => false, 'error' => 'El endpoint debe usar HTTPS público.'], 400);
}

// Bloquear IPs literales privadas/reservadas (prevención básica SSRF)
if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
    if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
        json_response(['ok' => false, 'error' => 'Endpoint no permitido.'], 400);
    }
}

$endpointHash = hash('sha256', $endpoint);

try {
    $pdo = get_db($config);

    if ($action === 'unsubscribe') {
        $del = $pdo->prepare('DELETE FROM `push_subscriptions` WHERE `endpoint_hash` = :hash');
        $del->execute([':hash' => $endpointHash]);
        json_response(['ok' => true, 'subscribed' => false]);
    }

    $keys = $payload['keys'] ?? null;
    if (!is_array($keys)) {
        json_response(['ok' => false, 'error' => 'Faltan claves de suscripción.'], 400);
    }

    $p256dh = trim((string) ($keys['p256dh'] ?? ''));
    $auth = trim((string) ($keys['auth'] ?? ''));

    $p256dhRaw = b64url_decode($p256dh);
    $authRaw = b64url_decode($auth);
    if ($p256dhRaw === null || strlen($p256dhRaw) !== 65 || $p256dhRaw[0] !== "\x04") {
        json_response(['ok' => false, 'error' => 'Clave p256dh inválida.'], 400);
    }
    if ($authRaw === null || strlen($authRaw) !== 16) {
        json_response(['ok' => false, 'error' => 'Clave auth inválida.'], 400);
    }

    // Verificar si ya existe para respetar límite máximo solo en nuevas filas
    $existsStmt = $pdo->prepare('SELECT `id` FROM `push_subscriptions` WHERE `endpoint_hash` = :hash LIMIT 1');
    $existsStmt->execute([':hash' => $endpointHash]);
    $exists = ($existsStmt->fetchColumn() !== false);

    if (!$exists) {
        $maxSubs = max(10, min(5000, (int) ($config['webpush']['max_subscriptions'] ?? 500)));
        $count = (int) $pdo->query('SELECT COUNT(*) FROM `push_subscriptions`')->fetchColumn();
        if ($count >= $maxSubs) {
            json_response(['ok' => false, 'error' => 'Se alcanzó el límite de suscripciones activas.'], 429);
        }
    }

    $nowUtc = utc_now();
    $upsert = $pdo->prepare(
        'INSERT INTO `push_subscriptions` (`endpoint_hash`, `endpoint`, `p256dh`, `auth`, `created_at`, `updated_at`)
         VALUES (:hash, :endpoint, :p256dh, :auth, :created_at, :updated_at)
         ON DUPLICATE KEY UPDATE
           `endpoint` = VALUES(`endpoint`),
           `p256dh` = VALUES(`p256dh`),
           `auth` = VALUES(`auth`),
           `updated_at` = VALUES(`updated_at`)'
    );
    $upsert->execute([
        ':hash' => $endpointHash,
        ':endpoint' => $endpoint,
        ':p256dh' => b64url_encode($p256dhRaw),
        ':auth' => b64url_encode($authRaw),
        ':created_at' => $nowUtc,
        ':updated_at' => $nowUtc,
    ]);

    json_response(['ok' => true, 'subscribed' => true]);
} catch (Throwable) {
    json_response(['ok' => false, 'error' => 'No se pudo actualizar la suscripción en este momento.'], 500);
}
