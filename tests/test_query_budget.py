"""Deterministic SQL budgets, not machine-dependent wall-clock assertions."""
import json
import os
from pathlib import Path
import shlex
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]


class QueryBudgetTests(unittest.TestCase):
    def test_feed_and_thread_queries_do_not_grow_per_post(self):
        with tempfile.TemporaryDirectory() as tmp:
            env = {**os.environ, 'FORBIRDS_STORAGE': str(Path(tmp) / 'live')}
            result = subprocess.run(shlex.split(os.environ.get('PHP_BIN', 'php')) +
                                    ['tests/fixtures/query_budget.php'], cwd=ROOT, env=env,
                                    capture_output=True, text=True, timeout=40)
            self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
            data = json.loads(result.stdout)
            self.assertEqual(data['feed_items'], 20)
            self.assertTrue(data['media_same'], 'batch denylist must equal single-file screening')
            self.assertIn('posts_public_bump', ' '.join(data['plans'][0]))
            self.assertIn('posts_public_recent', ' '.join(data['plans'][1]))
            self.assertTrue(data['same'], 'embedded roots must equal separately fetched posts')
            self.assertEqual(data['feed_one'], data['feed_twenty'])
            self.assertLessEqual(data['feed_twenty'], 5)
            self.assertLess(data['feed_twenty'], data['old_feed_twenty'] / 10)
            self.assertEqual(data['thread_one'], data['thread_twenty'])
            self.assertLessEqual(data['thread_twenty'], 8)
            self.assertEqual(data['attachment_queries'], 1)
            self.assertEqual(data['reaction_queries'], 1)
            self.assertEqual(data['live_page'], 3)
            self.assertEqual(data['live_tail'], 20)
            self.assertIn('posts_reply_order', ' '.join(data['plans'][2]))
