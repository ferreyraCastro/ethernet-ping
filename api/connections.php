<?php
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';

$pdo = db();
require_auth_api($pdo);
$method = $_SERVER['REQUEST_METHOD'];

const JOIN_SELECT = '
    SELECT c.*,
           sd.name AS source_name, sd.type AS source_type, sd.ip_address AS source_ip, sd.mac_address AS source_mac,
           dd.name AS dest_name,   dd.type AS dest_type,   dd.ip_address AS dest_ip,   dd.mac_address AS dest_mac,
           sp.port_number AS source_port_number, sp.label AS source_port_label,
           dp.port_number AS dest_port_number,   dp.label AS dest_port_label
      FROM connections c
      JOIN devices sd ON sd.id = c.source_device_id
      JOIN devices dd ON dd.id = c.dest_device_id
      LEFT JOIN device_ports sp ON sp.id = c.source_port_id
      LEFT JOIN device_ports dp ON dp.id = c.dest_port_id
';

switch ($method) {
    case 'GET':
        handle_get($pdo);
        break;
    case 'POST':
        handle_post($pdo);
        break;
    case 'PUT':
    case 'PATCH':
        handle_put($pdo);
        break;
    case 'DELETE':
        handle_delete($pdo);
        break;
    default:
        json_error('Método no soportado.', 405);
}

function handle_get(PDO $pdo): void
{
    if (!empty($_GET['id'])) {
        $stmt = $pdo->prepare(JOIN_SELECT . ' WHERE c.id = ?');
        $stmt->execute([(int) $_GET['id']]);
        $conn = $stmt->fetch();
        if (!$conn) json_error('Conexión no encontrada.', 404);
        json_out(['connection' => $conn]);
    }

    if (!empty($_GET['device_id'])) {
        $did = (int) $_GET['device_id'];
        $stmt = $pdo->prepare(JOIN_SELECT . ' WHERE c.source_device_id = ? OR c.dest_device_id = ? ORDER BY c.id');
        $stmt->execute([$did, $did]);
        json_out(['connections' => $stmt->fetchAll()]);
    }

    $stmt = $pdo->query(JOIN_SELECT . ' ORDER BY c.id');
    json_out(['connections' => $stmt->fetchAll()]);
}

function port_belongs_to_device(PDO $pdo, ?int $portId, int $deviceId): bool
{
    if ($portId === null) return true;
    $stmt = $pdo->prepare('SELECT device_id FROM device_ports WHERE id = ?');
    $stmt->execute([$portId]);
    $row = $stmt->fetch();
    return $row && (int) $row['device_id'] === $deviceId;
}

function port_already_used(PDO $pdo, ?int $portId, ?int $excludeConnId = null): ?array
{
    if ($portId === null) return null;
    $sql = 'SELECT * FROM connections WHERE (source_port_id = ? OR dest_port_id = ?)';
    $params = [$portId, $portId];
    if ($excludeConnId !== null) {
        $sql .= ' AND id != ?';
        $params[] = $excludeConnId;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $row = $stmt->fetch();
    return $row ?: null;
}

function handle_post(PDO $pdo): void
{
    $data = read_json_body();
    require_fields($data, ['source_device_id', 'dest_device_id']);

    $sourceId = (int) $data['source_device_id'];
    $destId   = (int) $data['dest_device_id'];
    $sourcePortId = !empty($data['source_port_id']) ? (int) $data['source_port_id'] : null;
    $destPortId   = !empty($data['dest_port_id']) ? (int) $data['dest_port_id'] : null;

    if ($sourceId === $destId) {
        json_error('Un dispositivo no puede conectarse a sí mismo.', 422);
    }

    $check = $pdo->prepare('SELECT id FROM devices WHERE id IN (?, ?)');
    $check->execute([$sourceId, $destId]);
    if (count($check->fetchAll()) < 2) {
        json_error('El dispositivo de origen o destino no existe.', 422);
    }

    if (!port_belongs_to_device($pdo, $sourcePortId, $sourceId)) {
        json_error('El puerto de origen no pertenece al dispositivo de origen.', 422);
    }
    if (!port_belongs_to_device($pdo, $destPortId, $destId)) {
        json_error('El puerto de destino no pertenece al dispositivo de destino.', 422);
    }
    if ($sourcePortId && ($used = port_already_used($pdo, $sourcePortId))) {
        json_error("El puerto de origen ya está en uso por la conexión #{$used['id']}.", 409);
    }
    if ($destPortId && ($used = port_already_used($pdo, $destPortId))) {
        json_error("El puerto de destino ya está en uso por la conexión #{$used['id']}.", 409);
    }

    $vlan       = clean_str($data['vlan'] ?? null, 20);
    $speed      = clean_str($data['speed'] ?? null, 20);
    $cableType  = clean_str($data['cable_type'] ?? null, 30);
    $statusMode = ($data['status_mode'] ?? 'auto') === 'manual' ? 'manual' : 'auto';
    $manualStatus = $statusMode === 'manual' ? valid_status($data['manual_status'] ?? 'gray') : null;
    $notes      = isset($data['notes']) ? trim((string) $data['notes']) : null;

    $stmt = $pdo->prepare(
        'INSERT INTO connections (source_device_id, source_port_id, dest_device_id, dest_port_id,
                                   vlan, speed, cable_type, status_mode, manual_status, status, notes)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, "gray", ?)'
    );
    $stmt->execute([$sourceId, $sourcePortId, $destId, $destPortId,
                     $vlan, $speed, $cableType, $statusMode, $manualStatus, $notes]);

    $id = (int) $pdo->lastInsertId();
    recalc_connection_status($pdo, $id);

    $stmt = $pdo->prepare(JOIN_SELECT . ' WHERE c.id = ?');
    $stmt->execute([$id]);
    json_out(['connection' => $stmt->fetch()], 201);
}

