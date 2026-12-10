<?php
declare(strict_types=1);
namespace ForBirds;

use PDO;
use RuntimeException;

/** CLI only. No archives, shell commands, live restores or unverified recursive deletions. */
final class Backup
{
    public function __construct(private array $config) {}

    public function create(string $directory): string
    {
        $this->installed();
        $directory = $this->directory($directory, true);
        $rootLock = $this->lock($directory . '/.backup.lock');
        $gate = (new SiteUpdater($this->config))->exclusiveRequests();
        $id = 'backup-' . gmdate('Ymd\THis\Z') . '-' . bin2hex(random_bytes(4));
        $stage = $directory . '/.incomplete-' . $id;
        if (!mkdir($stage, 0700)) throw new RuntimeException('Cannot create backup staging directory.');
        try {
            // VACUUM INTO captures committed WAL data; copying a live .sqlite file does not.
            $db = Database::connect($this->config['database']);
            $db->exec('VACUUM INTO ' . $db->quote($stage . '/forum.sqlite'));
            $db = null;
            chmod($stage . '/forum.sqlite', 0600);
            $snapshot = Database::readOnly($stage . '/forum.sqlite');
            $files = ['forum.sqlite' => $this->metadata($stage . '/forum.sqlite')];
            $files['app.key'] = $this->copy($this->source('app.key'), $stage . '/app.key');
            foreach ($this->references($snapshot) as $relative => $hash) {
                $files[$relative] = $this->copy($this->source($relative), $stage . '/' . $relative, $hash);
            }
            $snapshot = null;
            ksort($files);
            $manifest = ['version' => 1, 'id' => $id, 'created_at' => gmdate('c'), 'files' => $files];
            if (file_put_contents($stage . '/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) === false) {
                throw new RuntimeException('Cannot write backup manifest.');
            }
            chmod($stage . '/manifest.json', 0600);
            $this->verify($stage);
            $final = $directory . '/' . $id;
            if (!rename($stage, $final)) throw new RuntimeException('Cannot publish verified backup.');
            return $final;
        } finally {
            $snapshot = null; $db = null;
            if (is_dir($stage)) $this->removeTree($stage);
            fclose($gate); fclose($rootLock);
        }
    }

    public function verify(string $directory): array
    {
        $root = realpath($directory);
        if (!$root || !is_dir($root) || is_link($directory)) throw new RuntimeException('Backup directory missing or symlink.');
        $manifestPath = $root . '/manifest.json';
        if (is_link($manifestPath) || !is_file($manifestPath) || filesize($manifestPath) > 16 * 1024 * 1024) throw new RuntimeException('Invalid backup manifest.');
        $manifest = json_decode(file_get_contents($manifestPath), true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($manifest) || ($manifest['version'] ?? null) !== 1 || !preg_match('/\Abackup-[0-9]{8}T[0-9]{6}Z-[a-f0-9]{8}\z/', $manifest['id'] ?? '')
            || !is_array($manifest['files'] ?? null) || !isset($manifest['files']['forum.sqlite'], $manifest['files']['app.key'])) {
            throw new RuntimeException('Invalid backup manifest.');
        }
        $seen = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $entry) {
            if ($entry->isLink() || !$entry->isFile()) throw new RuntimeException('Unexpected backup entry.');
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($entry->getPathname(), strlen($root) + 1));
            if ($relative !== 'manifest.json') $seen[$relative] = true;
        }
        // Check directories separately: RecursiveDirectoryIterator does not follow symlinks,
        // but a linked directory still must not be silently ignored.
        $dirs = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($dirs as $entry) if ($entry->isLink()) throw new RuntimeException('Symlink in backup.');
        if (count($seen) !== count($manifest['files'])) throw new RuntimeException('Unexpected or missing backup files.');
        foreach ($manifest['files'] as $relative => $expected) {
            $this->relative($relative);
            if (!isset($seen[$relative]) || !is_array($expected) || !is_int($expected['size'] ?? null)
                || !is_string($expected['sha256'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/', $expected['sha256'])
                || $this->metadata($root . '/' . $relative) !== $expected) throw new RuntimeException('Backup checksum mismatch: ' . $relative);
        }
        if (filesize($root . '/app.key') > 128 || !preg_match('/\A[a-f0-9]{64}\s*\z/', file_get_contents($root . '/app.key'))) throw new RuntimeException('Invalid backup app key.');
        $db = Database::readOnly($root . '/forum.sqlite');
        if ($db->query('PRAGMA quick_check')->fetchColumn() !== 'ok' || $db->query('PRAGMA foreign_key_check')->fetch() !== false) {
            throw new RuntimeException('Backup database integrity check failed.');
        }
        $expectedReferences = $this->references($db);
        foreach ($expectedReferences as $relative => $hash) {
            if (!isset($manifest['files'][$relative]) || ($hash !== null && $manifest['files'][$relative]['sha256'] !== $hash)) {
                throw new RuntimeException('Backup is missing referenced media or contains changed media.');
            }
        }
        if (count($manifest['files']) !== count($expectedReferences) + 2) throw new RuntimeException('Unreferenced media in backup.');
        return $manifest;
    }

    /** Restore to a NEW sibling directory only. Switching production storage is an offline operator action. */
    public function restore(string $backup, string $destination): string
    {
        $manifest = $this->verify($backup);
        $backup = realpath($backup);
        if (file_exists($destination) || is_link($destination)) throw new RuntimeException('Restore destination must not exist.');
        $parent = $this->directory(dirname($destination), false);
        $name = basename($destination);
        if ($name === '' || $name === '.' || $name === '..' || preg_match('/[\x00-\x1f]/', $name)) throw new RuntimeException('Invalid restore destination.');
        $destination = $parent . '/' . $name;
        $storage = realpath($this->config['storage']);
        if ($storage && ($destination === $storage || str_starts_with($destination . '/', $storage . '/'))) throw new RuntimeException('Cannot restore into live storage.');
        $stage = $parent . '/.restore-' . bin2hex(random_bytes(8));
        if (!mkdir($stage, 0700)) throw new RuntimeException('Cannot stage restore.');
        try {
            foreach ($manifest['files'] as $relative => $expected) {
                $this->copy($backup . '/' . $relative, $stage . '/' . $relative, $expected['sha256']);
            }
            file_put_contents($stage . '/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
            chmod($stage . '/manifest.json', 0600);
            $this->verify($stage);
            unlink($stage . '/manifest.json');
            foreach (['uploads', 'avatars', 'sessions', 'previews'] as $directory) if (!is_dir($stage . '/' . $directory)) mkdir($stage . '/' . $directory, 0700);
            if (file_exists($destination) || !rename($stage, $destination)) throw new RuntimeException('Cannot publish restore destination.');
            return $destination;
        } finally { if (is_dir($stage)) $this->removeTree($stage); }
    }

    public function prune(string $directory, int $keep, bool $apply): array
    {
        if ($keep < 1 || $keep > 1000) throw new RuntimeException('Keep must be 1–1000.');
        $directory = $this->directory($directory, false);
        $lock = $this->lock($directory . '/.backup.lock');
        try {
            $candidates = [];
            foreach (scandir($directory) as $name) {
                if (!preg_match('/\Abackup-[0-9]{8}T[0-9]{6}Z-[a-f0-9]{8}\z/', $name)) continue;
                $path = $directory . '/' . $name;
                $manifest = $this->verify($path); // fail closed before deleting ANY candidate
                if ($manifest['id'] !== $name) throw new RuntimeException('Backup directory/manifest mismatch.');
                $candidates[] = $name;
            }
            rsort($candidates, SORT_STRING);
            $remove = array_slice($candidates, $keep);
            if ($apply) foreach ($remove as $name) $this->removeTree($directory . '/' . $name);
            return $remove;
        } finally { fclose($lock); }
    }

    private function installed(): void
    {
        if (!is_file($this->config['database']) || is_link($this->config['database']) || !is_file($this->config['storage'] . '/app.key')) {
            throw new RuntimeException('Forum is not installed, or database is a symlink.');
        }
    }

    /** All original media, including hidden/rejected content, but not permanently deleted files. */
    private function references(PDO $db): array
    {
        $result = [];
        foreach ($db->query("SELECT storage_name,sha256 FROM attachments WHERE moderation_state != 'deleted'") as $row) {
            $path = 'uploads/' . $row['storage_name']; $this->relative($path);
            $result[$path] = $row['sha256'] ?: null;
        }
        foreach ($db->query('SELECT DISTINCT avatar_name FROM users WHERE avatar_name IS NOT NULL') as $row) {
            $path = 'avatars/' . $row['avatar_name'] . '.jpg'; $this->relative($path); $result[$path] = null;
        }
        return $result;
    }

    private function relative(string $path): void
    {
        if (!preg_match('~\A(?:forum\.sqlite|app\.key|uploads/[a-f0-9]{48}|avatars/[a-f0-9]{48}\.jpg)\z~', $path)) throw new RuntimeException('Unsafe backup path.');
    }

    private function source(string $relative): string
    {
        $this->relative($relative);
        $root = realpath($this->config['storage']);
        $path = $root . '/' . $relative;
        if (is_link(dirname($path)) || is_link($path) || realpath($path) !== $path || !is_file($path)) throw new RuntimeException('Missing or linked source media: ' . $relative);
        return $path;
    }

    private function directory(string $directory, bool $create): string
    {
        if ($create && !is_dir($directory) && !mkdir($directory, 0700, true)) throw new RuntimeException('Cannot create backup directory.');
        $root = realpath($directory);
        $public = realpath(dirname(__DIR__) . '/public');
        if (!$root || !is_dir($root) || $root === $public || str_starts_with($root . '/', $public . '/')) throw new RuntimeException('Backup/restore directory must exist outside public/.');
        return $root;
    }

    private function copy(string $source, string $destination, ?string $expected = null): array
    {
        if (is_link($source) || !is_file($source)) throw new RuntimeException('Missing or linked backup source.');
        $before = $this->metadata($source);
        if ($expected !== null && $before['sha256'] !== $expected) throw new RuntimeException('Source media checksum mismatch.');
        if (!is_dir(dirname($destination)) && !mkdir(dirname($destination), 0700, true)) throw new RuntimeException('Cannot create backup subdirectory.');
        if (!copy($source, $destination)) throw new RuntimeException('Cannot copy backup file.');
        chmod($destination, 0600);
        if ($this->metadata($destination) !== $before || $this->metadata($source) !== $before) throw new RuntimeException('Source changed during backup/restore.');
        return $before;
    }

    private function metadata(string $path): array
    {
        clearstatcache(true, $path);
        $size = filesize($path); $hash = hash_file('sha256', $path);
        if ($size === false || $hash === false) throw new RuntimeException('Cannot checksum backup file.');
        return ['size' => $size, 'sha256' => $hash];
    }

    private function lock(string $path)
    {
        $lock = fopen($path, 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            if ($lock) fclose($lock);
            throw new RuntimeException('Another backup operation is running.');
        }
        chmod($path, 0600);
        return $lock;
    }

    private function removeTree(string $directory): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) {
            $ok = $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            if (!$ok) throw new RuntimeException('Cannot remove backup staging/retention file.');
        }
        if (!rmdir($directory)) throw new RuntimeException('Cannot remove backup directory.');
    }
}
