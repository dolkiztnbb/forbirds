"""Legacy reader assets are reproducible and restricted to the old CSS/HTML path."""
import importlib.util
from pathlib import Path
import re
import unittest

ROOT = Path(__file__).resolve().parents[1]


class OldAssetsTests(unittest.TestCase):
    def test_gif_strips_match_generator(self):
        spec = importlib.util.spec_from_file_location('gradients', ROOT / 'scripts/legacy-gradients.py')
        generator = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(generator)
        for name, args in generator.GRADIENTS.items():
            with self.subTest(name=name):
                self.assertEqual((generator.ROOT / (name + '.gif')).read_bytes(), generator.gradient(*args))

    def test_reader_has_no_modern_client_dependencies(self):
        css = (ROOT / 'public/old.css').read_text()
        css = re.sub(r'/\*.*?\*/', '', css, flags=re.S)
        self.assertNotRegex(css, r'\b(?:flex|grid|var|calc|expression|linear-gradient)\b|@(?:import|media)|::|\[[^]]+\]')
        assets = re.findall(r'url\([\'"]?([^\)\'\"]+)', css)
        self.assertEqual(len(assets), 5)
        for asset in assets:
            self.assertTrue(asset.startswith('/static/old/'))
            self.assertTrue((ROOT / 'public' / asset.lstrip('/')).is_file())
        php = (ROOT / 'src/OldSite.php').read_text()
        self.assertNotRegex(php, r'<(?:script|iframe|video|audio|object|header|nav|section)\b')
        self.assertIn('HTML 4.01 Transitional', php)
        self.assertIn("$_SERVER['HTTP_X_FORBIRDS_PUBLIC_VIEW'] = '1'", php)
        self.assertIn("$this->api->dispatch('GET', $path)", php)
        self.assertNotIn('AuthSession::start', php)
        # Keep the dynamic route out of the static-file allowlist, which would bypass rendering.
        self.assertNotIn("'/old.html'", (ROOT / 'src/StaticFiles.php').read_text())
        self.assertIn("'/old.html'", (ROOT / 'public/index.php').read_text())
