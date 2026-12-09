"""Central settings are validated, honored by server components and safely exposed."""
import json
import os
import re
from pathlib import Path
import shlex
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]


class ForumConfigTests(unittest.TestCase):
    def php(self, code, directory, **extra):
        return subprocess.run(shlex.split(os.environ.get('PHP_BIN', 'php')) + ['-r', code], cwd=ROOT,
            env={**os.environ, 'FORBIRDS_STORAGE': directory, **extra}, capture_output=True, text=True, timeout=30)

    def test_custom_settings_reach_limits_session_and_public_allowlist(self):
        with tempfile.TemporaryDirectory() as directory:
            config = (ROOT / 'config/forum.php').read_text().replace("'ForBirds',", "'Custom <forum>',")
            for old, new in [("'posting_guest_interval' => 45", "'posting_guest_interval' => 73"),
                             ("'posting_user_interval' => 30", "'posting_user_interval' => 41"),
                             ("'session_lifetime' => 7 * 86400", "'session_lifetime' => 7200"),
                             ("'pow_lifetime' => 300", "'pow_lifetime' => 90"),
                             ("'dm_body_max' => 8000", "'dm_body_max' => 900"),
                             ("'write' => [120, 60]", "'write' => [1, 60]")]:
                config = config.replace(old, new)
            path = Path(directory) / 'settings.php'
            path.write_text(config)
            result = self.php(r'''
                require 'src/bootstrap.php';
                $c = require getenv('CUSTOM_CONFIG');
                mkdir($c['storage'].'/sessions'); file_put_contents($c['storage'].'/app.key', str_repeat('a',64));
                \ForBirds\AuthSession::start($c);
                $cookie = session_get_cookie_params();
                $db = \ForBirds\Database::connect($c['database']); \ForBirds\Database::migrate($db);
                $guest = new \ForBirds\PostingGuard($db, $c, null);
                $user = new \ForBirds\PostingGuard($db, $c, ['id'=>123]);
                $challenge = $guest->issue();
                $api = new \ForBirds\Api($db, $c);
                $settings = (new ReflectionMethod($api, 'publicSettings'))->invoke($api);
                $rate = new ReflectionMethod($api, 'rateLimit'); $rate->invoke($api, 'write');
                try { $rate->invoke($api, 'write'); $denied = false; }
                catch (\ForBirds\ApiError $e) { $denied = $e->status === 429; }
                \ForBirds\AuthSession::login(123, $c['session_lifetime']);
                echo json_encode(['settings'=>$settings, 'cookie'=>$cookie['lifetime'],
                    'expiry'=>$_SESSION['auth_expires_at']-time(), 'guest'=>$guest->status()['interval_seconds'],
                    'user'=>$user->status()['interval_seconds'], 'pow'=>$challenge['expires_at']-time(), 'denied'=>$denied]);
            ''', directory, CUSTOM_CONFIG=str(path))
            self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
            self.assertEqual(result.stderr, '')
            data = json.loads(result.stdout)
            self.assertEqual(data['settings']['forum_name'], 'Custom <forum>')
            self.assertEqual(data['settings']['dm_body_max'], 900)
            for key in ['storage', 'database', 'translate_key', 'translate_url', 'rate_limits', 'updates_enabled']:
                self.assertNotIn(key, data['settings'])
            self.assertEqual(data['guest'], 73)
            self.assertEqual(data['user'], 41)
            self.assertEqual(data['cookie'], 7200)
            self.assertAlmostEqual(data['expiry'], 7200, delta=3)
            self.assertAlmostEqual(data['pow'], 90, delta=3)
            self.assertTrue(data['denied'])

    def test_invalid_environment_settings_fail_closed(self):
        with tempfile.TemporaryDirectory() as directory:
            for key, value in [('FORBIRDS_POW_DIFFICULTY', '0'), ('FORBIRDS_POW_DIFFICULTY', '25'),
                               ('FORBIRDS_LIVE_MAX_STREAMS', '999')]:
                result = self.php("try { require 'config/forum.php'; echo 'accepted'; } catch (RuntimeException $e) { echo 'rejected'; }", directory, **{key: value})
                self.assertEqual(result.stdout, 'rejected', key)

    def test_every_rate_limit_call_has_one_argument_and_a_configured_rule(self):
        scopes = set()
        for path in (ROOT / 'src').glob('*.php'):
            for call in re.finditer(r"\$this->rateLimit\(([^)]*)\)", path.read_text()):
                self.assertRegex(call.group(1), r"^'[-a-z]+'$", str(path) + ': obsolete rateLimit signature')
                scopes.add(call.group(1).strip("'"))
        self.assertIn('reaction', scopes)
        with tempfile.TemporaryDirectory() as directory:
            result = self.php("$c = require 'config/forum.php'; echo json_encode($c['rate_limits']);", directory)
            self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
            rules = json.loads(result.stdout)
            self.assertTrue(scopes <= rules.keys(), 'missing scopes: ' + str(scopes - rules.keys()))
            self.assertEqual(rules['reaction'], [30, 60])

    def test_config_is_not_a_public_route(self):
        with tempfile.TemporaryDirectory() as directory:
            result = self.php(r'''
                require 'src/bootstrap.php';
                echo json_encode([
                    \ForBirds\StaticFiles::serve('GET', '/config/forum.php'),
                    \ForBirds\StaticFiles::serve('GET', '/forum.php'),
                    \ForBirds\StaticFiles::serve('GET', '/src/bootstrap.php')]);
            ''', directory)
            self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
            self.assertEqual(json.loads(result.stdout), [False, False, False])
