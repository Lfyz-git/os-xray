<?php
require __DIR__ . '/../plugin/scripts/Xray/xray-config.php';
require __DIR__ . '/../plugin/scripts/Xray/xray-dashboard.php';

function check($condition): void
{
    if (!$condition) throw new RuntimeException('Dashboard fixture failed');
}
$c = ['subscription_uuid' => 'feed', 'selected_outbound' => 'B',
    'outbound_config' => json_encode(array_map(fn($tag) =>
        ['protocol' => 'http', 'tag' => $tag, 'settings' => ['password' => 'SECRET']], ['A','B','C']))];
$direct = xray_build_config($c);
check(xray_build_config($c + ['metrics_port'=>'18190']) === $direct);
check(!dashboard_pollable($direct + ['metrics'=>['listen'=>'127.0.0.1:18190']]));
$nodes = dashboard_nodes($direct, [], null);
check(count($nodes) === 1 && $nodes[0]['name'] === 'B' && $nodes[0]['up'] === null);
$config = xray_build_config($c + ['metrics_port' => '18190', 'route_mode' => 'leastLoad',
    'balancer_nodes' => '["A","B"]', 'balancer_fallback' => 'C']);
check(dashboard_pollable($config));
$missing = $config;
unset($missing['burstObservatory']);
check(!dashboard_pollable($missing));
check($config['metrics']['listen'] === '127.0.0.1:18190');
check($config['policy']['system']['statsOutboundDownlink']);
$metrics = ['stats' => ['outbound' => ['A' => ['uplink' => 0, 'downlink' => 111]]],
    'observatory' => ['A' => ['delay' => 42, 'health_ping' => ['all' => 10]],
        'B' => ['health_ping' => ['all' => 8, 'fail' => 8]]], 'cmdline' => 'SECRET'];
$nodes = array_column(dashboard_nodes($config, [], $metrics), null, 'name');
check($nodes['A']['member'] && $nodes['B']['member'] && !$nodes['C']['member'] && $nodes['C']['fallback']);
check($nodes['A']['failed'] === 0 && $nodes['A']['delay'] === 42 && $nodes['A']['up'] === '0');
check($nodes['B']['failed'] === 8 && $nodes['B']['delay'] === null && $nodes['C']['down'] === null);
check(!str_contains(json_encode($nodes), 'SECRET'));
check(dashboard_label('https://user:pass@example.org') === '[redacted]');
check(dashboard_window($config) === 600);
check(dashboard_counter(PHP_INT_MAX) === (string)PHP_INT_MAX);
check(dashboard_decode('invalid') === null && dashboard_decode('{"stats":{}}') === null);
check(dashboard_decode(json_encode(['observatory' => $metrics['observatory']]))['observatory'] === $metrics['observatory']);
check(dashboard_decode(json_encode(['stats' => $metrics['stats']]))['observatory'] === []);
$metrics['observatory']['A']['health_ping']['fail'] = 11;
check(array_column(dashboard_nodes($config, [], $metrics), null, 'name')['A']['probes'] === null);
$body = '';
foreach (range(1, 128) as $i) check(dashboard_append($body, str_repeat('x', 16384)) === 16384);
check(dashboard_append($body, 'x') === 0 && strlen($body) === 2097152);
check(dashboard_metrics(18190, 0) === null);
foreach (['0.0.0.0:1234', '127.0.0.1:08080', '127.0.0.1:80', '127.0.0.1:65536', 'localhost:8080'] as $bad) {
    try { xray_metrics_port($bad); check(false); } catch (InvalidArgumentException $expected) {}
}
foreach (['*','0.0.0.0','::','[::]','192.0.2.1'] as $addr) {
    check(!xray_listener_allowed([['4',$addr]], ['4']));
}
$listeners = [['4','127.0.0.1']];
check(xray_listener_allowed($listeners, ['4']) && !xray_listener_allowed($listeners, ['3']));
$snapshot = [[], [18190 => $listeners]];
check(dashboard_owned($snapshot, 18190, '4') && !dashboard_owned($snapshot, 18190, '3'));
check(!dashboard_owned($snapshot, 18191, '4'));
check(dashboard_projection($c, ['feed'=>'Home'], $direct, true)['source'] === 'Home');
$c['selected_outbound'] = 'A';
$pending = dashboard_projection($c, ['feed'=>'New'], $direct, true);
check(!$pending['confirmed'] && $pending['source'] === null && $pending['nodes'][0]['name'] === 'B');
$a = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';
$b = 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb';
$both = xray_prepare_balancer_sources(['route_mode'=>'leastLoad','subscription_uuid'=>$a,
    'balancer_nodes'=>json_encode([$a.'::A',$b.'::A']), 'balancer_fallback'=>$b.'::A'],
    [$a=>$c['outbound_config'], $b=>$c['outbound_config']]);
