<?php
declare(strict_types=1);

/**
 * Endpoint público de solo lectura para la webapp de Doña Lucía.
 * Método permitido: GET
 */

require_once __DIR__ . '/../src/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    header('Allow: GET');
    json_response(['ok' => false, 'error' => 'Método no permitido.'], 405);
}

header('Cache-Control: public, max-age=10');

try {
    $pdo = get_db($config);
    $data = get_public_dashboard_data($pdo, $config);
    json_response($data, 200);
} catch (Throwable) {
    json_response(['ok' => false, 'error' => 'No se pudieron cargar los datos en este momento.'], 500);
}
