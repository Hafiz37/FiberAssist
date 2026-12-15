#!/usr/bin/env python3
"""Run the local dashboard and retry worker under the current user; no sudo/cron."""
import argparse
import fcntl
import json
import os
from pathlib import Path
import shutil
import signal
import re
import socket
import subprocess
import sys
import time
import urllib.request

ROOT = Path(__file__).resolve().parent.parent
RUNTIME = ROOT / '.runtime'
STATE = RUNTIME / 'local.json'
SCRIPT = str(Path(__file__).resolve())
LOGS = ROOT / 'logs'


def read_state():
    try:
        return json.loads(STATE.read_text())
    except (OSError, ValueError):
        return {}


def alive(state):
    try:
        pid = int(state['pid'])
        process = Path('/proc') / str(pid)
        args = (process / 'cmdline').read_bytes().split(b'\0')
        return process.stat().st_uid == os.getuid() and SCRIPT.encode() in args and b'serve' in args
    except (OSError, KeyError, ValueError):
        return False


def save_state(state):
    temporary = RUNTIME / f'local.{os.getpid()}.tmp'
    temporary.write_text(json.dumps(state))
    temporary.chmod(0o600)
    temporary.replace(STATE)


def available_port(requested):
    ports = [requested] if requested else range(8080, 8091)
    for port in ports:
        with socket.socket() as sock:
            try:
                sock.bind(('127.0.0.1', port))
                return port
            except OSError:
                continue
    raise RuntimeError('Port lokal sedang dipakai. Coba --port 8091.')


def status():
    state = read_state()
    if not alive(state) or state.get('state') != 'running':
        print('FiberAssist lokal tidak berjalan.')
        return 1
    print('Dashboard: ' + state['url'])
    print('Worker: aktif, pemeriksaan antrean setiap 5 detik.')
    if state.get('webhook_port'):
        print('Listener webhook lokal: port ' + str(state['webhook_port']))
    if state.get('tunnel_provider') == 'cloudflare':
        try:
            tunnel_state = json.loads((RUNTIME / 'cloudflare.json').read_text())
            print('Registrasi webhook Meta: ' + tunnel_state['status'])
            if tunnel_state.get('callback'):
                print('Webhook: ' + tunnel_state['callback'])
        except (OSError, ValueError, KeyError):
            print('Tunnel Cloudflare sedang dimulai; periksa logs/local-tunnel.log.')
    if state.get('worker_exit') not in (None, 0):
        print('Worker terakhir mengalami error; periksa logs/local-worker.log.')
    return 0


def start(port):
    if alive(read_state()):
        return status()
    php = shutil.which('php')
    if not php:
        raise RuntimeError('PHP belum tersedia di perangkat ini.')
    # Preflight before opening a web port; errors do not disturb other servers.
    subprocess.run([php, str(ROOT / 'scripts/migrate_notifications.php')], cwd=ROOT, check=True)
    subprocess.run([php, str(ROOT / 'scripts/process_notifications.php'), '--check'], cwd=ROOT, check=True)
    port = available_port(port)
    RUNTIME.mkdir(mode=0o700, exist_ok=True)
    LOGS.mkdir(exist_ok=True)
    with (LOGS / 'local-runtime.log').open('ab') as log:
        child = subprocess.Popen([sys.executable, SCRIPT, 'serve', '--port', str(port)], cwd=ROOT,
                                 stdin=subprocess.DEVNULL, stdout=log, stderr=log,
                                 start_new_session=True, close_fds=True)
    for _ in range(100):
        state = read_state()
        if state.get('pid') == child.pid and state.get('state') == 'running' and alive(state):
            return status()
        if child.poll() is not None:
            raise RuntimeError('Server gagal dimulai. Periksa logs/local-runtime.log dan logs/local-web.log.')
        time.sleep(0.1)
    raise RuntimeError('Server belum siap. Periksa logs/local-runtime.log.')


def stop():
    state = read_state()
    if not alive(state):
        print('FiberAssist lokal sudah berhenti.')
        return 0
    os.kill(state['pid'], signal.SIGTERM)
    for _ in range(120):
        if not alive(state):
            print('Dashboard dan worker lokal dihentikan.')
            return 0
        time.sleep(0.1)
    raise RuntimeError('Proses belum berhenti; periksa logs/local-runtime.log.')


def terminate_group(child):
    if child is None:
        return
    try:
        os.killpg(child.pid, signal.SIGTERM)
        child.wait(timeout=5)
    except ProcessLookupError:
        pass
    except subprocess.TimeoutExpired:
        os.killpg(child.pid, signal.SIGKILL)
        child.wait()


def terminate(child):
    if child is not None and child.poll() is None:
        child.terminate()
        try:
            child.wait(timeout=5)
        except subprocess.TimeoutExpired:
            child.kill()
            child.wait()


def serve(port):
    RUNTIME.mkdir(mode=0o700, exist_ok=True)
    with (RUNTIME / 'local.lock').open('a') as lock:
        try:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except BlockingIOError:
            return 1
        return supervise(port)


