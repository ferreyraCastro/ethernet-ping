<?php
/**
 * Funciones auxiliares compartidas por los endpoints de la API.
 */
require_once __DIR__ . '/notify.php';

const DEVICE_TYPES = [
    'pc', 'switch', 'router', 'modem', 'ap', 'printer',
    'camera', 'server', 'access_control', 'ip_phone', 'internet',
    'video_equipment', 'audio_equipment', 'tv', 'mobile', 'other',
];

const CONN_STATUSES = ['green', 'yellow', 'red', 'gray'];

/** Orden de "gravedad" para combinar estados: rojo pisa a amarillo, pisa a gris, pisa a verde. */
const STATUS_SEVERITY = ['red' => 3, 'yellow' => 2, 'gray' => 1, 'green' => 0];

function json_out($data, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function json_error(string $message, int $code = 400): void
{
    json_out(['error' => $message], $code);
}

function read_json_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        return [];
    }
    $data = json_decode($raw, true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
        json_error('JSON inválido en el cuerpo de la solicitud.', 400);
    }
    return $data;
}

function require_fields(array $data, array $fields): void
{
    foreach ($fields as $f) {
        if (!array_key_exists($f, $data) || $data[$f] === '' || $data[$f] === null) {
            json_error("Falta el campo requerido: {$f}", 422);
        }
    }
}

function clean_str(?string $v, int $maxLen = 255): ?string
{
    if ($v === null) return null;
    $v = trim($v);
    if ($v === '') return null;
    return mb_substr($v, 0, $maxLen);
}

function valid_status(?string $s): string
{
    return in_array($s, CONN_STATUSES, true) ? $s : 'gray';
}

function valid_type(?string $t): string
{
    return in_array($t, DEVICE_TYPES, true) ? $t : 'other';
}

/**
 * Normaliza una fecha/hora recibida del frontend (formato "datetime-local"
 * del navegador, "2026-08-25T14:30", o ya "2026-08-25 14:30:00") a un
 * DATETIME de MySQL. Devuelve null si viene vacío o no se puede interpretar.
 */
function normalize_datetime(?string $v): ?string
{
    if ($v === null) return null;
    $v = trim(str_replace('T', ' ', $v));
    if ($v === '') return null;
    $ts = strtotime($v);
    return $ts === false ? null : date('Y-m-d H:i:s', $ts);
}

/**
 * Genera (o ajusta) las filas de device_ports para un dispositivo multipuerto,
 * preservando los puertos existentes (y sus conexiones) cuando se reduce/crece el conteo.
 */
function sync_device_ports(PDO $pdo, int $deviceId, ?int $portCount): void
{
    if (!$portCount || $portCount < 1) {
        return; // dispositivo de un solo puerto: no se generan filas en device_ports
    }
    $portCount = min($portCount, 512);

    $existing = $pdo->prepare('SELECT port_number FROM device_ports WHERE device_id = ?');
    $existing->execute([$deviceId]);
    $have = array_column($existing->fetchAll(), 'port_number');

    $insert = $pdo->prepare(
        'INSERT INTO device_ports (device_id, port_number) VALUES (?, ?)'
    );
    for ($i = 1; $i <= $portCount; $i++) {
        $num = (string) $i;
        if (!in_array($num, $have, true)) {
            $insert->execute([$deviceId, $num]);
        }
    }
    // Puertos por encima del nuevo conteo se dejan (no se borran conexiones existentes);
    // simplemente no se muestran en la grilla si el frontend respeta port_count.
}

/**
 * Un dispositivo está "en mantenimiento" si se activó manualmente y (si se
 * puso una hora límite) esa hora todavía no pasó. El barrido de ping ya se
 * encarga de apagar el flag solo cuando vence, pero esta función es la
 * fuente de verdad para todo lo demás (sirve aunque no se haya corrido un
 * barrido justo después de vencer).
 */
