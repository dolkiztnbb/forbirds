-- Cover reply visibility/counts and avoid per-thread scans when finding the public bump.
CREATE INDEX posts_reply_visibility ON posts(thread_id,is_root,status,is_hidden,is_blocked,id);
CREATE INDEX posts_reply_order ON posts(thread_id,is_root,id);
CREATE INDEX posts_public_bump ON posts(thread_id,status,is_hidden,is_blocked,bump_order DESC)
    WHERE status='approved' AND is_hidden=0 AND is_blocked=0;
CREATE INDEX posts_public_recent ON posts(status,id DESC,thread_id)
    WHERE is_hidden=0 AND is_blocked=0;
