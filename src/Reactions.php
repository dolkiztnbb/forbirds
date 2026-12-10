<?php
declare(strict_types=1);

namespace ForBirds;

trait Reactions
{
    private ?ReactionCatalog $reactionCatalog = null;

    private function reactionSummary(int $id): array
    {
        return $this->reactionSummaries([$id])[$id];
    }

    /** One grouped query for a whole visible page; catalog scanning is request-local. */
    private function reactionSummaries(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $catalog = ($this->reactionCatalog ??= new ReactionCatalog())->all();
        $result = array_fill_keys($ids, []);
        if (!$ids || !$catalog) return $result;
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $rows = $this->all("SELECT post_id,reaction_file,count(*) AS total,
            max(CASE WHEN user_id=? THEN 1 ELSE 0 END) AS selected
            FROM post_reactions WHERE post_id IN ($marks) GROUP BY post_id,reaction_file", [$this->user['id'] ?? 0, ...$ids]);
        $counts = [];
        foreach ($rows as $row) $counts[$row['post_id']][$row['reaction_file']] = $row;
        foreach ($ids as $id) foreach ($catalog as $file => $item) {
            $row = $counts[$id][$file] ?? [];
            $result[$id][] = $item + ['count' => (int) ($row['total'] ?? 0), 'selected' => (bool) ($row['selected'] ?? false)];
        }
        return $result;
    }

    private function react(int $id): array
    {
        $user = $this->requireUser();
        $file = $this->text('reaction', 0, 100);
        // Empty string removes a vote, even if its image has been removed from the catalog.
        if ($file !== '' && !($this->reactionCatalog ??= new ReactionCatalog())->find($file)) $this->invalid('Неизвестная реакция.');
        $this->rateLimit('reaction');
        return $this->transaction(function () use ($id, $file, $user) {
            $post = $this->visiblePost($id);
            $root = $this->one('SELECT p.status,t.is_locked,s.is_archived FROM posts p JOIN threads t ON t.id=p.thread_id JOIN sections s ON s.id=t.section_id WHERE p.thread_id=? AND p.is_root=1', [$post['thread_id']]);
            if ($post['status'] !== 'approved' || $root['status'] !== 'approved' || $root['is_locked'] || $root['is_archived']) {
                throw new ApiError(409, 'reactions_unavailable', 'Реакции для этого сообщения недоступны.');
            }
            $this->run('DELETE FROM post_reactions WHERE post_id=? AND user_id=?', [$id, $user['id']]);
            if ($file !== '') $this->run('INSERT INTO post_reactions(post_id,user_id,reaction_file) VALUES (?,?,?)', [$id, $user['id'], $file]);
            return $this->reactionSummary($id);
        });
    }
}
