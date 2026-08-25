<?php
/**
 * Backup / restore completo: exporta todo lo que hace falta para reconstruir
 * el mapa (dispositivos, puertos, conexiones, configuración, historial
 * reciente) a un único JSON, y lo restaura reemplazando los datos actuales
 * dentro de una transacción.
 */

/** Arma el JSON exportable. El historial se acota para no generar archivos enormes. */
function export_backup(PDO $pdo): array
{
    return [
        'app'           => 'ethernet-ping',
        'backup_version' => 1,
        'exported_at'   => date('c'),
        'devices'       => $pdo->query('SELECT * FROM devices')->fetchAll(),
        'device_ports'  => $pdo->query('SELECT * FROM device_ports')->fetchAll(),
        'connections'   => $pdo->query('SELECT * FROM connections')->fetchAll(),
        'settings'      => $pdo->query('SELECT * FROM settings')->fetchAll(),
        // status_events se acota a 180 días; ping_samples ya viene podado por
        // la retención configurada, así que se exporta entero.
        'status_events' => $pdo->query(
            'SELECT * FROM status_events WHERE occurred_at >= (NOW() - INTERVAL 180 DAY)'
        )->fetchAll(),
        'ping_samples'  => $pdo->query('SELECT * FROM ping_samples')->fetchAll(),
    ];
}

/**
 * Restaura un backup exportado con export_backup(), reemplazando TODO el
 * contenido actual de esas tablas. Preserva los ids originales (importante:
 * connections/device_ports referencian devices por id) y es tolerante a
 * diferencias de columnas entre versiones (una columna nueva que no está en
 * el backup simplemente queda con su valor por defecto).
 */
function restore_backup(PDO $pdo, array $data): array
{
    if (!isset($data['devices']) || !is_array($data['devices'])) {
        return ['ok' => false, 'error' => 'El archivo no tiene el formato esperado de un backup de ethernet-ping.'];
    }

    try {
        $pdo->beginTransaction();

        // Orden seguro para las claves foráneas: primero lo que depende de
        // "devices", después "devices". ping_samples/status_events no tienen
        // FK, pero se borran igual porque van a quedar reemplazadas.
        $pdo->exec('DELETE FROM connections');
        $pdo->exec('DELETE FROM ping_samples');
        $pdo->exec('DELETE FROM status_events');
        $pdo->exec('DELETE FROM device_ports');
        $pdo->exec('DELETE FROM devices');

        backup_insert_rows($pdo, 'devices', $data['devices'] ?? []);
        backup_insert_rows($pdo, 'device_ports', $data['device_ports'] ?? []);
        backup_insert_rows($pdo, 'connections', $data['connections'] ?? []);
        backup_insert_rows($pdo, 'status_events', $data['status_events'] ?? []);
        backup_insert_rows($pdo, 'ping_samples', $data['ping_samples'] ?? []);

        // settings: acá sí pisa lo que había (a diferencia de schema.sql) —
        // es una restauración explícita, el usuario ya confirmó que la quiere.
        foreach (($data['settings'] ?? []) as $row) {
            if (!isset($row['key'])) continue;
            $pdo->prepare(
                'INSERT INTO settings (`key`, `value`) VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)'
            )->execute([$row['key'], $row['value'] ?? '']);
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        return ['ok' => false, 'error' => 'No se pudo restaurar: ' . $e->getMessage()];
    }

    return [
        'ok' => true,
        'restored' => [
            'devices'      => count($data['devices'] ?? []),
            'device_ports' => count($data['device_ports'] ?? []),
            'connections'  => count($data['connections'] ?? []),
        ],
    ];
}

/** Inserta filas tal cual vinieron del export, usando sus propias columnas (tolera drift de esquema). */
function backup_insert_rows(PDO $pdo, string $table, array $rows): void
{
    if (empty($rows)) return;
    $cols = array_keys($rows[0]);
    $colList = '`' . implode('`, `', $cols) . '`';
    $placeholders = '(' . implode(', ', array_fill(0, count($cols), '?')) . ')';
    $stmt = $pdo->prepare("INSERT INTO `{$table}` ({$colList}) VALUES {$placeholders}");
    foreach ($rows as $row) {
        $values = [];
        foreach ($cols as $c) $values[] = array_key_exists($c, $row) ? $row[$c] : null;
        $stmt->execute($values);
    }
}
