<?php
// Called only by the minute watchdog. No path, signal or command from configd.
// FreeBSD 15.1 usr.bin/fstat/fstat.c: -n prints DEV INUM MODE SZ R/W NAME.
// Require a positive read-only witness for every inode, including closed logs.
function xray_writers(string $path, array $owners, string $old = ''): array
{
    $handles = $seen = $writers = [];
    foreach ([$path, "$path.next", "$path.0", "$path.1", "$path.2"] as $file) {
        clearstatcache(true, $file);
        if (is_link($file)) throw new RuntimeException('file-link');
        if ($file !== $path && !file_exists($file)) continue;
        if (!is_file($file) || !($handles[$file] = @fopen($file, 're'))) throw new RuntimeException('file-open');
        $stat = fstat($handles[$file]);
        if ($stat['nlink'] !== 1 || $stat['uid'] !== 0) throw new RuntimeException('file-owner');
    }
    $pipe = popen('/usr/bin/timeout 2 /usr/bin/fstat -n ' .
        implode(' ', array_map('escapeshellarg', array_keys($handles))) . ' 2>&1', 'r');
    if (!$pipe) throw new RuntimeException('fstat-start');
    $data = stream_get_contents($pipe, 65537);
    if (pclose($pipe) !== 0 || !$data || strlen($data) > 65536) throw new RuntimeException('fstat-output');
    $lines = explode("\n", rtrim($data, "\n"));
    if (preg_split('/\s+/', trim(array_shift($lines))) !==
        explode(' ', 'USER CMD PID FD DEV INUM MODE SZ|DV R/W NAME')) throw new RuntimeException('fstat-header');
    foreach ($lines as $line) {
        if (!preg_match('~^\S+\s+(\S+)\s+(\d+)\s+\d+\s+(?:0x[\da-f]+|0)\s+(\d+)\s+[0-7]+\s+\d+\s+(r|rw|w)\s+(\S+)$~D', $line, $m)) {
            throw new RuntimeException('fstat-row');
        }
        [, $cmd, $pid, $ino, $access, $file] = $m;
        if (!isset($handles[$file]) || (string)fstat($handles[$file])['ino'] !== $ino) throw new RuntimeException('fstat-inode');
        if ($access === 'r') {
            if ((int)$pid === getmypid()) $seen[$file] = true;
            continue;
        }
        if ($cmd !== 'daemon' || !in_array((int)$pid, $owners, true) || isset($writers[$pid]) ||
            ($file !== $path && $file !== $old)) throw new RuntimeException('writer-unexpected');
        $writers[$pid] = $file;
    }
    foreach ($handles as $file => $fd) {
        clearstatcache(true, $file);
        if (!isset($seen[$file]) || is_link($file) || fileinode($file) !== fstat($fd)['ino']) throw new RuntimeException('witness-missing');
    }
    if (count($writers) !== count($owners)) throw new RuntimeException('writer-missing');
    return $writers;
}

function xray_log_owners(string $id): array
{
    $owners = [];
    foreach (['xray_core' => "/usr/local/bin/xray run -c /usr/local/etc/xray-core/config-$id.json",
              'tun2socks' => "/usr/local/libexec/os-xray/tun2socks --config /usr/local/tun2socks/config-$id.yaml"] as $name => $expected) {
        clearstatcache();
        $child = "/var/run/{$name}_{$id}.pid";
        $parent = $child . '.supervisor';
        if (!file_exists($parent) && !is_link($parent) && !file_exists($child) && !is_link($child)) continue;
        foreach ([$child, $parent] as $file) {
            if (is_link($file) || !is_file($file) || filesize($file) > 16 ||
                stat($file)['uid'] !== 0 || stat($file)['nlink'] !== 1) throw new RuntimeException('pidfile-invalid');
        }
        $pid = trim((string)@file_get_contents($child));
        $sup = trim((string)@file_get_contents($parent));
        if (!ctype_digit($pid) || !ctype_digit($sup) || (int)$pid < 2 || (int)$sup < 2) throw new RuntimeException('pid-invalid');
        // FreeBSD ps consumes the rest of each -o argument after '=' as a heading.
        $rows = [];
        exec("/bin/ps -ww -o ppid= -o command= -p $pid 2>/dev/null", $rows, $rc);
        if ($rc !== 0 || count($rows) !== 1) throw new RuntimeException('ps-read');
        $row = trim($rows[0]);
        if (preg_split('/\s+/', $row, 2) !== [$sup, $expected]) throw new RuntimeException('child-identity');
        $lock = @fopen($parent, 're');
        if (!$lock || flock($lock, LOCK_EX | LOCK_NB, $blocked) || !$blocked) throw new RuntimeException('supervisor-lock');
        fclose($lock);
        $owners[$parent] = (int)$sup;
    }
    return $owners;
}

