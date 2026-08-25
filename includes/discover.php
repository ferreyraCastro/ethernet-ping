<?php
/**
 * Descubrimiento de dispositivos en la red local: barrido de ping
 * concurrente + lectura de la tabla ARP del sistema operativo, para
 * encontrar equipos (IP + MAC + nombre si se puede resolver) sin
 * necesidad de cargarlos a mano uno por uno.
 *
 * No requiere SNMP ni credenciales: por eso no puede saber a qué switch
 * o puerto físico está conectado cada equipo (eso sigue siendo una
 * decisión manual del usuario al agregarlo al mapa).
 */

function discover_is_windows(): bool
{
    return defined('PHP_OS_FAMILY') ? PHP_OS_FAMILY === 'Windows' : stripos(PHP_OS, 'WIN') === 0;
}

/**
 * Convierte una subred en notación CIDR (ej: "192.168.0.0/24") en la lista
 * de direcciones IP "de host" a probar (excluye red y broadcast).
 * Por seguridad/performance limita el tamaño máximo del barrido.
 */
function cidr_to_ip_list(string $cidr, int $maxHosts = 512): array
{
    $cidr = trim($cidr);
    if (!preg_match('#^(\d{1,3}\.\d{1,3}\.\d{1,3}\.\d{1,3})/(\d{1,2})$#', $cidr, $m)) {
        return [];
    }
    $base = $m[1];
    $prefix = (int) $m[2];
    if ($prefix < 16) $prefix = 16;   // evita barridos absurdamente grandes (ej: /8)
    if ($prefix > 30) $prefix = 30;   // /31 y /32 no tienen hosts "normales"

    $baseLong = ip2long($base);
    if ($baseLong === false) return [];

    $hostBits = 32 - $prefix;
    $networkLong = $baseLong & (~((1 << $hostBits) - 1));
    $usableHosts = (1 << $hostBits) - 2; // menos red y broadcast
    if ($usableHosts < 1) return [];

    $count = min($usableHosts, $maxHosts);
    $ips = [];
    for ($i = 1; $i <= $count; $i++) {
        $ips[] = long2ip($networkLong + $i);
    }
    return $ips;
}

function build_sweep_ping_cmd(string $ip): string
{
    $hostArg = escapeshellarg($ip);
    return discover_is_windows() ? "ping -n 1 -w 300 {$hostArg}" : "ping -c 1 -W 1 {$hostArg}";
}

/**
 * Pinguea una lista de IPs en tandas concurrentes (vía proc_open, sin
 * necesidad de pcntl ni extensiones extra) y devuelve el subconjunto que
 * respondió. También sirve para "calentar" la tabla ARP del sistema.
 */
function sweep_ping(array $ips, int $concurrency = 32): array
{
    $alive = [];
    foreach (array_chunk($ips, $concurrency) as $chunk) {
        $procs = [];
        foreach ($chunk as $ip) {
            $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
            $proc = @proc_open(build_sweep_ping_cmd($ip), $descriptors, $pipes);
            if (is_resource($proc)) {
                $procs[$ip] = ['proc' => $proc, 'pipes' => $pipes];
            }
        }
        foreach ($procs as $ip => $p) {
            @stream_get_contents($p['pipes'][1]);
            @stream_get_contents($p['pipes'][2]);
            fclose($p['pipes'][1]);
            fclose($p['pipes'][2]);
            $code = proc_close($p['proc']);
            if ($code === 0) $alive[$ip] = true;
        }
    }
    return $alive;
}

/** Lee la tabla ARP del sistema (IP => MAC) tras el barrido de ping. */
function read_arp_table(): array
{
    $cmd = discover_is_windows() ? 'arp -a' : 'arp -an';
    $out = [];
    @exec($cmd . ' 2>&1', $out);

    $macs = [];
    foreach ($out as $line) {
        if (preg_match('/(\d{1,3}(?:\.\d{1,3}){3}).*?([0-9a-fA-F]{2}(?:[:-][0-9a-fA-F]{2}){5})/', $line, $m)) {
            $mac = strtoupper(str_replace('-', ':', $m[2]));
            if ($mac !== '00:00:00:00:00:00' && $mac !== 'FF:FF:FF:FF:FF:FF') {
                $macs[$m[1]] = $mac;
            }
        }
    }
    return $macs;
}