$applied = json_decode(json_encode(xray_build_config($both)), true);
$projection = dashboard_projection($both, [$a=>'East',$b=>'West'], $applied, true);
check($projection['confirmed'] && count(array_unique(array_column($projection['nodes'], 'id'))) === 2);
check(str_contains(json_encode($projection, JSON_UNESCAPED_SLASHES), 'East / A'));
check(str_contains(json_encode($projection, JSON_UNESCAPED_SLASHES), 'West / A'));
check(in_array('East / A', array_column($projection['nodes'], 'name'), true));
check(in_array('West / A', array_column($projection['nodes'], 'name'), true));
check(!str_contains(json_encode(dashboard_projection($both, [$a=>'Changed'], $applied, false)), 'SECRET'));
check(xray_parse_listeners(['root xray 4 5 tcp4 127.0.0.1:18190 *:*',
    'root other 6 7 tcp6 *:18191 *:*']) === [18190 => $listeners, 18191 => [['6','*']]]);
$wideAddress = '[2001:db8:abcd:1234:5678:9abc:def0:1234]';
$wideListeners = xray_parse_listeners([
    'root websvc 123 7 tcp6 ' . $wideAddress . ':443 *:*',
    'root websvc 123 8 tcp6 ' . $wideAddress . ':18190 *:*',
]);
check($wideListeners[443] === [['123', $wideAddress]]);
check(!xray_listener_allowed($wideListeners[18190], ['123']));
try {
    xray_parse_listeners(['root websvc 123 7 tcp6 [2001:db8:abcd:1234: *:*']);
    check(false);
} catch (RuntimeException $ex) {
    check($ex->getMessage() === 'Unrecognized TCP listener');
}

// Read-only preferred-pool estimate for os-xray's unweighted LeastLoad.
// The core's report omits false, zero deviation and zero failure count.
$selectionConfig = xray_build_config($c + ['metrics_port'=>'18190', 'route_mode'=>'leastLoad',
    'balancer_nodes'=>'["A","B","C"]', 'balancer_fallback'=>'C',
    'balancer_expected'=>'2', 'balancer_tolerance'=>'0.2']);
$report = ['observatoryAvailable'=>true, 'observatory'=>[
    'A'=>['alive'=>true,'delay'=>300,'health_ping'=>['all'=>10,'fail'=>2,'average'=>300000000,'deviation'=>2000000]],
    'B'=>['alive'=>true,'delay'=>100,'health_ping'=>['all'=>10,'average'=>100000000,'deviation'=>3000000]],
    'C'=>['alive'=>true,'delay'=>300,'health_ping'=>['all'=>10,'average'=>300000000,'deviation'=>2000000]],
]];
$hash = static fn($tag) => hash('sha256', $tag);
$selection = dashboard_leastload_selection($selectionConfig, $report);
// At equal deviation and average, fewer failed probes wins. B's mean
// latency is lower but its higher deviation puts it outside expected=2.
check($selection['mode'] === 'preferred' && $selection['nodes'] === [$hash('C'), $hash('A')]);
check($selection['states'][$hash('B')] === 'standby');
$report['observatory']['A']['health_ping']['fail'] = 3;
$selection = dashboard_leastload_selection($selectionConfig, $report);
check($selection['nodes'] === [$hash('C'), $hash('B')] && $selection['states'][$hash('A')] === 'excluded');
$report['observatory']['B'] = ['health_ping'=>['all'=>10,'fail'=>10]];
unset($report['observatory']['C']);
$selection = dashboard_leastload_selection($selectionConfig, $report);
check($selection['mode'] === 'fallback' && $selection['nodes'] === [$hash('C')]);
check($selection['states'][$hash('B')] === 'excluded' && $selection['states'][$hash('C')] === 'fallback');
$report['observatoryAvailable'] = false;
check(dashboard_leastload_selection($selectionConfig, $report) === null);
$report['observatoryAvailable'] = true;
$report['observatory'] = [];
check(dashboard_leastload_selection($selectionConfig, $report)['mode'] === 'fallback');
$unsupported = $selectionConfig;
$unsupported['routing']['balancers'][0]['strategy']['settings']['costs'] = [['match'=>'A','value'=>2]];
check(dashboard_leastload_selection($unsupported, $report) === null);
$report['observatory']['A'] = ['alive'=>true,'health_ping'=>['all'=>10,'fail'=>10]];
check(dashboard_leastload_selection($selectionConfig, $report) === null);
check(dashboard_decode('{"stats":{"outbound":{}}}')['observatoryAvailable'] === false);
check(dashboard_decode('{"observatory":{}}')['observatoryAvailable'] === true);
check(dashboard_label('node-0123456789abcdef0123-Example') === 'Unidentified node');

