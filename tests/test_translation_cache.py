"""Deterministic SQLite cache behavior with a stubbed provider, no model downloads."""
import os
from pathlib import Path
import shlex
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]


class TranslationCacheTests(unittest.TestCase):
    def test_persistence_invalidation_failed_fills_races_and_bounded_rows(self):
        code = r'''
namespace ForBirds;
use PDO;
class ApiError extends \RuntimeException {
    public function __construct(public int $status, public string $errorCode, string $message, public ?int $retryAfter=null) { parent::__construct($message); }
}
class PostTranslation {
    public static int $calls = 0;
    public static bool $fail = false;
    public static $during = null;
    public function __construct(array $config) {}
    public function translate(string $body, string $target): string {
        self::$calls++;
        if (self::$fail) throw new ApiError(502, 'translation_unavailable', 'unavailable');
        if (self::$during) (self::$during)();
        return $target . ':' . $body;
    }
}
require 'src/Database.php';
require 'src/PostTranslationCache.php';
function check(bool $ok, string $message): void { if (!$ok) throw new \RuntimeException($message); }
$storage = getenv('FORBIRDS_STORAGE');
$config = ['storage' => $storage, 'translate_url' => 'http://translator:5000', 'translate_key' => 'first-secret'];
$db = Database::connect($storage . '/forum.sqlite');
$db->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, body TEXT NOT NULL)');
$db->exec(file_get_contents('database/migrations/009_post_translations.sql'));
$db->exec("INSERT INTO posts VALUES (1,'original'),(2,'other'),(3,'racing')");
$post = ['id' => 1, 'body' => 'original'];
$cache = new PostTranslationCache($db, $config);
check($cache->translate($post, 'en') === 'en:original', 'initial translation');
check(PostTranslation::$calls === 1, 'initial provider call');
// Close and reopen SQLite, simulating a later PHP process/request.
unset($cache, $db);
$db = Database::connect($storage . '/forum.sqlite');
$cache = new PostTranslationCache($db, $config);
PostTranslation::$fail = true;
check($cache->translate($post, 'en') === 'en:original', 'persistent hit while provider unavailable');
check(PostTranslation::$calls === 1, 'cache hit never calls provider');
try { $cache->translate($post, 'ru'); throw new \RuntimeException('missing provider failure'); }
catch (ApiError $e) { check($e->status === 502, 'failure propagates'); }
check((int)$db->query('SELECT count(*) FROM post_translations')->fetchColumn() === 1, 'failure is not cached');
PostTranslation::$fail = false;
check($cache->translate($post, 'ru') === 'ru:original', 'separate target');
$db->exec("UPDATE posts SET body='edited' WHERE id=1");
$post['body'] = 'edited';
check($cache->translate($post, 'en') === 'en:edited', 'body hash invalidates');
check($cache->translate($post, 'ru') === 'ru:edited', 'all target languages invalidate');
check((int)$db->query('SELECT count(*) FROM post_translations')->fetchColumn() === 2, 'edits replace old versions');
$before = PostTranslation::$calls;
$config['translate_key'] = 'rotated-secret';
$config['translate_url'] .= '/';
$cache = new PostTranslationCache($db, $config);
check($cache->translate($post, 'en') === 'en:edited' && PostTranslation::$calls === $before, 'key rotation and trailing slash preserve cache');
$config['translate_url'] = 'http://different-translator:5000';
$cache = new PostTranslationCache($db, $config);
$cache->translate($post, 'en');
check(PostTranslation::$calls === $before + 1, 'provider change invalidates');
$cache->translate(['id' => 2, 'body' => 'other'], 'en');
// A post edit during the slow provider call must not poison the latest version.
PostTranslation::$during = fn () => $db->exec("UPDATE posts SET body='changed while translating' WHERE id=3");
try { $cache->translate(['id' => 3, 'body' => 'racing'], 'en'); throw new \RuntimeException('missing source conflict'); }
catch (ApiError $e) { check($e->status === 409 && $e->errorCode === 'translation_source_changed', 'source conflict'); }
check((int)$db->query('SELECT count(*) FROM post_translations WHERE post_id=3')->fetchColumn() === 0, 'stale fill not saved');
PostTranslation::$during = null;
$cache->translate(['id' => 3, 'body' => 'changed while translating'], 'en');
// A held nonblocking lock rejects a duplicate miss without invoking the provider.
$bucket = substr(hash('sha256', '3:ru'), 0, 2);
$held = fopen($storage . '/translation-locks/' . $bucket . '.lock', 'c');
check(flock($held, LOCK_EX | LOCK_NB), 'take test lock');
$before = PostTranslation::$calls;
try { $cache->translate(['id' => 3, 'body' => 'changed while translating'], 'ru'); throw new \RuntimeException('missing busy error'); }
catch (ApiError $e) { check($e->status === 503 && $e->retryAfter === 2, 'duplicate reports busy'); }
check(PostTranslation::$calls === $before, 'busy does not call provider');
fclose($held);
$cache->translate(['id' => 3, 'body' => 'changed while translating'], 'ru');
$db->exec('DELETE FROM posts WHERE id=1');
check((int)$db->query('SELECT count(*) FROM post_translations WHERE post_id=1')->fetchColumn() === 0, 'cascade on physical deletion');
echo "Persistent SQLite translation cache: OK\n";
'''
        with tempfile.TemporaryDirectory(prefix='forbirds-translation-cache-') as storage:
            result = subprocess.run(shlex.split(os.environ.get('PHP_BIN', 'php')) + ['-r', code], cwd=ROOT,
                                    env={**os.environ, 'FORBIRDS_STORAGE': storage}, text=True, capture_output=True, timeout=40)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertIn('Persistent SQLite translation cache: OK', result.stdout)
