"""Native PHP streaming tests: no polling/page reload and no private text broadcasts."""
import json
import unittest
import test_api as base
import test_live_api as live


class CommunityLiveTests(unittest.TestCase):
    live_enabled = True
    cleanup = classmethod(base.ApiTests.cleanup.__func__)
    setUpClass = classmethod(live.LiveApiTests.setUpClass.__func__)
    setUp = live.LiveApiTests.setUp
    tearDown = live.LiveApiTests.tearDown
    ok = base.ApiTests.ok

    def test_invalidation_on_message_read_and_session_revocation(self):
        first = self.ok(self.normal.post('/api/conversations', {'recipient_id': self.ids['trusted'], 'body': 'private initial secret'}), 201)
        stream = live.EventReader(self.trusted, '/api/community/events')
        self.readers.append(stream)
        kind, initial = stream.next()
        self.assertEqual(kind, 'change')
        self.assertEqual(set(initial), {'version', 'scope'})
        self.ok(self.normal.post('/api/conversations', {'recipient_id': self.ids['trusted'], 'body': 'new private secret'}), 201)
        kind, changed = stream.next()
        self.assertEqual(kind, 'change')
        self.assertNotEqual(initial['version'], changed['version'])
        self.assertNotIn('private', json.dumps(changed))
        self.assertEqual(self.ok(self.trusted.get('/api/community/state'))['unread_count'], 2)
        self.ok(self.admin.post(f'/api/users/{self.ids["trusted"]}/ban', {'enabled': True}))
        kind, data = stream.next()
        self.assertEqual(kind, 'reset')
        # The shared SSE emitter encodes its empty PHP array as JSON [].
        self.assertEqual(data, [])
        self.ok(self.trusted.get('/api/community/state'), 403)