$first = fopen(__FILE__, 'r');
$second = fopen(__FILE__, 'r');
check(dashboard_claim($first) && !dashboard_claim($second));
fclose($first);
check(dashboard_claim($second));
fclose($second);
// The link row is the aggregate, not a sum of per-IP rows. Output is upload.
$netstat = [
    'Name Mtu Network Address Ipkts Ierrs Idrop Ibytes Opkts Oerrs Obytes Coll',
    'proxytun2socks0 1500 <Link#7> proxytun2socks0 11 0 0 12345 12 0 67890 0',
    'proxytun2socks0 - 10.255.0.0/30 10.255.0.1 11 - - 12345 12 - 67890 -',
    'vtnet0 1500 <Link#1> bc:24:11:03:e5:4b 11126 0 0 3101679 11328 0 1085279 0',
    'enc0* 1536 <Link#4> enc0 0 0 0 0 0 0 0 0',
];
$counters = dashboard_tun_counters($netstat);
check($counters['proxytun2socks0'] === ['link'=>'<Link#7>', 'up'=>'67890', 'down'=>'12345']);
check(!isset($counters['enc0*']));
check(!isset(dashboard_tun_counters(array_merge($netstat, [$netstat[1]]))['proxytun2socks0']));
check(dashboard_tun_counters(['invalid header']) === []);
$owners = dashboard_tun_owners([
    'vtnet0: flags=8843<UP,BROADCAST,RUNNING,SIMPLEX,MULTICAST> mtu 1500',
    'proxytun2socks0: flags=1008043<UP,BROADCAST,RUNNING,MULTICAST,LOWER_UP> metric 0 mtu 1500',
    '        Opened by PID 59544',
    'tun2: flags=8051<UP,POINTOPOINT,RUNNING,MULTICAST> mtu 1500',
    '        Opened by PID 987',
]);
check($owners === ['proxytun2socks0'=>59544, 'tun2'=>987]);
$tun = ['59544', 'Mon Dec 28 03:47:02 2026', 123, 123];
$tunnel = dashboard_tunnel($counters, $owners, 'proxytun2socks0', $tun, 100);
check($tunnel['up'] === '67890' && $tunnel['down'] === '12345' && $tunnel['sample'] === 100);
check(dashboard_tunnel($counters, $owners, 'proxytun2socks0', ['59543'], 100) === null);
check(dashboard_tunnel($counters, $owners, 'vtnet0', $tun, 100) === null);
$counters['proxytun2socks0']['link'] = '<Link#8>';
check(dashboard_tunnel($counters, $owners, 'proxytun2socks0', $tun, 100)['generation'] !== $tunnel['generation']);

$instances = [
    'a'=>['route_mode'=>'leastLoad','socks5_port'=>10808,'metrics_port'=>'auto'],
    'b'=>['route_mode'=>'leastLoad','socks5_port'=>10809,'metrics_port'=>''],
    'c'=>['route_mode'=>'manual','socks5_port'=>10810,'metrics_port'=>'auto'],
    'd'=>['route_mode'=>'leastLoad','socks5_port'=>10811,'metrics_port'=>'off'],
    'e'=>['route_mode'=>'leastLoad','socks5_port'=>10812,'metrics_port'=>'18200'],
];
$resolved = xray_resolve_metrics_ports($instances);
check(array_column($resolved, 'metrics_port') === ['18190','18191','','','18200']);
$instances['e']['metrics_port'] = '18190';
$resolved = xray_resolve_metrics_ports($instances);
check($resolved['a']['metrics_port'] === '18191' && $resolved['b']['metrics_port'] === '18192');
$instances['c']['socks5_port'] = 18191;
$resolved = xray_resolve_metrics_ports($instances);
check($resolved['a']['metrics_port'] === '18192' && $resolved['b']['metrics_port'] === '18193');
check(xray_resolve_metrics_ports(array_reverse($instances, true))['a']['metrics_port'] === '18192');
$instances['a']['socks5_listen'] = '0.0.0.0';
check(xray_resolve_metrics_ports($instances)['a']['metrics_port'] === '');
$instances['a']['metrics_port'] = '18222';
check(xray_resolve_metrics_ports($instances)['a']['metrics_port'] === '18222');

echo "Dashboard projection and collector checks passed\n";

$root = __DIR__ . '/../plugin/';
$acl = simplexml_load_file($root . 'mvc/app/models/OPNsense/Xray/ACL/ACL.xml');
$meta = simplexml_load_file($root . 'www/js/widgets/Metadata/Xray.xml');
$paths = $acl->acl_xray_dashboard->patterns->pattern;
check(count($paths) === 1 && (string)$paths[0] === 'api/xray/service/dashboard');
check((string)$meta->xray->endpoints->endpoint === '/' . (string)$paths[0]);
check((string)$meta->xray->filename === 'Xray.js');
echo "Dashboard metadata and ACL patterns passed\n";