function xray_rotate_one(string $path): void
{
    if (!preg_match('~^/var/log/os-xray-([a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12})\.log$~iD', $path, $m)) return;
    $pending = "$path.retry";
    $next = "$path.next";
    if (is_link($pending) || is_link($path) || !is_file($path) || is_link($next)) throw new RuntimeException('path-invalid');
    $retry = file_exists($pending);
    if (!$retry && file_exists($next)) throw new RuntimeException('pending-orphan');
    if (!$retry && filesize($path) < 600 * 1024) return;
    $owners = xray_log_owners($m[1]);
    // Older retries used .0 and did not record expected owners. Never
    // silently acknowledge an empty legacy marker after a writer disappears.
    $old = $retry && !file_exists($next) ? "$path.0" : $next;
    if ($retry) {
        if (!is_file($pending) || stat($pending)['uid'] !== 0 || stat($pending)['nlink'] !== 1 || !is_file($old) ||
            @file_get_contents($pending, false, null, 0, 1024) !== json_encode(array_keys($owners))) {
            throw new RuntimeException('retry-identity');
        }
    } else {
        xray_writers($path, $owners);
        $tmp = @tempnam(dirname($path), '.os-xray-');
        if (!$tmp) throw new RuntimeException('temp-create');
        try {
            if (dirname($tmp) !== dirname($path) || !chmod($tmp, 0600)) throw new RuntimeException('temp-mode');
            $marker = @fopen($pending, 'x');
            if (!$marker) throw new RuntimeException('marker-create');
            $expected = json_encode(array_keys($owners));
            if (fwrite($marker, $expected) !== strlen($expected) || !fclose($marker)) throw new RuntimeException('marker-write');
            if (!link($path, $next)) throw new RuntimeException('link-old');
            if (!rename($tmp, $path)) {
                unlink($next);
                throw new RuntimeException('replace-active');
            }
        } finally {
            if (file_exists($tmp)) @unlink($tmp);
        }
    }
    $writers = xray_writers($path, $owners, $old);
    foreach ($owners as $file => $pid) {
        if ($writers[$pid] === $path) continue;
        if (xray_log_owners($m[1]) !== $owners) throw new RuntimeException('owner-before-hup');
        exec('/bin/pkill -HUP -L -F ' . escapeshellarg($file) . ' -x daemon 2>/dev/null', $out, $rc);
        if ($rc !== 0) throw new RuntimeException('signal-failed');
    }
    // HUP is asynchronous. Only a verified writer still on the old
    // inode can delay completion. Unknown or absent writers fail immediately.
    $deadline = hrtime(true) + 1000000000;
    for ($attempt = 0; ; ++$attempt) {
        if ($owners) usleep(100000);
        if (xray_log_owners($m[1]) !== $owners) throw new RuntimeException('owner-after-hup');
        $current = xray_writers($path, $owners, $old);
        if (!in_array($old, $current, true)) break;
        if ($attempt >= 5 || hrtime(true) >= $deadline) throw new RuntimeException('reopen-timeout');
    }
    // Only expire history after every supervisor has moved.
    if ($old === $next) {
        for ($i = 1; $i >= 0; --$i) {
            if (is_file("$path.$i") && !rename("$path.$i", $path . '.' . ($i + 1))) throw new RuntimeException('archive-shift');
        }
        if (!rename($next, "$path.0")) throw new RuntimeException('archive-publish');
    }
    if (!unlink($pending)) throw new RuntimeException('marker-remove');
}

function xray_rotation_stage(Throwable $error): string
{
    return $error instanceof RuntimeException && preg_match('/^[a-z-]{1,32}$/D', $error->getMessage())
        ? $error->getMessage() : 'internal';
}

function xray_rotate_logs(): void
{
    $lock = @fopen('/var/run/xray_service_operation.lock', 'ce');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return;
    foreach (glob('/var/log/os-xray-*.log') ?: [] as $path) {
        if (!preg_match('~^os-xray-[a-f0-9-]{36}\.log$~iD', basename($path))) continue;
        try {
            $warning = "$path.degraded";
            xray_rotate_one($path);
            if (!is_link($warning) && is_file($warning)) @unlink($warning);
        } catch (Throwable $e) {
            clearstatcache(true, $warning);
            if (!is_link($warning) && (!file_exists($warning) ||
                (is_file($warning) && stat($warning)['nlink'] === 1 && filemtime($warning) < time() - 900))) {
                if (@touch($warning)) {
                    openlog('os-xray', LOG_PID, LOG_DAEMON);
                    syslog(LOG_WARNING, 'Xray log rotation deferred for ' . basename($path) .
                        ' [' . xray_rotation_stage($e) . ']. Check disk space and writer ownership. A controlled restart may be required.');
                    closelog();
                }
            }
        }
    }
    fclose($lock);
}
