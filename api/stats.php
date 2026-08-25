<?php
/**
 * Resumen para el panel de monitoreo: totales, estado general de la red
 * y lista de problemas detectados.
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    json_error('Método no soportado.', 405);
}

$pdo = db();
require_auth_api($pdo);

// --- Dispositivos: total, por tipo, por estado --------------------------
$devices = $pdo->query('SELECT id, name, type, ip_address, status, port_count, last_checked FROM devices')->fetchAll();

$byType = [];
$byStatus = ['green' => 0, 'yellow' => 0, 'red' => 0, 'gray' => 0];
foreach ($devices as $d) {
    $byType[$d['type']] = ($byType[$d['type']] ?? 0) + 1;
    $s = valid_status($d['status']);
    $byStatus[$s]++;
}

// --- Conexiones: total, por estado --------------------------------------
$connections = $pdo->query('SELECT id, status FROM connections')->fetchAll();
$connByStatus = ['green' => 0, 'yellow' => 0, 'red' => 0, 'gray' => 0];
foreach ($connections as $c) {
    $connByStatus[valid_status($c['status'])]++;
}

// --- Puertos: usados vs libres (solo dispositivos multipuerto) ----------
$portsUsed = (int) $pdo->query(
    "SELECT COUNT(*) c FROM device_ports p
      WHERE EXISTS (SELECT 1 FROM connections c WHERE c.source_port_id = p.id OR c.dest_port_id = p.id)"
)->fetch()['c'];
$portsTotal = (int) $pdo->query('SELECT COUNT(*) c FROM device_ports')->fetch()['c'];

// --- Problemas: dispositivos y conexiones en rojo/amarillo --------------
$problemDevices = $pdo->query(
    "SELECT id, name, type, ip_address, status, last_checked FROM devices
      WHERE status IN ('red','yellow') ORDER BY (status = 'red') DESC, name"
)->fetchAll();

$problemConnections = $pdo->query(
    "SELECT c.id, c.status, sd.name AS source_name, dd.name AS dest_name
       FROM connections c
       JOIN devices sd ON sd.id = c.source_device_id
       JOIN devices dd ON dd.id = c.dest_device_id
      WHERE c.status IN ('red','yellow')
      ORDER BY (c.status = 'red') DESC, c.id"
)->fetchAll();

$lastCheck = $pdo->query('SELECT MAX(last_checked) m FROM devices')->fetch()['m'];

json_out([
    'devices' => [
        'total'     => count($devices),
        'by_type'   => $byType,
        'by_status' => $byStatus,
    ],
    'connections' => [
        'total'     => count($connections),
        'by_status' => $connByStatus,
    ],
    'ports' => [
        'used'  => $portsUsed,
        'total' => $portsTotal,
        'free'  => max(0, $portsTotal - $portsUsed),
    ],
    'problems' => [
        'devices'     => $problemDevices,
        'connections' => $problemConnections,
    ],
    'last_check' => $lastCheck,
]);
