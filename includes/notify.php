<?php
/**
 * Notificaciones (Telegram / correo) cuando un dispositivo o conexión
 * cambia a un estado crítico, y su recuperación. Se configuran desde el
 * panel ⚙ Configuración del mapa (guardadas en la tabla settings).
 */

function send_telegram_message(string $botToken, string $chatId, string $text): array
{
    $botToken = trim($botToken);
    $chatId = trim($chatId);
    if (!$botToken || !$chatId) {
        return ['ok' => false, 'error' => 'Falta el token del bot o el chat_id de Telegram.'];
    }
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'error' => 'La extensión cURL de PHP no está habilitada.'];
    }

    $url = "https://api.telegram.org/bot{$botToken}/sendMessage";
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query(['chat_id' => $chatId, 'text' => $text]),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 8,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $body = curl_exec($ch);
    $err  = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($body === false) {
        return ['ok' => false, 'error' => "No se pudo contactar a Telegram: {$err}"];
    }
    $data = json_decode($body, true);
    if ($code !== 200 || empty($data['ok'])) {
        return ['ok' => false, 'error' => $data['description'] ?? "Telegram respondió HTTP {$code}"];
    }
    return ['ok' => true];
}

function send_email_notification(string $to, string $subject, string $body): array
{
    $to = trim($to);
    if (!$to) {
        return ['ok' => false, 'error' => 'Falta la dirección de correo destino.'];
    }
    $headers = "Content-Type: text/plain; charset=UTF-8\r\nFrom: ethernet-ping <no-reply@ethernet-ping.local>";
    $sent = @mail($to, $subject, $body, $headers);
    if (!$sent) {
        return [
            'ok' => false,
            'error' => 'PHP no pudo enviar el correo. En XAMPP para Windows hay que configurar un ' .
                       'servidor SMTP en php.ini (sección [mail function]) — por defecto no viene ' .
                       'configurado. Telegram es más simple de dejar andando en XAMPP.',
        ];
    }
    return ['ok' => true];
}

/**
 * Arma el texto de aviso y lo envía por los canales habilitados, si la
 * transición amerita avisar (cayó / se recuperó) y no está en cooldown.
 * $eventId es el id de la fila en status_events recién insertada para esta
 * transición (se marca notified=1 si se llegó a mandar algún aviso).
 */
function maybe_notify_transition(
    PDO $pdo,
    string $entityType,
    int $entityId,
    string $entityLabel,
    ?string $fromStatus,
    string $toStatus,
    int $eventId
): void {
    $wentDown = ($toStatus === 'red' && $fromStatus !== 'red');
    $recovered = ($fromStatus === 'red' && in_array($toStatus, ['green', 'yellow'], true));
    if (!$wentDown && !$recovered) {
        return; // cambios "aburridos" (ej: gris <-> verde) no generan aviso, solo quedan en el historial
    }

    $telegramOn = (string) get_setting($pdo, 'notify_telegram_enabled', '0') === '1';
    $emailOn    = (string) get_setting($pdo, 'notify_email_enabled', '0') === '1';
    if (!$telegramOn && !$emailOn) {
        return;
    }

    // Cooldown: no reavisar de la MISMA entidad antes de que pase X minutos
    // desde el último aviso realmente enviado (evita spam si algo "parpadea").
    $cooldownMin = (int) get_setting($pdo, 'notify_cooldown_minutes', 15);
    if ($cooldownMin > 0) {
        $stmt = $pdo->prepare(
            'SELECT occurred_at FROM status_events
              WHERE entity_type = ? AND entity_id = ? AND notified = 1
              ORDER BY occurred_at DESC LIMIT 1'
        );
        $stmt->execute([$entityType, $entityId]);
        $last = $stmt->fetch();
        if ($last) {
            $lastTime = strtotime($last['occurred_at']);
            if ($lastTime !== false && (time() - $lastTime) < $cooldownMin * 60) {
                return;
            }
        }
    }

    $kind = $entityType === 'device' ? 'Dispositivo' : 'Conexión';
    $verb = $wentDown ? '🔴 CAYÓ' : '🟢 SE RECUPERÓ';
    $text = "{$verb} — {$kind}: {$entityLabel}\n" . date('d/m/Y H:i');

    $sentAny = false;
    if ($telegramOn) {
        $r = send_telegram_message(
            (string) get_setting($pdo, 'notify_telegram_bot_token', ''),
            (string) get_setting($pdo, 'notify_telegram_chat_id', ''),
            $text
        );
        $sentAny = $sentAny || $r['ok'];
    }
    if ($emailOn) {
        $r = send_email_notification(
            (string) get_setting($pdo, 'notify_email_to', ''),
            "ethernet-ping: {$kind} {$entityLabel}",
            $text
        );
        $sentAny = $sentAny || $r['ok'];
    }

    if ($sentAny) {
        $pdo->prepare('UPDATE status_events SET notified = 1 WHERE id = ?')->execute([$eventId]);
    }
}

