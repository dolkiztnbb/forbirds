<?php
declare(strict_types=1);
namespace ForBirds;

/** Public directory, participant-only direct messages, and explicitly disclosed reports. */
trait Community
{
    private function communityGet(string $path): mixed
    {
        if ($path === '/api/users') return $this->people();
        if ($path === '/api/community/events') {
            $this->requireUser();
            $public = ($_GET['public_view'] ?? '') === '1' || ($_SERVER['HTTP_X_FORBIRDS_PUBLIC_VIEW'] ?? '') === '1';
            if ($public) $this->notFound();
            (new ThreadEvents($this->db, $this->config))->run(
                function (?string $sessionId): string {
                    if ($sessionId !== null) {
                        session_id($sessionId);
                        if (!session_start(['read_and_close' => true])) throw new \RuntimeException('Cannot read community session.');
                    }
                    AuthSession::expire();
                    $this->user = isset($_SESSION['user_id']) ? $this->one('SELECT * FROM users WHERE id=?', [$_SESSION['user_id']]) : null;
                    return hash('sha256', json_encode($this->user, JSON_THROW_ON_ERROR));
                }, fn (): array => $this->communityState()
            );
        }
        if ($path === '/api/community/state') return $this->communityState();
        if ($path === '/api/conversations') return $this->conversations();
        if ($path === '/api/me/blocks') {
            $user = $this->requireUser();
            $data = $this->page('SELECT u.id,u.username,u.created_at FROM user_blocks b JOIN users u ON u.id=b.blocked_id WHERE b.user_id=? ORDER BY b.created_at DESC,u.id', [$user['id']]);
            return $data;
        }
        if (preg_match('~^/api/conversations/([1-9][0-9]{0,8})$~D', $path, $m)) return $this->conversationMessages((int) $m[1]);
        if ($path === '/api/me/reports') return $this->reportList(false);
        if ($path === '/api/moderation/reports') return $this->reportList(true);
        if (preg_match('~^/api/reports/([1-9][0-9]{0,8})$~D', $path, $m)) return $this->reportDetail((int) $m[1]);
        return null;
    }

    private function communityPost(string $path): mixed
    {
        if ($path === '/api/conversations') return $this->sendMessage(null);
        if (preg_match('~^/api/conversations/([1-9][0-9]{0,8})/messages$~D', $path, $m)) return $this->sendMessage((int) $m[1]);
        if (preg_match('~^/api/conversations/([1-9][0-9]{0,8})/(read|archive)$~D', $path, $m)) {
            $conversation = $this->conversationMember((int) $m[1]);
            $user = $this->requireUser();
            if ($m[2] === 'archive') {
                $archived = (int) $this->boolean('archived');
                $this->run('UPDATE dm_members SET archived=? WHERE conversation_id=? AND user_id=?', [$archived, $conversation['id'], $user['id']]);
            } else {
                $upto = $this->positiveInt($this->input['message_id'] ?? null);
                if (!$this->one('SELECT id FROM dm_messages WHERE id=? AND conversation_id=?', [$upto, $conversation['id']])) $this->notFound();
                $this->run('UPDATE dm_members SET read_up_to=max(read_up_to,?) WHERE conversation_id=? AND user_id=?', [$upto, $conversation['id'], $user['id']]);
            }
            return ['ok' => true];
        }
        if ($path === '/api/me/messages/settings') {
            $user = $this->requireUser();
            $enabled = (int) $this->boolean('enabled');
            $this->run('UPDATE users SET dm_enabled=? WHERE id=?', [$enabled, $user['id']]);
            return ['enabled' => (bool) $enabled];
        }
        if (preg_match('~^/api/me/blocks/([1-9][0-9]{0,8})$~D', $path, $m)) {
            $user = $this->requireUser(); $id = (int) $m[1];
            if ($id === (int) $user['id'] || !$this->one('SELECT id FROM users WHERE id=?', [$id])) $this->notFound();
            if ($this->boolean('blocked')) $this->run('INSERT OR IGNORE INTO user_blocks VALUES (?,?,?)', [$user['id'], $id, time()]);
            else $this->run('DELETE FROM user_blocks WHERE user_id=? AND blocked_id=?', [$user['id'], $id]);
            return ['ok' => true];
        }
        if ($path === '/api/reports') return $this->createReport();
        if (preg_match('~^/api/moderation/reports/([1-9][0-9]{0,8})$~D', $path, $m)) return $this->updateReport((int) $m[1]);
        return null;
    }

