<?php

function dashboard_label(string $value): string
{
    if (preg_match('/^node-([a-f0-9]{20})-/', $value, $match)) return 'node-' . $match[1];
    if (preg_match('~://|@|-----|[A-Za-z0-9+/=_-]{42,}|[[:cntrl:]]~', $value)) return '[redacted]';
    return substr($value, 0, 100);
}

function dashboard_append(string &$body, string $chunk): int
{
    if (strlen($body) + strlen($chunk) > 2097152) return 0;
    $body .= $chunk;
    return strlen($chunk);
}

function dashboard_decode(string $body): ?array
{
    $data = json_decode($body, true, 32);
    $stats = $data['stats']['outbound'] ?? null;
    $obs = $data['observatory'] ?? null;
    if (!is_array($stats) && !is_array($obs)) return null;
    return ['stats' => ['outbound' => is_array($stats) ? $stats : []],
        'observatory' => is_array($obs) ? $obs : []];
}

// v26.3.27 queues an unresolved feature on every scrape without Observatory.
function dashboard_pollable(array $config): bool
{
    return !empty($config['routing']['balancers'][0]['selector'])
        && !empty($config['burstObservatory']['subjectSelector']);
}

function dashboard_metrics(int $port, int $ms): ?array
{
    if ($ms < 1 || $port < 1024 || $port > 65535) return null;
    $body = '';
    $ch = curl_init("http://127.0.0.1:$port/debug/vars");
    if (!curl_setopt_array($ch, [
        CURLOPT_PROXY => '', CURLOPT_TIMEOUT_MS => min($ms, 350), CURLOPT_NOSIGNAL => true,
        CURLOPT_FOLLOWLOCATION => false, CURLOPT_HTTPGET => true,
        CURLOPT_WRITEFUNCTION => static function ($ch, $chunk) use (&$body) {
            return dashboard_append($body, $chunk);
        },
    ])) return null;
    if (!curl_exec($ch) || curl_getinfo($ch, CURLINFO_RESPONSE_CODE) !== 200) return null;
    return dashboard_decode($body);
}

function dashboard_number($n): ?int
{
    return is_int($n) && $n >= 0 ? $n : null;
}

function dashboard_counter($value): ?string
{
    return dashboard_number($value) === null ? null : (string)$value;
}

function dashboard_window(array $config): ?int
{
    $ping = $config['burstObservatory']['pingConfig'] ?? [];
    $count = dashboard_number($ping['sampling'] ?? null);
    if (!$count || $count > 10000 || !preg_match('/^([1-9]\d{0,5})(s|m|h)$/D', $ping['interval'] ?? '', $m)) return null;
    return (int)$m[1] * ['s' => 1, 'm' => 60, 'h' => 3600][$m[2]] * $count;
}

function dashboard_nodes(array $config, array $labels, ?array $data): array
{
    $balance = $config['routing']['balancers'][0] ?? null;
    $nodes = [];
    foreach ($config['outbounds'] ?? [] as $out) {
        if (!is_array($out) || !is_string($out['protocol'] ?? null)) throw new RuntimeException();
        $tag = (string)($out['tag'] ?? '');
        if (in_array($tag, ['block', 'direct'], true)) continue;
        $stats = $tag === '' || str_contains($tag, '>>>') ? [] : ($data['stats']['outbound'][$tag] ?? []);
        $obs = $data['observatory'][$tag] ?? [];
        $ping = $obs['health_ping'] ?? [];
        if (!is_array($ping)) $ping = [];
        $all = dashboard_number($ping['all'] ?? null);
        // Go protobuf omitempty omits a zero failure count.
        $fail = $all ? dashboard_number(array_key_exists('fail', $ping) ? $ping['fail'] : 0) : null;
        $valid = $all && $fail !== null && $fail <= $all;
        $nodes[] = [
            'id' => hash('sha256', $tag), 'name' => $labels[$tag] ?? dashboard_label($tag ?: '(untagged)'),
            'member' => in_array($tag, $balance['selector'] ?? [], true),
            'fallback' => $tag === ($balance['fallbackTag'] ?? null),
            'up' => dashboard_counter($stats['uplink'] ?? null),
            'down' => dashboard_counter($stats['downlink'] ?? null),
            'probes' => $valid ? $all : null, 'failed' => $valid ? $fail : null,
            'delay' => $valid && $fail < $all ? dashboard_number($obs['delay'] ?? null) : null,
            'probeTime' => dashboard_number($obs['last_try_time'] ?? null),
            'window' => dashboard_window($config),
        ];
    }
    return $nodes;
}

