<?php
/**
 * Ejecuta el barrido de ping desde línea de comandos.
 * Pensado para programarse con el Programador de tareas de Windows,
 * así el estado de la red se actualiza aunque no haya nadie con el
 * navegador abierto.
 *
 * Uso:
 *   C:\xampp\php\php.exe C:\xampp\htdocs\ethernet-ping\bin\ping_cli.php
 *
 * Ver README.md, sección "Ping automático en segundo plano", para el
 * paso a paso de cómo crear la tarea programada.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "Este script solo puede ejecutarse desde línea de comandos.\n";
    exit(1);
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/ping_sweep.php';

$pdo = db();
$summary = run_ping_sweep($pdo);

echo "[" . $summary['checked_at'] . "] Dispositivos chequeados: {$summary['checked']}\n";
foreach ($summary['results'] as $r) {
    $icon = ['green' => 'OK  ', 'yellow' => 'WARN', 'red' => 'DOWN', 'gray' => '??? '][$r['status']] ?? '??? ';
    printf("  [%s] %-25s %-15s loss=%s%% avg=%sms\n",
        $icon,
        $r['name'],
        $r['ip'],
        $r['loss_pct'] ?? '-',
        $r['avg_ms'] ?? '-'
    );
}
