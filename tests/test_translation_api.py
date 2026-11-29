"""Real PHP -> local fake LibreTranslate, with no external translation service needed."""
import concurrent.futures
import http.server
import json
import os
import subprocess
import threading
import unittest
import test_api as base


class Translator(http.server.BaseHTTPRequestHandler):
    calls = []
    mode = 'ok'
    gate = None

    def log_message(self, *args):
        pass

    def do_POST(self):
        payload = json.loads(self.rfile.read(int(self.headers['Content-Length'])))
        self.calls.append((self.path, payload, dict(self.headers)))
        if self.gate is not None:
            self.gate[0].set()
            self.gate[1].wait(8)
        modes = {
            'ok': (200, json.dumps({'translatedText': 'Translated: ' + payload['q']}, ensure_ascii=False).encode()),
            'html': (200, b'<html>provider secret diagnostic</html>'),
            'empty': (200, b'{"translatedText":""}'),
            'array': (200, b'{"translatedText":[]}'),
            'large': (200, b'x' * 262145),
            'error': (503, b'{"error":"provider secret diagnostic"}'),
            'redirect': (302, b''),
        }
        status, body = modes[self.mode]
        self.send_response(status)
        self.send_header('Content-Type', 'application/json')
        self.send_header('Content-Length', str(len(body)))
        if self.mode == 'redirect': self.send_header('Location', '/must-not-follow')
        self.end_headers()
        try:
            self.wfile.write(body)
        except (BrokenPipeError, ConnectionResetError):
            pass


