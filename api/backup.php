<?php
/**
 * Backup completo del sistema: exporta e importa dispositivos, puertos,
 * conexiones, configuración e historial reciente como un único archivo
 * JSON, para poder reconstruir todo el mapa si el servidor se rompe.
 *
 * GET  /api/backup.php?action=export -> descarga el backup (attachment)
 * POST /api/backup.php?action=import -> restaura desde el JSON enviado
 *                                        (¡REEMPLAZA los datos actuales!)
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/backup.php';
require_once __DIR__ . '/../includes/auth.php';

$pdo = db();
require_auth_api($pdo);
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

if ($method === 'GET' && $action === 'export') {
    $data = export_backup($pdo);
    $filename = 'ethernet-ping-backup-' . date('Y-m-d_His') . '.json';
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

if ($method === 'POST' && $action === 'import') {
    $data = read_json_body();
    $result = restore_backup($pdo, $data);
    if (!$result['ok']) {
        json_error($result['error'], 422);
    }
    json_out($result);
}

json_error('Acción no soportada. Usá ?action=export o ?action=import.', 400);