/**
 * Escalamiento: si un dispositivo/conexión sigue caído después de N minutos
 * configurables, manda un segundo aviso (a un chat/correo de escalamiento,
 * que puede ser distinto del habitual) — para lo que no se puede permitir
 * que pase desapercibido. Se llama una vez al final de cada barrido de ping;
 * revisa TODO lo que está actualmente en rojo, no solo lo que cambió recién.
 */
function check_escalations(PDO $pdo): void
{
    if ((string) get_setting($pdo, 'notify_escalation_enabled', '0') !== '1') {
        return;
    }
    $thresholdMin = (int) get_setting($pdo, 'notify_escalation_minutes', 30);
    if ($thresholdMin < 1) {
        return;
    }
    $cutoff = time() - $thresholdMin * 60;

    $devices = $pdo->query(
        "SELECT id, name, maintenance_enabled, maintenance_until FROM devices WHERE status = 'red'"
    )->fetchAll();
    foreach ($devices as $d) {
        if (is_device_in_maintenance($d)) continue;
        escalate_if_due($pdo, 'device', (int) $d['id'], $d['name'], $cutoff);
    }

    $connections = $pdo->query(
        "SELECT c.id, c.source_device_id, c.dest_device_id, sd.name AS source_name, dd.name AS dest_name
           FROM connections c
           JOIN devices sd ON sd.id = c.source_device_id
           JOIN devices dd ON dd.id = c.dest_device_id
          WHERE c.status = 'red'"
    )->fetchAll();
    foreach ($connections as $c) {
        if (is_connection_in_maintenance($pdo, (int) $c['source_device_id'], (int) $c['dest_device_id'])) continue;
        $label = "{$c['source_name']} → {$c['dest_name']}";
        escalate_if_due($pdo, 'connection', (int) $c['id'], $label, $cutoff);
    }
}

/** Si la caída actual de esta entidad ya superó el umbral y no se escaló todavía, escala. */
function escalate_if_due(PDO $pdo, string $entityType, int $entityId, ?string $label, int $cutoff): void
{
    $stmt = $pdo->prepare(
        "SELECT id, occurred_at, escalated FROM status_events
          WHERE entity_type = ? AND entity_id = ? AND to_status = 'red'
          ORDER BY occurred_at DESC LIMIT 1"
    );
    $stmt->execute([$entityType, $entityId]);
    $event = $stmt->fetch();
    if (!$event || (int) $event['escalated'] === 1) {
        return;
    }

    $occurred = strtotime($event['occurred_at']);
    if ($occurred === false || $occurred > $cutoff) {
        return; // todavía no pasó el tiempo configurado
    }

    send_escalation_alert($pdo, $entityType, $label ?? ('#' . $entityId));
    $pdo->prepare('UPDATE status_events SET escalated = 1 WHERE id = ?')->execute([$event['id']]);
}

function send_escalation_alert(PDO $pdo, string $entityType, string $label): void
{
    $kind = $entityType === 'device' ? 'Dispositivo' : 'Conexión';
    $minutes = (int) get_setting($pdo, 'notify_escalation_minutes', 30);
    $text = "🚨 ESCALADO — sigue caído hace más de {$minutes} min\n{$kind}: {$label}\n" . date('d/m/Y H:i');

    $chatId = trim((string) get_setting($pdo, 'notify_escalation_telegram_chat_id', ''));
    if ($chatId !== '') {
        send_telegram_message((string) get_setting($pdo, 'notify_telegram_bot_token', ''), $chatId, $text);
    }
    $emailTo = trim((string) get_setting($pdo, 'notify_escalation_email_to', ''));
    if ($emailTo !== '') {
        send_email_notification($emailTo, "ethernet-ping: ESCALADO — {$label}", $text);
    }
}
