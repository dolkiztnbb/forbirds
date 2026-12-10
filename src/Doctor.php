<?php
declare(strict_types=1);
namespace ForBirds;

/** Read-only diagnostics: does not install, migrate, rotate keys or print secret values. */
final class Doctor
{
    public static function run(array $config): array
    {
        $checks = [];
        $add = static function (string $name, string $status, string $message) use (&$checks): void {
            $checks[] = compact('name', 'status', 'message');
        };
        $add('php', PHP_VERSION_ID >= 80300 ? 'pass' : 'fail', 'PHP ' . PHP_VERSION . '; required >=8.3.');
        foreach (['pdo_sqlite', 'fileinfo', 'mbstring', 'ctype', 'session', 'zlib', 'gd'] as $extension) {
            $add('extension.' . $extension, extension_loaded($extension) ? 'pass' : 'fail', extension_loaded($extension) ? 'Available.' : 'Required extension missing.');
        }
        $gd = function_exists('gd_info') ? gd_info() : [];
        foreach (['JPEG Support', 'PNG Support', 'GIF Read Support', 'WebP Support'] as $feature) {
            $add('gd.' . $feature, !empty($gd[$feature]) ? 'pass' : 'fail', !empty($gd[$feature]) ? 'Supported.' : 'Required image codec missing.');
        }
        try { $animation = ImageAnimation::available(); }
        catch (\Throwable) { $animation = false; }
        $add('animated_webp', $animation ? 'pass' : 'warn', $animation ? 'Imagick animated WebP encode/decode available.' : 'Animated uploads require Imagick with WebP mux/demux; static previews still work.');
        $memory = ini_parse_quantity(ini_get('memory_limit'));
        $add('memory', $memory < 0 || $memory >= 128 * 1024 * 1024 ? 'pass' : 'warn', 'memory_limit=' . ini_get('memory_limit') . '; image processing also enforces per-image limits.');
        $storage = realpath($config['storage']);
        $public = realpath(dirname(__DIR__) . '/public');
        $private = $storage && $storage !== $public && !str_starts_with($storage . '/', $public . '/');
        $add('storage.private', $private ? 'pass' : 'fail', $private ? 'Storage is outside the document root.' : 'Storage must exist outside public/.');
        foreach (['', '/uploads', '/avatars', '/previews', '/sessions'] as $directory) {
            $path = $config['storage'] . $directory;
            $add('storage' . ($directory ?: '.root'), is_dir($path) && is_readable($path) && is_writable($path) ? 'pass' : 'fail',
                is_dir($path) && is_readable($path) && is_writable($path) ? 'Readable/writable by this CLI user; also check the PHP-FPM user.' : 'Missing or inaccessible directory.');
        }
        $key = $config['storage'] . '/app.key';
        $validKey = !is_link($key) && is_file($key) && is_readable($key) && filesize($key) <= 128 && preg_match('/\A[a-f0-9]{64}\s*\z/', file_get_contents($key));
        $add('app_key', $validKey ? 'pass' : 'fail', $validKey ? 'Present and valid; value is never displayed.' : 'App key missing, linked, unreadable or invalid. No replacement generated.');
        if ($validKey && PHP_OS_FAMILY !== 'Windows') {
            $add('app_key.permissions', (fileperms($key) & 0077) === 0 ? 'pass' : 'warn', (fileperms($key) & 0077) === 0 ? 'Owner-only permissions.' : 'Restrict app.key to mode 0600.');
        }
        $database = realpath($config['database']);
        $dbPrivate = $database && !str_starts_with($database, $public . '/');
        $add('database.private', $dbPrivate ? 'pass' : 'fail', $dbPrivate ? 'Database is outside the document root.' : 'Database missing or inside public/.');
        $pending = [];
        try {
            $db = Database::readOnly($config['database']);
            $add('sqlite', version_compare($db->query('SELECT sqlite_version()')->fetchColumn(), '3.27.0', '>=') ? 'pass' : 'fail', 'SQLite >=3.27 is required for VACUUM INTO backups.');
            $add('database.integrity', $db->query('PRAGMA quick_check')->fetchColumn() === 'ok' ? 'pass' : 'fail', 'SQLite quick_check.');
            $add('database.foreign_keys', $db->query('PRAGMA foreign_key_check')->fetch() === false ? 'pass' : 'fail', 'SQLite foreign_key_check.');
            $add('database.journal', strtolower($db->query('PRAGMA journal_mode')->fetchColumn()) === 'wal' ? 'pass' : 'warn', 'WAL is recommended for concurrent readers.');
            $applied = $db->query('SELECT name FROM migrations')->fetchAll(\PDO::FETCH_COLUMN);
            $expected = array_map('basename', glob(dirname(__DIR__) . '/database/migrations/*.sql'));
            $pending = array_values(array_diff($expected, $applied));
            $add('database.migrations', $pending ? 'fail' : 'pass', $pending ? 'Run migrate: ' . implode(', ', $pending) : 'All application migrations applied.');
            $missing = 0;
            foreach ($db->query("SELECT storage_name FROM attachments WHERE moderation_state != 'deleted'") as $row) {
                if (!preg_match('/\A[a-f0-9]{48}\z/', $row['storage_name']) || !is_file($config['storage'] . '/uploads/' . $row['storage_name'])) $missing++;
            }
            foreach ($db->query('SELECT DISTINCT avatar_name FROM users WHERE avatar_name IS NOT NULL') as $row) {
                if (!preg_match('/\A[a-f0-9]{48}\z/', $row['avatar_name']) || !is_file($config['storage'] . '/avatars/' . $row['avatar_name'] . '.jpg')) $missing++;
            }
            $add('media.references', $missing ? 'fail' : 'pass', $missing ? $missing . ' missing/invalid original media files; backups will refuse an incomplete snapshot.' : 'Referenced originals and avatars exist.');
        } catch (\Throwable) { $add('database', 'fail', 'Database missing, unreadable or schema incomplete; no database created or migrated.'); }
        $maintenance = is_file($config['storage'] . '/site-update/maintenance');
        $add('maintenance', $maintenance ? 'warn' : 'pass', $maintenance ? 'Updater maintenance marker is present. Investigate before removing it.' : 'No updater maintenance marker.');
        $backups = glob($config['storage'] . '/backups/backup-*/manifest.json');
        $latest = $backups ? max(array_map('filemtime', $backups)) : 0;
        $add('backups', $latest && time() - $latest < 2 * 86400 ? 'pass' : 'warn', $latest ? 'Latest default-location manifest is ' . (int) ((time() - $latest) / 3600) . ' hours old; run backup-verify for checksums.' : 'No backup in the default location. External/off-site copies are not detected.');
        $add('web_server', 'warn', 'CLI cannot verify HTTPS, external routing, PHP-FPM identity or proxy/SSE timeouts. See OPERATIONS.md.');
        $failed = count(array_filter($checks, static fn ($c) => $c['status'] === 'fail'));
        $warnings = count(array_filter($checks, static fn ($c) => $c['status'] === 'warn'));
        return ['ok' => $failed === 0, 'failures' => $failed, 'warnings' => $warnings, 'checks' => $checks];
    }
}
