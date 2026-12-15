#!/usr/bin/env python3
"""Supervise a webhook-only Quick Tunnel and register each new URL with Meta."""
import argparse
import json
import os
from pathlib import Path
import re
import shutil
import signal
import subprocess
import time

ROOT = Path(__file__).resolve().parent.parent
STATE = ROOT / '.runtime/cloudflare.json'
URL_PATTERN = re.compile(r'https://[a-z0-9-]+\.trycloudflare\.com')


def save_state(status, callback=None):
    temporary = STATE.with_suffix('.tmp')
    temporary.write_text(json.dumps({'pid': os.getpid(), 'status': status, 'callback': callback}))
    temporary.chmod(0o600)
    temporary.replace(STATE)


def stop(child):
    if child is not None and child.poll() is None:
        child.terminate()
        try:
            child.wait(timeout=2)
        except subprocess.TimeoutExpired:
            child.kill()
            child.wait()


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--port', type=int, required=True)
    args = parser.parse_args()
    cloudflared, php = shutil.which('cloudflared'), shutil.which('php')
    if not cloudflared or not php:
        raise RuntimeError('cloudflared dan PHP harus tersedia.')
    running = True

    def shutdown(signum, frame):
        nonlocal running
        running = False

    signal.signal(signal.SIGTERM, shutdown)
    signal.signal(signal.SIGINT, shutdown)
    tunnel = registration = None
    callback = None
    save_state('connecting')
    # A fresh log prevents accidentally registering a URL from an older process.
    with (ROOT / 'logs/cloudflare.log').open('w+') as log:
        try:
            tunnel = subprocess.Popen([cloudflared, 'tunnel', '--url', f'http://127.0.0.1:{args.port}',
                '--protocol', 'http2', '--no-autoupdate'], cwd=ROOT,
                stdin=subprocess.DEVNULL, stdout=log, stderr=log)
            retry_at = 0.0
            registered = False
            while running and tunnel.poll() is None:
                if callback is None:
                    with (ROOT / 'logs/cloudflare.log').open() as reader:
                        match = URL_PATTERN.search(reader.read())
                    if match:
                        callback = match.group() + '/FiberAssist/api/webhook_wa.php'
                        save_state('registering', callback)
                if registration is not None and registration.poll() is not None:
                    registered = registration.returncode == 0
                    save_state('registered' if registered else 'registration_failed', callback)
                    registration = None
                    retry_at = time.monotonic() + 15
                if callback and not registered and registration is None and time.monotonic() >= retry_at:
                    registration = subprocess.Popen([php, str(ROOT / 'scripts/connect_whatsapp_webhook.php'),
                        '--callback=' + callback], cwd=ROOT, stdin=subprocess.DEVNULL)
                time.sleep(0.25)
        finally:
            stop(registration)
            stop(tunnel)
            save_state('stopped', callback)
    return 0 if not running else 1


if __name__ == '__main__':
    raise SystemExit(main())
