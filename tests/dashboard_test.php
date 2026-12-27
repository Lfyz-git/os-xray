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
check(!str_contains(json_encode(dashboard_projection($both, [$a=>'Changed'], $applied, false)), 'SECRET'));
check(xray_parse_listeners(['root xray 4 5 tcp4 127.0.0.1:18190 *:*',
    'root other 6 7 tcp6 *:18191 *:*']) === [18190 => $listeners, 18191 => [['6','*']]]);
$first = fopen(__FILE__, 'r');
$second = fopen(__FILE__, 'r');
check(dashboard_claim($first) && !dashboard_claim($second));
fclose($first);
check(dashboard_claim($second));
fclose($second);
echo "Dashboard projection and collector checks passed\n";

$root = __DIR__ . '/../plugin/';
$acl = simplexml_load_file($root . 'mvc/app/models/OPNsense/Xray/ACL/ACL.xml');
$meta = simplexml_load_file($root . 'www/js/widgets/Metadata/Xray.xml');
$paths = $acl->acl_xray_dashboard->patterns->pattern;
check(count($paths) === 1 && (string)$paths[0] === 'api/xray/service/dashboard');
check((string)$meta->xray->endpoints->endpoint === '/' . (string)$paths[0]);
check((string)$meta->xray->filename === 'Xray.js');
echo "Dashboard metadata and ACL patterns passed\n";
