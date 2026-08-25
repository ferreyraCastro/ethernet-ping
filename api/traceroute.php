<?php
/**
 * Traceroute de diagnóstico hacia un dispositivo: confirma si está en el
 * mismo segmento local o si hay routers de por medio. No revela switch ni
 * puerto físico (eso no es posible sin SNMP) — es un dato parcial, no
 * topología real.
 *
 * GET /api/traceroute.php?ip=<ip>
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/discover.php';
require_once __DIR__ . '/../includes/traceroute.php';
require_once __DIR__ . '/../includes/auth.php';

$method = $_SERVER['REQUEST_METHOD'];
if ($method !== 'GET') {
    json_error('Método no soportado.', 405);
}

require_auth_api(db());

$ip = trim((string) ($_GET['ip'] ?? ''));
if ($ip === '' || !is_valid_host($ip)) {
    json_error('IP/host inválido.', 422);
}

json_out(run_traceroute($ip));
