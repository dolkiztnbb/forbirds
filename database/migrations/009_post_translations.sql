-- At most one current translation per post/language. Authorization stays in the API.
CREATE TABLE post_translations (
    post_id INTEGER NOT NULL REFERENCES posts(id) ON DELETE CASCADE,
    target TEXT NOT NULL CHECK (target IN ('en', 'ru')),
    source_hash TEXT NOT NULL,
    provider_hash TEXT NOT NULL,
    translated_text TEXT NOT NULL,
    created_at INTEGER NOT NULL,
    PRIMARY KEY (post_id, target)
);
