<?php
/**
 * Estadísticas de un dispositivo: % de disponibilidad (calculado del
 * historial de status_events) y muestras recientes de latencia (de
 * ping_samples, acotadas por la retención configurada) para graficar.
 *
 * GET /api/device_stats.php?device_id=5&days=7
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    json_error('Método no soportado.', 405);
}

$pdo = db();
require_auth_api($pdo);
$deviceId = (int) ($_GET['device_id'] ?? 0);
if ($deviceId <= 0) {
    json_error('Falta el parámetro device_id.', 422);
}

$days = isset($_GET['days']) ? (int) $_GET['days'] : 7;
$days = max(1, min(90, $days));

$stmt = $pdo->prepare('SELECT id, name, created_at FROM devices WHERE id = ?');
$stmt->execute([$deviceId]);
$device = $stmt->fetch();
if (!$device) {
    json_error('Dispositivo no encontrado.', 404);
}

$uptime = compute_uptime_pct($pdo, 'device', $deviceId, $days, $device['created_at']);

$stmt = $pdo->prepare(
    'SELECT checked_at, status, avg_ms, loss_pct FROM ping_samples
      WHERE device_id = ? ORDER BY checked_at DESC LIMIT 500'
);
$stmt->execute([$deviceId]);
$samples = array_reverse($stmt->fetchAll());

json_out([
    'device_id'  => $deviceId,
    'days'       => $days,
    'uptime_pct' => $uptime['uptime_pct'],
    'samples'    => $samples,
]);
