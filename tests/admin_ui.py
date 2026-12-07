"""Website share editing must enforce the same access and revision rules as sync."""
import json
import hashlib
import struct
import time
import zlib
import re
import subprocess
from pathlib import Path



class AdminShareTests:
    def test_explicit_public_https_configuration_preserves_other_settings(self):
        helper = Path(__file__).resolve().parents[1] / 'scripts/configure-public-url.php'
        original = self.rows('SELECT key,value FROM settings ORDER BY key')
        def run(url):
            if self.container:
                command = ['docker', 'exec', '-i', '--user', 'www-data', self.container, 'php', '/dev/stdin', '/var/www/html', url]
                return subprocess.run(command, input=helper.read_text(encoding='utf-8'), capture_output=True, text=True, timeout=20)
            return subprocess.run([self.php_executable, str(helper), str(Path(self.bootstrap_path).parent), url], capture_output=True, text=True, timeout=20)
        try:
            for invalid in ['http://unsafe.example', 'https://user:secret@example.org', 'https://example.org/?q=1', 'https://example.org/#fragment']:
                rejected = run(invalid)
                self.assertNotEqual(rejected.returncode, 0)
            self.assertEqual(self.rows('SELECT key,value FROM settings ORDER BY key'), original)
            result = run('https://note.etalib.space')
            self.assertEqual(result.returncode, 0, result.stderr)
            after = self.rows('SELECT key,value FROM settings ORDER BY key')
            self.assertEqual([r for r in after if r['key'] != 'site_base_url'], [r for r in original if r['key'] != 'site_base_url'])
            share = self.share()
            page = self.admin().request('/admin/share?share_id=' + str(share['id']))[2]
            self.assertIn(('https://note.etalib.space/s/' + share['slug']).encode(), page)
        finally:
            previous = next(row['value'] for row in original if row['key'] == 'site_base_url')
            self.rows("UPDATE settings SET value='" + previous.replace("'", "''") + "' WHERE key='site_base_url'")

    def test_soft_delete_named_undo_and_permanent_confirmation(self):
        share = self.share(title='Undo <fixture>')
        admin = self.admin()
        page = admin.request('/dashboard')[2]
        token = re.search(rb'name="csrf" value="([^"]+)"', page)[1].decode()
        fields = {'csrf': token, 'share_id': share['id']}
        self.assertEqual(admin.request('/admin/share-delete', fields)[0], 302)
        notice = admin.request('/dashboard')[2]
        self.assertIn(b'data-notice-persistent', notice)
        self.assertIn(b'Undo &lt;fixture&gt;', notice)
        self.assertIn(b'>Undo</button>', notice)
        self.assertIn(b'The share link is inactive', notice)
        deleted = admin.request('/dashboard?status=deleted')[2]
        self.assertIn(b'This cannot be undone.', deleted)
        self.assertIn(b'Undo &lt;fixture&gt;', deleted)
        self.assertEqual(admin.request('/admin/share-restore', fields)[0], 302)
        self.assertIn(b'Share restored.', admin.request('/dashboard')[2])
        self.assertIn(b'PHP83_MARKER', type(self.client)(self.base).request('/s/' + share['slug'])[2])

    def test_english_site_brand_and_password_gate(self):
        admin = self.admin()
        status, _, body = admin.request('/dashboard')
        self.assertEqual(status, 200)
        self.assertIn(b"<html lang='en'>", body)
        self.assertIn(b'SiYuan Share</title>', body)
        share = self.share(password='Gate-Password!')
        visitor = type(self.client)(self.base)
        _, _, gate = visitor.request('/s/' + share['slug'])
        self.assertIn(b'<label for="share-password">Share password</label>', gate)
        self.assertIn(b'data-share-password-toggle', gate)
        _, _, error = visitor.form('/s/' + share['slug'], {'share_password': 'wrong'})
        self.assertIn(b'aria-describedby="share-password-error"', error)
        self.assertIn(b'id="share-password-error" role="alert"', error)

    def editor_fields(self, client, share, **changes):
        path = '/admin/share?share_id=' + str(share['id'])
        status, _, body = client.request(path)
        self.assertEqual(status, 200)
        fields = {'csrf': re.search(rb'name="csrf" value="([^"]+)"', body)[1].decode(),
                  'revision': re.search(rb'name="revision" value="([^"]+)"', body)[1].decode(),
                  'title': self.rows('SELECT title FROM shares WHERE id=' + str(share['id']))[0]['title'], 'slug': share['slug'], 'expires_at': '',
                  'password_mode': 'keep'}
        return path, {**fields, **changes}

    def test_admin_share_editor_access_and_password_lifecycle(self):
        share = self.share(password='Old-Share!')
        visitor = type(self.client)(self.base)
        share_path = '/s/' + share['slug']
        visitor.form(share_path, {'share_password': 'Old-Share!'})
        self.assertIn(b'PHP83_MARKER', visitor.request(share_path)[2])
        admin = self.admin()
        path, fields = self.editor_fields(admin, share, password_mode='set', password='New-Share!', expires_at='2030-12-31T23:59')
        self.assertEqual(type(self.client)(self.base).request(path)[0], 302)
        self.assertEqual(type(self.client)(self.base).request(path, fields)[0], 302)
        self.assertEqual(admin.request(path, {**fields, 'csrf': 'invalid'})[0], 400)
        self.assertEqual(admin.request(path, fields)[0], 302)
        row = self.rows('SELECT * FROM shares WHERE id=' + str(share['id']))[0]
        self.assertNotIn('visitor_limit', row)
        self.assertIsNotNone(row['expires_at'])
        self.assertEqual(row['revision'], int(fields['revision']) + 1)
        self.assertNotIn('New-Share!', row['password_hash'])
        self.assertNotIn(b'PHP83_MARKER', visitor.request(share_path)[2])
        self.assertEqual(visitor.form(share_path, {'share_password': 'New-Share!'})[0], 302)
        self.assertIn(b'PHP83_MARKER', visitor.request(share_path)[2])
        page = admin.request(path)[2]
        self.assertNotIn(b'New-Share!', page)
        self.assertNotIn(row['password_hash'].encode(), page)
        path, fields = self.editor_fields(admin, share, password_mode='remove')
        self.assertEqual(admin.request(path, fields)[0], 302)
        row = self.rows('SELECT * FROM shares WHERE id=' + str(share['id']))[0]
        self.assertIsNone(row['password_hash'])
        self.assertIsNone(row['expires_at'])
        self.assertIn(b'PHP83_MARKER', type(self.client)(self.base).request(share_path)[2])

    def test_admin_share_editor_conflicts_and_validation(self):
        share = self.share()
        reserved = self.share(docId=self.name + '-reserved')
        self.api('shares/delete', {'shareId': reserved['id']})
        admin = self.admin()
        path, fields = self.editor_fields(admin, share)
        before = self.rows('SELECT * FROM shares WHERE id=' + str(share['id']))[0]
        for invalid in [{'slug': reserved['slug']}, {'slug': 'bad/path'}, {'slug': ''},
                        {'expires_at': '2030-02-31T12:00'}, {'password_mode': 'unknown'},
                        {'password_mode': 'set', 'password': ''}]:
            self.assertEqual(admin.request(path, {**fields, **invalid})[0], 400, invalid)
            self.assertEqual(self.rows('SELECT * FROM shares WHERE id=' + str(share['id']))[0], before)
        self.api('shares/access/update', {'shareId': share['id'], 'expiresAt': 1900000000000})
        self.assertEqual(admin.request(path, fields)[0], 409)
        self.assertEqual(self.rows('SELECT expires_at FROM shares WHERE id=' + str(share['id']))[0]['expires_at'], 1900000000)
        # Stale form re-submission is still stale, rather than silently rebased.
        self.assertEqual(admin.request(path, fields)[0], 409)
        self.api('shares/delete', {'shareId': share['id']})
        self.assertEqual(admin.request(path)[0], 404)
        self.assertEqual(admin.request(path, fields)[0], 404)

    def test_admin_share_editor_owner_and_slug(self):
        share = self.share()
        owner_id = self.rows('SELECT user_id FROM shares WHERE id=' + str(share['id']))[0]['user_id']
        admin = self.admin()
        path, fields = self.editor_fields(admin, share, slug='edit' + self.name.replace('_', ''), title='<Title & notes>')
        self.assertEqual(admin.request(path, fields)[0], 302)
        row = self.rows('SELECT * FROM shares WHERE id=' + str(share['id']))[0]
        self.assertEqual(row['user_id'], owner_id)
        self.assertEqual(row['slug'], fields['slug'])
        self.assertIn(b'&lt;Title &amp; notes&gt;', admin.request(path)[2])
        self.assertIn(b'PHP83_MARKER', type(self.client)(self.base).request('/s/' + fields['slug'])[2])
        self.assertNotIn(b'PHP83_MARKER', type(self.client)(self.base).request('/s/' + share['slug'])[2])

    def test_admin_shares_all_results_and_retired_fields(self):
        for n in range(13):
            self.share(docId=self.name + '-card-' + str(n), title=self.name + '-card-' + str(n))
        page = self.client.request('/dashboard?share_search=' + self.name + '-card-&share_page=99&share_size=1')[2]
        self.assertEqual(page.count(b'class="share-card"'), 13)
        self.assertNotIn(b'Page ', page)
        self.assertNotIn(b'Visitors', page)
        self.assertIn(b'controls.js', page)
        self.assertIn(b'data-confirm-message', self.client.request('/admin')[2])

    def test_admin_image_compression_settings_and_action(self):
        admin = self.admin()
        page = admin.request('/admin')[2]
        self.assertIn(b'id="image-compression"', page)
        self.assertIn(b'Image compression', page)
        self.assertIn(b'Pending review', page)
        self.assertNotIn(b'TinyPNG', page)
        section = page.split(b'id="image-compression"', 1)[1].split(b'</section>', 1)[0]
        self.assertNotIn(b'style=', section)

        self.assertEqual(type(self.client)(self.base).request('/admin/images/status')[0], 302)
        self.assertEqual(admin.request('/admin/images/compress', {'csrf': 'invalid'})[0], 400)
        self.assertEqual(admin.request('/admin/images/compress-stop', {'csrf': 'invalid'})[0], 400)
        code, headers, data = admin.request('/admin/images/status')
        self.assertEqual(headers['Cache-Control'], 'no-store')
        self.assertEqual(code, 200)
        status = json.loads(data.decode('utf-8'))
        payload = status.get('data', status)
        self.assertIn('total_images', payload)
        self.assertIn('compressed_images', payload)
        self.assertIn('pending_images', payload)
        self.assertIn('tools', payload)
        self.assertIn('background_task', payload)

        token = re.search(rb'name="csrf" value="([^"]+)"', page)[1].decode()
        resp_code, _, _ = admin.request('/admin/images/compress', {'csrf': token})
        self.assertEqual(resp_code, 302)
        after_page = admin.request('/admin')[2]
        self.assertTrue(b'Background image optimization' in after_page or b'No pending images' in after_page)

        # Test stop endpoint
        stop_code, _, _ = admin.request('/admin/images/compress-stop', {'csrf': token})
        self.assertEqual(stop_code, 302)

    def test_uploaded_images_queue_after_commit_and_preserve_snapshot(self):
        def chunk(kind, data):
            return struct.pack('>I', len(data)) + kind + data + struct.pack('>I', zlib.crc32(kind + data))
        pixels = b''.join(b'\0' + bytes([20, 100, 210]) * 100 for _ in range(100))
        png = b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', struct.pack('>IIBBBBB', 100, 100, 8, 2, 0, 0, 0)) + chunk(b'IDAT', zlib.compress(pixels, 0)) + chunk(b'IEND', b'')
        metadata = {'docId': self.name, 'title': 'Queued image', 'markdown': '![Image](assets/queued.png)'}
        status, _, body = self.client.request('/api/v1/shares/doc',
            {'metadata': json.dumps(metadata), 'assetPaths[]': 'assets/queued.png'}, {'X-Api-Key': self.key},
            files={'assets[]': ('queued.png', png)})
        self.assertEqual(status, 200, body)
        share = json.loads(body)['data']['share']
        deadline = time.monotonic() + 10
        while True:
            row = self.rows('SELECT * FROM share_assets WHERE share_id=' + str(share['id']))[0]
            if row['compressed_at']:
                break
            self.assertLess(time.monotonic(), deadline, 'Automatic image worker did not finish')
            time.sleep(0.05)
        self.assertEqual(row['asset_hash'], hashlib.sha256(png).hexdigest())
        self.assertEqual(row['original_size_bytes'], len(png))
        self.assertLess(row['size_bytes'], len(png))
        snapshot = self.api('shares/snapshot', {'shareId': share['id']})
        self.assertEqual(snapshot['assets'][0]['hash'], hashlib.sha256(png).hexdigest())

    def _run_app_php(self, code, *args):
        if self.container:
            cmd = ['docker', 'exec', '-i', '--user', 'www-data', self.container, 'php', '/dev/stdin', '/var/www/html/bootstrap.php', *args]
            result = subprocess.run(cmd, input=code, capture_output=True, text=True, timeout=30)
        else:
            result = subprocess.run([self.php_executable, '-r', code.lstrip('<?php\n'), self.bootstrap_path, *args], capture_output=True, text=True, timeout=30)
        self.assertEqual(result.returncode, 0, result.stdout + result.stderr)
        return result.stdout

    def _run_cleanup_cli(self, *args):
        helper = Path(__file__).resolve().parents[1] / 'scripts/cleanup-storage.php'
        if self.container:
            cmd = ['docker', 'exec', '-i', '--user', 'www-data', self.container, 'php', '/dev/stdin', '/var/www/html', *args]
            return subprocess.run(cmd, input=helper.read_text(encoding='utf-8'), capture_output=True, text=True, timeout=30)
        return subprocess.run([self.php_executable, str(helper), str(Path(self.bootstrap_path).parent), *args], capture_output=True, text=True, timeout=30)

    def test_admin_storage_cleanup_auth_and_ui(self):
        admin = self.admin()
        page = admin.request('/admin')[2]
        self.assertIn(b'id="storage-cleanup"', page)
        self.assertIn(b'Storage maintenance', page)
        self.assertNotIn(b'data-scan', page)
        self.assertNotIn(b'data-report', page)
        section = page.split(b'id="storage-cleanup"', 1)[1].split(b'</section>', 1)[0]
        self.assertNotIn(b'style=', section)

        stranger = type(self.client)(self.base)
        self.assertEqual(stranger.request('/admin/storage-cleanup/report')[0], 302)
        for endpoint in [
            '/admin/storage-cleanup/inspect',
            '/admin/storage-cleanup/clean-physical',
            '/admin/storage-cleanup/clean-unreferenced',
            '/admin/storage-cleanup/clean-broken',
        ]:
            self.assertEqual(stranger.request(endpoint, {'csrf': 'x'})[0], 302)
            self.assertEqual(admin.request(endpoint, {'csrf': 'invalid'})[0], 400)

        code, headers, body = admin.request('/admin/storage-cleanup/report')
        self.assertEqual(code, 200)
        self.assertEqual(headers['Cache-Control'], 'no-store')
        payload = json.loads(body.decode('utf-8'))['data']
        for key in ('active_recorded_bytes', 'deleted_recorded_bytes', 'asset_recorded_bytes', 'disk_uploads_bytes', 'disk_overhead_bytes'):
            self.assertIn(key, payload['overview'])

    def test_storage_cleanup_physical_orphans_grace_and_locks(self):
        metadata = {'docId': self.name + '-phys', 'title': 'Physical test', 'markdown': '[kept](assets/kept.txt)'}
        status, _, body = self.client.request(
            '/api/v1/shares/doc',
            {'metadata': json.dumps(metadata), 'assetPaths[]': 'assets/kept.txt', 'assetDocIds[]': self.name + '-phys'},
            {'X-Api-Key': self.key},
            files={'assets[]': ('kept.txt', b'KEPT_BYTES_12345')},
        )
        self.assertEqual(status, 200, body)
        share_id = json.loads(body)['data']['share']['id']
        kept_rel = self.rows(f'SELECT file_path FROM share_assets WHERE share_id={int(share_id)}')[0]['file_path']

        old_gen = 'a' * 32
        old_lock_id = 'b' * 32
        fresh_lock_id = 'c' * 32
        expired_upload_id = 'd' * 32
        setup_php = """<?php
define('SIYUAN_CLI_BOOTSTRAP_ONLY', true);
require $argv[1];
$sid = (int)$argv[2];
$oldGen = $argv[3];
$oldLockId = $argv[4];
$freshLockId = $argv[5];
$expiredUploadId = $argv[6];
$root = $config['uploads_dir'];
$oldTime = time() - 7200;
$lockOldTime = time() - 90000;
$files = [
    $root . '/shares/' . $sid . '/assets/old-legacy.txt' => ['OLD_LEGACY', $oldTime],
    $root . '/shares/' . $sid . '/versions/' . $oldGen . '/assets/old-ver.txt' => ['OLD_VERSION', $oldTime],
    $root . '/shares/' . $sid . '/assets/fresh-orphan.txt' => ['FRESH_ORPHAN', time()],
    $root . '/shares/999999/assets/ghost.txt' => ['ORPHAN_SHARE', $oldTime],
    $root . '/staging/image-compression-deadbeef/tmp.png' => ['STALE_STAGING', $oldTime],
    $root . '/.locks/' . $oldLockId . '.lock' => ['', $lockOldTime],
    $root . '/.locks/' . $freshLockId . '.lock' => ['', time()],
    $root . '/chunks/' . $expiredUploadId . '/part0' => ['EXPIRED_CHUNK', $oldTime],
];
foreach ($files as $path => [$content, $mtime]) {
    ensure_dir(dirname($path));
    file_put_contents($path, $content);
    touch($path, $mtime);
}
touch($root . '/shares/' . $sid . '/versions/' . $oldGen, $oldTime);
touch($root . '/shares/999999', $oldTime);
touch($root . '/staging/image-compression-deadbeef', $oldTime);
$pdo = db();
$oldIso = date('Y-m-d H:i:s', time() - 10800);
$pdo->prepare('INSERT INTO share_uploads (upload_id, user_id, type, status, created_at, updated_at) VALUES (?, 1, "doc", "pending", ?, ?)')
    ->execute([$expiredUploadId, $oldIso, $oldIso]);
echo 'OK';
"""
        cleanup_php = """<?php
define('SIYUAN_CLI_BOOTSTRAP_ONLY', true);
require $argv[1];
$sid = (int)$argv[2];
$freshLockId = $argv[3];
$root = $config['uploads_dir'];
@unlink($root . '/shares/' . $sid . '/assets/fresh-orphan.txt');
@unlink($root . '/.locks/' . $freshLockId . '.lock');
"""
        check_php = """<?php
define('SIYUAN_CLI_BOOTSTRAP_ONLY', true);
require $argv[1];
$sid = (int)$argv[2];
$keptRel = $argv[3];
$oldGen = $argv[4];
$oldLockId = $argv[5];
$freshLockId = $argv[6];
$expiredUploadId = $argv[7];
$root = $config['uploads_dir'];
echo json_encode([
    'kept' => is_file($root . '/' . $keptRel),
    'old_legacy' => is_file($root . '/shares/' . $sid . '/assets/old-legacy.txt'),
    'old_ver' => is_file($root . '/shares/' . $sid . '/versions/' . $oldGen . '/assets/old-ver.txt'),
    'fresh_orphan' => is_file($root . '/shares/' . $sid . '/assets/fresh-orphan.txt'),
    'orphan_share' => is_dir($root . '/shares/999999'),
    'stale_staging' => is_dir($root . '/staging/image-compression-deadbeef'),
    'old_lock' => is_file($root . '/.locks/' . $oldLockId . '.lock'),
    'fresh_lock' => is_file($root . '/.locks/' . $freshLockId . '.lock'),
    'expired_chunk' => is_dir($root . '/chunks/' . $expiredUploadId),
]);
"""
        self._run_app_php(setup_php, str(share_id), old_gen, old_lock_id, fresh_lock_id, expired_upload_id)
        try:
            admin = self.admin()
            token = self.csrf(admin, '/admin')
            code, _, body = admin.request(
                '/admin/storage-cleanup/inspect',
                {'csrf': token},
                {'Accept': 'application/json'},
            )
            self.assertEqual(code, 200, body)
            report = json.loads(body.decode('utf-8'))['data']['report']
            orphan_paths = {item['path'] for item in report['physical']['orphan_files']}
            self.assertIn(f'shares/{share_id}/assets/old-legacy.txt', orphan_paths)
            self.assertIn(f'shares/{share_id}/versions/{old_gen}/assets/old-ver.txt', orphan_paths)
            self.assertIn('shares/999999/assets/ghost.txt', orphan_paths)
            self.assertNotIn(f'shares/{share_id}/assets/fresh-orphan.txt', orphan_paths)
            self.assertNotIn(kept_rel, orphan_paths)

            temp_paths = {item['path'] for item in report['physical']['stale_temp_dirs']}
            self.assertIn('staging/image-compression-deadbeef', temp_paths)
            stale_upload_ids = {item['upload_id'] for item in report['physical']['stale_uploads']}
            self.assertIn(expired_upload_id, stale_upload_ids)
            lock_paths = {item['path'] for item in report['physical']['stale_locks']}
            self.assertIn(f'.locks/{old_lock_id}.lock', lock_paths)
            self.assertNotIn(f'.locks/{fresh_lock_id}.lock', lock_paths)

            code, _, clean_body = admin.request(
                '/admin/storage-cleanup/clean-physical',
                {'csrf': token},
                {'Accept': 'application/json'},
            )
            self.assertEqual(code, 200, clean_body)
            clean_data = json.loads(clean_body.decode('utf-8'))['data']
            self.assertGreaterEqual(clean_data['deleted_orphan_files'], 3)
            self.assertGreaterEqual(clean_data['deleted_temp_dirs'], 1)
            self.assertGreaterEqual(clean_data['deleted_uploads'], 1)
            self.assertGreaterEqual(clean_data['deleted_locks'], 1)

            state = json.loads(self._run_app_php(check_php, str(share_id), kept_rel, old_gen, old_lock_id, fresh_lock_id, expired_upload_id))
            self.assertTrue(state['kept'])
            self.assertFalse(state['old_legacy'])
            self.assertFalse(state['old_ver'])
            self.assertTrue(state['fresh_orphan'])
            self.assertFalse(state['orphan_share'])
            self.assertFalse(state['stale_staging'])
            self.assertFalse(state['old_lock'])
            self.assertTrue(state['fresh_lock'])
            self.assertFalse(state['expired_chunk'])
        finally:
            self._run_app_php(cleanup_php, str(share_id), fresh_lock_id)

    def test_storage_cleanup_logical_unreferenced_references_and_conflicts(self):
        markdown = (
            '![normal](assets/md-normal.png)\n\n'
            '![encoded](assets/space%20name.png)\n\n'
            '![parens](assets/fig(1).png)\n\n'
            '<img src="assets/html-img.png" style="width: 240px;">\n\n'
            'Emoji :party: and [comment](/uploads/comment-files/1/kept-comment.txt)\n'
        )
        assets = [
            ('assets/share-icons/doc-icon.png', b'ICON_BYTES'),
            ('assets/md-normal.png', b'MD_NORMAL_BYTES'),
            ('assets/space name.png', b'SPACE_NAME_BYTES'),
            ('assets/fig(1).png', b'FIG_PARENS_BYTES'),
            ('assets/html-img.png', b'HTML_IMG_BYTES'),
            ('emojis/party-01.png', b'EMOJI_BYTES'),
            ('comment-files/1/kept-comment.txt', b'COMMENT_BYTES'),
            ('assets/unused-one.png', b'UNUSED_ONE_BYTES_12345'),
            ('assets/unused-two.png', b'UNUSED_TWO_BYTES_67890'),
        ]
        meta = {
            'docId': self.name + '-log',
            'title': 'Logical test',
            'docs': [{
                'docId': self.name + '-log',
                'title': 'Logical test',
                'icon': 'assets/share-icons/doc-icon.png',
                'markdown': markdown,
            }],
        }
        boundary = '----StorageTestBoundary' + self.name
        parts = [f'--{boundary}\r\nContent-Disposition: form-data; name="metadata"\r\n\r\n{json.dumps(meta)}\r\n'.encode()]
        for idx, (asset_path, content) in enumerate(assets):
            parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="assetPaths[]"\r\n\r\n{asset_path}\r\n'.encode())
            parts.append(f'--{boundary}\r\nContent-Disposition: form-data; name="assetDocIds[]"\r\n\r\n{self.name}-log\r\n'.encode())
            parts.append(
                f'--{boundary}\r\nContent-Disposition: form-data; name="assets[]"; filename="f{idx}.bin"\r\nContent-Type: application/octet-stream\r\n\r\n'.encode()
                + content + b'\r\n'
            )
        payload = b''.join(parts) + f'--{boundary}--\r\n'.encode()
        status, _, body = self.client.request(
            '/api/v1/shares/doc',
            payload,
            {'X-Api-Key': self.key, 'Content-Type': f'multipart/form-data; boundary={boundary}'},
        )
        self.assertEqual(status, 200, body)
        share = json.loads(body)['data']['share']
        share_id = int(share['id'])

        # Soft-deleted share must never appear in Category B unreferenced list.
        trash_status, _, trash_body = self.client.request(
            '/api/v1/shares/doc',
            {'metadata': json.dumps({'docId': self.name + '-trash', 'title': 'Trash share', 'markdown': 'no image'}), 'assetPaths[]': 'assets/trash-kept.png'},
            {'X-Api-Key': self.key},
            files={'assets[]': ('trash-kept.png', b'TRASH_KEPT_BYTES')},
        )
        self.assertEqual(trash_status, 200, trash_body)
        trash_share_id = int(json.loads(trash_body)['data']['share']['id'])
        self.api('shares/delete', {'shareId': trash_share_id})

        admin = self.admin()
        token = self.csrf(admin, '/admin')
        code, _, inspect_body = admin.request('/admin/storage-cleanup/inspect', {'csrf': token}, {'Accept': 'application/json'})
        self.assertEqual(code, 200, inspect_body)
        report = json.loads(inspect_body.decode('utf-8'))['data']['report']

        share_unref = [item for item in report['unreferenced_assets'] if item['share_id'] == share_id]
        self.assertEqual([item['asset_path'] for item in share_unref], ['assets/unused-one.png', 'assets/unused-two.png'])
        trash_unref = [item for item in report['unreferenced_assets'] if item['share_id'] == trash_share_id]
        self.assertEqual(trash_unref, [])
        self.assertGreaterEqual(report['soft_deleted_shares']['count'], 1)

        admin_page = admin.request('/admin')[2]
        self.assertIn(b'assets/unused-one.png', admin_page)
        self.assertIn(b'Open trash', admin_page)

        unused_one = share_unref[0]
        unused_two = share_unref[1]
        before_share = self.rows(f'SELECT revision, size_bytes FROM shares WHERE id={share_id}')[0]

        # Delete only unused-one.png
        code, _, del_body = admin.request(
            '/admin/storage-cleanup/clean-unreferenced',
            {'csrf': token, 'asset_ids[]': str(unused_one['id']), f'revisions[{share_id}]': str(unused_one['share_revision'])},
            {'Accept': 'application/json'},
        )
        self.assertEqual(code, 200, del_body)
        del_data = json.loads(del_body.decode('utf-8'))['data']
        self.assertEqual(del_data['deleted_count'], 1)
        self.assertEqual(del_data['freed_bytes'], len(b'UNUSED_ONE_BYTES_12345'))
        after_share = self.rows(f'SELECT revision, size_bytes FROM shares WHERE id={share_id}')[0]
        self.assertEqual(after_share['revision'], before_share['revision'] + 1)
        self.assertLess(after_share['size_bytes'], before_share['size_bytes'])

        # Stale revision must be skipped safely without deleting unused-two.png
        code, _, stale_body = admin.request(
            '/admin/storage-cleanup/clean-unreferenced',
            {'csrf': token, 'asset_ids[]': str(unused_two['id']), f'revisions[{share_id}]': str(unused_one['share_revision'])},
            {'Accept': 'application/json'},
        )
        self.assertEqual(code, 200, stale_body)
        stale_data = json.loads(stale_body.decode('utf-8'))['data']
        self.assertEqual(stale_data['deleted_count'], 0)
        self.assertEqual(stale_data['skipped_conflict'], 1)
        self.assertEqual(len(self.rows(f'SELECT id FROM share_assets WHERE id={int(unused_two["id"])}')), 1)

        # Shared file_path across two shares must keep the physical file when only share1's row is removed
        other_share = self.share(docId=self.name + '-shared-target', markdown='other')
        clone_php = """<?php
define('SIYUAN_CLI_BOOTSTRAP_ONLY', true);
require $argv[1];
$otherSid = (int)$argv[2];
$filePath = $argv[3];
db()->prepare('INSERT INTO share_assets (share_id, doc_id, asset_path, file_path, size_bytes, created_at) VALUES (?, ?, ?, ?, ?, ?)')
    ->execute([$otherSid, 'doc', 'assets/shared-copy.png', $filePath, 22, now()]);
"""
        self._run_app_php(clone_php, str(other_share['id']), unused_two['file_path'])
        code, _, shared_del_body = admin.request(
            '/admin/storage-cleanup/clean-unreferenced',
            {'csrf': token, 'asset_ids[]': str(unused_two['id']), f'revisions[{share_id}]': str(after_share['revision'])},
            {'Accept': 'application/json'},
        )
        self.assertEqual(code, 200, shared_del_body)
        self.assertEqual(json.loads(shared_del_body.decode('utf-8'))['data']['deleted_count'], 1)
        exists_php = """<?php
define('SIYUAN_CLI_BOOTSTRAP_ONLY', true);
require $argv[1];
echo is_file($config['uploads_dir'] . '/' . $argv[2]) ? '1' : '0';
"""
        self.assertEqual(self._run_app_php(exists_php, unused_two['file_path']).strip(), '1')

    def test_storage_cleanup_broken_references_and_cli(self):
        meta = {'docId': self.name + '-broken', 'title': 'Broken test', 'markdown': '[m](assets/missing.txt)'}
        status, _, body = self.client.request(
            '/api/v1/shares/doc',
            {'metadata': json.dumps(meta), 'assetPaths[]': 'assets/missing.txt'},
            {'X-Api-Key': self.key},
            files={'assets[]': ('missing.txt', b'BROKEN_FILE_BYTES')},
        )
        self.assertEqual(status, 200, body)
        share_id = int(json.loads(body)['data']['share']['id'])
        asset_row = self.rows(f'SELECT id, file_path FROM share_assets WHERE share_id={share_id}')[0]

        delete_backing_php = """<?php
define('SIYUAN_CLI_BOOTSTRAP_ONLY', true);
require $argv[1];
@unlink($config['uploads_dir'] . '/' . $argv[2]);
"""
        self._run_app_php(delete_backing_php, asset_row['file_path'])

        admin = self.admin()
        token = self.csrf(admin, '/admin')
        code, _, inspect_body = admin.request('/admin/storage-cleanup/inspect', {'csrf': token}, {'Accept': 'application/json'})
        self.assertEqual(code, 200, inspect_body)
        report = json.loads(inspect_body.decode('utf-8'))['data']['report']
        broken_ids = [item['id'] for item in report['broken_assets'] if item['share_id'] == share_id]
        self.assertEqual(broken_ids, [asset_row['id']])
        self.assertFalse(any(item['id'] == asset_row['id'] for item in report['unreferenced_assets']))

        rev = self.rows(f'SELECT revision FROM shares WHERE id={share_id}')[0]['revision']
        code, _, clean_body = admin.request(
            '/admin/storage-cleanup/clean-broken',
            {'csrf': token, 'asset_ids[]': str(asset_row['id']), f'revisions[{share_id}]': str(rev)},
            {'Accept': 'application/json'},
        )
        self.assertEqual(code, 200, clean_body)
        self.assertEqual(json.loads(clean_body.decode('utf-8'))['data']['deleted_count'], 1)
        self.assertEqual(self.rows(f'SELECT id FROM share_assets WHERE id={int(asset_row["id"])}'), [])

        # Verify CLI inspect and clean-physical
        cli_orphan_php = """<?php
define('SIYUAN_CLI_BOOTSTRAP_ONLY', true);
require $argv[1];
$path = $config['uploads_dir'] . '/shares/888888/cli-orphan.txt';
ensure_dir(dirname($path));
file_put_contents($path, 'CLI_ORPHAN_BYTES');
touch($path, time() - 120);
touch(dirname($path), time() - 120);
"""
        self._run_app_php(cli_orphan_php)
        inspect_cli = self._run_cleanup_cli('--inspect')
        self.assertEqual(inspect_cli.returncode, 0, inspect_cli.stdout + inspect_cli.stderr)
        cli_report = json.loads(inspect_cli.stdout)
        self.assertIn('overview', cli_report)

        clean_cli = self._run_cleanup_cli('--clean-physical', '--grace=30')
        self.assertEqual(clean_cli.returncode, 0, clean_cli.stdout + clean_cli.stderr)
        cli_res = json.loads(clean_cli.stdout)
        self.assertGreaterEqual(cli_res['deleted_orphan_files'], 1)
        self.assertNotEqual(self._run_cleanup_cli('--unknown-flag').returncode, 0)

