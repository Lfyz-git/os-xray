#!/usr/bin/env python3
"""Real boot syshook -> PHP dispatch/atomic log -> configd reader -> API.
Only lifecycle work and OPNsense framework are adapted; no router is used.
"""
from pathlib import Path
import configparser
import fcntl
import json
import os
import shlex
import select
import shutil
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[1]
service = (ROOT/'plugin/scripts/Xray/xray-service-control.php').read_text()
apply = (ROOT/'plugin/scripts/Xray/xray-apply.php').read_text()

def function(source, name):
    start = source.index('function '+name+'(')
    return source[start:source.index('\n}\n', start)+3]

with tempfile.TemporaryDirectory(prefix='xray-boot-log-') as tmp:
    d = Path(tmp)
    log = d/'os-xray-boot.history'
    controller = d/'controller.php'
    main = service[service.index('// ─── Main'):]
    main = main.replace('/var/run/xray_service_operation.lock', str(d/'lock'))
    logger = function(service, 'xray_boot_log').replace('/var/log/os-xray-boot.history', str(log))
    controller.write_text('''<?php
function xray_apply_action($action,$uuid) {
 if (getenv('BOOT_HOLD')==='1') {
  echo "ready\\n"; fflush(STDOUT); fgets(STDIN);
 }
 echo "synthetic-secret-not-for-boot-log\\n";
 return getenv('BOOT_FAIL')!=='1';
}
''' + function(apply, 'xray_atomic_write') + logger + main)
    hook_source = (ROOT/'plugin/etc/rc.syshook.d/start/50-xray').read_text()
    hook_source = hook_source.replace('/usr/local/bin/php', shlex.quote(shutil.which('php')))
    hook_source = hook_source.replace('/usr/local/opnsense/scripts/Xray/xray-service-control.php', shlex.quote(str(controller)))
    # configctl is an external OS boundary; reload-only must not write Boot log.
    true_executable = shutil.which('true')
    assert true_executable is not None, 'true executable not found in PATH'
    hook_source = hook_source.replace('/usr/local/sbin/configctl', shlex.quote(true_executable))
    hook = d/'hook.sh'; hook.write_text(hook_source)
    log.write_text('obsolete boot record\n')
    for index, fail in enumerate([False, True, False]):
        env = dict(os.environ, BOOT_FAIL='1' if fail else '0')
        run = subprocess.run(['sh', str(hook)], env=env, text=True, capture_output=True, timeout=10)
        assert run.returncode == (1 if fail else 0), run.stdout+run.stderr
        assert not run.stdout and not run.stderr
        text = log.read_text()
        assert 'Xray boot: '+('failed' if fail else 'completed') in text.splitlines()[-1], text
        assert all(' UTC] Xray boot: ' in line for line in text.splitlines()), 'invalid UTC timestamp'
        assert len(text.splitlines()) >= 2 and text.splitlines()[-2].endswith('started')
        assert 'obsolete' not in text and 'synthetic-secret' not in text
        assert len(text.splitlines()) == 2 * (index + 1)
        assert log.stat().st_mode & 0o777 == 0o600
    print('Boot syshook: fresh bounded private summary on success/failure, no raw secrets: PASS')
    before = log.read_bytes()
    subprocess.run(['sh', str(hook), '--reload-only'], check=True, timeout=10)
    subprocess.run(['php', str(controller), 'watchdog'], check=True, capture_output=True, timeout=10)
    assert log.read_bytes() == before
    print('Reload-only and watchdog preserve Boot log: PASS')

    # A real OS flock held outside the controller: the previous success is stale.
    assert 'Xray boot: completed' in log.read_text()
    with (d/'lock').open('a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        run = subprocess.run(['sh', str(hook)], capture_output=True, text=True, timeout=10)
        assert run.returncode == 1 and not run.stdout
        text = log.read_text()
        assert text.splitlines()[-1].endswith('failed; operation lock unavailable') and 'completed' in text
        assert len(text.splitlines()) <= 150
        assert log.stat().st_mode & 0o777 == 0o600
        assert 'synthetic-secret' not in text
        for action in ['start', 'stop', 'restart', 'reconfigure', 'watchdog']:
            denied = subprocess.run(['php', str(controller), action],
                                    capture_output=True, text=True, timeout=10)
            assert denied.returncode == 1
            assert log.read_text() == text
    subprocess.run(['sh', str(hook)], check=True, capture_output=True, timeout=10)
    assert 'Xray boot: completed' in log.read_text()
    print('Busy operation lock: boot failure follows earlier success; other actions unchanged; retry succeeds: PASS')

    # Two actual controller invocations: the losing boot must neither block nor
    # disrupt the owner. Each publication replaces a complete private file.
    holder = subprocess.Popen(['php', str(controller), 'boot'],
                              env=dict(os.environ, BOOT_HOLD='1', BOOT_FAIL='0'),
                              stdin=subprocess.PIPE, stdout=subprocess.PIPE,
                              stderr=subprocess.PIPE, text=True)
    try:
        ready, _, _ = select.select([holder.stdout], [], [], 5)
        assert ready and holder.stdout.readline() == 'ready\n', 'boot owner did not become ready'
        run = subprocess.run(['sh', str(hook)], capture_output=True, text=True, timeout=10)
        assert run.returncode == 1
        assert 'failed; operation lock unavailable' in log.read_text()
        assert holder.poll() is None, 'lock owner was interrupted'
        stdout, stderr = holder.communicate('continue\n', timeout=10)
        assert holder.returncode == 0, stdout + stderr
        text = log.read_text()
        assert text.splitlines()[-1].endswith('completed') and 'failed' in text
        assert len(text.splitlines()) <= 150
        assert log.stat().st_mode & 0o777 == 0o600
        assert 'synthetic-secret' not in text
    finally:
        if holder.poll() is None:
            holder.kill()
            holder.communicate(timeout=5)
    print('Concurrent boot: complete records, no deadlock; lock owner completes successfully: PASS')

    actions = configparser.ConfigParser(interpolation=None)
    actions.read(ROOT/'plugin/service/conf/actions.d/actions_xray.conf')
    assert actions['log']['command'] == '/usr/local/opnsense/scripts/Xray/xray-log.php'
    assert actions['log']['parameters'] == '--boot'
    assert actions['xraylog']['command'] == actions['log']['command']
    assert actions['xraylog']['parameters'] == '%s'
    reader = d/'reader.php'
    reader.write_text((ROOT/'plugin/scripts/Xray/xray-log.php').read_text().replace('/var/log/', str(d)+'/'))
    tail = ['php', str(reader), '--boot']
    previous = log.read_text().splitlines()[-1]
    log.write_text((previous+'\n')*150)
    subprocess.run(['sh', str(hook)], check=True, capture_output=True, timeout=10)
    assert len(log.read_text().splitlines()) == 150
    api = d/'api.php'
    api.write_text('''<?php
namespace OPNsense\\Base;
class ApiMutableServiceControllerBase { public $request; }
namespace OPNsense\\Core;
class Backend {
 function configdRun($command) {
  if ($command==='xray xraylog 01234567-89ab-cdef-0123-456789abcdef') return shell_exec($GLOBALS['core']);
  if ($command!=='xray log') throw new \\RuntimeException('wrong backend action');
  return shell_exec($GLOBALS['tail']);
 }
}
namespace Test;
$GLOBALS['tail']=getenv('TEST_TAIL');
$GLOBALS['core']=getenv('TEST_CORE');
''' +
        (ROOT/'plugin/mvc/app/controllers/OPNsense/Xray/Api/ServiceController.php').read_text()[5:] + '''
namespace Test;
$api=new \\OPNsense\\Xray\\Api\\ServiceController();
$api->request=new class { function isPost() { return true; } };
echo json_encode([$api->logAction(),$api->xraylogAction('01234567-89ab-cdef-0123-456789abcdef'),
                  $api->xraylogAction('../invalid')]);
''')
    uuid = '01234567-89ab-cdef-0123-456789abcdef'
    (d/f'os-xray-{uuid}.log.0').write_text('previous event\n')
    env = dict(os.environ, TEST_TAIL=shlex.join(tail), TEST_CORE=shlex.join(['php',str(reader),uuid]))
    response = subprocess.run(['php', str(api)], env=env,
                              capture_output=True, text=True, check=True, timeout=10)
    boot, core, invalid = json.loads(response.stdout)
    assert boot['log'] == log.read_text()
    assert core['log'] == 'previous event\n' and 'valid' in invalid['log']
    gui = (ROOT/'plugin/mvc/app/views/OPNsense/Xray/partials/scripts.volt').read_text()
    assert 'loadLog("/api/xray/service/log", \'logBootContent\'' in gui
    assert "var text = (data && data.log)" in gui
    print('Boot log configd reader -> production API -> existing GUI contract: PASS')
    # Refusing a symlink must not alter the boot operation's outcome or its target.
    target = d/'untouched'; target.write_text('unchanged')
    log.unlink(); log.symlink_to(target)
    run = subprocess.run(['php', str(controller), 'boot'], capture_output=True, text=True, timeout=10)
    assert run.returncode == 0 and 'Cannot update Xray Boot log' in run.stdout
    assert target.read_text() == 'unchanged'
    print('Boot log publication failure: explicit warning, boot exit status preserved: PASS')
