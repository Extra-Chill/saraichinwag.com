#!/usr/bin/env python3
"""Execute the Discord reporter with fake curl; never contact Discord."""
import json
import os
from pathlib import Path
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
WEBHOOK = 'https://example.invalid/api/webhooks/test/secret'
RUN_URL = 'https://github.com/Extra-Chill/saraichinwag.com/actions/runs/13'
DEPLOYED = dict(id='sarai-site', status='deployed', local_version='1.0.2',
                remote_version='1.0.2', previous_version=None, changes=[])
PLANNED = dict(id='sarai-site', status='planned', local_version='1.0.2', remote_version='1.0.1')
REPORT_PREFIX = 'wp-coding-agents 3.7.17 → 3.7.18'
COMPLETED = f'{REPORT_PREFIX} (Roadie 0.85.0)'
NOT_COMPLETED = (
    f'{REPORT_PREFIX}: upgrade started (includes the pinned Roadie release)',
    f'{REPORT_PREFIX}: deferred (sudo grant unavailable; #871)',
    f'{REPORT_PREFIX}: deferred (already running)',
    f'{REPORT_PREFIX}: would upgrade (dry run; includes the pinned Roadie release)',
)


class ReportDiscordTest(unittest.TestCase):
    def run_case(self, outputs=(), selection=None, *, job='success', dry='false',
                 report='', webhook=WEBHOOK, curl_exit=0, homeboy_success=True):
        with tempfile.TemporaryDirectory() as directory:
            tmp = Path(directory)
            curl = tmp / 'curl'
            curl.write_text('''#!/usr/bin/env python3
import json, os, pathlib, sys
args = sys.argv[1:]
with (pathlib.Path(os.environ['RUNNER_TEMP']) / 'requests').open('a') as log:
    print(json.dumps(args), file=log)
if int(os.environ['CURL_EXIT']):
    print('Fake response for ' + args[args.index('--url') + 1])
    print('Fake curl error for ' + args[args.index('--url') + 1], file=sys.stderr)
sys.exit(int(os.environ['CURL_EXIT']))
''')
            curl.chmod(0o755)
            for subdir, batches in (('homeboy-output', outputs),
                                    ('homeboy-select', () if selection is None else (selection,))):
                for i, rows in enumerate(batches):
                    (tmp / subdir).mkdir(exist_ok=True)
                    (tmp / subdir / f'operations-{i}.json').write_text(json.dumps(
                        {'success': homeboy_success, 'data': {'results': rows}}))
            env = dict(os.environ, PATH=f'{tmp}:{os.environ["PATH"]}', RUNNER_TEMP=str(tmp),
                       JOB_STATUS=job, DRY_RUN=dry, CODING_AGENTS_REPORT=report, RUN_URL=RUN_URL,
                       DISCORD_DEPLOY_WEBHOOK=webhook, CURL_EXIT=str(curl_exit))
            result = subprocess.run(['bash', 'deploy/report-discord.sh'], cwd=ROOT, env=env,
                                    capture_output=True, text=True, timeout=10)
            self.assertEqual(result.returncode, 0, result.stderr)
            self.assertNotIn(WEBHOOK, result.stdout + result.stderr)
            requests = tmp / 'requests'
            if not requests.exists():
                return result, None
            request, = requests.read_text().splitlines()
            args = json.loads(request)
            self.assertEqual(args[args.index('--url') + 1], WEBHOOK)
            self.assertGreater(float(args[args.index('--max-time') + 1]), 0)
            self.assertEqual(args[args.index('--header') + 1], 'Content-Type: application/json')
            payload = json.loads(args[args.index('--data-binary') + 1])
            self.assertEqual(payload['allowed_mentions'], {'parse': []})
            embed, = payload['embeds']
            self.assertEqual(embed['url'], RUN_URL)
            self.assertEqual(embed['title'], ('Deploy failed - saraichinwag.com' if job == 'failure'
                                              else 'Deployed to saraichinwag.com'))
            self.assertEqual(embed['color'], 0xE74C3C if job == 'failure' else 0x2ECC71)
            return result, embed['description']

    def assert_silent(self, **kwargs):
        result, description = self.run_case(**kwargs)
        self.assertIsNone(description)
        self.assertEqual(result.stdout + result.stderr, '')

    def test_deployed_versions_and_toolchain_order(self):
        updated = dict(DEPLOYED, id='updated-plugin', previous_version='1.0.0')
        first_install = dict(DEPLOYED, id='new-plugin')
        unchanged = dict(DEPLOYED, id='same-version', previous_version='1.0.2')
        _, description = self.run_case(
            outputs=[[DEPLOYED, updated], [first_install, unchanged]],
            selection=[PLANNED, dict(PLANNED, id='updated-plugin', remote_version='0.9.0')],
            report=COMPLETED)
        self.assertEqual(description, '\n'.join([
            '- sarai-site 1.0.1 → 1.0.2', '- updated-plugin 1.0.0 → 1.0.2',
            '- new-plugin → 1.0.2', '- same-version → 1.0.2', COMPLETED,
        ]))

    def test_completed_toolchain_only(self):
        for report in (COMPLETED, f'{COMPLETED[:-1]}, Homeboy 0.479.3, Homeboy pending 0.482.7)'):
            with self.subTest(report=report):
                _, description = self.run_case(report=report)
                self.assertEqual(description, report)

    def test_failure_includes_partial_deploy_errors_and_report(self):
        error = dict(id='broken-plugin', status='failed', error='Could not copy "plugin" @everyone\nTry again.')
        report = f'{REPORT_PREFIX}: status failed: ssh timed out'
        _, description = self.run_case(outputs=[[DEPLOYED, error]], selection=[PLANNED],
                                       job='failure', report=report, homeboy_success=False)
        self.assertEqual(description, f'- sarai-site 1.0.1 → 1.0.2\n- broken-plugin: {error["error"]}\n{report}')

    def test_failure_without_results(self):
        _, description = self.run_case(job='failure', dry='')
        self.assertEqual(description, 'See the workflow run for details.')
        for report in (*NOT_COMPLETED, COMPLETED):
            with self.subTest(report=report):
                _, description = self.run_case(job='failure', report=report)
                self.assertEqual(description, report)

    def test_noop_is_silent(self):
        self.assert_silent()
        self.assert_silent(outputs=[[PLANNED, dict(PLANNED, status='current')]], selection=[PLANNED])

    def test_dry_run_and_cancelled_job_are_silent(self):
        for job, dry in (('success', 'true'), ('failure', 'true'), ('cancelled', 'false')):
            with self.subTest(job=job, dry=dry):
                self.assert_silent(outputs=[[DEPLOYED]], report=COMPLETED, job=job, dry=dry)

    def test_incomplete_toolchain_reports_do_not_count_as_deploys(self):
        for report in NOT_COMPLETED:
            with self.subTest(report=report):
                self.assert_silent(report=report)
                _, description = self.run_case(outputs=[[DEPLOYED]], report=report)
                self.assertEqual(description, '- sarai-site → 1.0.2')

    def test_missing_webhook_logs_once_without_posting(self):
        result, description = self.run_case(job='failure', webhook='')
        self.assertIsNone(description)
        self.assertEqual(result.stdout.splitlines(), ['Discord deploy webhook is not configured.'])
        self.assertEqual(result.stderr, '')

    def test_description_is_bounded(self):
        error = dict(id='x', status='failed', error='🧪' * 5000)
        _, description = self.run_case(outputs=[[error]], job='failure')
        self.assertEqual(description, '- x: ' + '🧪' * 2045)
        self.assertLessEqual(len(description.encode('utf-16-le')) // 2, 4096)

    def test_curl_failure_only_warns(self):
        result, description = self.run_case(outputs=[[DEPLOYED]], curl_exit=22)
        self.assertIsNotNone(description)
        self.assertEqual(result.stdout.splitlines(), ['::warning::Could not send the Discord deploy notification.'])
        self.assertEqual(result.stderr, '')


if __name__ == '__main__':
    unittest.main()