function is_device_in_maintenance(array $device): bool
{
    if (empty($device['maintenance_enabled'])) return false;
    if (empty($device['maintenance_until'])) return true; // sin hora límite = indefinido hasta que lo apaguen a mano
    $until = strtotime($device['maintenance_until']);
    return $until !== false && $until > time();
}

/** true si cualquiera de los dos extremos de una conexión está en mantenimiento. */
function is_connection_in_maintenance(PDO $pdo, int $sourceId, int $destId): bool
{
    $stmt = $pdo->prepare(
        'SELECT maintenance_enabled, maintenance_until FROM devices WHERE id IN (?, ?)'
    );
    $stmt->execute([$sourceId, $destId]);
    foreach ($stmt->fetchAll() as $d) {
        if (is_device_in_maintenance($d)) return true;
    }
    return false;
}

/**
 * Recalcula el estado efectivo de una conexión a partir del modo (auto/manual)
 * y del estado de ping de los dispositivos en sus extremos. Si el estado
 * cambió respecto al que tenía, queda registrado en el historial y, si
 * corresponde (y ninguno de los dos extremos está en mantenimiento), dispara
 * una notificación.
 */
function recalc_connection_status(PDO $pdo, int $connectionId): void
{
    $stmt = $pdo->prepare('SELECT * FROM connections WHERE id = ?');
    $stmt->execute([$connectionId]);
    $conn = $stmt->fetch();
    if (!$conn) return;

    if ($conn['status_mode'] === 'manual') {
        $status = valid_status($conn['manual_status']);
    } else {
        $status = compute_auto_status($pdo, (int) $conn['source_device_id'], (int) $conn['dest_device_id']);
    }

    $oldStatus = valid_status($conn['status']);

    $upd = $pdo->prepare('UPDATE connections SET status = ? WHERE id = ?');
    $upd->execute([$status, $connectionId]);

    if ($status !== $oldStatus) {
        $label = connection_label($pdo, $conn);
        $eventId = record_status_event($pdo, 'connection', $connectionId, $label, $oldStatus, $status);
        if (!is_connection_in_maintenance($pdo, (int) $conn['source_device_id'], (int) $conn['dest_device_id'])) {
            maybe_notify_transition($pdo, 'connection', $connectionId, $label, $oldStatus, $status, $eventId);
        }
    }
}

/** Nombre legible de una conexión ("Origen → Destino") para historial/notificaciones. */
function connection_label(PDO $pdo, array $conn): string
{
    $stmt = $pdo->prepare('SELECT name FROM devices WHERE id = ?');
    $stmt->execute([$conn['source_device_id']]);
    $src = $stmt->fetchColumn();
    $stmt->execute([$conn['dest_device_id']]);
    $dst = $stmt->fetchColumn();
    $src = $src ?: ('#' . $conn['source_device_id']);
    $dst = $dst ?: ('#' . $conn['dest_device_id']);
    return "{$src} → {$dst}";
}

/** Registra un cambio de estado en el historial. Devuelve el id insertado. */
function record_status_event(
    PDO $pdo,
    string $entityType,
    int $entityId,
    ?string $entityName,
    ?string $fromStatus,
    string $toStatus
): int {
    $stmt = $pdo->prepare(
        'INSERT INTO status_events (entity_type, entity_id, entity_name, from_status, to_status)
         VALUES (?, ?, ?, ?, ?)'
    );
    $stmt->execute([$entityType, $entityId, $entityName, $fromStatus, $toStatus]);
    return (int) $pdo->lastInsertId();
}

/**
 * Estado automático de una conexión: se basa en el ping del dispositivo "hoja"
 * (el que no es switch/router, típicamente el que tiene la IP relevante).
 * Si ambos extremos tienen IP, se toma el peor estado de los dos.
 */