/** Intenta resolver un nombre para la IP: NetBIOS (Windows) y si no, DNS inverso. */
function resolve_hostname(string $ip): ?string
{
    if (discover_is_windows() && function_exists('exec')) {
        $name = resolve_hostname_nbtstat($ip);
        if ($name) return $name;
    }
    $host = @gethostbyaddr($ip);
    if ($host && $host !== $ip) {
        return rtrim($host, '.');
    }
    return null;
}

function resolve_hostname_nbtstat(string $ip): ?string
{
    $out = [];
    @exec('nbtstat -A ' . escapeshellarg($ip) . ' 2>&1', $out);
    foreach ($out as $line) {
        if (preg_match('/^\s*([^\s<]{1,15})\s*<00>\s+(?:ÚNICO|UNICO|UNIQUE)/iu', $line, $m)) {
            return trim($m[1]);
        }
    }
    return null;
}

/**
 * Corre el descubrimiento completo sobre una subred y devuelve, por cada
 * host encontrado, su IP/MAC/nombre y si ya existe como dispositivo cargado
 * (por IP o por MAC), para que el frontend no lo ofrezca dos veces.
 */
function run_network_scan(PDO $pdo, string $subnet): array
{
    if (!function_exists('proc_open') || !function_exists('exec')) {
        return [
            'error' => 'Las funciones proc_open()/exec() están deshabilitadas en PHP ' .
                       '(disable_functions en php.ini), así que no se puede escanear la red desde acá.',
            'subnet' => $subnet,
            'found' => [],
        ];
    }

    $ips = cidr_to_ip_list($subnet);
    if (empty($ips)) {
        return [
            'error' => "La subred \"{$subnet}\" no es válida. Usá el formato IP/máscara, por ejemplo 192.168.0.0/24.",
            'subnet' => $subnet,
            'found' => [],
        ];
    }

    @set_time_limit(90);
    $t0 = microtime(true);

    $alive = sweep_ping($ips);
    $arpTable = read_arp_table();

    $candidates = [];
    foreach ($ips as $ip) {
        $isAlive = isset($alive[$ip]);
        $mac = $arpTable[$ip] ?? null;
        if ($isAlive || $mac) {
            $candidates[$ip] = ['ip' => $ip, 'mac' => $mac, 'alive' => $isAlive];
        }
    }

    foreach ($candidates as $ip => &$c) {
        $c['hostname'] = resolve_hostname($ip);
    }
    unset($c);

    $existingByIp = [];
    $existingByMac = [];
    foreach ($pdo->query('SELECT id, name, ip_address, mac_address FROM devices')->fetchAll() as $d) {
        if (!empty($d['ip_address'])) $existingByIp[$d['ip_address']] = $d;
        if (!empty($d['mac_address'])) $existingByMac[strtoupper($d['mac_address'])] = $d;
    }

    $found = [];
    foreach ($candidates as $c) {
        $existing = $existingByIp[$c['ip']]
            ?? ($c['mac'] ? ($existingByMac[strtoupper($c['mac'])] ?? null) : null);
        $found[] = [
            'ip'                   => $c['ip'],
            'mac'                  => $c['mac'],
            'hostname'             => $c['hostname'],
            'alive'                => $c['alive'],
            'existing_device_id'   => $existing['id'] ?? null,
            'existing_device_name' => $existing['name'] ?? null,
        ];
    }
    usort($found, fn($a, $b) => ip2long($a['ip']) <=> ip2long($b['ip']));

    return [
        'subnet'      => $subnet,
        'scanned'     => count($ips),
        'found_count' => count($found),
        'duration_ms' => (int) round((microtime(true) - $t0) * 1000),
        'found'       => $found,
    ];
}
