<?php
/**
 * Login opcional con contraseña única (no hay usuarios, es un candado para
 * todo el sitio). Si nunca se configuró una contraseña desde ⚙ Configuración,
 * el sitio queda abierto igual que hasta ahora (retrocompatible: no bloquea
 * a nadie que ya lo esté usando sin login).
 */

function auth_start_session(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
}

function auth_is_enabled(PDO $pdo): bool
{
    return trim((string) get_setting($pdo, 'auth_password_hash', '')) !== '';
}

function auth_is_logged_in(): bool
{
    auth_start_session();
    return !empty($_SESSION['eth_ping_auth']);
}

function auth_log_in(): void
{
    auth_start_session();
    session_regenerate_id(true);
    $_SESSION['eth_ping_auth'] = true;
}

function auth_log_out(): void
{
    auth_start_session();
    $_SESSION = [];
    session_destroy();
}

/** Para los endpoints de la API: si el login está habilitado y no está logueado, corta con 401 JSON. */
function require_auth_api(PDO $pdo): void
{
    if (auth_is_enabled($pdo) && !auth_is_logged_in()) {
        json_error('Sesión requerida. Iniciá sesión para usar ethernet-ping.', 401);
    }
}

/** Para index.php: si el login está habilitado y no está logueado, redirige a login.php. */
function require_auth_page(PDO $pdo): void
{
    if (auth_is_enabled($pdo) && !auth_is_logged_in()) {
        header('Location: login.php');
        exit;
    }
}
