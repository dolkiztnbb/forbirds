"""Seven-day server-side expiry without waiting a week or changing the system clock."""
import json
import os
from pathlib import Path
import shlex
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]


class AuthSessionTests(unittest.TestCase):
    def test_cookie_retention_rotation_absolute_expiry_and_legacy_upgrade(self):
        for secure in ['0', '1']:
            with self.subTest(secure=secure), tempfile.TemporaryDirectory() as directory:
                (Path(directory) / 'sessions').mkdir()
                result = subprocess.run(shlex.split(os.environ.get('PHP_BIN', 'php')) + ['-r', r'''
                    require 'src/AuthSession.php';
                    use ForBirds\AuthSession;
                    $config = ['session_lifetime' => 604800, 'storage' => getenv('FORBIRDS_STORAGE'), 'secure_cookie' => getenv('TEST_SECURE') === '1'];
                    AuthSession::start($config);
                    $cookie = session_get_cookie_params();
                    $gc = (int) ini_get('session.gc_maxlifetime');
                    $oldId = session_id(); $oldCsrf = $_SESSION['csrf'];
                    AuthSession::login(123, 604800);
                    $deadline = $_SESSION['auth_expires_at'];
                    $login = [session_id() !== $oldId, $_SESSION['csrf'] !== $oldCsrf, $_SESSION['user_id']];
                    // Activity must not slide the deadline forward.
                    $before = !AuthSession::expire($deadline - 1) && $_SESSION['auth_expires_at'] === $deadline;
                    $_SESSION['privacy_until'] = $deadline + 1000;
                    $authCsrf = $_SESSION['csrf'];
                    $expired = AuthSession::expire($deadline);
                    $cleared = !isset($_SESSION['user_id'], $_SESSION['auth_expires_at'], $_SESSION['privacy_until'])
                        && count($_SESSION) === 1 && $_SESSION['csrf'] !== $authCsrf;
                    // Expired session snapshots in SSE also lose their identity.
                    $_SESSION = ['user_id' => 123, 'auth_expires_at' => $deadline, 'csrf' => $authCsrf];
                    session_write_close();
                    session_start(['read_and_close' => true]);
                    $stream = AuthSession::expire($deadline) && !isset($_SESSION['user_id']);
                    session_start();
                    // Still-existing pre-upgrade sessions receive one fixed deadline.
                    $_SESSION = ['user_id' => 123, 'csrf' => $authCsrf]; session_write_close();
                    AuthSession::start($config);
                    $legacyDeadline = $_SESSION['auth_expires_at']; session_write_close();
                    AuthSession::start($config);
                    $legacy = $_SESSION['user_id'] === 123 && $_SESSION['auth_expires_at'] === $legacyDeadline;
                    // Normal request startup must reject an expired retained session file.
                    $_SESSION['auth_expires_at'] = time() - 1;
                    $expiredId = session_id(); session_write_close();
                    AuthSession::start($config);
                    $startup = !isset($_SESSION['user_id']) && session_id() !== $expiredId;
                    session_write_close();
                    echo json_encode(compact('cookie', 'gc', 'login', 'deadline', 'before', 'expired', 'cleared', 'stream', 'legacy', 'startup'));
                '''], cwd=ROOT, env={**os.environ, 'FORBIRDS_STORAGE': directory, 'TEST_SECURE': secure},
                    capture_output=True, text=True, timeout=30)
                self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
                self.assertEqual(result.stderr, '')
                data = json.loads(result.stdout)
                self.assertEqual(data['cookie']['lifetime'], 604800)
                self.assertEqual(data['gc'], 604800)
                self.assertEqual(data['cookie']['secure'], secure == '1')
                self.assertTrue(data['cookie']['httponly'])
                self.assertEqual(data['cookie']['samesite'], 'Lax')
                self.assertEqual(data['cookie']['path'], '/')
                self.assertEqual(data['login'], [True, True, 123])
                for key in ['before', 'expired', 'cleared', 'stream', 'legacy', 'startup']:
                    self.assertTrue(data[key], key)
