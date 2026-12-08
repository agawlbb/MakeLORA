#!/usr/bin/env python3
"""Small host supervisor. Application work executes in the existing PHP container."""
import datetime
import json
import os
from pathlib import Path
import subprocess
import time

PRIVATE = Path('/opt/services/shared-frontend/data/makelora/private')
MARKER = PRIVATE / 'work/requested'
CLAIM = PRIVATE / 'work/processing'
UNIT = Path('/etc/systemd/system/makelora-pending-work.timer')
FAILURE = Path('/run/makelora-work/failure-since')

def run(*args, **kwargs):
    return subprocess.run(args, check=True, **kwargs)

def arm(deadline):
    if deadline is None:
        if UNIT.exists():
            run('systemctl', 'stop', 'makelora-pending-work.timer')
            UNIT.unlink()
            run('systemctl', 'daemon-reload')
        return
    if not isinstance(deadline, int) or isinstance(deadline, bool) or deadline < 0:
        raise ValueError('Invalid PHP work deadline')
    when = datetime.datetime.fromtimestamp(max(int(time.time()) + 2, deadline), datetime.timezone.utc)
    text = ('[Unit]\nDescription=Next known MakeLORA work deadline\n[Timer]\n'
            'Unit=makelora-pending-work.service\nAccuracySec=1s\nRandomizedDelaySec=0\n'
            'Persistent=true\nOnCalendar=' + when.strftime('%Y-%m-%d %H:%M:%S UTC') + '\n')
    temp = UNIT.with_suffix('.timer.pending')
    temp.write_text(text)
    os.chmod(temp, 0o644)
    temp.replace(UNIT)
    run('systemctl', 'daemon-reload')
    # Do not wait for a timer's ordering job while its target service is running.
    run('systemctl', '--no-block', 'restart', 'makelora-pending-work.timer')

def main():
    # systemd serializes activations of this one service. Removing the marker
    # before the SQL snapshot lets a concurrent request leave a fresh wake.
    try:
        MARKER.replace(CLAIM)
    except FileNotFoundError:
        pass
    try:
        result = run('docker', 'exec', '--user', '33:33', '-e',
                     'MAKELORA_CONFIG=/run/site-private/makelora/settings.php',
                     'shared-frontend-web-1', 'timeout', '--kill-after=5', '780', 'php',
                     '/run/site-private/makelora/app/bin/retry-generations.php',
                     capture_output=True, text=True, timeout=850)
        value = json.loads(result.stdout)
        if set(value) != {'next'}:
            raise ValueError('Invalid PHP work response')
        arm(value['next'])
        CLAIM.unlink(missing_ok=True)
        FAILURE.unlink(missing_ok=True)
    except Exception:
        # Retry this interrupted activation, not an empty queue scan. The next
        # successful SQL snapshot disarms the timer if no work remains.
        now = int(time.time())
        try:
            with FAILURE.open('x') as state: state.write(str(now))
        except FileExistsError:
            pass
        since = int(FAILURE.read_text())
        arm(min(now + 60, since + 43200) if now < since + 43200 else None)
        raise

if __name__ == '__main__':
    main()