// Read only the interface-wide <Link#> row. Address rows duplicate a subset
// of these counters and must not be added. In a TUN device, host output goes
// to tun2socks (upload), and host input comes from tun2socks (download).
function dashboard_tun_counters(array $lines): array
{
    $header = preg_split('/\s+/', trim(array_shift($lines) ?? ''));
    $columns = array_flip($header);
    foreach (['Name', 'Network', 'Ibytes', 'Obytes'] as $field) {
        if (!isset($columns[$field])) return [];
    }
    $result = $duplicates = [];
    foreach ($lines as $line) {
        $parts = preg_split('/\s+/', trim($line));
        if (count($parts) !== count($header)) continue;
        $name = $parts[$columns['Name']];
        $link = $parts[$columns['Network']];
        $up = $parts[$columns['Obytes']];
        $down = $parts[$columns['Ibytes']];
        if (!preg_match('/^[a-z][a-z0-9]{0,13}[0-9]$/D', $name) ||
            !preg_match('/^<Link#\d+>$/D', $link) ||
            !preg_match('/^\d{1,20}$/D', $up) || !preg_match('/^\d{1,20}$/D', $down)) continue;
        if (isset($result[$name])) $duplicates[$name] = true;
        $result[$name] = ['link' => $link, 'up' => $up, 'down' => $down];
    }
    return array_diff_key($result, $duplicates);
}

// NativeTun exposes the owning PID in ifconfig. Verify it independently
// from the generated YAML and the PID file; never attribute arbitrary NICs.
function dashboard_tun_owners(array $lines): array
{
    $owners = $duplicates = [];
    $iface = null;
    foreach ($lines as $line) {
        if (preg_match('/^(\S+):\s+flags=/', $line, $m)) {
            $iface = preg_match('/^[a-z][a-z0-9]{0,13}[0-9]$/D', $m[1]) ? $m[1] : null;
        }
        if ($iface !== null && preg_match('/\bOpened by PID\s+(\d+)\b/', $line, $m)) {
            if (isset($owners[$iface])) $duplicates[$iface] = true;
            $owners[$iface] = (int)$m[1];
        }
    }
    return array_diff_key($owners, $duplicates);
}

function dashboard_interface_owners(): array
{
    exec('/usr/bin/timeout 1 /sbin/ifconfig -a 2>/dev/null', $lines, $rc);
    return $rc === 0 ? dashboard_tun_owners($lines) : [];
}

function dashboard_interface_counters(): array
{
    exec('/usr/bin/timeout 1 /usr/bin/netstat -ibn 2>/dev/null', $lines, $rc);
    return $rc === 0 ? dashboard_tun_counters($lines) : [];
}

function dashboard_tunnel(array $counters, array $owners, string $iface, array $tun, int $sample): ?array
{
    if (!isset($counters[$iface]) || ($owners[$iface] ?? null) !== (int)$tun[0]) return null;
    $node = $counters[$iface];
    return ['up' => $node['up'], 'down' => $node['down'], 'sample' => $sample,
        'generation' => hash('sha256', json_encode([$iface, $node['link'], $tun]))];
}

// Two bounded snapshots per collection, independent of the number of instances.
function dashboard_snapshot(): array
{
    exec('/usr/bin/timeout 1 /bin/ps -axww -o pid= -o lstart= -o command= 2>/dev/null', $lines, $rc);
    if ($rc !== 0 || !$lines) throw new RuntimeException();
    $processes = [];
    foreach ($lines as $line) {
        if (preg_match('/^\s*(\d+)\s+((?:\S+\s+){5})(.*)$/D', $line, $m)) {
            $processes[$m[1]] = [$m[2], $m[3]];
        }
    }
    try {
        $listeners = xray_listener_table();
    } catch (Throwable $e) {
        $listeners = [];
    }
    return [$processes, $listeners];
}

