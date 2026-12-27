<?php
declare(strict_types=1);

/**
 * Generador CLI de claves VAPID (P-256) para Web Push de Doña Lucía.
 * Uso: php web/cron/generate-vapid.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Acceso solo por CLI.';
    exit;
}

require_once __DIR__ . '/../src/webpush.php';

$keys = webpush_generate_vapid_keys();
if ($keys === null) {
    fwrite(STDERR, "No se pudieron generar las claves VAPID con OpenSSL.\n");
    exit(1);
}

echo "Agrega estas líneas a tu archivo .env (NO las subas a GitHub):\n\n";
echo "DONA_LUCIA_WEBPUSH_ENABLED=true\n";
echo "DONA_LUCIA_VAPID_SUBJECT=mailto:admin@tu-dominio.com\n";
echo "DONA_LUCIA_VAPID_PUBLIC_KEY=" . $keys['public_key'] . "\n";
echo "DONA_LUCIA_VAPID_PRIVATE_KEY=" . $keys['private_key'] . "\n";
