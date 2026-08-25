<?php
/**
 * Descubrimiento de dispositivos en la red local (ping + ARP), sin SNMP.
 *
 * GET  /api/discover.php  -> devuelve la subred sugerida/recordada, para
 *                             prellenar el formulario ("192.168.0.0/24").
 * POST /api/discover.php  -> { "subnet": "192.168.0.0/24" } (opcional;
 *                             si no se manda, usa la sugerida/recordada).
 *                             Ejecuta el escaneo y devuelve los hosts
 *                             encontrados. Si se manda subnet, además la
 *                             recuerda como preferida para la próxima vez.
 *
 * Este endpoint SOLO detecta y reporta: para agregar un dispositivo al
 * mapa, el frontend llama a api/devices.php (igual que un alta manual).
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/discover.php';
require_once __DIR__ . '/../includes/auth.php';

$pdo = db();
require_auth_api($pdo);
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    json_out(['subnet' => get_scan_subnet($pdo)]);
}

if ($method === 'POST') {
    $data = read_json_body();
    $subnet = clean_str($data['subnet'] ?? null, 40) ?: get_scan_subnet($pdo);

    $result = run_network_scan($pdo, $subnet);

    // Solo se recuerda la subred si el escaneo pudo correr (formato válido);
    // así una subred mal escrita nunca "envenena" la próxima sugerencia.
    if (empty($result['error'])) {
        set_setting($pdo, 'scan_subnet', $subnet);
    }

    json_out($result);
}

json_error('Método no soportado.', 405);
