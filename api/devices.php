<?php
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';

$pdo = db();
require_auth_api($pdo);
$method = $_SERVER['REQUEST_METHOD'];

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
        $stmt = $pdo->prepare('SELECT * FROM devices WHERE id = ?');
        $stmt->execute([(int) $_GET['id']]);
        $device = $stmt->fetch();
        if (!$device) json_error('Dispositivo no encontrado.', 404);
        [$device] = attach_ports_and_status($pdo, [$device]);
        json_out(['device' => $device]);
    }

    $stmt = $pdo->query('SELECT * FROM devices ORDER BY name');
    $devices = $stmt->fetchAll();
    $devices = attach_ports_and_status($pdo, $devices);
    json_out(['devices' => $devices]);
}

function handle_post(PDO $pdo): void
{
    $data = read_json_body();
    require_fields($data, ['name']);

    $name        = clean_str($data['name'], 120);
    $type        = valid_type($data['type'] ?? 'other');
    $ip          = clean_str($data['ip_address'] ?? null, 45);
    $mac         = clean_str($data['mac_address'] ?? null, 17);
    $workgroup   = clean_str($data['workgroup'] ?? null, 120);
    $location    = clean_str($data['location'] ?? null, 150);
    $model       = clean_str($data['model'] ?? null, 120);
    $notes       = isset($data['notes']) ? trim((string) $data['notes']) : null;
    $portCount   = isset($data['port_count']) && $data['port_count'] !== '' ? (int) $data['port_count'] : null;
    $posX        = isset($data['pos_x']) ? (int) $data['pos_x'] : 80;
    $posY        = isset($data['pos_y']) ? (int) $data['pos_y'] : 80;
    $pingEnabled = isset($data['ping_enabled']) ? (int) (bool) $data['ping_enabled'] : 1;

    if ($ip !== null && !filter_var($ip, FILTER_VALIDATE_IP) && !preg_match('/^[a-zA-Z0-9.\-]+$/', $ip)) {
        json_error('La dirección IP/host no es válida.', 422);
    }

    $stmt = $pdo->prepare(
        'INSERT INTO devices (name, type, ip_address, mac_address, workgroup, location, model, notes,
                               port_count, pos_x, pos_y, ping_enabled, status)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "gray")'
    );
    $stmt->execute([$name, $type, $ip, $mac, $workgroup, $location, $model, $notes,
                     $portCount, $posX, $posY, $pingEnabled]);

    $id = (int) $pdo->lastInsertId();
    sync_device_ports($pdo, $id, $portCount);

    $stmt = $pdo->prepare('SELECT * FROM devices WHERE id = ?');
    $stmt->execute([$id]);
    $device = $stmt->fetch();
    [$device] = attach_ports_and_status($pdo, [$device]);

    json_out(['device' => $device], 201);
}

function handle_put(PDO $pdo): void
{
    if (empty($_GET['id'])) json_error('Falta el parámetro id.', 422);
    $id = (int) $_GET['id'];

    $stmt = $pdo->prepare('SELECT * FROM devices WHERE id = ?');
    $stmt->execute([$id]);
    $existing = $stmt->fetch();
    if (!$existing) json_error('Dispositivo no encontrado.', 404);

    $data = read_json_body();

    $fieldsMap = [
        'name'         => fn($v) => clean_str($v, 120) ?? $existing['name'],
        'type'         => fn($v) => valid_type($v),
        'ip_address'   => fn($v) => clean_str($v, 45),
        'mac_address'  => fn($v) => clean_str($v, 17),
        'workgroup'    => fn($v) => clean_str($v, 120),
        'location'     => fn($v) => clean_str($v, 150),
        'model'        => fn($v) => clean_str($v, 120),
        'notes'        => fn($v) => $v !== null ? trim((string) $v) : null,
        'port_count'   => fn($v) => $v !== '' && $v !== null ? (int) $v : null,
        'pos_x'        => fn($v) => (int) $v,
        'pos_y'        => fn($v) => (int) $v,
        'ping_enabled' => fn($v) => (int) (bool) $v,
        'maintenance_enabled' => fn($v) => (int) (bool) $v,
        'maintenance_until'   => fn($v) => normalize_datetime($v === '' ? null : $v),
        'maintenance_note'    => fn($v) => ($v === null || $v === '') ? null : clean_str((string) $v, 255),
    ];

    $set = [];
    $params = [];
    foreach ($fieldsMap as $field => $transform) {
        if (array_key_exists($field, $data)) {
            $set[] = "{$field} = ?";
            $params[] = $transform($data[$field]);
        }
    }

    if (!empty($data['ip_address']) &&
        !filter_var($data['ip_address'], FILTER_VALIDATE_IP) &&
        !preg_match('/^[a-zA-Z0-9.\-]+$/', $data['ip_address'])) {
        json_error('La dirección IP/host no es válida.', 422);
    }

    if (empty($set)) json_error('No se enviaron campos para actualizar.', 422);

    $params[] = $id;
    $pdo->prepare('UPDATE devices SET ' . implode(', ', $set) . ' WHERE id = ?')->execute($params);

    if (array_key_exists('port_count', $data)) {
        sync_device_ports($pdo, $id, $fieldsMap['port_count']($data['port_count']));
    }

    // Si cambió la IP o se deshabilitó el ping, el estado vuelve a "pendiente de verificar".
    if (array_key_exists('ip_address', $data) || array_key_exists('ping_enabled', $data)) {
        $pdo->prepare('UPDATE devices SET status = "gray", last_checked = NULL WHERE id = ?')->execute([$id]);
        recalc_connections_for_device($pdo, $id);
    }

    $stmt = $pdo->prepare('SELECT * FROM devices WHERE id = ?');
    $stmt->execute([$id]);
    $device = $stmt->fetch();
    [$device] = attach_ports_and_status($pdo, [$device]);

    json_out(['device' => $device]);
}

function handle_delete(PDO $pdo): void
{
    if (empty($_GET['id'])) json_error('Falta el parámetro id.', 422);
    $id = (int) $_GET['id'];

    $stmt = $pdo->prepare('SELECT id FROM devices WHERE id = ?');
    $stmt->execute([$id]);
    if (!$stmt->fetch()) json_error('Dispositivo no encontrado.', 404);

    $pdo->prepare('DELETE FROM devices WHERE id = ?')->execute([$id]);
    json_out(['ok' => true]);
}
