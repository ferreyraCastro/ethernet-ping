<?php
/**
 * Gestión de etiquetas de puertos individuales.
 * (La creación/eliminación masiva de puertos se maneja automáticamente
 *  desde devices.php según el campo port_count).
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';

$pdo = db();
require_auth_api($pdo);
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    if (empty($_GET['device_id'])) json_error('Falta el parámetro device_id.', 422);
    $stmt = $pdo->prepare(
        'SELECT * FROM device_ports WHERE device_id = ? ORDER BY (port_number + 0), port_number'
    );
    $stmt->execute([(int) $_GET['device_id']]);
    json_out(['ports' => $stmt->fetchAll()]);
}

if ($method === 'PUT' || $method === 'PATCH') {
    if (empty($_GET['id'])) json_error('Falta el parámetro id.', 422);
    $id = (int) $_GET['id'];

    $stmt = $pdo->prepare('SELECT id FROM device_ports WHERE id = ?');
    $stmt->execute([$id]);
    if (!$stmt->fetch()) json_error('Puerto no encontrado.', 404);

    $data = read_json_body();
    if (!array_key_exists('label', $data)) json_error('Falta el campo label.', 422);

    $label = clean_str($data['label'], 100);
    $pdo->prepare('UPDATE device_ports SET label = ? WHERE id = ?')->execute([$label, $id]);

    $stmt = $pdo->prepare('SELECT * FROM device_ports WHERE id = ?');
    $stmt->execute([$id]);
    json_out(['port' => $stmt->fetch()]);
}

json_error('Método no soportado.', 405);
