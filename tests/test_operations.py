"""Diagnostics, WAL-aware private snapshots, checksums and non-destructive recovery."""
import hashlib
import json
import os
from pathlib import Path
import shlex
import sqlite3
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]


class OperationsTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        self.root = Path(self.tmp.name)
        self.storage = self.root / 'live'
        self.env = {**os.environ, 'FORBIRDS_STORAGE': str(self.storage), 'FORBIRDS_SECURE_COOKIE': '0'}
        self.php = shlex.split(os.environ.get('PHP_BIN', 'php'))
        installed = subprocess.run(self.php + ['bin/console.php', 'install'], cwd=ROOT, env=self.env, capture_output=True, text=True, timeout=30)
        self.assertEqual(installed.returncode, 0, installed.stdout + installed.stderr)
        self.media = 'a' * 48
        self.avatar = 'b' * 48
        self.original = b'original attachment, not a derived cache'
        (self.storage / 'uploads' / self.media).write_bytes(self.original)
        (self.storage / 'avatars' / (self.avatar + '.jpg')).write_bytes(b'processed avatar')
        (self.storage / 'sessions' / 'session-private').write_bytes(b'not backed up')
        (self.storage / 'previews' / (self.media + '.webp')).write_bytes(b'regenerable preview')
        with sqlite3.connect(self.storage / 'forum.sqlite') as db:
            db.execute("INSERT INTO users(id,username,password_hash,role,avatar_name) VALUES (1,'operator','hash','admin',?)", [self.avatar])
            db.execute("INSERT INTO sections(id,slug,title) VALUES (1,'test','Test')")
            db.execute("INSERT INTO threads(id,section_id,title) VALUES (1,1,'Snapshot')")
            db.execute("INSERT INTO posts(id,thread_id,user_id,is_root,body,status) VALUES (1,1,1,1,'Private snapshot body','approved')")
            db.execute("INSERT INTO attachments(post_id,storage_name,original_name,mime_type,byte_size,sha256) VALUES (1,?,'file.txt','text/plain',?,?)",
                       [self.media, len(self.original), hashlib.sha256(self.original).hexdigest()])
        db.close()
        self.copies = self.root / 'copies'

    def call(self, code, **env):
        wrapped = "try { $config=require 'src/bootstrap.php'; $value=(static function($config) { " + code + " })($config); echo json_encode(['ok'=>true,'value'=>$value],JSON_THROW_ON_ERROR); } catch(Throwable $e) { echo json_encode(['ok'=>false,'error'=>$e->getMessage()]); }"
        result = subprocess.run(self.php + ['-r', wrapped], cwd=ROOT, env={**self.env, **env}, capture_output=True, text=True, timeout=45)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        try:
            return json.loads(result.stdout)
        except ValueError:
            self.fail(result.stdout + result.stderr)

    def create(self):
        result = self.call("return (new \\ForBirds\\Backup($config))->create(getenv('OUT'));", OUT=str(self.copies))
        self.assertTrue(result['ok'], result)
        return Path(result['value'])

    def verify(self, backup):
        return self.call("return (new \\ForBirds\\Backup($config))->verify(getenv('BACKUP'));", BACKUP=str(backup))

    def test_doctor_is_read_only_reports_missing_install_and_never_replaces_key(self):
        result = self.call('return \\ForBirds\\Doctor::run($config);')
        self.assertTrue(result['ok'], result)
        self.assertTrue(result['value']['ok'], result)
        encoded = json.dumps(result)
        self.assertNotIn((self.storage / 'app.key').read_text().strip(), encoded)
        self.assertNotIn('Private snapshot body', encoded)
        key = (self.storage / 'app.key').read_bytes()
        (self.storage / 'app.key').write_text('invalid-key')
        report = self.call('return \\ForBirds\\Doctor::run($config);')['value']
        self.assertFalse(report['ok'])
        self.assertEqual((self.storage / 'app.key').read_text(), 'invalid-key')
        (self.storage / 'app.key').write_bytes(key)
        missing = self.root / 'not-installed'
        report = self.call('return \\ForBirds\\Doctor::run($config);', FORBIRDS_STORAGE=str(missing))['value']
        self.assertFalse(report['ok'])
        self.assertFalse(missing.exists(), 'doctor must not perform install side effects')

    def test_doctor_cli_json_and_database_connection_really_read_only(self):
        result = subprocess.run(self.php + ['bin/console.php', 'doctor', '--json'], cwd=ROOT, env=self.env, text=True, capture_output=True, timeout=30)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        self.assertTrue(json.loads(result.stdout)['ok'])
        result = self.call("$db=\\ForBirds\\Database::readOnly($config['database']); $db->exec(\"DELETE FROM posts\"); return true;")
        self.assertFalse(result['ok'])
        with sqlite3.connect(self.storage / 'forum.sqlite') as db:
            self.assertEqual(db.execute('SELECT count(*) FROM posts').fetchone()[0], 1)
        db.close()

    def test_backup_includes_committed_wal_and_referenced_media_not_sessions_or_caches(self):
        # Keep the writer connection alive in the same PHP runtime (also works with WASM VFS locks).
        result = self.call(r"""
            $writer=\ForBirds\Database::connect($config['database']);
            $writer->exec('PRAGMA wal_autocheckpoint=0');
            $writer->exec("INSERT INTO posts(thread_id,body,status) VALUES (1,'Committed WAL reply','pending')");
            $wal=is_file($config['database'].'-wal') && filesize($config['database'].'-wal')>0;
            $path=(new \ForBirds\Backup($config))->create(getenv('OUT'));
            return ['path'=>$path,'wal'=>$wal];
        """, OUT=str(self.copies))
        self.assertTrue(result['ok'], result)
        self.assertTrue(result['value']['wal'])
        backup = Path(result['value']['path'])
        manifest = self.verify(backup)
        self.assertTrue(manifest['ok'], manifest)
        self.assertEqual(set(manifest['value']['files']), {'forum.sqlite', 'app.key', 'uploads/' + self.media, 'avatars/' + self.avatar + '.jpg'})
        self.assertFalse((backup / 'sessions').exists())
        self.assertFalse((backup / 'previews').exists())
        with sqlite3.connect(backup / 'forum.sqlite') as snapshot:
            self.assertEqual(snapshot.execute("SELECT count(*) FROM posts WHERE body='Committed WAL reply'").fetchone()[0], 1)
        snapshot.close()
        self.assertEqual((backup / 'uploads' / self.media).read_bytes(), self.original)
        if os.name != 'nt':
            self.assertEqual(backup.stat().st_mode & 0o777, 0o700)
            self.assertEqual((backup / 'app.key').stat().st_mode & 0o777, 0o600)

    def test_restore_to_new_directory_preserves_data_and_cannot_replace_live_storage(self):
        backup = self.create()
        destination = self.root / 'restored'
        result = self.call("return (new \\ForBirds\\Backup($config))->restore(getenv('BACKUP'),getenv('DEST'));", BACKUP=str(backup), DEST=str(destination))
        self.assertTrue(result['ok'], result)
        self.assertEqual((destination / 'app.key').read_bytes(), (self.storage / 'app.key').read_bytes())
        self.assertEqual((destination / 'uploads' / self.media).read_bytes(), self.original)
        self.assertEqual(list((destination / 'sessions').iterdir()), [])
        for target in [self.storage, destination, self.storage / 'nested-restore']:
            result = self.call("return (new \\ForBirds\\Backup($config))->restore(getenv('BACKUP'),getenv('DEST'));", BACKUP=str(backup), DEST=str(target))
            self.assertFalse(result['ok'], result)
        self.assertEqual((self.storage / 'uploads' / self.media).read_bytes(), self.original)

    def test_missing_or_changed_source_media_fails_without_publishing_partial_backup(self):
        path = self.storage / 'uploads' / self.media
        for mode in ['missing', 'changed']:
            if mode == 'missing': path.unlink()
            else: path.write_bytes(b'changed after indexing')
            result = self.call("return (new \\ForBirds\\Backup($config))->create(getenv('OUT'));", OUT=str(self.copies))
            self.assertFalse(result['ok'], result)
            self.assertEqual(list(self.copies.glob('backup-*')), [])
            self.assertEqual(list(self.copies.glob('.incomplete-*')), [])

    def test_tampering_extra_files_traversal_and_symlinks_are_rejected(self):
        backup = self.create()
        path = backup / 'uploads' / self.media
        original = path.read_bytes()
        path.write_bytes(b'corrupted')
        self.assertFalse(self.verify(backup)['ok'])
        destination = self.root / 'never-restored'
        result = self.call("return (new \\ForBirds\\Backup($config))->restore(getenv('BACKUP'),getenv('DEST'));", BACKUP=str(backup), DEST=str(destination))
        self.assertFalse(result['ok'])
        self.assertFalse(destination.exists())
        path.write_bytes(original)
        (backup / 'extra.php').write_bytes(b'not allowed')
        self.assertFalse(self.verify(backup)['ok'])
        (backup / 'extra.php').unlink()
        manifest_path = backup / 'manifest.json'
        manifest = json.loads(manifest_path.read_text())
        manifest['files']['../outside'] = next(iter(manifest['files'].values()))
        manifest_path.write_text(json.dumps(manifest))
        self.assertFalse(self.verify(backup)['ok'])

    @unittest.skipUnless(hasattr(os, 'symlink'), 'symlink tests require platform support')
    def test_symlinked_media_and_backup_directories_are_not_followed(self):
        path = self.storage / 'uploads' / self.media
        path.unlink()
        external = self.root / 'external'
        external.write_bytes(self.original)
        path.symlink_to(external)
        result = self.call("return (new \\ForBirds\\Backup($config))->create(getenv('OUT'));", OUT=str(self.copies))
        self.assertFalse(result['ok'])
        path.unlink(); path.write_bytes(self.original)
        backup = self.create()
        link = self.root / 'linked-backup'; link.symlink_to(backup, target_is_directory=True)
        self.assertFalse(self.verify(link)['ok'])
        (backup / 'uploads' / self.media).unlink()
        (backup / 'uploads' / self.media).symlink_to(external)
        self.assertFalse(self.verify(backup)['ok'])
        self.assertEqual(external.read_bytes(), self.original)

    def test_backup_gate_fails_fast_with_active_request_and_releases_after_failure(self):
        result = self.call("$gate=(new \\ForBirds\\SiteUpdater($config))->enterRequest(); try { (new \\ForBirds\\Backup($config))->create(getenv('OUT')); } finally { fclose($gate); } return true;", OUT=str(self.copies))
        self.assertFalse(result['ok'])
        self.assertTrue(self.verify(self.create())['ok'])
        marker = self.storage / 'site-update' / 'maintenance'
        marker.write_text('operator maintenance')
        result = self.call("return (new \\ForBirds\\Backup($config))->create(getenv('OUT'));", OUT=str(self.copies))
        self.assertFalse(result['ok'])
        self.assertTrue(marker.exists(), 'backup must never remove updater maintenance markers')

    def test_migration_does_not_bypass_gate_with_environment_flag_alone(self):
        result = self.call("return (new \\ForBirds\\SiteUpdater($config))->migrationRequest();", FORBIRDS_UPDATE_GATE='3')
        self.assertFalse(result['ok'])
        marker = self.storage / 'site-update' / 'maintenance'
        marker.write_text('operator maintenance')
        result = self.call("return (new \\ForBirds\\SiteUpdater($config))->migrationRequest();")
        self.assertFalse(result['ok'])

    def test_retention_is_dry_run_by_default_and_only_deletes_verified_owned_backups(self):
        backups = [self.create() for _ in range(3)]
        unrelated = self.copies / 'my-important-data'; unrelated.mkdir()
        (unrelated / 'keep.txt').write_text('keep')
        args = {'OUT': str(self.copies)}
        result = self.call("return (new \\ForBirds\\Backup($config))->prune(getenv('OUT'),1,false);", **args)
        self.assertTrue(result['ok'], result)
        self.assertEqual(len(result['value']), 2)
        self.assertTrue(all(p.exists() for p in backups))
        result = self.call("return (new \\ForBirds\\Backup($config))->prune(getenv('OUT'),1,true);", **args)
        self.assertTrue(result['ok'], result)
        self.assertEqual(len(list(self.copies.glob('backup-*'))), 1)
        self.assertEqual((unrelated / 'keep.txt').read_text(), 'keep')
        self.assertFalse(self.call("return (new \\ForBirds\\Backup($config))->prune(getenv('OUT'),0,true);", **args)['ok'])

    def test_retention_refuses_corrupted_candidate_before_any_deletion(self):
        backups = [self.create() for _ in range(2)]
        (backups[0] / 'app.key').write_text('corrupt')
        result = self.call("return (new \\ForBirds\\Backup($config))->prune(getenv('OUT'),1,true);", OUT=str(self.copies))
        self.assertFalse(result['ok'])
        self.assertTrue(all(p.exists() for p in backups))
