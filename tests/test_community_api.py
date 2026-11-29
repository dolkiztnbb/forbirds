"""Public directory and private community API boundaries."""
import json
import os
import sqlite3
import subprocess
import unittest
import test_api as base


class CommunityApiTests(unittest.TestCase):
    setUpClass = classmethod(base.ApiTests.setUpClass.__func__)
    cleanup = classmethod(base.ApiTests.cleanup.__func__)
    setUp = base.ApiTests.setUp
    ok = base.ApiTests.ok
    topic = base.ApiTests.topic
    moderate = base.ApiTests.moderate

    def send(self, client=None, recipient=None, body='Private hello <script>bad()</script>'):
        return self.ok((client or self.normal).post('/api/conversations', {'recipient_id': recipient or self.ids['trusted'], 'body': body, 'sender_id': 1, 'status': 'approved'}), 201)

    def report(self, kind, target, client=None, **extra):
        return (client or self.normal).post('/api/reports', {'target_type': kind, 'target_id': target, 'category': 'abuse', 'description': 'Detailed report description', **extra})

    def test_directory_search_sorts_and_public_counts(self):
        pending = self.topic(self.normal, body='Private pending root')
        root = self.topic(self.trusted)
        self.moderate(root['post_id'])
        reply = self.ok(self.normal.post(f'/api/threads/{root["thread_id"]}/replies', {'body': 'Published reply'}), 201)
        self.moderate(reply['post_id'])
        self.topic(self.normal)
        data = self.ok(self.guest.get('/api/users?sort=posts'))
        normal = next(u for u in data['items'] if u['id'] == self.ids['normal'])
        self.assertEqual(normal['post_count'], 1)
        self.assertNotIn('password_hash', json.dumps(data))
        self.assertNotIn('auto_approve', normal)
        self.assertNotIn('dm_enabled', normal)
        self.assertEqual(len(self.ok(self.guest.get('/api/users?q=NoRmAl'))['items']), 1)
        self.assertEqual(self.ok(self.guest.get('/api/users?q=%25'))['items'], [])
        self.ok(self.guest.get('/api/users?sort=invalid'), 422)
        self.ok(self.guest.get('/api/users?q[]=abc'), 422)
        page = self.ok(self.guest.get('/api/users?sort=name&limit=1'))
        self.assertTrue(page['has_more'])
        self.assertEqual(len(page['items']), 1)
        self.ok(self.mod.post(f'/api/posts/{root["post_id"]}/restrict', {'action': 'hide', 'reason': 'Directory privacy'}))
        data = self.ok(self.admin.get('/api/users?sort=posts&q=normal'))
        self.assertEqual(data['items'][0]['post_count'], 0, 'even staff directory excludes hidden root descendants')

    def test_private_messages_membership_no_staff_bypass_and_no_premoderation(self):
        data = self.send(); cid = data['conversation_id']; mid = data['message']['id']
        self.assertEqual(data['message']['sender_id'], self.ids['normal'])
        result = self.ok(self.trusted.get(f'/api/conversations/{cid}'))
        self.assertEqual(result['items'][0]['body'], data['message']['body'])
        self.assertNotIn('status', result['items'][0])
        for client in [self.admin, self.mod]:
            self.ok(client.get(f'/api/conversations/{cid}'), 404)
            self.ok(client.post(f'/api/conversations/{cid}/messages', {'body': 'Intrusion'}), 404)
            self.ok(client.post(f'/api/conversations/{cid}/read', {'message_id': mid}), 404)
            self.ok(client.post(f'/api/conversations/{cid}/archive', {'archived': True}), 404)
        for path in ['/api/conversations', f'/api/conversations/{cid}', '/api/community/state', '/api/me/blocks']:
            self.ok(self.guest.get(path), 401)
            self.ok(self.normal.request('GET', path, headers={'X-ForBirds-Public-View': '1'}), 401)
        self.ok(self.normal.request('POST', f'/api/conversations/{cid}/messages', data={'body': 'No CSRF'}, headers={'X-CSRF-Token': 'bad'}), 403)
        self.assertEqual(self.ok(self.mod.get('/api/moderation/queue'))['items'], [])
        self.assertEqual(self.ok(self.guest.get('/api/users?q=normal'))['items'][0]['post_count'], 0)

    def test_unread_read_receipts_archive_and_pair_uniqueness(self):
        first = self.send(); cid = first['conversation_id']; mid = first['message']['id']
        self.assertEqual(self.ok(self.trusted.get('/api/community/state'))['unread_count'], 1)
        self.ok(self.trusted.get(f'/api/conversations/{cid}'))
        self.assertEqual(self.ok(self.trusted.get('/api/community/state'))['unread_count'], 1, 'GET never marks read')
        self.ok(self.trusted.post(f'/api/conversations/{cid}/read', {'message_id': mid}))
        self.assertEqual(self.ok(self.trusted.get('/api/community/state'))['unread_count'], 0)
        self.assertEqual(self.ok(self.normal.get(f'/api/conversations/{cid}'))['peer_read_up_to'], mid)
        self.ok(self.trusted.post(f'/api/conversations/{cid}/archive', {'archived': True}))
        self.assertEqual(self.ok(self.trusted.get('/api/conversations'))['items'], [])
        self.assertEqual(len(self.ok(self.normal.get('/api/conversations'))['items']), 1)
        self.assertEqual(len(self.ok(self.trusted.get('/api/conversations?archived=1'))['items']), 1)
        response = self.ok(self.trusted.post('/api/conversations', {'recipient_id': self.ids['normal'], 'body': 'Reply immediately'}), 201)
        self.assertEqual(response['conversation_id'], cid)
        self.assertEqual(len(self.ok(self.trusted.get('/api/conversations'))['items']), 1)
        self.ok(self.trusted.post(f'/api/conversations/{cid}/read', {'message_id': mid}))
        self.assertGreaterEqual(self.ok(self.normal.get(f'/api/conversations/{cid}'))['peer_read_up_to'], mid)
        self.ok(self.normal.post(f'/api/conversations/{cid}/read', {'message_id': 999999}), 404)

    def test_message_retry_key_deduplicates_lost_responses(self):
        payload = {'recipient_id': self.ids['trusted'], 'body': 'Retry this exact message', 'client_nonce': 'test_retry_key_00001'}
        first = self.ok(self.normal.post('/api/conversations', payload), 201)
        retry = self.ok(self.normal.post('/api/conversations', payload), 201)
        self.assertEqual(first['message']['id'], retry['message']['id'])
        self.assertEqual(len(self.ok(self.trusted.get(f'/api/conversations/{first["conversation_id"]}'))['items']), 1)
        self.ok(self.normal.post('/api/conversations', {**payload, 'body': 'Different body'}), 409)
        self.ok(self.normal.post('/api/conversations', {**payload, 'recipient_id': self.ids['moderator']}), 409)
        self.ok(self.normal.post('/api/conversations', {**payload, 'client_nonce': '../bad'}), 422)

    def test_blocks_settings_bans_and_rate_limits(self):
        self.send()
        self.ok(self.trusted.post(f'/api/me/blocks/{self.ids["normal"]}', {'blocked': True}))
        self.ok(self.normal.post('/api/conversations', {'recipient_id': self.ids['trusted'], 'body': 'blocked'}), 403)
        self.ok(self.trusted.post('/api/conversations', {'recipient_id': self.ids['normal'], 'body': 'also blocked'}), 403)
        self.assertEqual(self.ok(self.normal.get('/api/me/blocks'))['items'], [])
        self.ok(self.trusted.post(f'/api/me/blocks/{self.ids["normal"]}', {'blocked': False}))
        self.ok(self.trusted.post('/api/me/messages/settings', {'enabled': False}))
        self.ok(self.normal.post('/api/conversations', {'recipient_id': self.ids['trusted'], 'body': 'disabled'}), 403)
        self.ok(self.trusted.post('/api/me/messages/settings', {'enabled': True}))
        for i in range(9): self.send(body=f'Message {i}')
        self.ok(self.normal.post('/api/conversations', {'recipient_id': self.ids['trusted'], 'body': 'over quota'}), 429)
        self.ok(self.admin.post(f'/api/users/{self.ids["trusted"]}/ban', {'enabled': True}))
        self.ok(self.trusted.get('/api/conversations'), 403)

    def test_message_history_cursor_is_bounded_and_read_marker_cannot_cross_dialogs(self):
        sent = self.send(); cid = sent['conversation_id']
        with sqlite3.connect(self.storage / 'forum.sqlite') as db:
            db.executemany('INSERT INTO dm_messages(conversation_id,sender_id,body,created_at) VALUES (?,?,?,1)',
                [(cid, self.ids['normal'], f'History {i}') for i in range(35)])
        db.close()
        newest = self.ok(self.trusted.get(f'/api/conversations/{cid}'))
        self.assertEqual(len(newest['items']), 30)
        self.assertTrue(newest['has_more'])
        older = self.ok(self.trusted.get(f'/api/conversations/{cid}?before={newest["before"]}'))
        self.assertEqual(len(older['items']), 6)
        self.assertFalse(older['has_more'])
        ids = [m['id'] for m in older['items'] + newest['items']]
        self.assertEqual(ids, sorted(set(ids)))
        other = self.send(self.mod, self.ids['normal'])
        self.ok(self.trusted.post(f'/api/conversations/{cid}/read', {'message_id': other['message']['id']}), 404)
        self.ok(self.trusted.get(f'/api/conversations/{other["conversation_id"]}'), 404)
        snapshot = self.ok(self.trusted.get('/api/community/state'))
        self.assertNotIn('History', json.dumps(snapshot))
        self.assertNotIn('body', snapshot)

    def test_report_quota_and_validation(self):
        targets = [self.topic() for _ in range(6)]
        self.ok(self.normal.post('/api/reports', {'target_type': 'post', 'target_id': targets[0]['post_id'], 'category': 'wrong', 'description': 'Details here'}), 422)
        for target in targets[:5]: self.ok(self.report('post', target['post_id']), 201)
        self.ok(self.report('post', targets[5]['post_id']), 429)
        self.ok(self.normal.post('/api/conversations', {'recipient_id': self.ids['normal'], 'body': 'Self message'}), 422)
        self.ok(self.normal.post('/api/conversations', {'recipient_id': self.ids['trusted'], 'body': ''}), 422)
        self.ok(self.normal.post('/api/conversations', {'recipient_id': self.ids['trusted'], 'body': 'x'*8001}), 422)

    def test_reports_consent_immutable_evidence_and_private_staff_notes(self):
        sent = self.send(); cid = sent['conversation_id']; mid = sent['message']['id']
        self.ok(self.report('message', mid, self.mod, share_message=True), 404)
        self.ok(self.report('message', mid, self.trusted), 422)
        created = self.ok(self.report('message', mid, self.trusted, share_message=True), 201)
        rid = created['id']
        self.ok(self.report('message', mid, self.trusted, share_message=True), 409)
        self.ok(self.normal.get(f'/api/reports/{rid}'), 404)
        self.ok(self.normal.get('/api/moderation/reports'), 403)
        detail = self.ok(self.mod.get(f'/api/reports/{rid}'))
        self.assertEqual(detail['snapshot']['body'], sent['message']['body'])
        self.assertNotIn('conversation_id', detail['snapshot'])
        self.ok(self.mod.get(f'/api/conversations/{cid}'), 404)
        updated = self.ok(self.mod.post(f'/api/moderation/reports/{rid}', {'version': detail['version'], 'status': 'in_progress', 'assignment': 'me', 'staff_note': 'Private investigation note'}))
        self.assertEqual(updated['assignee_id'], self.ids['moderator'])
        own = self.ok(self.trusted.get(f'/api/reports/{rid}'))
        self.assertNotIn('Private investigation', json.dumps(own))
        self.assertNotIn('staff_note', json.dumps(own))
        self.ok(self.mod.post(f'/api/moderation/reports/{rid}', {'version': 1, 'status': 'dismissed', 'note': 'Stale change'}), 409)
        self.ok(self.mod.post(f'/api/moderation/reports/{rid}', {'version': 2, 'status': 'resolved'}), 422)
        self.ok(self.mod.post(f'/api/moderation/reports/{rid}', {'version': 2, 'status': 'resolved', 'note': 'Reviewed and action taken'}))
        self.assertEqual(self.ok(self.trusted.get('/api/me/reports?status=resolved'))['items'][0]['id'], rid)
        self.assertEqual(self.ok(self.mod.get('/api/moderation/reports'))['items'], [])
        self.assertEqual(len(self.ok(self.trusted.get(f'/api/reports/{rid}'))['events']), 3)
        self.assertEqual(len(self.ok(self.trusted.get(f'/api/conversations/{cid}'))['items']), 1, 'report resolution does not moderate private messages')

    def test_post_profile_reports_and_invisible_target(self):
        root = self.topic()
        rid = self.ok(self.report('post', root['post_id']), 201)['id']
        pending = self.topic(self.trusted)
        self.ok(self.report('post', pending['post_id']), 404)
        self.ok(self.report('user', self.ids['trusted']), 201)
        self.ok(self.guest.post('/api/reports', {'target_type': 'post', 'target_id': root['post_id'], 'category': 'spam', 'description': 'Guest report'}), 401)
        self.ok(self.mod.post(f'/api/posts/{root["post_id"]}/restrict', {'action': 'hide', 'reason': 'Hide reported evidence'}))
        self.assertEqual(self.ok(self.mod.get(f'/api/reports/{rid}'))['snapshot']['body'], 'Начальное сообщение')
        self.ok(self.normal.request('GET', f'/api/reports/{rid}', headers={'X-ForBirds-Public-View': '1'}), 401)
        for suffix in ['?status=bad', '?status[]=open']:
            self.ok(self.mod.get('/api/moderation/reports' + suffix), 422)

    @unittest.skipUnless(os.environ.get('FORBIRDS_BROWSER') == '1', 'optional browser test')
    def test_browser_community(self):
        root = self.topic()
        result = subprocess.run(['node', 'tests/test_community_browser.cjs'], cwd=base.ROOT,
            env={**os.environ, 'FORBIRDS_TEST_URL': self.base, 'FORBIRDS_TEST_PASSWORD': base.PASSWORD,
                 'FORBIRDS_COMMUNITY_FIXTURE': json.dumps({'normal': self.ids['normal'], 'trusted': self.ids['trusted'], 'root': root})},
            text=True, capture_output=True, timeout=100)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