    private function people(): array
    {
        $query = $_GET['q'] ?? '';
        $sort = $_GET['sort'] ?? 'newest';
        if (!is_string($query) || strlen($query) > 64 || !preg_match('//u', $query) || !is_string($sort)
            || !in_array($sort, ['newest', 'posts', 'name'], true)) {
            throw new ApiError(422, 'invalid_directory', 'Некорректные параметры поиска пользователей.');
        }
        // Public statistics must never include pending/hidden replies or replies to a hidden root.
        $stats = "SELECT p.user_id,count(*) AS post_count FROM posts p JOIN posts root ON root.thread_id=p.thread_id AND root.is_root=1
            WHERE p.status='approved' AND p.is_hidden=0 AND p.is_blocked=0
              AND root.status='approved' AND root.is_hidden=0 AND root.is_blocked=0 GROUP BY p.user_id";
        $order = ['newest' => 'u.created_at DESC,u.id DESC', 'posts' => 'post_count DESC,u.id DESC', 'name' => 'u.username COLLATE NOCASE,u.id'][$sort];
        $data = $this->page("SELECT u.*,coalesce(s.post_count,0) AS post_count FROM users u LEFT JOIN ($stats) s ON s.user_id=u.id
            WHERE instr(lower(u.username),lower(?))>0 ORDER BY $order", [trim($query)]);
        $data['items'] = array_map(fn ($u) => $this->publicUser($u) + ['post_count' => (int) $u['post_count']], $data['items']);
        return $data;
    }

    private function conversationMember(int $id): array
    {
        $user = $this->requireUser();
        $row = $this->one('SELECT c.*,m.read_up_to,m.archived FROM dm_conversations c JOIN dm_members m ON m.conversation_id=c.id WHERE c.id=? AND m.user_id=?', [$id, $user['id']]);
        // No staff/admin bypass, even for administrators.
        if (!$row) $this->notFound();
        return $row;
    }

    private function dmPeer(array $conversation): int
    {
        return (int) ((int) $conversation['user_low'] === (int) $this->user['id'] ? $conversation['user_high'] : $conversation['user_low']);
    }

    private function canMessage(int $from, int $to): bool
    {
        $recipient = $this->one('SELECT id,is_banned,dm_enabled FROM users WHERE id=?', [$to]);
        return $recipient && !$recipient['is_banned'] && $recipient['dm_enabled']
            && !$this->one('SELECT 1 FROM user_blocks WHERE (user_id=? AND blocked_id=?) OR (user_id=? AND blocked_id=?)', [$from, $to, $to, $from]);
    }

    private function conversations(): array
    {
        $user = $this->requireUser();
        $archive = ($_GET['archived'] ?? '0') === '1' ? 1 : 0;
        $data = $this->page('SELECT c.id,m.archived,m.read_up_to,
            (SELECT max(id) FROM dm_messages WHERE conversation_id=c.id) AS last_message_id,
            (SELECT count(*) FROM dm_messages WHERE conversation_id=c.id AND sender_id!=? AND id>m.read_up_to) AS unread_count,
            CASE WHEN c.user_low=? THEN c.user_high ELSE c.user_low END AS peer_id
            FROM dm_conversations c JOIN dm_members m ON m.conversation_id=c.id WHERE m.user_id=? AND m.archived=? ORDER BY last_message_id DESC,c.id DESC',
            [$user['id'], $user['id'], $user['id'], $archive]);
        foreach ($data['items'] as &$row) {
            $row['peer'] = $this->publicUser($this->one('SELECT * FROM users WHERE id=?', [$row['peer_id']]));
            $row['last_message'] = $this->one('SELECT id,sender_id,substr(body,1,160) AS excerpt,created_at FROM dm_messages WHERE id=?', [$row['last_message_id']]);
            unset($row['peer_id']);
        }
        unset($row);
        return $data;
    }

    private function conversationMessages(int $id): array
    {
        $conversation = $this->conversationMember($id);
        $peer = $this->dmPeer($conversation);
        $before = isset($_GET['before']) ? $this->positiveInt($_GET['before']) : PHP_INT_MAX;
        $rows = $this->all('SELECT id,conversation_id,sender_id,body,created_at FROM dm_messages WHERE conversation_id=? AND id<? ORDER BY id DESC LIMIT 31', [$id, $before]);
        $hasMore = count($rows) > 30;
        $rows = array_reverse(array_slice($rows, 0, 30));
        return ['id' => $id, 'peer' => $this->publicUser($this->one('SELECT * FROM users WHERE id=?', [$peer])),
            'items' => $rows, 'has_more' => $hasMore, 'before' => $rows[0]['id'] ?? null,
            'peer_read_up_to' => (int) $this->one('SELECT read_up_to FROM dm_members WHERE conversation_id=? AND user_id=?', [$id, $peer])['read_up_to'],
            'archived' => (bool) $conversation['archived'], 'blocked' => (bool) $this->one('SELECT 1 FROM user_blocks WHERE user_id=? AND blocked_id=?', [$this->user['id'], $peer]),
            'can_send' => $this->canMessage((int) $this->user['id'], $peer)];
    }

    private function sendMessage(?int $id): array
    {
        $user = $this->requireUser();
        $body = $this->text('body', 1, $this->config['dm_body_max']);
        $nonce = $this->text('client_nonce', 0, 64, '');
        if ($nonce !== '' && !preg_match('/\A[a-zA-Z0-9_-]{16,64}\z/', $nonce)) throw new ApiError(422, 'invalid_message_nonce', 'Некорректный ключ отправки.');
        $recipient = $id === null ? $this->positiveInt($this->input['recipient_id'] ?? null) : $this->dmPeer($this->conversationMember($id));
        if ($recipient === (int) $user['id']) throw new ApiError(422, 'self_message', 'Нельзя отправить сообщение самому себе.');
        $this->rateLimit('direct-message');
        return $this->transaction(function () use ($user, $body, $recipient, $id, $nonce) {
            // Acquire the write lock before checking quotas, blocks and pair uniqueness.
            $this->run('UPDATE users SET dm_enabled=dm_enabled WHERE id=?', [$user['id']]);
            if ($nonce !== '') {
                $existing = $this->one('SELECT m.id,m.conversation_id,m.sender_id,m.body,m.created_at,c.user_low,c.user_high FROM dm_messages m JOIN dm_conversations c ON c.id=m.conversation_id WHERE m.sender_id=? AND m.client_nonce=?', [$user['id'], $nonce]);
                if ($existing) {
                    if ($existing['body'] !== $body || $this->dmPeer($existing) !== $recipient) throw new ApiError(409, 'message_nonce_conflict', 'Этот ключ отправки уже использован.');
                    $cid = (int) $existing['conversation_id']; unset($existing['user_low'], $existing['user_high']);
                    http_response_code(201); return ['conversation_id' => $cid, 'message' => $existing];
                }
            }
            if (!$this->canMessage((int) $user['id'], $recipient)) throw new ApiError(403, 'messages_unavailable', 'Отправка этому пользователю недоступна.');
            if ((int) $this->one('SELECT count(*) AS total FROM dm_messages WHERE sender_id=? AND created_at>?', [$user['id'], time()-$this->config['dm_user_window']])['total'] >= $this->config['dm_user_limit']) {
                throw new ApiError(429, 'message_rate_limited', 'Слишком много личных сообщений. Повторите позже.', $this->config['dm_user_window']);
            }
            $low = min((int) $user['id'], $recipient); $high = max((int) $user['id'], $recipient);
            $conversation = $this->one('SELECT id FROM dm_conversations WHERE user_low=? AND user_high=?', [$low, $high]);
            if (!$conversation) {
                if ((int) $this->one('SELECT count(*) AS total FROM dm_conversations WHERE created_by=? AND created_at>?', [$user['id'], time()-$this->config['dm_new_pairs_window']])['total'] >= $this->config['dm_new_pairs_limit']) {
                    throw new ApiError(429, 'conversation_rate_limited', 'Слишком много новых диалогов. Повторите позже.', $this->config['dm_new_pairs_window']);
                }
                $this->run('INSERT INTO dm_conversations(user_low,user_high,created_by,created_at) VALUES (?,?,?,?)', [$low, $high, $user['id'], time()]);
                $cid = (int) $this->db->lastInsertId();
                foreach ([$low, $high] as $member) $this->run('INSERT INTO dm_members(conversation_id,user_id) VALUES (?,?)', [$cid, $member]);
            } else $cid = (int) $conversation['id'];
            $this->run('INSERT INTO dm_messages(conversation_id,sender_id,body,client_nonce,created_at) VALUES (?,?,?,?,?)', [$cid, $user['id'], $body, $nonce, time()]);
            $mid = (int) $this->db->lastInsertId();
            $this->run('UPDATE dm_members SET archived=0 WHERE conversation_id=?', [$cid]);
            http_response_code(201);
            return ['conversation_id' => $cid, 'message' => ['id' => $mid, 'sender_id' => (int) $user['id'], 'body' => $body, 'created_at' => time()]];
        });
    }

    private function communityState(): array
    {
        $user = $this->requireUser();
        $id = (int) $user['id'];
        $rows = $this->all('SELECT m.conversation_id,m.archived,m.read_up_to,
            (SELECT max(id) FROM dm_messages WHERE conversation_id=m.conversation_id) AS latest,
            (SELECT read_up_to FROM dm_members peer WHERE peer.conversation_id=m.conversation_id AND peer.user_id!=m.user_id) AS peer_read,
            (SELECT count(*) FROM dm_messages WHERE conversation_id=m.conversation_id AND sender_id!=m.user_id AND id>m.read_up_to) AS unread
            FROM dm_members m WHERE m.user_id=? ORDER BY m.conversation_id', [$id]);
        $unread = array_sum(array_map(fn ($r) => $r['archived'] ? 0 : (int) $r['unread'], $rows));
        $own = $this->one('SELECT count(*) AS total,coalesce(max(id),0) AS latest,coalesce(sum(version),0) AS revision FROM reports WHERE reporter_id=?', [$id]);
        $staff = $this->isStaff() ? $this->one('SELECT count(*) AS total,coalesce(max(id),0) AS latest,coalesce(sum(version),0) AS revision FROM reports') : [];
        return ['unread_count' => $unread, 'dm_enabled' => (bool) $user['dm_enabled'],
            'pending_reports' => $this->isStaff() ? (int) $this->one("SELECT count(*) AS total FROM reports WHERE status IN ('open','in_progress')")['total'] : null,
            'live_scope' => hash('sha256', 'community:' . $id . ':' . $user['role']),
            'revision' => hash('sha256', json_encode([$rows, $own, $staff, $this->all('SELECT blocked_id FROM user_blocks WHERE user_id=? ORDER BY blocked_id', [$id])], JSON_THROW_ON_ERROR))];
    }

    private function reportList(bool $staff): array
    {
        $user = $staff ? $this->requireStaff() : $this->requireUser();
        $status = $_GET['status'] ?? 'active';
        if (!is_string($status) || !in_array($status, ['active','all','open','in_progress','resolved','dismissed'], true)) throw new ApiError(422, 'invalid_report_filter', 'Некорректный фильтр жалоб.');
        $where = $staff ? '1=1' : 'r.reporter_id=?'; $params = $staff ? [] : [$user['id']];
        if ($status === 'active') $where .= " AND r.status IN ('open','in_progress')";
        elseif ($status !== 'all') { $where .= ' AND r.status=?'; $params[] = $status; }
        return $this->page('SELECT r.id,r.target_type,r.target_id,r.category,r.status,r.assignee_id,r.version,r.created_at,r.updated_at,
            a.username AS assignee_name FROM reports r LEFT JOIN users a ON a.id=r.assignee_id WHERE ' . $where . ' ORDER BY r.updated_at DESC,r.id DESC', $params);
    }

    private function reportDetail(int $id): array
    {
        $user = $this->requireUser();
        $row = $this->one('SELECT r.*,u.username AS reporter_name,a.username AS assignee_name FROM reports r JOIN users u ON u.id=r.reporter_id LEFT JOIN users a ON a.id=r.assignee_id WHERE r.id=?', [$id]);
        if (!$row || (!$this->isStaff() && (int) $row['reporter_id'] !== (int) $user['id'])) $this->notFound();
        $row['snapshot'] = json_decode($row['snapshot'], true, 16, JSON_THROW_ON_ERROR);
        $columns = $this->isStaff() ? 'e.*,u.username AS actor_name' : 'e.id,e.status,e.note,e.created_at';
        $row['events'] = $this->all('SELECT ' . $columns . ' FROM report_events e JOIN users u ON u.id=e.actor_id WHERE e.report_id=? ORDER BY e.id', [$id]);
        return $row;
    }

    private function createReport(): array
    {
        $user = $this->requireUser();
        $type = $this->text('target_type', 1, 12); $id = $this->positiveInt($this->input['target_id'] ?? null);
        $category = $this->text('category', 1, 16); $description = $this->text('description', 10, $this->config['report_body_max']);
        if (!in_array($category, ['spam','abuse','threats','illegal','privacy','other'], true)) throw new ApiError(422, 'invalid_report', 'Некорректная категория жалобы.');
        if ($type === 'post') {
            $post = $this->visiblePost($id);
            $snapshot = ['body' => $post['body'], 'author' => $post['username'], 'post_id' => $id, 'thread_id' => $post['thread_id']];
        } elseif ($type === 'user') {
            $target = $this->one('SELECT * FROM users WHERE id=?', [$id]);
            if (!$target) $this->notFound();
            $snapshot = ['body' => $this->publicUser($target)['description'], 'author' => $target['username'], 'user_id' => $id];
        } elseif ($type === 'message') {
            $message = $this->one('SELECT * FROM dm_messages WHERE id=?', [$id]);
            if (!$message) $this->notFound();
            $this->conversationMember((int) $message['conversation_id']);
            if (!$this->boolean('share_message', false)) throw new ApiError(422, 'report_consent', 'Подтвердите передачу этого сообщения модераторам.');
            $sender = $this->one('SELECT username FROM users WHERE id=?', [$message['sender_id']]);
            $snapshot = ['body' => $message['body'], 'author' => $sender['username'], 'message_id' => $id, 'created_at' => $message['created_at']];
        } else throw new ApiError(422, 'invalid_report', 'Некорректный объект жалобы.');
        $this->rateLimit('report');
        return $this->transaction(function () use ($user, $type, $id, $category, $description, $snapshot) {
            $this->run('UPDATE users SET dm_enabled=dm_enabled WHERE id=?', [$user['id']]);
            $duplicate = $this->one("SELECT id FROM reports WHERE reporter_id=? AND target_type=? AND target_id=? AND status IN ('open','in_progress')", [$user['id'], $type, $id]);
            if ($duplicate) throw new ApiError(409, 'duplicate_report', 'Ваша жалоба на этот объект уже рассматривается.');
            if ((int) $this->one('SELECT count(*) AS total FROM reports WHERE reporter_id=? AND created_at>?', [$user['id'], time()-$this->config['report_user_window']])['total'] >= $this->config['report_user_limit']) throw new ApiError(429, 'report_rate_limited', 'Слишком много жалоб. Повторите позже.', $this->config['report_user_window']);
            $this->run('INSERT INTO reports(reporter_id,target_type,target_id,category,description,snapshot,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?)', [$user['id'], $type, $id, $category, $description, json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), time(), time()]);
            $rid = (int) $this->db->lastInsertId();
            $this->run("INSERT INTO report_events(report_id,actor_id,status,created_at) VALUES (?,?,'open',?)", [$rid, $user['id'], time()]);
            http_response_code(201);
            return ['id' => $rid, 'status' => 'open'];
        });
    }

    private function updateReport(int $id): array
    {
        $actor = $this->requireStaff(); $version = $this->positiveInt($this->input['version'] ?? null);
        $status = $this->text('status', 1, 16); $assignment = $this->text('assignment', 1, 12, 'keep');
        if (!in_array($status, ['open','in_progress','resolved','dismissed'], true) || !in_array($assignment, ['keep','me','unassigned'], true)) throw new ApiError(422, 'invalid_report', 'Некорректное действие с жалобой.');
        $note = $this->text('note', 0, $this->config['report_body_max'], ''); $staffNote = $this->text('staff_note', 0, $this->config['report_body_max'], '');
        if (in_array($status, ['resolved','dismissed'], true) && strlen($note) < 3) throw new ApiError(422, 'report_resolution', 'Добавьте ответ заявителю перед закрытием жалобы.');
        return $this->transaction(function () use ($id, $actor, $version, $status, $assignment, $note, $staffNote) {
            $this->run('UPDATE users SET dm_enabled=dm_enabled WHERE id=?', [$actor['id']]);
            $row = $this->one('SELECT * FROM reports WHERE id=?', [$id]);
            if (!$row) $this->notFound();
            if ((int) $row['version'] !== $version) throw new ApiError(409, 'report_conflict', 'Жалоба уже изменена. Обновите карточку.');
            $assignee = $assignment === 'me' ? $actor['id'] : ($assignment === 'unassigned' ? null : $row['assignee_id']);
            $this->run('UPDATE reports SET status=?,assignee_id=?,public_note=?,version=version+1,updated_at=? WHERE id=?', [$status, $assignee, $note, time(), $id]);
            $this->run('INSERT INTO report_events(report_id,actor_id,status,note,staff_note,created_at) VALUES (?,?,?,?,?,?)', [$id, $actor['id'], $status, $note, $staffNote, time()]);
            $this->audit((int) $actor['id'], 'report.' . $status, 'report', $id, ['assignee_id' => $assignee]);
            return $this->reportDetail($id);
        });
    }
}
