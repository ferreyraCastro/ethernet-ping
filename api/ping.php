<?php
/**
 * Dispara un chequeo de ping (ICMP) sobre uno o todos los dispositivos
 * con IP configurada, actualiza su estado y recalcula las conexiones
 * automáticas afectadas.
 *
 * GET/POST /api/ping.php             -> chequea todos los dispositivos habilitados
 * GET/POST /api/ping.php?device_id=5 -> chequea un solo dispositivo
 *
 * Para chequeos programados sin necesidad de un navegador abierto,
 * usar bin/ping_cli.php con el Programador de tareas de Windows.
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/ping_sweep.php';
require_once __DIR__ . '/../includes/auth.php';

if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'POST'], true)) {
    json_error('Método no soportado.', 405);
}

$pdo = db();
require_auth_api($pdo);
$deviceId = !empty($_GET['device_id']) ? (int) $_GET['device_id'] : null;
json_out(run_ping_sweep($pdo, $deviceId));
