#!/usr/bin/env python3
"""Isolated CLI panel fixture; replaces only the release catalog transport."""
import fcntl
import json
import os
import select
import shutil
import subprocess
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
OP_ID = 'a' * 32
STAMP = '2026-01-01T00:00:00+00:00'


def main():
    with tempfile.TemporaryDirectory(prefix='.updater-panel-fixture-', dir=ROOT) as tmp:
        work = Path(tmp)
        root = work / 'installation'
        code = work / 'code'
        root.mkdir()
        (code / 'src').mkdir(parents=True)
        shutil.copytree(ROOT / 'src/Updater', code / 'src/Updater')
        storage = root / '.achbot-updater'
        storage.mkdir(mode=0o700)
        sessions = work / 'sessions'
        sessions.mkdir()
        catalog = work / 'catalog.json'
        releases = code / 'src/Updater/Releases.php'
        source = releases.read_text()
        start = source.index('    private static function request(')
        end = source.index('    private static function json(', start)
        replacement = '''
    private static function request(string $url, $output, ?int $expectedSize = null): void
    {
        if (getenv('READY_FD')!==false) {
            $ready=fopen('php://fd/'.getenv('READY_FD'),'w');
            $resume=fopen('php://fd/'.getenv('RESUME_FD'),'r');
            fwrite($ready,'R');fflush($ready);
            if (fread($resume,1)!=='G') throw new \\RuntimeException('fixture_barrier_failed');
        }
        $bytes=@file_get_contents(CATALOG);
        if ($bytes===false) throw new \\RuntimeException('github_unavailable:http_0:curl_7');
        fwrite($output,$bytes);
    }

'''.replace('CATALOG', json.dumps(str(catalog)))
        releases.write_text(source[:start] + replacement + source[end:])
        preparation = code / 'src/Updater/Preparation.php'
        source = preparation.read_text()
        original_clock = "'checked_at'=>gmdate('c')"
        assert source.count(original_clock) == 1
        preparation.write_text(source.replace(original_clock, "'checked_at'=>'" + STAMP + "'"))
        (root / 'baseInfo.php').write_text(
            "<?php $botUrl='https://fixture.invalid';$botUsername='fixture';"
            "$updaterUsername='fixture';"
            "$updaterPasswordHash='$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';")
        wrapper = work / 'request.php'
        wrapper.write_text('''<?php
$root=ROOT;$codeRoot=CODE;
$_SERVER['HTTPS']='on';
$_SERVER['REQUEST_METHOD']=getenv('ACTION')===''?'GET':'POST';
require_once $codeRoot.'/src/Updater/Instance.php';
session_save_path(SESSIONS);
session_name('ACHBOT_UPDATE_'.substr(hash('sha256',$root),0,24));
session_id('fixturepaneltest');
session_start();
$_SESSION=['identity'=>AchBot\\Updater\\Instance::read($root)->credentialIdentity(),'csrf'=>'fixture-csrf'];
session_write_close();
$_POST=['action'=>getenv('ACTION'),'csrf'=>'fixture-csrf'];
require $codeRoot.'/src/Updater/Panel.php';
'''.replace('ROOT', json.dumps(str(root))).replace('CODE', json.dumps(str(code)))
            .replace('SESSIONS', json.dumps(str(sessions))))
        (code / 'update').mkdir()
        cli = code / 'update/cli.php'
        cli_source = (ROOT / 'update/cli.php').read_text()
        assert '$root=$codeRoot;' in cli_source
        cli.write_text(cli_source.replace('$root=$codeRoot;', '$root=' + json.dumps(str(root)) + ';', 1))

        def write(name, value):
            path = storage / name
            path.write_text(json.dumps(value))
            path.chmod(0o600)

        def request(action=''):
            env = dict(os.environ, ACTION=action, TMPDIR=str(work))
            result = subprocess.run(['php', str(wrapper)], env=env, capture_output=True, text=True, check=True)
            assert not result.stderr, result.stderr
            return result.stdout

        def cli_check():
            result = subprocess.run(['php', str(cli), 'check'], env=dict(os.environ, TMPDIR=str(work)),
                                    capture_output=True, text=True, check=True)
            assert not result.stderr, result.stderr
            return json.loads(result.stdout)

        def card(html):
            return html.split('<section class="panel" aria-labelledby="operation-heading">', 1)[1].split(
                '<section class="panel" aria-labelledby="version-heading">', 1)[0]

        def in_flight(change, hold_lease=False, initial_busy=False):
            ready_read, ready_write = os.pipe()
            resume_read, resume_write = os.pipe()
            initial_lock = (storage / 'operation.lock').open('r') if initial_busy else None
            if initial_lock:
                fcntl.flock(initial_lock, fcntl.LOCK_EX)
            env = dict(os.environ, ACTION='check', TMPDIR=str(work),
                       READY_FD=str(ready_write), RESUME_FD=str(resume_read))
            proc = subprocess.Popen(['php', str(wrapper)], env=env, stdout=subprocess.PIPE,
                                    stderr=subprocess.PIPE, text=True, pass_fds=(ready_write, resume_read))
            os.close(ready_write)
            os.close(resume_read)
            try:
                assert select.select([ready_read], [], [], 10)[0], 'catalog request did not reach barrier'
                assert os.read(ready_read, 1) == b'R'
                if initial_lock:
                    fcntl.flock(initial_lock, fcntl.LOCK_UN)
                with (storage / 'operation.lock').open('r') as lock:
                    fcntl.flock(lock, fcntl.LOCK_EX)
                    change()
                    if not hold_lease:
                        fcntl.flock(lock, fcntl.LOCK_UN)
                    os.write(resume_write, b'G')
                    output, stderr = proc.communicate(timeout=10)
                assert proc.returncode == 0 and not stderr, stderr
                return output
            finally:
                if initial_lock:
                    initial_lock.close()
                os.close(ready_read)
                os.close(resume_write)
                if proc.poll() is None:
                    proc.kill()
                    proc.wait()

        installed = {'tag': 'v1.0.0', 'legacy': False, 'manifest': {'candidate': 'fixture'}}
        op = {'id': OP_ID, 'phase': 'complete', 'target': 'v1.0.0', 'updated_at': STAMP}
        recovery = {'id': OP_ID, 'after': {'manifest': {
            'candidate': 'fixture', 'update': {'rollback_compatible': True}}}}
        row = {'id': 10, 'tag_name': 'v1.0.0', 'draft': False, 'prerelease': False,
               'published_at': STAMP}
        write('installed.json', installed)
        write('operation.json', op)
        write('recovery.json', recovery)
        catalog.write_text(json.dumps([row]))
        initial = request()
        assert 'Update completed' in card(initial) and 'Installation verified' in card(initial)
        checked = request('check')
        assert 'Up to date' in card(checked) and 'Installation verified' not in card(checked)
        saved = (storage / 'check.json').read_bytes()
        assert 'Up to date' in card(request())
        catalog.unlink()
        failed = request('check')
        assert 'Up to date' not in card(failed) and 'Update completed' in card(failed)
        assert 'github_unavailable' in failed and OP_ID in failed and 'value="rollback"' in failed
        assert (storage / 'check.json').read_bytes() == saved
        assert json.loads((storage / 'recovery.json').read_text()) == recovery
        catalog.write_text(json.dumps([row]))
        assert 'Up to date' in card(request('check'))
        fresh = json.loads((storage / 'check.json').read_text())
        write('operation.json', dict(op, cleanup_warning='artifact_cleanup_failed'))
        warning = request()
        assert 'Up to date' in card(warning) and 'Artifact cleanup is incomplete' in card(warning)
        assert 'artifact_cleanup_failed' in warning and OP_ID in warning
        write('operation.json', op)
        write('check.json', dict(fresh, checked_at=STAMP))
        assert 'Up to date' in card(request())
        write('check.json', dict(fresh, checked_at='2025-12-31T23:59:59+00:00'))
        assert 'Update completed' in card(request()) and 'Up to date' not in card(request())
        write('check.json', dict(fresh, installed='v0.9.0'))
        assert 'Update completed' in card(request()) and 'Up to date' not in card(request())
        legacy = {k: v for k, v in fresh.items()
                  if k not in ('installed_identity', 'operation_identity')}
        write('check.json', legacy)
        assert 'Update completed' in card(request()) and 'Up to date' not in card(request())
        write('check.json', dict(fresh, operation_identity=dict(fresh['operation_identity'], id='b' * 32)))
        assert 'Update completed' in card(request()) and 'Up to date' not in card(request())
        write('check.json', dict(fresh, installed_identity=dict(fresh['installed_identity'], commit='other')))
        assert 'Update completed' in card(request()) and 'Up to date' not in card(request())

        # The response started while the same operation was queued, then
        # completed with the same tag and timestamp before the network returned.
        # A timestamp-only comparison would publish it as a fresh check.
        write('operation.json', dict(op, phase='queued'))
        write('check.json', legacy)
        before = (storage / 'check.json').read_bytes()
        raced = in_flight(lambda: write('operation.json', op))
        assert 'release_selection_changed_check_again' not in raced
        assert 'Update completed' in card(raced) and 'Up to date' not in card(raced)
        assert (storage / 'check.json').read_bytes() == before
        assert 'Update completed' in card(request()) and 'Up to date' not in card(request())
        assert json.loads((storage / 'operation.json').read_text()) == op

        # Replacement by another completed operation at the same timestamp
        # is also different even if the installed tag stays the same.
        replacement_op = dict(op, id='b' * 32)
        raced = in_flight(lambda: write('operation.json', replacement_op))
        assert 'release_selection_changed_check_again' not in raced
        assert 'Update completed' in card(raced) and 'Up to date' not in card(raced)
        assert (storage / 'check.json').read_bytes() == before
        write('operation.json', op)

        # Even with an unchanged operation and tag, a changed installed
        # identity invalidates an in-flight response.
        changed_installed = dict(installed, manifest={'candidate': 'different'})
        raced = in_flight(lambda: write('installed.json', changed_installed))
        assert 'release_selection_changed_check_again' not in raced
        assert 'Up to date' not in card(raced)
        assert (storage / 'check.json').read_bytes() == before
        write('installed.json', installed)
        raced = in_flight(lambda: None, hold_lease=True)
        assert 'release_selection_changed_check_again' not in raced
        assert 'Update completed' in card(raced) and 'Up to date' not in card(raced)
        assert (storage / 'check.json').read_bytes() == before
        # A snapshot read while busy remains unpublishable even if the lease
        # is released before the catalog returns, including after a change.
        raced = in_flight(lambda: None, initial_busy=True)
        assert 'release_selection_changed_check_again' not in raced
        assert 'Update completed' in card(raced) and 'Up to date' not in card(raced)
        assert (storage / 'check.json').read_bytes() == before
        raced = in_flight(lambda: write('operation.json', replacement_op), initial_busy=True)
        assert 'release_selection_changed_check_again' not in raced
        assert 'Update completed' in card(raced) and 'Up to date' not in card(raced)
        assert (storage / 'check.json').read_bytes() == before
        write('operation.json', op)
        # A genuinely subsequent successful check in the same second is valid.
        assert 'Up to date' in card(request('check'))
        assert 'Up to date' in card(request())
        catalog.write_text(json.dumps([row, dict(row, id=11, tag_name='v1.0.1', body='Release notes')]))
        next_html = request('check')
        assert 'Update available' in card(next_html) and 'value="11"' in next_html
        catalog.unlink()
        failed_next = request('check')
        assert 'Up to date' not in card(failed_next) and 'value="11"' in failed_next
        assert 'value="rollback"' in failed_next and OP_ID in failed_next
        write('check.json', fresh)
        for phase, headline in [('rolled_back', 'Rollback completed'),
                                ('failed_before_activation', 'Update failed'),
                                ('recovery_required', 'Recovery required'),
                                ('queued', 'Operation awaiting continuation')]:
            write('operation.json', dict(op, phase=phase))
            html = request()
            assert headline in card(html) and 'Up to date' not in card(html) and OP_ID in html
        write('operation.json', dict(op, phase='queued'))
        catalog.write_text(json.dumps([row, dict(row, id=11, tag_name='v1.0.1', body='Release notes')]))
        before = (storage / 'check.json').read_bytes()
        with (storage / 'operation.lock').open('w') as lock:
            (storage / 'operation.lock').chmod(0o600)
            fcntl.flock(lock, fcntl.LOCK_EX)
            assert 'Update in progress' in card(request()) and 'Up to date' not in card(request())
            busy = request('check')
            assert 'Update in progress' in card(busy) and 'Up to date' not in card(busy)
            assert 'release_selection_changed_check_again' not in busy
            result = cli_check()
            assert result['installed'] == 'v1.0.0' and result['latest'] == 'v1.0.1'
            assert result['next'] == 'v1.0.1' and result['next_release_id'] == 11
            assert result['published'] is False
            assert (storage / 'check.json').read_bytes() == before
            (storage / 'operation.json').unlink()
            no_operation = request('check')
            assert 'Update available' not in card(no_operation) and 'Up to date' not in card(no_operation)
            assert (storage / 'check.json').read_bytes() == before
        catalog.unlink()
        write('operation.json', op)
        write('activation.pending', {'fixture': True})
        pending = request()
        assert 'Recovery required' in card(pending) and 'value="recover"' in pending
        assert 'No update in progress' not in card(pending)
        (storage / 'activation.pending').unlink()
        (storage / 'operation.json').unlink()
        no_op_failed = request('check')
        assert 'Up to date' not in card(no_op_failed) and 'github_unavailable' in no_op_failed
        write('installed.json', {'legacy': False})
        write('check.json', dict(fresh, installed=None, latest=None))
        assert 'Up to date' not in card(request())
        print('isolated updater panel status fixture: PASS')


if __name__ == '__main__':
    main()
