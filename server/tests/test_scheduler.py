"""Test host coordination without Docker, systemd, credentials or production state."""
import importlib.util
from pathlib import Path
import tempfile
import types
import unittest
from unittest.mock import patch

SOURCE = Path(__file__).resolve().parents[1] / 'deploy/pending-work.py'
spec = importlib.util.spec_from_file_location('pending_work', SOURCE)
worker = importlib.util.module_from_spec(spec)
spec.loader.exec_module(worker)

class SchedulerTests(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory(prefix='ml-schedule-')
        self.addCleanup(self.temp.cleanup)
        self.root = Path(self.temp.name)
        for name, value in [('MARKER', self.root/'requested'), ('CLAIM', self.root/'processing'), ('UNIT', self.root/'work.timer'), ('FAILURE', self.root/'failure-since')]:
            p = patch.object(worker, name, value); p.start(); self.addCleanup(p.stop)

    def test_empty_queue_has_no_timer_or_repeated_invocation(self):
        with patch.object(worker, 'run', return_value=types.SimpleNamespace(stdout='{"next":null}')) as run:
            worker.main()
            self.assertEqual(run.call_count, 1)
            self.assertEqual(run.call_args.args[0], 'docker')
            self.assertFalse(worker.UNIT.exists())
            self.assertFalse(worker.MARKER.exists())
            self.assertFalse(worker.CLAIM.exists())

    def test_real_deadline_is_single_calendar_activation(self):
        with patch.object(worker, 'run') as run:
            worker.arm(2_000_000_000)
            content = worker.UNIT.read_text()
            self.assertIn('OnCalendar=2033-05-18 03:33:20 UTC', content)
            self.assertNotIn('OnUnit', content)
            self.assertNotIn('OnBoot', content)
            self.assertIn('--no-block', run.call_args.args)
            worker.arm(None)
            self.assertFalse(worker.UNIT.exists())

    def test_concurrent_request_wake_is_not_consumed_by_earlier_snapshot(self):
        worker.MARKER.write_text('1')
        def execute(*args, **kwargs):
            if args[0] == 'docker':
                self.assertTrue(worker.CLAIM.exists())
                worker.MARKER.write_text('new request')
                return types.SimpleNamespace(stdout='{"next":null}')
        with patch.object(worker, 'run', side_effect=execute): worker.main()
        self.assertEqual(worker.MARKER.read_text(), 'new request')
        self.assertFalse(worker.CLAIM.exists())

    def test_failed_activation_retries_only_its_interrupted_work(self):
        worker.MARKER.write_text('1')
        with patch.object(worker, 'run', side_effect=RuntimeError('interrupted')), patch.object(worker, 'arm') as arm:
            with self.assertRaises(RuntimeError): worker.main()
            self.assertIsInstance(arm.call_args.args[0], int)
        self.assertFalse(worker.MARKER.exists())
        self.assertTrue(worker.CLAIM.exists())

    def test_supervisor_failure_cannot_schedule_indefinite_idle_work(self):
        worker.FAILURE.write_text('1')
        with patch.object(worker, 'run', side_effect=RuntimeError('unavailable')), patch.object(worker, 'arm') as arm:
            with self.assertRaises(RuntimeError): worker.main()
            arm.assert_called_once_with(None)

    def test_deadline_is_data_never_a_shell_command(self):
        for value in [True, '$(touch /tmp/unwanted)', -1]:
            with self.assertRaises(ValueError): worker.arm(value)
        self.assertFalse(worker.UNIT.exists())
