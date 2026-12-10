<?php
declare(strict_types=1);

use ForBirds\Database;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
try {
    $config = require dirname(__DIR__) . '/src/bootstrap.php';
    $command = $argv[1] ?? '';
    if (!in_array($command, ['install', 'migrate', 'create-admin', 'prune-identities', 'reindex-media', 'purge-banned-media', 'import-network-list', 'network-status', 'remove-network-ban', 'doctor', 'backup', 'backup-verify', 'backup-restore', 'backup-prune'], true)) {
        throw new RuntimeException("Команды: install | migrate | create-admin USERNAME | prune-identities | reindex-media | purge-banned-media | import-network-list tor|i2p FILE | network-status | remove-network-ban ID REASON | doctor [--json] | backup [DIRECTORY] | backup-verify DIRECTORY | backup-restore BACKUP NEW_DIRECTORY | backup-prune DIRECTORY --keep=N [--apply]");
    }
    umask(0077);
    if ($command === 'doctor') {
        if (count($argv) > 3 || (isset($argv[2]) && $argv[2] !== '--json')) throw new RuntimeException('Usage: doctor [--json]');
        $report = ForBirds\Doctor::run($config);
        if (($argv[2] ?? '') === '--json') echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        else foreach ($report['checks'] as $check) echo strtoupper($check['status']) . ' ' . $check['name'] . ': ' . $check['message'] . "\n";
        exit($report['ok'] ? 0 : 1);
    }
    if (str_starts_with($command, 'backup')) {
        $backups = new ForBirds\Backup($config);
        if ($command === 'backup' && count($argv) <= 3) {
            echo $backups->create($argv[2] ?? ($config['storage'] . '/backups')) . "\n";
        } elseif ($command === 'backup-verify' && count($argv) === 3) {
            $manifest = $backups->verify($argv[2]);
            echo 'Verified ' . $manifest['id'] . ': ' . count($manifest['files']) . " files.\n";
        } elseif ($command === 'backup-restore' && count($argv) === 4) {
            echo $backups->restore($argv[2], $argv[3]) . "\n";
        } elseif ($command === 'backup-prune' && in_array(count($argv), [4, 5], true)
            && preg_match('/\A--keep=([1-9][0-9]{0,3})\z/', $argv[3], $match) && (!isset($argv[4]) || $argv[4] === '--apply')) {
            $apply = isset($argv[4]);
            foreach ($backups->prune($argv[2], (int) $match[1], $apply) as $name) echo ($apply ? 'Removed ' : 'Would remove ') . $name . "\n";
            if (!$apply) echo "Dry run only; add --apply to delete verified older backups.\n";
        } else throw new RuntimeException('Invalid backup command/arguments.');
        exit;
    }
    // All data-changing CLI commands participate in the same gate as API requests/backups.
    $updater = new ForBirds\SiteUpdater($config);
    $requestGate = $command === 'migrate' ? $updater->migrationRequest() : $updater->enterRequest();
    foreach (['', '/sessions', '/uploads', '/previews', '/avatars'] as $directory) {
        $path = $config['storage'] . $directory;
        if (!is_dir($path) && !mkdir($path, 0700, true)) {
            throw new RuntimeException('Не удалось создать ' . $path);
        }
    }
    $keyPath = $config['storage'] . '/app.key';
    if (!is_file($keyPath)) {
        file_put_contents($keyPath, bin2hex(random_bytes(32)), LOCK_EX);
    }
    chmod($keyPath, 0600);
    $db = Database::connect($config['database']);
    chmod($config['database'], 0600);
    Database::migrate($db);
    if ($command === 'import-network-list') {
        $count = ForBirds\NetworkAccess::import($db, $argv[2] ?? '', $argv[3] ?? '');
        echo "Imported $count network entries.\n";
    } elseif ($command === 'network-status') {
        foreach (['tor', 'i2p'] as $source) {
            $stmt = $db->prepare('SELECT count(*) AS total,max(imported_at) AS updated FROM network_ranges WHERE source=?');
            $stmt->execute([$source]); $row = $stmt->fetch();
            echo $source . ': ' . $row['total'] . ' entries; updated: ' . ($row['updated'] ? gmdate('c', (int) $row['updated']) : 'NEVER') . "\n";
            if (!$row['updated'] || time() - (int) $row['updated'] > 86400) echo "WARNING: list missing or older than 24 hours.\n";
        }
        echo "Active write restrictions (private operator output):\n";
        foreach ($db->query('SELECT id,kind,value,source,reason FROM network_write_bans ORDER BY id') as $ban) echo json_encode($ban, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    } elseif ($command === 'remove-network-ban') {
        if (!ctype_digit($argv[2] ?? '') || !ForBirds\NetworkAccess::removeBan($db, (int) $argv[2], $argv[3] ?? '', null)) throw new RuntimeException('Ban not found or invalid ID.');
        echo "Network write ban removed.\n";
    } elseif ($command === 'prune-identities') {
        $db->prepare("UPDATE posts SET author_ip=NULL,browser_id=NULL,fingerprint=NULL WHERE created_at < strftime('%Y-%m-%dT%H:%M:%SZ','now','-30 days')")->execute();
        $db->prepare('DELETE FROM privacy_access WHERE created_at < ?')->execute([time() - 30 * 86400]);
        $db->prepare('DELETE FROM identity_bans WHERE expires_at <= ?')->execute([time()]);
        echo "Old identity records removed.\n";
    } elseif (in_array($command, ['reindex-media', 'purge-banned-media'], true)) {
        $screening = new ForBirds\MediaBans($db);
        $cursor = $db->query("SELECT * FROM attachments WHERE moderation_state != 'deleted'");
        while ($file = $cursor->fetch()) {
            $path = $config['storage'] . '/uploads/' . $file['storage_name'];
            if (!is_file($path)) continue;
            $hashes = ForBirds\MediaBans::hashes($path, $file['mime_type']);
            $db->prepare('UPDATE attachments SET sha256=?,dhash=?,ahash=? WHERE id=?')->execute([
                $hashes['sha256'], $hashes['dhash'], $hashes['ahash'], $file['id']]);
            if ($command === 'purge-banned-media' && $screening->matches($hashes)) {
                $db->prepare("UPDATE attachments SET moderation_state='deleted' WHERE id=?")->execute([$file['id']]);
                foreach ([$path, (new ForBirds\ImagePreview($config['storage']))->path($file['storage_name']), (new ForBirds\ImagePreview($config['storage']))->path($file['storage_name'], 'jpg')] as $remove) {
                    if (is_file($remove) && !unlink($remove)) throw new RuntimeException('Cannot purge media.');
                }
            }
        }
        if ($command === 'purge-banned-media') {
            foreach ($db->query('SELECT id,avatar_name FROM users WHERE avatar_name IS NOT NULL') as $user) {
                $path = (new ForBirds\ImagePreview($config['storage'], 'avatars'))->path($user['avatar_name']);
                if (is_file($path) && $screening->matches(ForBirds\MediaBans::hashes($path, 'image/jpeg'))) {
                    $db->prepare('UPDATE users SET avatar_name=NULL WHERE id=?')->execute([$user['id']]);
                    if (!unlink($path)) throw new RuntimeException('Cannot purge avatar.');
                }
            }
        }
        echo "Media processing complete.\n";
    } elseif ($command === 'create-admin') {
        $username = $argv[2] ?? '';
        if (!preg_match('/\A[a-zA-Z0-9_]{3,32}\z/', $username)) {
            throw new RuntimeException('Имя: 3–32 латинских буквы, цифры или _.');
        }
        fwrite(STDERR, "Пароль (12–72 байта), ввод через stdin:\n");
        $password = rtrim(fgets(STDIN) ?: '', "\r\n");
        if (strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0")) {
            throw new RuntimeException('Неверная длина пароля.');
        }
        $db->prepare("INSERT INTO users(username,password_hash,role) VALUES (?,?,'admin')")
            ->execute([$username, password_hash($password, PASSWORD_DEFAULT)]);
        echo "Администратор создан.\n";
    } else {
        echo "База данных готова.\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
