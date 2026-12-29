#!/usr/local/bin/php
<?php
// Read at most 256 KiB from each plain file. Legacy bzip2 files have a
// separate compressed-input ceiling and a hard limit on expanded bytes.
function xray_log_tail(string $path): string
{
    if (is_link($path) || !is_file($path) || stat($path)['nlink'] !== 1) throw new RuntimeException();
    if (str_ends_with($path, '.bz2')) {
        if (filesize($path) > 2097152) throw new RuntimeException();
        $pipe = popen('/usr/bin/timeout 1 /usr/bin/bzip2 -dc ' . escapeshellarg($path) . ' 2>/dev/null', 'r');
        if (!$pipe) throw new RuntimeException();
        $data = stream_get_contents($pipe, 2097153);
        if (pclose($pipe) !== 0 || $data === false || strlen($data) > 2097152) throw new RuntimeException();
        if (strlen($data) <= 262144) return $data;
        $data = substr($data, -262144);
    } else {
        $size = filesize($path);
        $data = @file_get_contents($path, false, null, max(0, $size - 262144), 262144);
        if ($data === false) throw new RuntimeException();
        if ($size <= 262144) return $data;
    }
    $start = strpos($data, "\n");
    if ($start === false) throw new RuntimeException();
    return substr($data, $start + 1);
}

$arg = $argv[1] ?? '';
$boot = $arg === '--boot';
if (!$boot && !preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/iD', $arg)) {
    exit("Select a valid Xray instance.\n");
}
$limit = $boot ? 150 : 200;
$paths = [];
if ($boot) {
    $history = '/var/log/os-xray-boot.history';
    $legacy = '/tmp/xray_syshook.log';
    if (!file_exists($history) && !is_link($history) && !is_link($legacy) && is_file($legacy) &&
        stat($legacy)['uid'] === 0) {
        $fd = @fopen($legacy, 're');
        $st = $fd ? fstat($fd) : null;
        if ($st && $st['size'] < 256 && $st['uid'] === 0 && $st['nlink'] === 1 && ($st['mode'] & 0170022) === 0100000 &&
            preg_match('~^\[\d{4}-\d\d-\d\d \d\d:\d\d:\d\d (?:UTC|(\d{10})(?:GMT|UTC)C)\] Xray boot: (?:started|completed|failed; operation lock unavailable|failed; inspect controller output and per-instance logs)\n?$~D',
                $summary = (string)fread($fd, 256), $match) &&
            (empty($match[1]) || str_starts_with($summary, gmdate('[Y-m-d H:i:s ', (int)$match[1])))) {
            // Older gmdate formats expanded U and T into epoch and timezone.
            $summary = preg_replace('~ \d{10}(?:GMT|UTC)C\]~', ' UTC]', $summary);
            exit("[Legacy boot summary]\n" . trim($summary) . "\n");
        }
    }
    $paths[] = $history;
} else {
    foreach (["/var/log/os-xray-$arg.log", "/var/log/xray-core-$arg.log"] as $base) {
        $paths[] = $base;
        if (str_contains($base, 'os-xray-')) $paths[] = "$base.next";
        for ($i = 0; $i < 3; $i++) {
            $paths[] = "$base.$i";
            if (str_contains($base, 'xray-core-')) $paths[] = "$base.$i.bz2";
        }
    }
}
$rows = [];
$errors = false;
$found = false;
$legacyFound = false;
foreach ($paths as $path) {
    if (!file_exists($path) && !is_link($path)) continue;
    $found = true;
    if (str_starts_with(basename($path), 'xray-core-') && !is_link($path) && is_file($path)) {
        $legacyFound = true;
    }
    // Check remaining names for legacy history without reading more rows.
    if (count($rows) === $limit) continue;
    try {
        $body = xray_log_tail($path);
        $end = strlen($body);
        while ($end > 0 && count($rows) < $limit) {
            $end = rtrim_length($body, $end);
            if (!$end) break;
            $begin = $end;
            while ($begin && $body[$begin - 1] !== "\n") --$begin;
            $line = $end - $begin > 2048 ? '[oversized line withheld]' : substr($body, $begin, $end - $begin);
            $end = $begin;
            if (str_contains($line, 'logfile turned over')) continue;
            if (!preg_match('//u', $line) || preg_match('~[[:cntrl:]]|-----|^\s*[{}]\s*,?$|["\x27][^"\x27]+["\x27]\s*:|\b(?:inbounds|outbounds|streamSettings)\b\s*[:=]~i', $line)) {
                $line = '[sensitive or invalid log line withheld]';
            } else {
                // Keep the diagnostic prefix. Never try to parse credentials
                // out of a secret assignment, which can contain whitespace.
                $line = preg_replace([
                    '~(?:password|passwd|pwd|credential|private[ _-]?key|access[ _-]?key|token|authorization|secret|api[ _-]?key|bearer|cookie|shortid|psk)\b.*$~i',
                    '~[a-z][a-z0-9+.-]*://\S+|\S+@\S+|\?\S+|\b(?:GET|POST|PUT|PATCH|DELETE|HEAD)\s+/\S+~i',
                    '~[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}|[A-Za-z0-9+/_=-]{40,}~i'
                ], '[redacted]', $line) ?? '[invalid line withheld]';
            }
            $rows[] = $line;
        }
    } catch (Throwable $e) {
        $errors = true;
    }
}
if (!$boot && !is_file("/var/log/os-xray-$arg.log") && $legacyFound) {
    echo "[Legacy history. A controlled restart is required for new logging.]\n";
}
if (!$boot && (is_file("/var/log/os-xray-$arg.log.retry") || is_file("/var/log/os-xray-$arg.log.degraded"))) {
    echo "[Rotation deferred. Check disk space and supervisors. A controlled restart may be required.]\n";
}
if ($errors) echo "[Some history is unsafe, unreadable or oversized.]\n";
if ($rows) echo implode("\n", array_reverse($rows)) . "\n";
elseif ($boot) echo "No boot summary recorded yet. Volatile logs may have been cleared.\n";
else echo $found ? "No recent Xray or tun2socks events.\n" : "No log for this instance yet.\n";

function rtrim_length(string $body, int $end): int
{
    while ($end && ($body[$end - 1] === "\n" || $body[$end - 1] === "\r")) --$end;
    return $end;
}