function dashboard_identity(array $snapshot, string $id, bool $core): ?array
{
    $file = $core ? xray_pid_path($id) : t2s_pid_path($id);
    clearstatcache(true, $file);
    if (!is_file($file)) return null;
    $pid = trim((string)@file_get_contents($file));
    if (!ctype_digit($pid) || (int)$pid < 1) throw new RuntimeException();
    if (!isset($snapshot[0][$pid])) throw new RuntimeException();
    [$started, $cmd] = $snapshot[0][$pid];
    $expected = $core ? XRAY_BIN . ' run -c ' . xray_conf_path($id) : T2S_BIN . ' --config ' . t2s_conf_path($id);
    if (trim($cmd) !== $expected) throw new RuntimeException();
    return [$pid, $started, fileinode($file), filemtime($file)];
}

function dashboard_owned(array $snapshot, int $port, string $pid): bool
{
    return ($snapshot[1][$port] ?? []) === [[$pid, '127.0.0.1']];
}

function dashboard_projection(array $c, array $names, ?array $applied, bool $matched): array
{
    $labels = [];
    foreach ($c['dashboard_labels'] ?? [] as $tag => [$sid, $original]) {
        $labels[$tag] = ($names[$sid] ?? '?') . ' / ' . dashboard_label($original) . ' #' . substr($tag, 5, 8);
    }
    $source = $names[$c['subscription_uuid']] ?? ($c['subscription_uuid'] ? 'missing' : null);
    $candidate = null;
    try {
        if (empty($c['balancer_error'])) $candidate = xray_build_config($c);
    } catch (Throwable $e) {
        // A broken pending edit must not hide a valid applied file.
    }
    $config = $applied ?? $candidate;
    if (empty($config['outbounds'])) throw new RuntimeException();
    $confirmed = $matched && $candidate !== null &&
        json_decode(json_encode($candidate, JSON_THROW_ON_ERROR), true) === $applied;
    $pending = [];
    if ($applied && !$confirmed && $candidate) {
        foreach (dashboard_nodes($candidate, $labels, null) as $node) {
            $pending[] = ($node['member'] ? 'member ' : '') . ($node['fallback'] ? 'fallback ' : '') . $node['name'];
        }
    }
    $b = $config['routing']['balancers'][0] ?? null;
    return [
        'confirmed' => $confirmed, 'source' => (($applied && !$confirmed) || $labels) ? null : $source,
        'configured' => $pending ? trim(($labels ? '' : ($source ?? '')) . ' ' .
            (isset($candidate['routing']['balancers'][0]) ? 'LeastLoad ' : 'default ') . implode(', ', $pending)) : null,
        'balance' => $b ? dashboard_label($b['tag'] . ' / ' . $b['strategy']['type']) : null,
        'nodes' => dashboard_nodes($config, $applied && !$confirmed ? [] : $labels, null),
    ];
}

function dashboard_claim($lock): bool
{
    return $lock && flock($lock, LOCK_EX | LOCK_NB);
}

