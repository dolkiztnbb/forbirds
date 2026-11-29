ALTER TABLE users ADD COLUMN dm_enabled INTEGER NOT NULL DEFAULT 1 CHECK (dm_enabled IN (0,1));
CREATE TABLE dm_conversations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_low INTEGER NOT NULL REFERENCES users(id),
    user_high INTEGER NOT NULL REFERENCES users(id),
    created_by INTEGER NOT NULL REFERENCES users(id),
    created_at INTEGER NOT NULL,
    CHECK (user_low < user_high),
    UNIQUE(user_low,user_high)
);
CREATE TABLE dm_members (
    conversation_id INTEGER NOT NULL REFERENCES dm_conversations(id) ON DELETE CASCADE,
    user_id INTEGER NOT NULL REFERENCES users(id),
    read_up_to INTEGER NOT NULL DEFAULT 0,
    archived INTEGER NOT NULL DEFAULT 0 CHECK (archived IN (0,1)),
    PRIMARY KEY(conversation_id,user_id)
);
CREATE INDEX dm_members_user ON dm_members(user_id,archived,conversation_id);
CREATE TABLE dm_messages (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    conversation_id INTEGER NOT NULL REFERENCES dm_conversations(id) ON DELETE CASCADE,
    sender_id INTEGER NOT NULL REFERENCES users(id),
    body TEXT NOT NULL,
    client_nonce TEXT NOT NULL DEFAULT '',
    created_at INTEGER NOT NULL
);
CREATE UNIQUE INDEX dm_messages_retry ON dm_messages(sender_id,client_nonce) WHERE client_nonce != '';
CREATE INDEX dm_messages_conversation ON dm_messages(conversation_id,id);
CREATE INDEX dm_messages_sender ON dm_messages(sender_id,created_at);
CREATE TABLE user_blocks (
    user_id INTEGER NOT NULL REFERENCES users(id),
    blocked_id INTEGER NOT NULL REFERENCES users(id),
    created_at INTEGER NOT NULL,
    CHECK (user_id != blocked_id),
    PRIMARY KEY(user_id,blocked_id)
);
CREATE TABLE reports (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    reporter_id INTEGER NOT NULL REFERENCES users(id),
    target_type TEXT NOT NULL CHECK (target_type IN ('post','user','message')),
    target_id INTEGER NOT NULL,
    category TEXT NOT NULL CHECK (category IN ('spam','abuse','threats','illegal','privacy','other')),
    description TEXT NOT NULL,
    snapshot TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'open' CHECK (status IN ('open','in_progress','resolved','dismissed')),
    assignee_id INTEGER REFERENCES users(id),
    public_note TEXT NOT NULL DEFAULT '',
    version INTEGER NOT NULL DEFAULT 1,
    created_at INTEGER NOT NULL,
    updated_at INTEGER NOT NULL
);
CREATE UNIQUE INDEX reports_active_duplicate ON reports(reporter_id,target_type,target_id) WHERE status IN ('open','in_progress');
CREATE INDEX reports_queue ON reports(status,updated_at,id);
CREATE INDEX reports_reporter ON reports(reporter_id,id);
CREATE TABLE report_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    report_id INTEGER NOT NULL REFERENCES reports(id) ON DELETE CASCADE,
    actor_id INTEGER NOT NULL REFERENCES users(id),
    status TEXT NOT NULL,
    note TEXT NOT NULL DEFAULT '',
    staff_note TEXT NOT NULL DEFAULT '',
    created_at INTEGER NOT NULL
);
