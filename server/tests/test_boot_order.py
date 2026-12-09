"""Verify boot ordering offline, without Docker or a running systemd manager."""
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import unittest


DEPLOY = Path(__file__).resolve().parents[1] / 'deploy'


@unittest.skipUnless(shutil.which('systemd-analyze'), 'systemd-analyze required')
class BootOrderTests(unittest.TestCase):
    def test_watcher_allows_docker_to_start_before_worker(self):
        with tempfile.TemporaryDirectory(prefix='ml-boot-') as directory:
            root = Path(directory)
            # Minimal boot targets preserve the relevant real systemd ordering.
            # Docker retains its default dependency on basic.target.
            units = {
                'sysinit.target': '[Unit]\nDefaultDependencies=no\n',
                'shutdown.target': '[Unit]\nDefaultDependencies=no\n',
                'paths.target': '[Unit]\nDefaultDependencies=no\n',
                'basic.target': (
                    '[Unit]\nDefaultDependencies=no\nRequires=sysinit.target\n'
                    'Wants=paths.target\nAfter=sysinit.target paths.target\n'),
                'multi-user.target': (
                    '[Unit]\nRequires=basic.target\nAfter=basic.target\n'
                    'Wants=makelora-pending-work.path makelora-pending-work.service\n'),
                'docker.service': '[Service]\nExecStart=/bin/true\n',
            }
            for name, content in units.items():
                (root / name).write_text(content)
            for name in ('makelora-pending-work.path', 'makelora-pending-work.service'):
                shutil.copyfile(DEPLOY / name, root / name)
            # Validate the actual worker unit, substituting only its executable.
            override = root / 'makelora-pending-work.service.d'
            override.mkdir()
            (override / 'test.conf').write_text(
                '[Service]\nExecStart=\nExecStart=/bin/true\n')
            env = dict(os.environ, SYSTEMD_UNIT_PATH=str(root), SYSTEMD_COLORS='0',
                       LC_ALL='C')

            def verify():
                result = subprocess.run(
                    ['systemd-analyze', 'verify', '--man=no',
                     str(root / 'multi-user.target')],
                    env=env, capture_output=True, text=True, timeout=30)
                return result

            # Verify may return success after dropping a job to break a cycle;
            # diagnostics must also be empty for the corrected transaction.
            result = verify()
            self.assertEqual(result.returncode, 0, result.stderr)
            self.assertEqual(result.stderr, '')
            service = (root / 'makelora-pending-work.service').read_text()
            self.assertIn('Requires=docker.service', service)
            self.assertIn('After=docker.service', service)

            # Positive control: restoring the old edge must expose the cycle.
            watcher = root / 'makelora-pending-work.path'
            watcher.write_text(watcher.read_text().replace(
                '[Unit]\n', '[Unit]\nAfter=docker.service\n', 1))
            self.assertIn('ordering cycle', verify().stderr)
