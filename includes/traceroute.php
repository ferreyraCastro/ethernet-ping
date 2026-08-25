<?php
/**
 * Traceroute multiplataforma (tracert en Windows, traceroute en Linux/macOS)
 * vía exec(), en el mismo estilo que ping.php y discover.php.
 *
 * Sirve solo como diagnóstico L3: confirma si un equipo está en el mismo
 * segmento local (responde en 1 salto) o si hay uno o más routers de por
 * medio (N saltos). NO puede revelar a qué switch o puerto físico está
 * conectado un equipo — eso requeriría SNMP y no es lo que hace esta
 * herramienta. Se ofrece como una ayuda parcial, no como topología real.
 */
require_once __DIR__ . '/ping.php';

function build_traceroute_cmd(string $host, int $maxHops): string
{
    $hostArg = escapeshellarg($host);
    if (discover_is_windows()) {
        // -d: no resuelve nombres (más rápido), -h saltos máx, -w timeout por salto (ms)
        return "tracert -d -h {$maxHops} -w 800 {$hostArg} 2>&1";
    }
    // -n: no resuelve nombres, -m saltos máx, -w timeout por salto (s)
    return "traceroute -n -m {$maxHops} -w 1 {$hostArg} 2>&1";
}

/**
 * Corre traceroute hacia un host y devuelve la lista de saltos intermedios
 * (IP o null si ese salto no respondió) junto con un resumen simple:
 * "direct" (mismo segmento, 1 solo salto) vs. ruteado a través de N saltos.
 */
function run_traceroute(string $host, int $maxHops = 20): array
{
    $result = [
        'host'      => $host,
        'reached'   => false,
        'direct'    => false,
        'hop_count' => 0,
        'hops'      => [],
        'error'     => null,
    ];

    if (!is_valid_host($host)) {
        $result['error'] = 'IP/host inválido.';
        return $result;
    }

    if (!function_exists('exec')) {
        $result['error'] = 'La función exec() está deshabilitada en PHP (disable_functions en php.ini).';
        return $result;
    }

    $maxHops = max(1, min($maxHops, 30));
    $cmd = build_traceroute_cmd($host, $maxHops);

    @set_time_limit(30);
    exec($cmd, $output, $exitCode);

    $hops = [];
    foreach ($output as $line) {
        if (!preg_match('/^\s*(\d{1,2})\s+(.*)$/', $line, $m)) continue;
        $hopNum = (int) $m[1];
        if ($hopNum < 1 || $hopNum > $maxHops) continue;
        $rest = $m[2];

        $ip = null;
        if (preg_match('/(\d{1,3}(?:\.\d{1,3}){3})/', $rest, $im)) {
            $ip = $im[1];
        }
        $hops[] = ['hop' => $hopNum, 'ip' => $ip, 'timed_out' => $ip === null];
    }

    $result['hops'] = $hops;
    $result['hop_count'] = count($hops);

    if (empty($hops)) {
        $result['error'] = 'No se pudo interpretar la salida de traceroute (¿el comando existe en este servidor?).';
        return $result;
    }

    $last = end($hops);
    $result['reached'] = $last['ip'] !== null;
    $result['direct'] = $result['reached'] && $result['hop_count'] <= 1;

    return $result;
}
