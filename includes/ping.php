<?php
/**
 * Ping ICMP multiplataforma (Windows / Linux / macOS) vía exec().
 * Diseñado para funcionar tanto en el XAMPP de Windows de destino
 * como en entornos Linux (útil para pruebas).
 */

function is_valid_host(string $host): bool
{
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        return true;
    }
    // Nombre de host simple (letras, números, guiones y puntos).
    return (bool) preg_match('/^[a-zA-Z0-9]([a-zA-Z0-9\-.]{0,253}[a-zA-Z0-9])?$/', $host);
}

/**
 * Hace ping a un host y devuelve un estado green|yellow|red|gray.
 *   green  = 0% de pérdida
 *   yellow = pérdida parcial (posible problema / intermitencia)
 *   red    = 100% de pérdida / host inalcanzable
 *   gray   = no se pudo determinar (IP inválida, exec deshabilitado, etc.)
 */
function ping_host(string $host, int $count = 2, int $timeoutMs = 800): array
{
    $result = [
        'status'   => 'gray',
        'loss_pct' => null,
        'avg_ms'   => null,
        'error'    => null,
    ];

    if (!is_valid_host($host)) {
        $result['error'] = 'IP/host inválido';
        return $result;
    }

    if (!function_exists('exec')) {
        $result['error'] = 'La función exec() está deshabilitada en PHP (disable_functions en php.ini).';
        return $result;
    }

    $count      = max(1, min($count, 10));
    $timeoutMs  = max(200, min($timeoutMs, 5000));
    $hostArg    = escapeshellarg($host);
    $isWindows  = (defined('PHP_OS_FAMILY') ? PHP_OS_FAMILY === 'Windows' : stripos(PHP_OS, 'WIN') === 0);

    if ($isWindows) {
        $cmd = "ping -n {$count} -w {$timeoutMs} {$hostArg} 2>&1";
    } else {
        $timeoutSec = max(1, (int) ceil($timeoutMs / 1000));
        $cmd = "ping -c {$count} -W {$timeoutSec} {$hostArg} 2>&1";
    }

    exec($cmd, $output, $exitCode);
    $text = implode("\n", $output);

    $loss = null;
    if (preg_match('/(\d+)\s*%/', $text, $m)) {
        $loss = (int) $m[1];
    }

    $avg = null;
    if (preg_match('/(?:Average|Media|avg)[^=:]*[:=]\s*(\d+(?:\.\d+)?)\s*ms/i', $text, $m)) {
        $avg = (float) $m[1];
    } elseif (preg_match('#=\s*[\d.]+/(\d+(?:\.\d+)?)/[\d.]+#', $text, $m)) {
        $avg = (float) $m[1]; // Linux: rtt min/avg/max/mdev
    }

    $result['loss_pct'] = $loss;
    $result['avg_ms']   = $avg;

    if ($loss === null) {
        $result['status'] = ($exitCode === 0) ? 'gray' : 'red';
        $result['error']  = 'No se pudo interpretar la salida de ping.';
    } elseif ($loss >= 100) {
        $result['status'] = 'red';
    } elseif ($loss > 0) {
        $result['status'] = 'yellow';
    } else {
        $result['status'] = 'green';
    }

    return $result;
}