function compute_auto_status(PDO $pdo, int $sourceId, int $destId): string
{
    $stmt = $pdo->prepare('SELECT id, type, ip_address, status FROM devices WHERE id IN (?, ?)');
    $stmt->execute([$sourceId, $destId]);
    $devices = $stmt->fetchAll();
    if (count($devices) < 2) return 'gray';

    $infra = ['switch', 'router'];
    $withIp = array_values(array_filter($devices, fn($d) => !empty($d['ip_address'])));

    if (empty($withIp)) {
        return 'gray'; // sin información para verificar
    }

    // Preferir el dispositivo "hoja" (no switch/router) si tiene IP.
    $leaf = array_values(array_filter($withIp, fn($d) => !in_array($d['type'], $infra, true)));
    $candidates = !empty($leaf) ? $leaf : $withIp;

    $worst = 'green';
    foreach ($candidates as $d) {
        $s = valid_status($d['status']);
        if (STATUS_SEVERITY[$s] > STATUS_SEVERITY[$worst]) {
            $worst = $s;
        }
    }
    return $worst;
}

/**
 * % de disponibilidad de un dispositivo/conexión en los últimos $days días,
 * calculado a partir del historial de status_events (no necesita guardar
 * cada ping, solo las transiciones). Solo "red" cuenta como caída — gris/
 * amarillo no restan uptime. Si el dispositivo/conexión se creó dentro de
 * la ventana pedida, la ventana se acorta a partir de su creación (no se le
 * cobra como "caído" el tiempo antes de existir). Sin ningún evento previo
 * al inicio de la ventana, se asume que estaba activo (no hay forma de saber
 * lo contrario, y es preferible no mostrar 0% por falta de datos).
 */
function compute_uptime_pct(PDO $pdo, string $entityType, int $entityId, int $days, ?string $createdAt = null): array
{
    $now = time();
    $windowStart = $now - $days * 86400;
    if ($createdAt) {
        $createdTs = strtotime($createdAt);
        if ($createdTs !== false && $createdTs > $windowStart) {
            $windowStart = $createdTs;
        }
    }
    if ($windowStart >= $now) {
        return ['uptime_pct' => null, 'window_seconds' => 0, 'down_seconds' => 0];
    }
    $windowStartSql = date('Y-m-d H:i:s', $windowStart);

    $stmt = $pdo->prepare(
        'SELECT to_status FROM status_events
          WHERE entity_type = ? AND entity_id = ? AND occurred_at < ?
          ORDER BY occurred_at DESC LIMIT 1'
    );
    $stmt->execute([$entityType, $entityId, $windowStartSql]);
    $prior = $stmt->fetchColumn();
    $state = $prior !== false ? valid_status($prior) : 'green';

    $stmt = $pdo->prepare(
        'SELECT to_status, occurred_at FROM status_events
          WHERE entity_type = ? AND entity_id = ? AND occurred_at >= ?
          ORDER BY occurred_at ASC'
    );
    $stmt->execute([$entityType, $entityId, $windowStartSql]);

    $downSeconds = 0;
    $cursor = $windowStart;
    foreach ($stmt->fetchAll() as $ev) {
        $t = strtotime($ev['occurred_at']);
        if ($t === false) continue;
        if ($state === 'red') $downSeconds += max(0, $t - $cursor);
        $cursor = $t;
        $state = valid_status($ev['to_status']);
    }
    if ($state === 'red') {
        $downSeconds += max(0, $now - $cursor);
    }

    $windowSeconds = max(1, $now - $windowStart);
    $uptimePct = max(0, min(100, round((1 - ($downSeconds / $windowSeconds)) * 100, 2)));

    return ['uptime_pct' => $uptimePct, 'window_seconds' => $windowSeconds, 'down_seconds' => $downSeconds];
}

/** Lee un valor de la tabla settings (o el default si no existe). */
function get_setting(PDO $pdo, string $key, $default)
{
    $stmt = $pdo->prepare('SELECT `value` FROM settings WHERE `key` = ?');
    $stmt->execute([$key]);
    $row = $stmt->fetch();
    return $row ? $row['value'] : $default;
}

/** Guarda (o actualiza) un valor en la tabla settings. */
function set_setting(PDO $pdo, string $key, string $value): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO settings (`key`, `value`) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)'
    );
    $stmt->execute([$key, $value]);
}

