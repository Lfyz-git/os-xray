"""Private temporary paths only. FreeBSD additionally tests real daemon supervisors."""
import bz2
import fcntl
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import time

root = Path(__file__).resolve().parents[1] / 'plugin/scripts/Xray'
uuid = '01234567-89ab-cdef-0123-456789abcdef'
php = shutil.which('php')
assert php, 'PHP CLI required'

def wait_for(predicate):
    for _ in range(100):
        if predicate():
            return
        time.sleep(.05)
    raise AssertionError('writer timeout')

with tempfile.TemporaryDirectory(prefix='osxraylogs') as tmp:
    d = Path(tmp)
    freebsd = sys.platform.startswith('freebsd')
    def adapt(source):
        source = source.replace('/tmp/xray_syshook.log', tmp+'/legacy').replace(
            "['uid'] !== 0", f"['uid'] !== {os.getuid()}").replace("['uid'] === 0", f"['uid'] === {os.getuid()}")
        return source.replace('/var/log/', tmp+'/').replace('/var/run/', tmp+'/')
    reader = d/'read.php'
    reader.write_text(adapt((root/'xray-log.php').read_text()))
    def read(arg=uuid):
        return subprocess.check_output([php, reader, arg], text=True, timeout=6)

    log = d/f'os-xray-{uuid}.log'
    old = d/f'xray-core-{uuid}.log'
    (d/'xray-core.log').write_text('global-secret')
    assert 'No log' in read() and 'No boot' in read('--boot')
    assert 'valid' in read('../bad')
    legacy = d/'legacy'
    legacy.write_text('[2026-05-01 00:00:00 UTC] Xray boot: completed\n')
    legacy.chmod(0o600)
    assert 'Legacy boot summary' in read('--boot')
    stamp = subprocess.check_output([php, '-r', "echo gmdate('[Y-m-d H:i:s UTC]', 1777593600);"], text=True)
    legacy.write_text(stamp+' Xray boot: completed\n')
    assert read('--boot') == '[Legacy boot summary]\n[2026-05-01 00:00:00 UTC] Xray boot: completed\n'
    legacy.write_text(stamp+' Xray boot: completed\nraw-secret\n')
    assert 'No boot' in read('--boot') and 'raw-secret' not in read('--boot')
    legacy.write_text(stamp.replace('2026-', '2025-')+' Xray boot: completed\n')
    assert 'No boot' in read('--boot')
    legacy.write_text('not a boot event')
    assert 'No boot' in read('--boot')
    legacy.unlink()
    legacy.symlink_to(log)
    assert 'No boot' in read('--boot')
    for suffix in ('.0', '.next', '.2'):
        native = Path(str(log)+suffix)
        native.write_text('native event\n')
        assert read() == 'native event\n'
        assert read('../bad') == 'Select a valid Xray instance.\n'
        native.unlink()
    old.write_text('legacy plain\n')
    assert 'Legacy history' in read() and read().endswith('legacy plain\n')
    log.touch()
    assert read() == 'legacy plain\n'
    old.unlink()
    assert 'No recent' in read()
    old.write_text('newsyslog: logfile turned over due to size>600K\n')
    compressed = Path(str(old)+'.0.bz2')
    compressed.write_bytes(bz2.compress(b'old-event\n'))
    assert read() == 'old-event\n'
    assert 'No log' in read('1'+uuid[1:])
    log.unlink()
    assert 'Legacy history' in read()
    old.unlink()
    assert 'Legacy history' in read() and read().endswith('old-event\n')
    old.touch()
    log.touch()
    compressed.write_bytes(bz2.compress(b'x' * 2200000))
    assert 'oversized' in read()
    compressed.unlink()
    old.unlink()
    log.unlink()
    log.symlink_to(d/'xray-core.log')
    assert 'unsafe' in read() and 'global-secret' not in read()
    log.unlink()
    log.write_text(''.join(f'{i}\n' for i in range(220)))
    assert read().splitlines() == list(map(str, range(20,220)))
    log.write_text('password=secret\n')
    assert 'secret' not in read()
    log.write_text('12:34 [Warning] dial https://user:hide@host/hide?q=hide timed out {retry} '+uuid+
                   '\nGET /hide HTTP/1.1\nprivateKey: hide\nAuthorization: Bearer hide\n{"id":"hide"}\n' +
                   'user@hide failed '+('X'*48)+'\n')
    view = read()
    assert '12:34 [Warning] dial' in view and 'timed out {retry}' in view and 'failed' in view
    assert all(x not in view for x in ['hide', uuid, 'XXXX'])

    rotate = d/'rotate.php'
    code = adapt((root/'xray-rotate.php').read_text())
    # Same parser on Linux using synthetic FreeBSD -n rows and real fixture inodes.
    fake = d/'fstat.py'
    fake.write_text("""import sys
from pathlib import Path
print('USER CMD PID FD DEV INUM MODE SZ|DV R/W NAME')
mode, pid, *files = sys.argv[1:]
if mode == 'empty': sys.exit(0)
if mode == 'error': sys.exit(1)
if mode == 'bad': print('ambiguous')
for name in files:
    info = Path(name).stat()
    row = f'3 0x1 {info.st_ino} 100600 {info.st_size}'
    print('root php', pid, row, 'r', name)
    if name.endswith(mode): print('root daemon 444', row, 'rw', name)
""")
    def mock(mode):
        return code.replace("/usr/bin/timeout 2 /usr/bin/fstat -n ",
                            f"{sys.executable} {fake} {mode} ' . getmypid() . ' ")
    def install_rotation(body):
        rotate.write_text(body+'\ntry { xray_rotate_one('+repr(str(log))+'); } '
                          'catch (Throwable $e) { fwrite(STDERR, "rotation-stage=" . xray_rotation_stage($e) . PHP_EOL); exit(1); }\n')
    def run(ok=True, stage=None):
        result = subprocess.run([php, rotate], capture_output=True, timeout=8)
        diagnostic = (result.returncode, result.stdout, result.stderr)
        assert result.returncode == (0 if ok else 1), diagnostic
        if not ok:
            assert b'rotation-stage=' in result.stderr and b'internal' not in result.stderr, diagnostic
        if stage:
            assert ('rotation-stage='+stage+'\n').encode() in result.stderr, diagnostic
    normal = code if freebsd else mock('none')
    install_rotation(normal)
    for i in range(5):
        log.write_text('x'*614400+'\n'+str(i)+'\n')
        run()
        assert log.stat().st_mode & 0o777 == 0o600
    assert read() == '2\n3\n4\n'
    assert not Path(str(log)+'.3').exists()
    log.write_text('x'*614400+'\n')
    stale = d/f'xray_core_{uuid}.pid.supervisor'
    stale.write_text('999999')
    before = log.stat().st_ino
    run(False)
    assert log.stat().st_ino == before
    stale.unlink()
    log.write_bytes(b'a' * 1300000)
    archives = [Path(str(log)+'.'+str(i)) for i in range(3)]
    def snapshot():
        return [(f.stat().st_ino, f.read_bytes()) for f in [log]+archives]
    saved = snapshot()
    for mode in ['bad','empty','error','.log','.0','.2']:
        install_rotation(mock(mode))
        run(False)
        assert snapshot() == saved
    retry = Path(str(log)+'.retry')
    retry.write_text('[]')
    install_rotation(mock('.0'))
    run(False)
    assert retry.exists() and snapshot() == saved
    retry.unlink()
    # Capture the syslog call rather than sending synthetic warnings to the host.
    rotate.write_text(mock('.log').replace('syslog(LOG_WARNING,', 'fwrite(STDERR,')+
                      '\nxray_rotate_logs();\n')
    for expected in [1, 0]:
        result = subprocess.run([php,rotate], capture_output=True, timeout=8, check=True)
        assert result.stderr.count(b'rotation deferred') == expected, result.stderr
        assert snapshot() == saved and 'Rotation deferred' in read()
    Path(str(log)+'.degraded').unlink()
    if freebsd:
        install_rotation(code)
        for file in [log, *archives]:
            with file.open('a'):
                run(False)
                assert snapshot() == saved
    print('Bounded reader, UUID isolation, legacy compression, retention, stale owner: PASS')
    if not freebsd:
        print('FreeBSD daemon reopen: UNRUN')
        sys.exit(0)

    writer = d/'writer.php'
    writer.write_text("""<?php
for ($i=0; $i<1200 && !file_exists(__DIR__.'/done'); $i++) {
    fwrite(STDOUT, $argv[1]." stdout\\n");
    fwrite(STDERR, $argv[1]." stderr\\n");
    usleep(50000);
}
""")
    svc = (root/'xray-service-control.php').read_text()
    def function(name):
        start = svc.index('function '+name+'(')
        return adapt(svc[start:svc.index('\n}', start)+2])
    launch = d/'launch.php'
    launch.write_text("<?php\nconst XRAY_BIN = '/fixture';\n"+function('xray_valid_instance_uuid')+
                      function('proc_start')+'\nexit(proc_start($argv[1],$argv[2],$argv[3],$argv[4]) ? 0 : 1);')
    testpid = d/f'xray_core_{uuid}.pid'
    with stale.open('w') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX)
        assert subprocess.run([php,launch,php,str(writer),testpid,log], timeout=4).returncode == 1
        assert not testpid.exists()
    stale.unlink()
    names = ['xray_core','tun2socks']
    pids = {}
    try:
        log.write_text('')
        for name, expected in zip(names, [
            '/usr/local/bin/xray run -c /usr/local/etc/xray-core/config-$id.json',
            '/usr/local/libexec/os-xray/tun2socks --config /usr/local/tun2socks/config-$id.yaml']):
            code = code.replace(expected, f'{php} {writer} {name}')
            pidfile = d/f'{name}_{uuid}.pid'
            subprocess.run([php,launch,php,f'{writer} {name}',pidfile,log],check=True,timeout=5)
            wait_for(lambda: pidfile.exists() and pidfile.read_text().strip().isdigit())
            pids[pidfile] = pidfile.read_text()
        install_rotation(code)
        def both():
            data = log.read_text()
            return all(f'{name} {stream}' in data for name in names for stream in ['stdout','stderr'])
        wait_for(both)
        with log.open('a') as out:
            out.write('x'*614400+'\n')
        def missing_registration():
            for files in [[testpid], [stale], [testpid, stale]]:
                try:
                    for file in files:
                        file.rename(str(file)+'.saved')
                    run(False)
                finally:
                    for file in files:
                        Path(str(file)+'.saved').rename(file)
        inode = log.stat().st_ino
        missing_registration()
        assert log.stat().st_ino == inode
        run()
        wait_for(both)
        assert all(path.read_text() == pid for path,pid in pids.items())
        assert 'stdout' in Path(str(log)+'.0').read_text()
        with log.open('a') as out:
            out.write('x'*614400+'\n')
        history = [a.read_bytes() for a in archives]
        install_rotation(code.replace('/bin/pkill', '/usr/bin/false'))
        run(False, 'signal-failed')
        assert all(path.read_text() == pid for path,pid in pids.items())
        assert Path(str(log)+'.retry').is_file()
        install_rotation(code)
        missing_registration()
        with archives[0].open('a'):
            run(False)
        assert retry.exists() and history == [a.read_bytes() for a in archives]
        run()
        wait_for(both)
        assert not Path(str(log)+'.retry').exists()
        print('FreeBSD dual writer reopen, unchanged child PIDs and failed signal recovery: PASS')
    finally:
        (d/'done').touch()
        wait_for(lambda: all(not path.exists() for path in pids))
