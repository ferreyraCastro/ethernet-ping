<?php
/**
 * Lógica compartida de "barrido" de ping, usada tanto por api/ping.php
 * (disparado desde el navegador) como por bin/ping_cli.php (disparado
 * desde el Programador de tareas de Windows / cron).
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/ping.php';

function run_ping_sweep(PDO $pdo, ?int $onlyDeviceId = null): array
{
    $count     = (int) get_setting($pdo, 'ping_count', PING_COUNT_DEFAULT);
    $timeoutMs = (int) get_setting($pdo, 'ping_timeout_ms', PING_TIMEOUT_MS_DEFAULT);

    $sql = 'SELECT id, name, ip_address, status FROM devices
            WHERE ping_enabled = 1 AND ip_address IS NOT NULL AND ip_address != ""';
    $params = [];
    if ($onlyDeviceId !== null) {
        $sql .= ' AND id = ?';
        $params[] = $onlyDeviceId;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $devices = $stmt->fetchAll();

    $results = [];
    $affectedDeviceIds = [];

    $updStmt = $pdo->prepare(
        'UPDATE devices
            SET status = ?,
                last_checked = NOW(),
                last_seen = CASE WHEN ? IN ("green","yellow") THEN NOW() ELSE last_seen END
          WHERE id = ?'
    );

    foreach ($devices as $d) {
        $r = ping_host($d['ip_address'], $count, $timeoutMs);
        $oldStatus = valid_status($d['status']);
        $updStmt->execute([$r['status'], $r['status'], $d['id']]);
        $affectedDeviceIds[] = (int) $d['id'];

        if ($r['status'] !== $oldStatus) {
            $eventId = record_status_event($pdo, 'device', (int) $d['id'], $d['name'], $oldStatus, $r['status']);
            maybe_notify_transition($pdo, 'device', (int) $d['id'], $d['name'], $oldStatus, $r['status'], $eventId);
        }

        $results[] = [
            'device_id' => (int) $d['id'],
            'name'      => $d['name'],
            'ip'        => $d['ip_address'],
            'status'    => $r['status'],
            'loss_pct'  => $r['loss_pct'],
            'avg_ms'    => $r['avg_ms'],
            'error'     => $r['error'],
        ];
    }

    foreach ($affectedDeviceIds as $devId) {
        recalc_connections_for_device($pdo, $devId);
    }

    return [
        'checked_at' => date('c'),
        'checked'    => count($results),
        'results'    => $results,
    ];
}
