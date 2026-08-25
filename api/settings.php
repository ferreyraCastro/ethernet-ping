<?php
/**
 * Configuración del sistema (notificaciones, ping, escaneo), guardada en
 * la tabla settings como clave/valor.
 *
 * GET  /api/settings.php               -> devuelve la configuración actual
 * PUT  /api/settings.php                -> { "clave": "valor", ... } guarda
 * POST /api/settings.php?action=test    -> prueba Telegram/correo con los
 *                                          valores enviados (sin guardarlos)
 */
require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/auth.php';

$pdo = db();
require_auth_api($pdo);
$method = $_SERVER['REQUEST_METHOD'];

const SETTINGS_KEYS = [
    'ping_interval_seconds', 'ping_timeout_ms', 'ping_count', 'scan_subnet',
    'notify_telegram_enabled', 'notify_telegram_bot_token', 'notify_telegram_chat_id',
    'notify_email_enabled', 'notify_email_to', 'notify_cooldown_minutes',
    'notify_escalation_enabled', 'notify_escalation_minutes',
    'notify_escalation_telegram_chat_id', 'notify_escalation_email_to',
    'ping_samples_retention_hours',
    'map_background_image', 'map_background_opacity',
];

function all_settings(PDO $pdo): array
{
    $out = [];
    foreach (SETTINGS_KEYS as $k) {
        $out[$k] = get_setting($pdo, $k, '');
    }
    return $out;
}

if ($method === 'POST' && ($_GET['action'] ?? '') === 'test') {
    $data = read_json_body();
    $kind = ($data['kind'] ?? 'up') === 'down' ? 'down' : 'up';
    $text = $kind === 'down'
        ? "🔴 CAYÓ (esto es una prueba) — así se ve un aviso real cuando algo se cae.\n" . date('d/m/Y H:i')
        : "✅ Conectado (esto es una prueba) — ethernet-ping está activo y puede enviar avisos.\n" . date('d/m/Y H:i');

    $results = [];
    if (!empty($data['telegram'])) {
        $results['telegram'] = send_telegram_message(
            (string) ($data['telegram']['bot_token'] ?? ''),
            (string) ($data['telegram']['chat_id'] ?? ''),
            $text
        );
    }
    if (!empty($data['email'])) {
        $results['email'] = send_email_notification(
            (string) ($data['email']['to'] ?? ''),
            'ethernet-ping: prueba (' . ($kind === 'down' ? 'caída' : 'conectado') . ')',
            $text
        );
    }
    json_out(['results' => $results]);
}

if ($method === 'GET') {
    json_out(['settings' => all_settings($pdo)]);
}

if ($method === 'PUT' || $method === 'POST') {
    $data = read_json_body();
    foreach ($data as $k => $v) {
        if (!in_array($k, SETTINGS_KEYS, true)) continue;
        set_setting($pdo, $k, (string) $v);
    }
    json_out(['settings' => all_settings($pdo)]);
}

json_error('Método no soportado.', 405);