function handle_put(PDO $pdo): void
{
    if (empty($_GET['id'])) json_error('Falta el parámetro id.', 422);
    $id = (int) $_GET['id'];

    $stmt = $pdo->prepare('SELECT * FROM connections WHERE id = ?');
    $stmt->execute([$id]);
    $existing = $stmt->fetch();
    if (!$existing) json_error('Conexión no encontrada.', 404);

    $data = read_json_body();

    $sourceId = array_key_exists('source_device_id', $data) ? (int) $data['source_device_id'] : (int) $existing['source_device_id'];
    $destId   = array_key_exists('dest_device_id', $data) ? (int) $data['dest_device_id'] : (int) $existing['dest_device_id'];
    $sourcePortId = array_key_exists('source_port_id', $data)
        ? (!empty($data['source_port_id']) ? (int) $data['source_port_id'] : null)
        : $existing['source_port_id'];
    $destPortId = array_key_exists('dest_port_id', $data)
        ? (!empty($data['dest_port_id']) ? (int) $data['dest_port_id'] : null)
        : $existing['dest_port_id'];

    if ($sourceId === $destId) {
        json_error('Un dispositivo no puede conectarse a sí mismo.', 422);
    }
    if (!port_belongs_to_device($pdo, $sourcePortId, $sourceId)) {
        json_error('El puerto de origen no pertenece al dispositivo de origen.', 422);
    }
    if (!port_belongs_to_device($pdo, $destPortId, $destId)) {
        json_error('El puerto de destino no pertenece al dispositivo de destino.', 422);
    }
    if ($sourcePortId && ($used = port_already_used($pdo, $sourcePortId, $id))) {
        json_error("El puerto de origen ya está en uso por la conexión #{$used['id']}.", 409);
    }
    if ($destPortId && ($used = port_already_used($pdo, $destPortId, $id))) {
        json_error("El puerto de destino ya está en uso por la conexión #{$used['id']}.", 409);
    }

    $statusMode = array_key_exists('status_mode', $data)
        ? (($data['status_mode'] ?? 'auto') === 'manual' ? 'manual' : 'auto')
        : $existing['status_mode'];
    $manualStatus = $statusMode === 'manual'
        ? valid_status($data['manual_status'] ?? $existing['manual_status'] ?? 'gray')
        : null;

    $fields = [
        'source_device_id' => $sourceId,
        'source_port_id'   => $sourcePortId,
        'dest_device_id'   => $destId,
        'dest_port_id'     => $destPortId,
        'vlan'             => array_key_exists('vlan', $data) ? clean_str($data['vlan'], 20) : $existing['vlan'],
        'speed'            => array_key_exists('speed', $data) ? clean_str($data['speed'], 20) : $existing['speed'],
        'cable_type'       => array_key_exists('cable_type', $data) ? clean_str($data['cable_type'], 30) : $existing['cable_type'],
        'status_mode'      => $statusMode,
        'manual_status'    => $manualStatus,
        'notes'            => array_key_exists('notes', $data) ? trim((string) $data['notes']) : $existing['notes'],
    ];

    $set = implode(', ', array_map(fn($f) => "{$f} = ?", array_keys($fields)));
    $params = array_values($fields);
    $params[] = $id;

    $pdo->prepare("UPDATE connections SET {$set} WHERE id = ?")->execute($params);
    recalc_connection_status($pdo, $id);

    $stmt = $pdo->prepare(JOIN_SELECT . ' WHERE c.id = ?');
    $stmt->execute([$id]);
    json_out(['connection' => $stmt->fetch()]);
}

function handle_delete(PDO $pdo): void
{
    if (empty($_GET['id'])) json_error('Falta el parámetro id.', 422);
    $id = (int) $_GET['id'];

    $stmt = $pdo->prepare('SELECT id FROM connections WHERE id = ?');
    $stmt->execute([$id]);
    if (!$stmt->fetch()) json_error('Conexión no encontrada.', 404);

    $pdo->prepare('DELETE FROM connections WHERE id = ?')->execute([$id]);
    json_out(['ok' => true]);
}
