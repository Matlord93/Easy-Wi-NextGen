"""Exercise installer migration output and failure handling with a fake console."""

import os
from pathlib import Path
import select
import subprocess
import tempfile
import time
import unittest


INSTALLER = Path(__file__).resolve().parents[1] / 'easywi-installer-menu-linux.sh'
FUNCTIONS = INSTALLER.read_text().split('\nparse_cli_args "$@"\n', 1)[0]


class PanelMigrationProgressTest(unittest.TestCase):
    def setUp(self):
        scratch = tempfile.TemporaryDirectory()
        self.addCleanup(scratch.cleanup)
        self.root = Path(scratch.name)
        self.log = self.root / 'install.log'
        self.commands = self.root / 'commands.log'
        self.continue_file = self.root / 'continue'
        self.console = self.root / 'core/bin/console'
        self.console.parent.mkdir(parents=True)
        self.console.write_text('''
printf '%s\n' "$*" >>"$TEST_COMMANDS"
case "$1" in
  doctrine:migrations:migrate)
    printf 'Migrating version 20261211000000\n'
    while [[ ! -e "$TEST_CONTINUE_FILE" ]]; do sleep 0.02; done
    printf 'Migration diagnostic\n' >&2
    exit "$TEST_MIGRATION_STATUS"
    ;;
esac
''')

    def arguments(self, action):
        script = self.root / 'test.sh'
        script.write_text(FUNCTIONS + '\n' + action + '\n')
        return ['bash', str(script), str(self.console)]

    def environment(self, status='0'):
        return {
            **os.environ,
            'EASYWI_INSTALLER_LOG_FILE': str(self.log),
            'APP_CORE_UPDATE_RELEASES_DIR': str(self.root / 'releases'),
            'APP_CORE_UPDATE_LOCK_FILE': str(self.root / 'tmp/update.lock'),
            'TEST_COMMANDS': str(self.commands),
            'TEST_CONTINUE_FILE': str(self.continue_file),
            'TEST_MIGRATION_STATUS': status,
        }

    def test_streams_before_the_migration_finishes_and_reports_all_phases(self):
        with subprocess.Popen(
            self.arguments('run_panel_migrations bash "$1"'),
            stderr=subprocess.PIPE,
            env=self.environment(),
        ) as process:
            seen = b''
            deadline = time.monotonic() + 5
            try:
                while b'Migrating version 20261211000000' not in seen and time.monotonic() < deadline:
                    if select.select([process.stderr], [], [], 0.1)[0]:
                        chunk = os.read(process.stderr.fileno(), 4096)
                        if not chunk:
                            break
                        seen += chunk
            finally:
                self.continue_file.touch()
            try:
                final_output = seen + process.communicate(timeout=5)[1]
            except subprocess.TimeoutExpired:
                process.kill()
                raise

        self.assertIn(b'Migrating version 20261211000000', seen)
        self.assertEqual(process.returncode, 0, final_output)
        self.assertIn(b'Produktionscache', final_output)
        self.assertIn(b'Weboberfl', final_output)
        self.assertIn('Migration diagnostic', self.log.read_text())
        self.assertEqual([line.split()[0] for line in self.commands.read_text().splitlines()], [
            'doctrine:migrations:migrate', 'cache:clear', 'assets:install',
        ])

    def test_failure_retains_the_exit_status_and_stops_before_cache_and_assets(self):
        self.continue_file.touch()
        result = subprocess.run(
            self.arguments('run_panel_migrations bash "$1"'),
            capture_output=True, text=True, timeout=5,
            env=self.environment(status='7'),
        )

        self.assertEqual(result.returncode, 7, result.stderr)
        self.assertIn('Migration diagnostic', result.stderr)
        self.assertIn('Exit-Code 7', result.stderr)
        self.assertEqual(len(self.commands.read_text().splitlines()), 1)

    def test_quiet_period_reports_elapsed_time_and_preserves_partial_lines(self):
        result = subprocess.run(
            self.arguments('''
{ printf 'migration '; sleep 1.2; printf 'finished\nfinal diagnostic'; } |
  stream_panel_setup_output "$SECONDS" 1
'''),
            capture_output=True, text=True, timeout=5,
            env=self.environment(),
        )

        self.assertEqual(result.returncode, 0, result.stderr)
        output = result.stderr.splitlines()
        self.assertIn('Der Schritt läuft seit', output[0])
        self.assertEqual(output[1:], ['migration finished', 'final diagnostic'])


if __name__ == '__main__':
    unittest.main()