def supervise(port):
    php = shutil.which('php')
    sessions = RUNTIME / 'sessions'
    sessions.mkdir(mode=0o700, exist_ok=True)
    environment = os.environ.copy()
    # The dashboard sends a new status immediately; the worker handles retries.
    environment['NOTIFICATION_AUTOSTART'] = 'false'
    environment['NOTIFICATION_IMMEDIATE_SEND'] = 'true'
    running = True
    def shutdown(signum, frame):
        nonlocal running
        running = False
    signal.signal(signal.SIGTERM, shutdown)
    signal.signal(signal.SIGINT, shutdown)
    state = {'pid': os.getpid(), 'state': 'starting', 'port': port,
             'url': f'http://localhost:{port}/FiberAssist/dashboard/', 'webhook_port': port + 1}
    save_state(state)
    server = worker = webhook_server = tunnel = None
    with (LOGS / 'local-web.log').open('ab') as web_log, (LOGS / 'local-worker.log').open('ab') as worker_log, (LOGS / 'local-tunnel.log').open('ab') as tunnel_log:
        try:
            server = subprocess.Popen([php, '-d', f'session.save_path={sessions}',
                '-d', 'session.name=FIBERASSIST_LOCAL_SESSION', '-S', f'127.0.0.1:{port}',
                str(ROOT / 'scripts/local_router.php')], cwd=ROOT, env=environment,
                stdin=subprocess.DEVNULL, stdout=web_log, stderr=web_log)
            webhook_server = subprocess.Popen([php, '-S', f'127.0.0.1:{port + 1}',
                str(ROOT / 'scripts/webhook_router.php')], cwd=ROOT, env=environment,
                stdin=subprocess.DEVNULL, stdout=web_log, stderr=web_log)
            tunnel_config = RUNTIME / 'whatsapp-tunnel.json'
            tunnel_command = None
            if tunnel_config.exists():
                config = json.loads(tunnel_config.read_text())
                provider = config.get('provider', 'localtunnel')
                if provider == 'cloudflare':
                    if not shutil.which('cloudflared'):
                        raise RuntimeError('cloudflared belum tersedia.')
                    tunnel_command = [sys.executable, str(ROOT / 'scripts/cloudflare_webhook.py'),
                        '--port', str(port + 1)]
                elif provider == 'localtunnel':
                    subdomain = config['subdomain']
                    if not re.fullmatch(r'[a-z0-9-]+', subdomain):
                        raise RuntimeError('Subdomain tunnel lokal tidak valid.')
                    tunnel_command = [shutil.which('npx') or 'npx', '--no-install', 'localtunnel',
                        '--port', str(port + 1), '--local-host', '127.0.0.1', '--subdomain', subdomain]
                    state['tunnel_subdomain'] = subdomain
                else:
                    raise RuntimeError('Provider tunnel tidak dikenal.')
                tunnel = subprocess.Popen(tunnel_command, cwd=ROOT, env=environment,
                    stdin=subprocess.DEVNULL, stdout=tunnel_log, stderr=tunnel_log, start_new_session=True)
                state['tunnel_provider'] = provider
            tunnel_retry_at = 0.0
            for _ in range(50):
                if server.poll() is not None or webhook_server.poll() is not None or not running:
                    raise RuntimeError('PHP server berhenti sebelum siap.')
                try:
                    request = urllib.request.Request(f'http://127.0.0.1:{port}/FiberAssist/api/auth.php?action=check')
                    with urllib.request.urlopen(request, timeout=1) as response:
                        if json.load(response).get('status') == 'SUCCESS':
                            break
                except (OSError, ValueError):
                    time.sleep(0.1)
            else:
                raise RuntimeError('Pemeriksaan awal API gagal.')
            state['state'] = 'running'
            save_state(state)
            due = 0.0
            while running:
                if server.poll() is not None or webhook_server.poll() is not None:
                    raise RuntimeError('PHP server berhenti. Jalankan run-local.sh lagi.')
                if tunnel is not None and tunnel.poll() is not None:
                    terminate_group(tunnel)
                    tunnel = None
                    tunnel_retry_at = time.monotonic() + 10
                if tunnel_command and tunnel is None and time.monotonic() >= tunnel_retry_at:
                    tunnel = subprocess.Popen(tunnel_command, cwd=ROOT, env=environment,
                        stdin=subprocess.DEVNULL, stdout=tunnel_log, stderr=tunnel_log, start_new_session=True)
                if worker is not None and worker.poll() is not None:
                    state['worker_exit'] = worker.returncode
                    state['worker_finished_at'] = time.time()
                    save_state(state)
                    worker = None
                    due = time.monotonic() + 5
                if worker is None and time.monotonic() >= due:
                    worker = subprocess.Popen([php, str(ROOT / 'scripts/process_notifications.php'), '--quiet'],
                        cwd=ROOT, env=environment, stdin=subprocess.DEVNULL, stdout=worker_log, stderr=worker_log)
                time.sleep(0.25)
        finally:
            terminate_group(tunnel)
            terminate(worker)
            terminate(webhook_server)
            terminate(server)
            state['state'] = 'stopped'
            save_state(state)
    return 0


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('command', nargs='?', choices=['start', 'stop', 'status', 'serve'], default='start')
    parser.add_argument('--port', type=int)
    args = parser.parse_args()
    if args.port is not None and not 1024 <= args.port <= 65534:
        parser.error('Port harus berada pada rentang 1024–65534.')
    try:
        if args.command == 'start': return start(args.port)
        if args.command == 'stop': return stop()
        if args.command == 'status': return status()
        if args.command == 'serve': return serve(args.port or 8080)
    except (OSError, RuntimeError, subprocess.CalledProcessError) as error:
        print(str(error), file=sys.stderr)
        return 1


if __name__ == '__main__':
    sys.exit(main())
