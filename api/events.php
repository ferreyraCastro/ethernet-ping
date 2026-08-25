<?php
/**
 * Historial de cambios de estado (caídas / recuperaciones) de dispositivos
 * y conexiones, registrado en la tabla status_events.
 *
 * GET /api/events.php
 *     ?entity_type=device|connection   (opcional: filtra por tipo)
 *     &entity_id=123                   (opcional: filtra por una entidad puntual)
 *     &days=30                         (opcional, default 30, entre 1 y 90)
 *     &limit=50                        (opcional, default 50, entre 1 y 200)
 *
 * Devuelve { "events": [...], "down_count": N, "days": N }
 * donde down_count es la cantidad de transiciones "cayó" (to_status = red)
 * dentro de la ventana solicitada (útil para un contador tipo "N caídas (30 días)").
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';

$pdo = db();
require_auth_api($pdo);
$method = $_SERVER['REQUEST_METHOD'];

if ($method !== 'GET') {
    json_error('Método no soportado.', 405);
}

$entityType = $_GET['entity_type'] ?? null;
if ($entityType !== null && !in_array($entityType, ['device', 'connection'], true)) {
    json_error('entity_type inválido (debe ser "device" o "connection").', 422);
}

$entityId = isset($_GET['entity_id']) ? (int) $_GET['entity_id'] : null;

$days = isset($_GET['days']) ? (int) $_GET['days'] : 30;
$days = max(1, min($days, 90));

$limit = isset($_GET['limit']) ? (int) $_GET['limit'] : 50;
$limit = max(1, min($limit, 200));

$where = ['occurred_at >= DATE_SUB(NOW(), INTERVAL ? DAY)'];
$params = [$days];

if ($entityType !== null) {
    $where[] = 'entity_type = ?';
    $params[] = $entityType;
}
if ($entityId !== null) {
    $where[] = 'entity_id = ?';
    $params[] = $entityId;
}

$whereSql = implode(' AND ', $where);

$stmt = $pdo->prepare(
    "SELECT id, entity_type, entity_id, entity_name, from_status, to_status, occurred_at, notified
       FROM status_events
      WHERE {$whereSql}
      ORDER BY occurred_at DESC
      LIMIT {$limit}"
);
$stmt->execute($params);
$events = $stmt->fetchAll();

$countStmt = $pdo->prepare(
    "SELECT COUNT(*) FROM status_events WHERE {$whereSql} AND to_status = 'red'"
);
$countStmt->execute($params);
$downCount = (int) $countStmt->fetchColumn();

json_out([
    'events'     => $events,
    'down_count' => $downCount,
    'days'       => $days,
]);
