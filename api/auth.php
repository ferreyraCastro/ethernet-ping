<?php
/**
 * Login opcional del sitio (una sola contraseña, sin usuarios). Este
 * endpoint NO exige sesión (sería imposible loguearse si lo hiciera) —
 * es el único de la API con esa excepción.
 *
 * GET  /api/auth.php?action=status        -> { enabled, logged_in }
 * POST /api/auth.php?action=login         -> { password }
 * POST /api/auth.php?action=logout
 * POST /api/auth.php?action=set_password  -> { current_password?, new_password }
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';

$pdo = db();
$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

if ($method === 'GET' && $action === 'status') {
    json_out(['enabled' => auth_is_enabled($pdo), 'logged_in' => auth_is_logged_in()]);
}

if ($method === 'POST' && $action === 'login') {
    $data = read_json_body();
    $password = (string) ($data['password'] ?? '');
    $hash = (string) get_setting($pdo, 'auth_password_hash', '');
    if ($hash === '' || !password_verify($password, $hash)) {
        json_error('Contraseña incorrecta.', 401);
    }
    auth_log_in();
    json_out(['ok' => true]);
}

if ($method === 'POST' && $action === 'logout') {
    auth_log_out();
    json_out(['ok' => true]);
}

if ($method === 'POST' && $action === 'set_password') {
    $data = read_json_body();
    $newPassword = (string) ($data['new_password'] ?? '');

    if (auth_is_enabled($pdo)) {
        // Ya hay una contraseña puesta: hace falta estar logueado para cambiarla
        // (o mandar la actual, por si la sesión se cortó justo en ese momento).
        $currentOk = auth_is_logged_in();
        if (!$currentOk) {
            $current = (string) ($data['current_password'] ?? '');
            $hash = (string) get_setting($pdo, 'auth_password_hash', '');
            $currentOk = $current !== '' && password_verify($current, $hash);
        }
        if (!$currentOk) {
            json_error('Hace falta la contraseña actual para cambiarla.', 401);
        }
    }

    if ($newPassword === '') {
        // Vacía = desactivar el login (vuelve a quedar abierto, como al principio).
        set_setting($pdo, 'auth_password_hash', '');
        auth_log_out();
        json_out(['ok' => true, 'enabled' => false]);
    }

    if (mb_strlen($newPassword) < 4) {
        json_error('La contraseña tiene que tener al menos 4 caracteres.', 422);
    }

    set_setting($pdo, 'auth_password_hash', password_hash($newPassword, PASSWORD_DEFAULT));
    auth_log_in();
    json_out(['ok' => true, 'enabled' => true]);
}

json_error('Acción no soportada.', 400);
