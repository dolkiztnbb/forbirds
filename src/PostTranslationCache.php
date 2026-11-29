<?php
declare(strict_types=1);

namespace ForBirds;

use PDO;
use RuntimeException;

/** Persistent derived text, not an authorization cache. Call only after visiblePost(). */
final class PostTranslationCache
{
    public function __construct(private PDO $db, private array $config) {}

    public function translate(array $post, string $target): string
    {
        $sourceHash = hash('sha256', $post['body']);
        // Changing the service invalidates its output; rotating a secret does not.
        $providerHash = hash('sha256', 'libretranslate:text:auto:v1:' . rtrim(trim($this->config['translate_url'] ?? ''), '/'));
        $read = function () use ($post, $target, $sourceHash, $providerHash): ?string {
            $stmt = $this->db->prepare('SELECT translated_text FROM post_translations WHERE post_id=? AND target=? AND source_hash=? AND provider_hash=?');
            $stmt->execute([$post['id'], $target, $sourceHash, $providerHash]);
            $text = $stmt->fetchColumn();
            return $text === false ? null : $text;
        };
        $cached = $read();
        if ($cached !== null) return $cached;

        $directory = $this->config['storage'] . '/translation-locks';
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot prepare translation locks.');
        }
        // Nonblocking single-flight: no PHP worker waits for another slow translation.
        // Fixed buckets bound inode usage; unrelated keys can occasionally report busy.
        $bucket = substr(hash('sha256', $post['id'] . ':' . $target), 0, 2);
        $lock = fopen($directory . '/' . $bucket . '.lock', 'c');
        if (!$lock) throw new RuntimeException('Cannot open translation lock.');
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new ApiError(503, 'translation_busy', 'Перевод уже выполняется. Повторите через несколько секунд.', 2);
            }
            // Another worker may have filled the cache between the first read and flock.
            $cached = $read();
            if ($cached !== null) return $cached;
            $text = (new PostTranslation($this->config))->translate($post['body'], $target);
            // Never hold a SQLite transaction over the network. Never replace a newer
            // version with a translation whose source changed during the request.
            $stmt = $this->db->prepare('INSERT INTO post_translations
                (post_id,target,source_hash,provider_hash,translated_text,created_at)
                SELECT ?,?,?,?,?,? WHERE EXISTS (SELECT 1 FROM posts WHERE id=? AND body=?)
                ON CONFLICT(post_id,target) DO UPDATE SET source_hash=excluded.source_hash,
                    provider_hash=excluded.provider_hash,translated_text=excluded.translated_text,created_at=excluded.created_at');
            $stmt->execute([$post['id'], $target, $sourceHash, $providerHash, $text, time(), $post['id'], $post['body']]);
            if ($stmt->rowCount() === 0) {
                throw new ApiError(409, 'translation_source_changed', 'Пост изменился. Повторите перевод.');
            }
            return $text;
        } finally {
            // Do not unlink lockfiles: that can create two independently locked inodes.
            fclose($lock);
        }
    }
}