function xray_dashboard(): void
{
    $lock = @fopen('/var/run/xray_dashboard.lock', 'ce');
    if (!dashboard_claim($lock)) {
        echo '{"status":"busy"}';
        return;
    }
    $deadline = hrtime(true) + 2500000000;
    $names = [];
    $xml = OPNsense\Core\Config::getInstance()->object();
    foreach ($xml->OPNsense->xray->subscriptions->subscription ?? [] as $src) {
        $names[(string)$src['uuid']] = dashboard_label((string)$src->name);
    }
    $all = xray_get_all_instances();
    $rows = $checks = [];
    foreach ($all as $id => $c) {
        $rows[$id] = ['id' => $id, 'name' => dashboard_label($c['name']), 'enabled' => $c['enabled'],
            'core' => null, 'tun' => null, 'metrics' => 'unavailable', 'nodes' => []];
    }
    $before = dashboard_snapshot();
    $owners = hrtime(true) < $deadline ? dashboard_interface_owners() : [];
    $counters = $owners && hrtime(true) < $deadline ? dashboard_interface_counters() : [];
    $tunnelTime = time();
    $tunnelChecks = [];
    $ids = array_keys($all);
    $offset = intdiv(time(), 10) % max(1, count($ids));
    foreach (array_merge(array_slice($ids, $offset), array_slice($ids, 0, $offset)) as $id) {
        if (hrtime(true) >= $deadline) break;
        try {
            $c = $all[$id];
            $core = dashboard_identity($before, $id, true);
            $tun = dashboard_identity($before, $id, false);
            $raw = $core ? @file_get_contents(xray_conf_path($id)) : '';
            $checks[$id] = [$core, $tun, hash('sha256', (string)$raw)];
            $rows[$id]['core'] = (bool)$core;
            $rows[$id]['tun'] = (bool)$tun;
            $config = $core ? json_decode((string)$raw, true, 512, JSON_THROW_ON_ERROR) : null;
            if ($core && empty($config['outbounds'])) throw new RuntimeException();
            $matched = $core && trim((string)@file_get_contents(xray_applied_hash_path($id))) === xray_instance_hash($c);
            $rows[$id] = array_replace($rows[$id], dashboard_projection($c, $names, $config, $matched));
            if ($core && $tun && $counters) {
                try {
                    $runtime = xray_runtime_config($id);
                    $iface = $runtime['tun_iface'] ?? '';
                    $tunnel = dashboard_tunnel($counters, $owners, $iface, $tun, $tunnelTime);
                    if ($tunnel !== null) {
                        $rows[$id]['tunnel'] = $tunnel;
                        $tunnelChecks[$id] = [$iface, (int)$tun[0]];
                    }
                } catch (Throwable $e) {
                    // Unknown interface counters must not hide node telemetry.
                }
            }
            if ($core && !dashboard_pollable($config)) {
                $rows[$id]['metrics'] = 'unavailable without Burst Observatory';
                continue;
            }
            if (!$core || !isset($config['metrics'])) {
                $rows[$id]['metrics'] = $core ? 'disabled' : 'stopped';
                continue;
            }
            $port = xray_metrics_port($config['metrics']['listen'] ?? '');
            if (!dashboard_owned($before, $port, $core[0])
                || $core !== dashboard_identity($before, $id, true)) continue;
            $data = dashboard_metrics($port, intdiv($deadline - hrtime(true), 1000000));
            if ($data === null) continue;
            $labels = $rows[$id]['nodes'];
            $nodes = dashboard_nodes($config, [], $data);
            foreach ($nodes as $i => $node) $nodes[$i]['name'] = $labels[$i]['name'];
            $checks[$id][] = $port;
            $rows[$id]['nodes'] = $nodes;
            $rows[$id]['generation'] = hash('sha256', json_encode($checks[$id]));
            $rows[$id]['metrics'] = 'live';
            $rows[$id]['sample'] = time();
        } catch (Throwable $e) {
            continue;
        }
    }
    $after = dashboard_snapshot();
    $afterOwners = $tunnelChecks ? dashboard_interface_owners() : [];
    foreach ($tunnelChecks as $id => [$iface, $pid]) {
        if (($afterOwners[$iface] ?? null) !== $pid) unset($rows[$id]['tunnel']);
    }
    foreach ($checks as $id => $check) {
        [$core, $tun, $digest] = $check;
        try {
            if ($core === dashboard_identity($after, $id, true) && $tun === dashboard_identity($after, $id, false)
                && (!$core || $digest === @hash_file('sha256', xray_conf_path($id)))
                && (!isset($check[3]) || dashboard_owned($after, $check[3], $core[0]))) continue;
        } catch (Throwable $e) {
        }
        $rows[$id] = ['id' => $id, 'name' => $rows[$id]['name'], 'enabled' => $rows[$id]['enabled'],
            'core' => null, 'tun' => null, 'metrics' => 'changed during poll', 'nodes' => []];
    }
    echo json_encode(['instances' => array_values($rows), 'time' => time()], JSON_INVALID_UTF8_SUBSTITUTE);
}