/**
 * Subred /24 sugerida a partir de la IP con la que el navegador llegó al
 * servidor de XAMPP (típicamente la IP LAN de la máquina). Solo es un punto
 * de partida razonable para el escaneo: el usuario puede cambiarla.
 */
function detect_default_subnet(): string
{
    $ip = $_SERVER['SERVER_ADDR'] ?? null;
    if (!$ip || $ip === '127.0.0.1' || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        return '192.168.0.0/24';
    }
    $parts = explode('.', $ip);
    return count($parts) === 4 ? "{$parts[0]}.{$parts[1]}.{$parts[2]}.0/24" : '192.168.0.0/24';
}

/** Subred configurada para el escaneo (recordada en settings) o la sugerida por defecto. */
function get_scan_subnet(PDO $pdo): string
{
    $saved = get_setting($pdo, 'scan_subnet', null);
    return $saved ?: detect_default_subnet();
}

/** Recalcula todas las conexiones automáticas que tocan un dispositivo dado. */
function recalc_connections_for_device(PDO $pdo, int $deviceId): void
{
    $stmt = $pdo->prepare(
        'SELECT id FROM connections WHERE source_device_id = ? OR dest_device_id = ?'
    );
    $stmt->execute([$deviceId, $deviceId]);
    foreach ($stmt->fetchAll() as $row) {
        recalc_connection_status($pdo, (int) $row['id']);
    }
}

/**
 * Decora una lista de dispositivos con:
 *  - ports: [] con estado (connected/free) para dispositivos multipuerto
 *  - endpoint_status: color del "punto" para dispositivos de un solo puerto
 *  - connections_count
 * Recibe/devuelve arrays asociativos (no objetos), listos para json_encode.
 */
function attach_ports_and_status(PDO $pdo, array $devices): array
{
    if (empty($devices)) return [];

    $ids = array_column($devices, 'id');
    $placeholders = implode(',', array_fill(0, count($ids), '?'));

    $portsStmt = $pdo->prepare(
        "SELECT * FROM device_ports WHERE device_id IN ($placeholders) ORDER BY device_id, (port_number + 0), port_number"
    );
    $portsStmt->execute($ids);
    $portsByDevice = [];
    foreach ($portsStmt->fetchAll() as $p) {
        $portsByDevice[$p['device_id']][] = $p;
    }

    $connStmt = $pdo->prepare(
        "SELECT * FROM connections WHERE source_device_id IN ($placeholders) OR dest_device_id IN ($placeholders)"
    );
    $connStmt->execute(array_merge($ids, $ids));
    $allConns = $connStmt->fetchAll();

    $connByPort = [];   // port_id => connection
    $connByDevice = []; // device_id => [connections]
    foreach ($allConns as $c) {
        if (!empty($c['source_port_id'])) $connByPort[$c['source_port_id']] = $c;
        if (!empty($c['dest_port_id']))   $connByPort[$c['dest_port_id']] = $c;
        $connByDevice[$c['source_device_id']][] = $c;
        $connByDevice[$c['dest_device_id']][] = $c;
    }

    foreach ($devices as &$d) {
        $id = $d['id'];
        $ports = $portsByDevice[$id] ?? [];
        foreach ($ports as &$p) {
            $c = $connByPort[$p['id']] ?? null;
            $p['connected'] = $c !== null;
            $p['status'] = $c ? valid_status($c['status']) : 'free';
            $p['connection_id'] = $c['id'] ?? null;
        }
        unset($p);
        $d['ports'] = $ports;

        $myConns = $connByDevice[$id] ?? [];
        $d['connections_count'] = count($myConns);

        if (empty($myConns)) {
            $d['endpoint_status'] = 'free';
        } else {
            $worst = 'green';
            foreach ($myConns as $c) {
                $s = valid_status($c['status']);
                if (STATUS_SEVERITY[$s] > STATUS_SEVERITY[$worst]) $worst = $s;
            }
            $d['endpoint_status'] = $worst;
        }
    }
    unset($d);

    return $devices;
}