class TranslationApiTests(unittest.TestCase):
    cleanup = classmethod(base.ApiTests.cleanup.__func__)
    setUp = base.ApiTests.setUp
    ok = base.ApiTests.ok
    topic = base.ApiTests.topic
    moderate = base.ApiTests.moderate

    @classmethod
    def setUpClass(cls):
        server = http.server.ThreadingHTTPServer(('127.0.0.1', 0), Translator)
        cls.addClassCleanup(server.server_close)
        cls.addClassCleanup(server.shutdown)
        threading.Thread(target=server.serve_forever, daemon=True).start()
        cls.translate_url = f'http://127.0.0.1:{server.server_port}'
        cls.translate_key = 'test-only-private-key'
        base.ApiTests.setUpClass.__func__(cls)

    def setUp(self):
        Translator.calls.clear()
        Translator.mode = 'ok'
        Translator.gate = None
        base.ApiTests.setUp(self)

    def translate(self, client, post, target='en'):
        return client.get(f'/api/posts/{post}/translation?target={target}')

    def test_payload_targets_privacy_and_no_store(self):
        topic = self.topic(body='Привет! >>123 <script>alert(1)</script>')
        for target in ['en', 'ru']:
            response = self.translate(self.guest, topic['post_id'], target)
            result = self.ok(response)
            self.assertEqual(result['text'], 'Translated: Привет! >>123 <script>alert(1)</script>')
            self.assertEqual(result['target'], target)
            self.assertEqual(result['post_id'], topic['post_id'])
            self.assertIn('no-store', response[2]['Cache-Control'])
            self.assertIsNone(response[2].get('ETag'))
        path, payload, headers = Translator.calls[0]
        self.assertEqual(path, '/translate')
        self.assertEqual(payload, {'q': 'Привет! >>123 <script>alert(1)</script>', 'source': 'auto', 'target': 'en', 'format': 'text', 'api_key': self.translate_key})
        self.assertFalse(any(key.lower() in ['cookie', 'authorization', 'x-csrf-token', 'x-forbirds-fingerprint'] for key in headers))
        self.assertEqual(self.ok(self.guest.get(f'/api/posts/{topic["post_id"]}'))['body'], payload['q'])

    def test_permissions_and_public_presentation_before_upstream(self):
        pending = self.topic(self.normal)
        pid = pending['post_id']
        self.ok(self.translate(self.guest, pid), 404)
        self.ok(self.translate(self.trusted, pid), 404)
        self.ok(self.admin.request('GET', f'/api/posts/{pid}/translation?target=en', headers={'X-ForBirds-Public-View': '1'}), 404)
        self.assertEqual(Translator.calls, [])
        self.ok(self.translate(self.normal, pid))
        self.ok(self.translate(self.mod, pid))
        self.moderate(pid)
        reply = self.ok(self.admin.post(f'/api/threads/{pending["thread_id"]}/replies', {'body': 'Reply'}), 201)
        self.ok(self.mod.post(f'/api/posts/{pid}/restrict', {'action': 'hide', 'reason': 'translation visibility test'}))
        count = len(Translator.calls)
        self.ok(self.translate(self.guest, reply['post_id']), 404)
        self.ok(self.translate(self.normal, pid), 404)
        self.assertEqual(len(Translator.calls), count)
        self.ok(self.translate(self.admin, reply['post_id']))
        self.ok(self.mod.post(f'/api/posts/{pid}/restrict', {'action': 'unhide', 'reason': 'translation visibility test'}))
        rid = reply['post_id']
        self.ok(self.mod.post(f'/api/posts/{rid}/restrict', {'action': 'block', 'reason': 'translation visibility test'}))
        count = len(Translator.calls)
        self.ok(self.translate(self.guest, rid), 404)
        self.ok(self.mod.post(f'/api/posts/{rid}/restrict', {'action': 'unblock', 'reason': 'translation visibility test'}))
        for action in ['reject', 'delete']:
            self.moderate(rid, action)
            self.ok(self.translate(self.guest, rid), 404)
        self.assertEqual(len(Translator.calls), count)

    def test_cached_translation_shared_between_viewers_and_provider_outage(self):
        topic = self.topic(body='Persistent cache test')
        pid = topic['post_id']
        first = self.ok(self.translate(self.guest, pid))
        Translator.mode = 'error'
        self.assertEqual(self.ok(self.translate(self.normal, pid)), first)
        self.assertEqual(self.ok(self.translate(self.mod, pid)), first)
        self.assertEqual(len(Translator.calls), 1)
        self.ok(self.translate(self.guest, pid, 'ru'), 502)
        Translator.mode = 'ok'
        self.ok(self.translate(self.guest, pid, 'ru'))
        Translator.mode = 'error'
        self.ok(self.translate(self.guest, pid, 'ru'))
        self.assertEqual(len(Translator.calls), 3, 'separate languages, failures are not cached')

    def test_cache_never_bypasses_current_permissions(self):
        root = self.topic()
        reply = self.ok(self.admin.post(f'/api/threads/{root["thread_id"]}/replies', {'body': 'Cached reply'}), 201)
        rid = reply['post_id']
        self.ok(self.translate(self.guest, rid))
        self.ok(self.mod.post(f'/api/posts/{rid}/restrict', {'action': 'hide', 'reason': 'cache permission test'}))
        self.ok(self.translate(self.guest, rid), 404)
        self.ok(self.admin.request('GET', f'/api/posts/{rid}/translation?target=en', headers={'X-ForBirds-Public-View': '1'}), 404)
        self.ok(self.translate(self.admin, rid))
        self.ok(self.mod.post(f'/api/posts/{rid}/restrict', {'action': 'unhide', 'reason': 'cache permission test'}))
        self.ok(self.mod.post(f'/api/posts/{root["post_id"]}/restrict', {'action': 'block', 'reason': 'cache root permission test'}))
        self.ok(self.translate(self.guest, rid), 404)
        self.ok(self.translate(self.mod, rid))
        self.assertEqual(len(Translator.calls), 1)
        self.ok(self.mod.post(f'/api/posts/{root["post_id"]}/restrict', {'action': 'unblock', 'reason': 'cache root permission test'}))
        self.moderate(rid, 'unapprove')
        self.ok(self.translate(self.guest, rid), 404)
        self.moderate(rid, 'delete')
        self.ok(self.translate(self.guest, rid), 404)
        self.assertEqual(len(Translator.calls), 1)

    def test_concurrent_miss_calls_provider_once(self):
        probe = subprocess.run(self.php + ['-r', "echo extension_loaded('wasm_memory_storage') ? 'wasm' : 'native';"],
                               capture_output=True, text=True, check=True)
        if probe.stdout == 'wasm' or self.env.get('PHP_CLI_SERVER_WORKERS') == '1':
            self.skipTest('Concurrent HTTP workers require native PHP; deterministic lock test runs separately')
        topic = self.topic()
        started, release = threading.Event(), threading.Event()
        Translator.gate = (started, release)
        self.addCleanup(release.set)
        with concurrent.futures.ThreadPoolExecutor(max_workers=1) as pool:
            first = pool.submit(self.translate, self.guest, topic['post_id'])
            try:
                self.assertTrue(started.wait(4), 'first request reached provider')
                response = self.translate(self.normal, topic['post_id'])
                self.assertEqual(self.ok(response, 503)['error']['code'], 'translation_busy')
                self.assertEqual(response[2]['Retry-After'], '2')
            finally:
                release.set()
            expected = self.ok(first.result(timeout=10))
        self.assertEqual(self.ok(self.translate(self.normal, topic['post_id'])), expected)
        self.assertEqual(len(Translator.calls), 1)

    def test_invalid_targets_never_call_provider(self):
        topic = self.topic()
        for suffix in ['', '?target=de', '?target[]=en', '?target=https://example.org', '?target=EN']:
            self.ok(self.guest.get(f'/api/posts/{topic["post_id"]}/translation' + suffix), 422)
        self.assertEqual(Translator.calls, [])

    def test_failures_are_generic_and_redirects_not_followed(self):
        topic = self.topic()
        for mode in ['html', 'empty', 'array', 'large', 'error', 'redirect']:
            Translator.mode = mode
            response = self.translate(self.guest, topic['post_id'])
            self.assertEqual(self.ok(response, 502)['error']['code'], 'translation_unavailable')
            self.assertNotIn('secret', json.dumps(response[1]))
        self.assertEqual(len(Translator.calls), 6)
        self.assertTrue(all(call[0] == '/translate' for call in Translator.calls))

    def test_per_ip_rate_limit(self):
        topic = self.topic()
        for _ in range(10):
            self.ok(self.translate(self.guest, topic['post_id']))
        response = self.translate(self.normal, topic['post_id'])
        self.ok(response, 429)
        self.assertEqual(response[2]['Retry-After'], '60')
        self.assertEqual(len(Translator.calls), 1)

    @unittest.skipUnless(os.environ.get('FORBIRDS_BROWSER') == '1', 'optional browser test')
    def test_browser_translation(self):
        topic = self.topic(body='Привет! <script>window.TRANSLATION_XSS=1</script>')
        reply = self.ok(self.admin.post(f'/api/threads/{topic["thread_id"]}/replies', {'body': 'Reply text'}), 201)
        result = subprocess.run(['node', 'tests/test_translation_browser.cjs'], cwd=base.ROOT,
                                env={**os.environ, 'FORBIRDS_TEST_URL': self.base, 'FORBIRDS_TRANSLATION_FIXTURE': json.dumps({'topic': topic, 'reply': reply})},
                                text=True, capture_output=True, timeout=90)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
