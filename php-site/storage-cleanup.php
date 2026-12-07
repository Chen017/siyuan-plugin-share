<?php
declare(strict_types=1);

// Storage inspection, orphan/temp/lock cleanup, and unreferenced asset diagnostics.

function storage_cleanup_grace_seconds(?int $override = null): int {
    global $config;
    $value = $override ?? (int)($config['storage_cleanup_grace_seconds'] ?? 1800);
    return max(0, $value);
}

function storage_cleanup_lock_ttl_seconds(?int $override = null): int {
    global $config;
    $value = $override ?? (int)($config['storage_cleanup_lock_ttl_seconds'] ?? 86400);
    return max(0, $value);
}

function storage_cleanup_report_file(): string {
    global $config;
    $directory = dirname((string)$config['db_path']);
    ensure_dir($directory);
    return $directory . '/storage-cleanup-report.json';
}

function storage_cleanup_load_report(): ?array {
    $file = storage_cleanup_report_file();
    if (!is_file($file)) {
        return null;
    }
    $lock = @fopen($file . '.lock', 'c');
    if ($lock === false) {
        return null;
    }
    try {
        if (!flock($lock, LOCK_SH)) {
            return null;
        }
        $raw = @file_get_contents($file);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    } finally {
        fclose($lock);
    }
}

function storage_cleanup_save_report(array $report): void {
    $file = storage_cleanup_report_file();
    $lock = fopen($file . '.lock', 'c');
    if ($lock === false) {
        throw new RuntimeException('Unable to open storage inspection lock');
    }
    $tmp = null;
    try {
        if (!flock($lock, LOCK_EX)) {
            throw new RuntimeException('Unable to lock storage inspection report');
        }
        $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $json = json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (file_put_contents($tmp, $json) === false || !@rename($tmp, $file)) {
            throw new RuntimeException('Unable to save storage inspection report');
        }
    } finally {
        if ($tmp !== null && is_file($tmp)) {
            @unlink($tmp);
        }
        fclose($lock);
    }
}

function storage_cleanup_uploads_root(): ?string {
    global $config;
    $dir = (string)($config['uploads_dir'] ?? '');
    if ($dir === '' || !is_dir($dir)) {
        return null;
    }
    $real = realpath($dir);
    return $real !== false ? $real : null;
}

function storage_cleanup_is_within_root(string $path, string $root): bool {
    $normPath = rtrim(str_replace('\\', '/', $path), '/');
    $normRoot = rtrim(str_replace('\\', '/', $root), '/');
    if (PHP_OS_FAMILY === 'Windows') {
        $normPath = strtolower($normPath);
        $normRoot = strtolower($normRoot);
    }
    return $normPath !== '' && $normRoot !== '' && $normPath !== $normRoot && str_starts_with($normPath, $normRoot . '/');
}

function storage_cleanup_dir_stats(string $dir): array {
    if (!is_dir($dir)) {
        return ['bytes' => 0, 'files' => 0];
    }
    $bytes = 0;
    $files = 0;
    try {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($iterator as $item) {
            if ($item->isLink() || !$item->isFile()) {
                continue;
            }
            $files++;
            $bytes += max(0, (int)$item->getSize());
        }
    } catch (Throwable $ignored) {
    }
    return ['bytes' => $bytes, 'files' => $files];
}

function storage_cleanup_prune_empty_dirs(string $dir, string $uploadsRoot): void {
    $protected = [
        $uploadsRoot,
        $uploadsRoot . DIRECTORY_SEPARATOR . 'shares',
        $uploadsRoot . DIRECTORY_SEPARATOR . 'chunks',
        $uploadsRoot . DIRECTORY_SEPARATOR . 'staging',
        $uploadsRoot . DIRECTORY_SEPARATOR . '.locks',
    ];
    $normProtected = [];
    foreach ($protected as $p) {
        $normProtected[] = PHP_OS_FAMILY === 'Windows' ? strtolower(rtrim($p, '/\\')) : rtrim($p, '/\\');
    }
    $cursor = $dir;
    while (storage_cleanup_is_within_root($cursor, $uploadsRoot)) {
        $normCursor = PHP_OS_FAMILY === 'Windows' ? strtolower(rtrim($cursor, '/\\')) : rtrim($cursor, '/\\');
        if (in_array($normCursor, $normProtected, true)) {
            break;
        }
        if (!@rmdir($cursor)) {
            break;
        }
        $cursor = dirname($cursor);
    }
}

function get_storage_cleanup_overview(PDO $pdo): array {
    global $config;
    $shareRow = $pdo->query("SELECT
        COALESCE(SUM(CASE WHEN deleted_at IS NULL THEN size_bytes ELSE 0 END), 0) AS active_bytes,
        COALESCE(SUM(CASE WHEN deleted_at IS NOT NULL THEN size_bytes ELSE 0 END), 0) AS deleted_bytes,
        COALESCE(SUM(CASE WHEN deleted_at IS NOT NULL THEN 1 ELSE 0 END), 0) AS deleted_count
        FROM shares")->fetch(PDO::FETCH_ASSOC) ?: [];
    $assetRow = $pdo->query("SELECT
        COUNT(*) AS asset_count,
        COALESCE(SUM(size_bytes), 0) AS asset_bytes
        FROM share_assets")->fetch(PDO::FETCH_ASSOC) ?: [];
    $docBytes = (int)$pdo->query("SELECT COALESCE(SUM(size_bytes), 0) FROM share_docs")->fetchColumn();
    $diskStats = storage_cleanup_dir_stats((string)($config['uploads_dir'] ?? ''));

    $assetBytes = max(0, (int)($assetRow['asset_bytes'] ?? 0));
    $diskBytes = max(0, (int)($diskStats['bytes'] ?? 0));

    return [
        'active_recorded_bytes' => max(0, (int)($shareRow['active_bytes'] ?? 0)),
        'deleted_recorded_bytes' => max(0, (int)($shareRow['deleted_bytes'] ?? 0)),
        'deleted_share_count' => max(0, (int)($shareRow['deleted_count'] ?? 0)),
        'asset_recorded_bytes' => $assetBytes,
        'asset_count' => max(0, (int)($assetRow['asset_count'] ?? 0)),
        'doc_recorded_bytes' => max(0, $docBytes),
        'disk_uploads_bytes' => $diskBytes,
        'disk_uploads_files' => max(0, (int)($diskStats['files'] ?? 0)),
        'disk_overhead_bytes' => max(0, $diskBytes - $assetBytes),
    ];
}

function storage_cleanup_scan_physical(PDO $pdo, array $options = []): array {
    $now = time();
    $grace = storage_cleanup_grace_seconds(isset($options['grace_seconds']) ? (int)$options['grace_seconds'] : null);
    $lockTtl = storage_cleanup_lock_ttl_seconds(isset($options['lock_ttl_seconds']) ? (int)$options['lock_ttl_seconds'] : null);
    $chunkTtl = isset($options['chunk_ttl_seconds']) ? max(0, (int)$options['chunk_ttl_seconds']) : chunk_cleanup_settings()[0];

    $referencedFiles = [];
    foreach ($pdo->query('SELECT file_path FROM share_assets')->fetchAll(PDO::FETCH_COLUMN) as $rawPath) {
        $clean = sanitize_asset_path((string)$rawPath);
        if ($clean !== '') {
            $referencedFiles[$clean] = true;
        }
    }

    $existingShareIds = [];
    foreach ($pdo->query('SELECT id FROM shares')->fetchAll(PDO::FETCH_COLUMN) as $sid) {
        $id = (int)$sid;
        if ($id > 0) {
            $existingShareIds[$id] = true;
        }
    }

    $activeUploadIds = [];
    foreach ($pdo->query('SELECT upload_id FROM share_uploads')->fetchAll(PDO::FETCH_COLUMN) as $uid) {
        $cleanUid = sanitize_upload_id((string)$uid);
        if ($cleanUid !== '') {
            $activeUploadIds[$cleanUid] = true;
        }
    }

    $staleUploads = [];
    $cutoff = date('Y-m-d H:i:s', $now - $chunkTtl);
    $stmt = $pdo->prepare('SELECT upload_id, reserved_bytes, updated_at FROM share_uploads WHERE updated_at < ? ORDER BY updated_at ASC');
    $stmt->execute([$cutoff]);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $uploadId = sanitize_upload_id((string)($row['upload_id'] ?? ''));
        if ($uploadId === '') {
            continue;
        }
        $lock = lock_upload_session($uploadId, false);
        if ($lock === false) {
            continue;
        }
        fclose($lock);
        $chunkStats = storage_cleanup_dir_stats(upload_chunks_dir($uploadId));
        $stagingStats = storage_cleanup_dir_stats(upload_staging_dir($uploadId));
        $staleUploads[] = [
            'upload_id' => $uploadId,
            'reserved_bytes' => max(0, (int)($row['reserved_bytes'] ?? 0)),
            'size_bytes' => $chunkStats['bytes'] + $stagingStats['bytes'],
            'files' => $chunkStats['files'] + $stagingStats['files'],
            'updated_at' => (string)($row['updated_at'] ?? ''),
        ];
    }

    $uploadsRoot = storage_cleanup_uploads_root();
    $staleTempDirs = [];
    $orphanFiles = [];
    $staleLocks = [];

    if ($uploadsRoot !== null) {
        foreach (['chunks', 'staging'] as $bucket) {
            $bucketDir = $uploadsRoot . DIRECTORY_SEPARATOR . $bucket;
            if (!is_dir($bucketDir)) {
                continue;
            }
            $items = @scandir($bucketDir);
            if ($items === false) {
                continue;
            }
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $dirPath = $bucketDir . DIRECTORY_SEPARATOR . $item;
                if (is_link($dirPath) || !is_dir($dirPath)) {
                    continue;
                }
                $uploadId = sanitize_upload_id($item);
                if ($uploadId !== '' && isset($activeUploadIds[$uploadId])) {
                    continue;
                }
                $mtime = latest_mtime($dirPath);
                if ($mtime <= 0 || ($now - $mtime) < $grace) {
                    continue;
                }
                $stats = storage_cleanup_dir_stats($dirPath);
                $staleTempDirs[] = [
                    'path' => $bucket . '/' . $item,
                    'kind' => $bucket,
                    'size_bytes' => $stats['bytes'],
                    'files' => $stats['files'],
                    'mtime' => $mtime,
                ];
            }
        }

        $topItems = @scandir($uploadsRoot);
        if ($topItems !== false) {
            foreach ($topItems as $top) {
                if ($top === '.' || $top === '..' || in_array($top, ['chunks', 'staging', '.locks'], true)) {
                    continue;
                }
                $topPath = $uploadsRoot . DIRECTORY_SEPARATOR . $top;
                if (is_link($topPath)) {
                    continue;
                }
                if ($top !== 'shares') {
                    storage_cleanup_collect_orphan_tree($topPath, $top, $uploadsRoot, $referencedFiles, $now, $grace, 'orphan_file', $orphanFiles);
                    continue;
                }
                if (!is_dir($topPath)) {
                    continue;
                }
                $shareDirs = @scandir($topPath);
                if ($shareDirs === false) {
                    continue;
                }
                foreach ($shareDirs as $entry) {
                    if ($entry === '.' || $entry === '..') {
                        continue;
                    }
                    $entryPath = $topPath . DIRECTORY_SEPARATOR . $entry;
                    $relEntry = 'shares/' . $entry;
                    if (is_link($entryPath)) {
                        continue;
                    }
                    if (!is_dir($entryPath)) {
                        if (is_file($entryPath) && !isset($referencedFiles[$relEntry])) {
                            $mtime = (int)(@filemtime($entryPath) ?: 0);
                            if ($mtime > 0 && ($now - $mtime) >= $grace) {
                                $orphanFiles[] = [
                                    'path' => $relEntry,
                                    'size_bytes' => max(0, (int)(@filesize($entryPath) ?: 0)),
                                    'mtime' => $mtime,
                                    'reason' => 'orphan_file',
                                ];
                            }
                        }
                        continue;
                    }
                    if (!ctype_digit($entry) || !isset($existingShareIds[(int)$entry])) {
                        $latest = latest_mtime($entryPath);
                        if ($latest > 0 && ($now - $latest) >= $grace) {
                            $beforeCount = count($orphanFiles);
                            storage_cleanup_collect_orphan_tree($entryPath, $relEntry, $uploadsRoot, $referencedFiles, $now, $grace, 'orphan_share_dir', $orphanFiles, true);
                            if (count($orphanFiles) === $beforeCount && storage_cleanup_dir_is_empty($entryPath)) {
                                $staleTempDirs[] = [
                                    'path' => $relEntry,
                                    'kind' => 'orphan_share_dir',
                                    'size_bytes' => 0,
                                    'files' => 0,
                                    'mtime' => $latest,
                                ];
                            }
                        }
                        continue;
                    }

                    // Existing share directory: inspect files and version generations.
                    $shareItems = @scandir($entryPath);
                    if ($shareItems === false) {
                        continue;
                    }
                    foreach ($shareItems as $child) {
                        if ($child === '.' || $child === '..') {
                            continue;
                        }
                        $childPath = $entryPath . DIRECTORY_SEPARATOR . $child;
                        $relChild = $relEntry . '/' . $child;
                        if (is_link($childPath)) {
                            continue;
                        }
                        if ($child !== 'versions') {
                            storage_cleanup_collect_orphan_tree($childPath, $relChild, $uploadsRoot, $referencedFiles, $now, $grace, 'orphan_file', $orphanFiles);
                            continue;
                        }
                        if (!is_dir($childPath)) {
                            continue;
                        }
                        $versions = @scandir($childPath);
                        if ($versions === false) {
                            continue;
                        }
                        foreach ($versions as $gen) {
                            if ($gen === '.' || $gen === '..') {
                                continue;
                            }
                            $genPath = $childPath . DIRECTORY_SEPARATOR . $gen;
                            $relGen = $relChild . '/' . $gen;
                            if (is_link($genPath)) {
                                continue;
                            }
                            if (!is_dir($genPath)) {
                                if (is_file($genPath) && !isset($referencedFiles[$relGen])) {
                                    $mtime = (int)(@filemtime($genPath) ?: 0);
                                    if ($mtime > 0 && ($now - $mtime) >= $grace) {
                                        $orphanFiles[] = [
                                            'path' => $relGen,
                                            'size_bytes' => max(0, (int)(@filesize($genPath) ?: 0)),
                                            'mtime' => $mtime,
                                            'reason' => 'orphan_file',
                                        ];
                                    }
                                }
                                continue;
                            }
                            $genId = sanitize_upload_id($gen);
                            if ($genId !== '') {
                                $lock = lock_upload_session($genId, false);
                                if ($lock === false) {
                                    continue;
                                }
                                fclose($lock);
                            }
                            $genMtime = latest_mtime($genPath);
                            if ($genMtime <= 0 || ($now - $genMtime) < $grace) {
                                continue;
                            }
                            $beforeCount = count($orphanFiles);
                            storage_cleanup_collect_orphan_tree($genPath, $relGen, $uploadsRoot, $referencedFiles, $now, $grace, 'orphan_version_file', $orphanFiles, true);
                            if (count($orphanFiles) === $beforeCount && storage_cleanup_dir_is_empty($genPath)) {
                                $staleTempDirs[] = [
                                    'path' => $relGen,
                                    'kind' => 'empty_version_dir',
                                    'size_bytes' => 0,
                                    'files' => 0,
                                    'mtime' => $genMtime,
                                ];
                            }
                        }
                    }
                }
            }
        }

        $locksDir = $uploadsRoot . DIRECTORY_SEPARATOR . '.locks';
        if (is_dir($locksDir)) {
            $activeGenerations = [];
            foreach (glob($uploadsRoot . '/shares/*/versions/*', GLOB_ONLYDIR) ?: [] as $genDir) {
                $genId = sanitize_upload_id(basename($genDir));
                if ($genId !== '') {
                    $activeGenerations[$genId] = true;
                }
            }
            $lockFiles = @scandir($locksDir);
            if ($lockFiles !== false) {
                foreach ($lockFiles as $lockFile) {
                    if ($lockFile === '.' || $lockFile === '..' || !str_ends_with($lockFile, '.lock')) {
                        continue;
                    }
                    $base = substr($lockFile, 0, -5);
                    $lockId = sanitize_upload_id($base);
                    if ($lockId === '' || isset($activeUploadIds[$lockId]) || isset($activeGenerations[$lockId])) {
                        continue;
                    }
                    $fullLock = $locksDir . DIRECTORY_SEPARATOR . $lockFile;
                    if (is_link($fullLock) || !is_file($fullLock)) {
                        continue;
                    }
                    $mtime = (int)(@filemtime($fullLock) ?: 0);
                    if ($mtime <= 0 || ($now - $mtime) < $lockTtl) {
                        continue;
                    }
                    $handle = @fopen($fullLock, 'c');
                    if ($handle === false) {
                        continue;
                    }
                    $acquired = flock($handle, LOCK_EX | LOCK_NB);
                    if ($acquired) {
                        flock($handle, LOCK_UN);
                    }
                    fclose($handle);
                    if (!$acquired) {
                        continue;
                    }
                    $staleLocks[] = [
                        'path' => '.locks/' . $lockFile,
                        'size_bytes' => max(0, (int)(@filesize($fullLock) ?: 0)),
                        'mtime' => $mtime,
                    ];
                }
            }
        }
    }

    usort($orphanFiles, static fn(array $a, array $b): int => strcmp($a['path'], $b['path']));
    usort($staleTempDirs, static fn(array $a, array $b): int => strcmp($a['path'], $b['path']));
    usort($staleLocks, static fn(array $a, array $b): int => strcmp($a['path'], $b['path']));

    $reclaimableBytes = 0;
    foreach ($orphanFiles as $item) {
        $reclaimableBytes += (int)$item['size_bytes'];
    }
    foreach ($staleTempDirs as $item) {
        $reclaimableBytes += (int)$item['size_bytes'];
    }
    foreach ($staleUploads as $item) {
        $reclaimableBytes += (int)$item['size_bytes'];
    }
    foreach ($staleLocks as $item) {
        $reclaimableBytes += (int)$item['size_bytes'];
    }

    return [
        'grace_seconds' => $grace,
        'lock_ttl_seconds' => $lockTtl,
        'chunk_ttl_seconds' => $chunkTtl,
        'orphan_files' => $orphanFiles,
        'stale_temp_dirs' => $staleTempDirs,
        'stale_uploads' => $staleUploads,
        'stale_locks' => $staleLocks,
        'reclaimable_bytes' => $reclaimableBytes,
        'item_count' => count($orphanFiles) + count($staleTempDirs) + count($staleUploads) + count($staleLocks),
    ];
}

function storage_cleanup_dir_is_empty(string $dir): bool {
    if (!is_dir($dir)) {
        return false;
    }
    $items = @scandir($dir);
    if ($items === false) {
        return false;
    }
    foreach ($items as $item) {
        if ($item !== '.' && $item !== '..') {
            return false;
        }
    }
    return true;
}

function storage_cleanup_collect_orphan_tree(
    string $fsPath,
    string $relPrefix,
    string $uploadsRoot,
    array $referencedFiles,
    int $now,
    int $grace,
    string $reason,
    array &$out,
    bool $skipPerFileMtime = false
): void {
    if (is_link($fsPath)) {
        return;
    }
    if (is_file($fsPath)) {
        $rel = sanitize_asset_path($relPrefix);
        if ($rel === '' || isset($referencedFiles[$rel])) {
            return;
        }
        $mtime = (int)(@filemtime($fsPath) ?: 0);
        if (!$skipPerFileMtime && ($mtime <= 0 || ($now - $mtime) < $grace)) {
            return;
        }
        $out[] = [
            'path' => $rel,
            'size_bytes' => max(0, (int)(@filesize($fsPath) ?: 0)),
            'mtime' => $mtime,
            'reason' => $reason,
        ];
        return;
    }
    if (!is_dir($fsPath)) {
        return;
    }
    $items = @scandir($fsPath);
    if ($items === false) {
        return;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $childFs = $fsPath . DIRECTORY_SEPARATOR . $item;
        $childRel = $relPrefix . '/' . $item;
        if ($reason === 'orphan_share_dir' && $item === 'versions' && is_dir($childFs)) {
            $versions = @scandir($childFs);
            if ($versions !== false) {
                foreach ($versions as $gen) {
                    if ($gen === '.' || $gen === '..') {
                        continue;
                    }
                    $genId = sanitize_upload_id($gen);
                    if ($genId !== '') {
                        $lock = lock_upload_session($genId, false);
                        if ($lock === false) {
                            continue;
                        }
                        fclose($lock);
                    }
                    storage_cleanup_collect_orphan_tree($childFs . DIRECTORY_SEPARATOR . $gen, $childRel . '/' . $gen, $uploadsRoot, $referencedFiles, $now, $grace, $reason, $out, $skipPerFileMtime);
                }
            }
            continue;
        }
        storage_cleanup_collect_orphan_tree($childFs, $childRel, $uploadsRoot, $referencedFiles, $now, $grace, $reason, $out, $skipPerFileMtime);
    }
}

function storage_cleanup_build_share_emoji_index(int $shareId, array $assetRows, ?string $uploadsRoot): array {
    $map = [];
    if ($uploadsRoot !== null) {
        $emojiRoot = $uploadsRoot . DIRECTORY_SEPARATOR . 'shares' . DIRECTORY_SEPARATOR . $shareId . DIRECTORY_SEPARATOR . 'emojis';
        if (is_dir($emojiRoot)) {
            try {
                $iterator = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($emojiRoot, FilesystemIterator::SKIP_DOTS)
                );
                foreach ($iterator as $file) {
                    if (!$file->isFile() || $file->isLink()) {
                        continue;
                    }
                    $fullPath = str_replace('\\', '/', $file->getPathname());
                    if (!preg_match('/\.(svg|png|jpe?g|gif|webp|bmp)$/i', $fullPath)) {
                        continue;
                    }
                    $relative = substr($fullPath, strlen(str_replace('\\', '/', rtrim($emojiRoot, '/\\'))) + 1);
                    if (!is_string($relative) || $relative === '') {
                        continue;
                    }
                    $relative = ltrim($relative, '/');
                    $name = preg_replace('/\.(svg|png|jpe?g|gif|webp|bmp)$/i', '', $relative);
                    if (!is_string($name) || $name === '') {
                        continue;
                    }
                    $map[$name] = 'emojis/' . $relative;
                    $baseName = basename($name);
                    if ($baseName !== '' && !isset($map[$baseName])) {
                        $map[$baseName] = 'emojis/' . $relative;
                    }
                }
            } catch (Throwable $ignored) {
            }
        }
    }

    foreach ($assetRows as $row) {
        $path = sanitize_asset_path((string)($row['asset_path'] ?? ''));
        if ($path === '' || !str_starts_with($path, 'emojis/')) {
            continue;
        }
        $relative = substr($path, strlen('emojis/'));
        if (!is_string($relative) || $relative === '' || str_ends_with($relative, '/')) {
            continue;
        }
        $name = preg_replace('/\.(svg|png|jpe?g|gif|webp|bmp)$/i', '', $relative);
        if (!is_string($name) || $name === '') {
            continue;
        }
        if (!isset($map[$name])) {
            $map[$name] = $path;
        }
        $baseName = basename($name);
        if ($baseName !== '' && !isset($map[$baseName])) {
            $map[$baseName] = $path;
        }
    }
    return $map;
}

function storage_cleanup_resolve_emoji_asset_path(string $name, array $emojiIndex, array $exactAssets, ?string $uploadsRoot, int $shareId): string {
    $clean = str_replace('\\', '/', $name);
    $clean = ltrim($clean, '/');
    if ($clean === '' || str_contains($clean, '..')) {
        return '';
    }
    $decoded = rawurldecode($clean);
    $candidates = [$clean];
    if ($decoded !== '' && $decoded !== $clean) {
        $candidates[] = $decoded;
    }
    $compact = preg_replace('/\s+/', '', $clean);
    if (is_string($compact) && $compact !== '' && $compact !== $clean) {
        $candidates[] = $compact;
    }
    $extensions = ['svg', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'bmp'];
    foreach ($candidates as $candidate) {
        $hasExt = (bool)preg_match('/\.(svg|png|jpe?g|gif|webp|bmp)$/i', $candidate);
        $names = $hasExt ? [$candidate] : array_merge(
            [$candidate],
            array_map(static fn(string $ext): string => $candidate . '.' . $ext, $extensions)
        );
        foreach ($names as $file) {
            $rel = sanitize_asset_path('emojis/' . $file);
            if ($rel === '') {
                continue;
            }
            if (isset($exactAssets[$rel])) {
                return $rel;
            }
            if ($uploadsRoot !== null && is_file($uploadsRoot . DIRECTORY_SEPARATOR . 'shares' . DIRECTORY_SEPARATOR . $shareId . DIRECTORY_SEPARATOR . $rel)) {
                return $rel;
            }
        }
    }

    if (!empty($emojiIndex)) {
        $normalizedIndex = [];
        foreach ($emojiIndex as $nameKey => $rel) {
            $norm = normalize_emoji_key((string)$nameKey);
            if ($norm !== '' && !isset($normalizedIndex[$norm])) {
                $normalizedIndex[$norm] = $rel;
            }
        }
        foreach ($candidates as $candidate) {
            if (isset($emojiIndex[$candidate])) {
                return $emojiIndex[$candidate];
            }
            $lower = strtolower($candidate);
            foreach ($emojiIndex as $nameKey => $rel) {
                if (strtolower((string)$nameKey) === $lower) {
                    return $rel;
                }
            }
            foreach ($emojiIndex as $nameKey => $rel) {
                if (str_starts_with((string)$nameKey, $candidate . '-')) {
                    return $rel;
                }
            }
            $normalized = normalize_emoji_key($candidate);
            if ($normalized !== '' && isset($normalizedIndex[$normalized])) {
                return $normalizedIndex[$normalized];
            }
        }
    }
    return '';
}

function storage_cleanup_match_url_to_asset(string $rawUrl, int $shareId, string $slug, array $exactAssets, array $lowerAssets): string {
    $raw = trim($rawUrl);
    if ($raw === '') {
        return '';
    }
    $raw = trim($raw, "<>\"' \t\r\n");
    if ($raw === '' || preg_match('/^(?:data:|javascript:|vbscript:|mailto:|tel:|#)/i', $raw)) {
        return '';
    }
    // Strip query and fragment
    $raw = preg_replace('/[?#].*$/', '', $raw) ?? $raw;
    // Handle optional Markdown title after whitespace inside (...) when unquoted
    if (preg_match('/^([^\s]+)\s+["\'].*["\']$/', $raw, $m)) {
        $raw = $m[1];
    }

    $candidates = [];
    $parsedPath = parse_url($raw, PHP_URL_PATH);
    if (is_string($parsedPath) && $parsedPath !== '') {
        $candidates[] = $parsedPath;
    }
    $candidates[] = $raw;

    $prefixes = [
        '/uploads/shares/' . $shareId . '/',
        'uploads/shares/' . $shareId . '/',
        '/uploads/',
        'uploads/',
    ];
    if ($slug !== '') {
        $slugEncoded = rawurlencode($slug);
        $prefixes[] = '/s/' . $slug . '/res/';
        $prefixes[] = 's/' . $slug . '/res/';
        if ($slugEncoded !== $slug) {
            $prefixes[] = '/s/' . $slugEncoded . '/res/';
            $prefixes[] = 's/' . $slugEncoded . '/res/';
        }
    }

    foreach ($candidates as $candidate) {
        $variants = [$candidate];
        $dec1 = rawurldecode($candidate);
        if ($dec1 !== $candidate) {
            $variants[] = $dec1;
            $dec2 = rawurldecode($dec1);
            if ($dec2 !== $dec1) {
                $variants[] = $dec2;
            }
        }
        foreach ($variants as $variant) {
            $norm = str_replace('\\', '/', trim($variant));
            while (str_starts_with($norm, './')) {
                $norm = substr($norm, 2);
            }
            foreach ($prefixes as $prefix) {
                if (str_starts_with($norm, $prefix)) {
                    $trimmed = substr($norm, strlen($prefix));
                    if (is_string($trimmed) && $trimmed !== '') {
                        $norm = $trimmed;
                    }
                    break;
                }
            }
            $clean = sanitize_asset_path($norm);
            if ($clean === '') {
                continue;
            }
            if (isset($exactAssets[$clean])) {
                return $clean;
            }
            $lower = strtolower($clean);
            if (isset($lowerAssets[$lower])) {
                return $lowerAssets[$lower];
            }
        }
    }
    return '';
}

function storage_cleanup_extract_markdown_urls(string $markdown): array {
    $urls = [];
    $len = strlen($markdown);
    $i = 0;
    // 1. Markdown inline links/images: [text](url) with balanced parentheses support.
    while ($i < $len) {
        $pos = strpos($markdown, '](', $i);
        if ($pos === false) {
            break;
        }
        $cursor = $pos + 2;
        while ($cursor < $len && ($markdown[$cursor] === ' ' || $markdown[$cursor] === "\t")) {
            $cursor++;
        }
        if ($cursor < $len && $markdown[$cursor] === '<') {
            $end = strpos($markdown, '>', $cursor + 1);
            if ($end !== false) {
                $urls[] = substr($markdown, $cursor + 1, $end - $cursor - 1);
                $i = $end + 1;
                continue;
            }
        }
        $depth = 1;
        $end = $cursor;
        $inQuote = '';
        while ($end < $len && $depth > 0) {
            $ch = $markdown[$end];
            if ($ch === '\\' && $end + 1 < $len) {
                $end += 2;
                continue;
            }
            if ($inQuote !== '') {
                if ($ch === $inQuote) {
                    $inQuote = '';
                }
                $end++;
                continue;
            }
            if ($ch === '"' || $ch === "'") {
                $inQuote = $ch;
                $end++;
                continue;
            }
            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
                if ($depth === 0) {
                    break;
                }
            } elseif ($ch === "\n" || $ch === "\r") {
                break;
            }
            $end++;
        }
        if ($depth === 0) {
            $inside = trim(substr($markdown, $cursor, $end - $cursor));
            if ($inside !== '') {
                if (preg_match('/^<([^>]+)>/', $inside, $m)) {
                    $urls[] = $m[1];
                } elseif (preg_match('/^(.+?)\s+["\']/', $inside, $m)) {
                    $urls[] = $m[1];
                } else {
                    $urls[] = $inside;
                }
            }
            $i = $end + 1;
        } else {
            $i = $pos + 2;
        }
    }

    // 2. Markdown reference link definitions: [id]: url
    if (preg_match_all('/^[ \t]{0,3}\[[^\]]+\]:[ \t]*<?([^\s>]+)>?/m', $markdown, $refMatches)) {
        foreach ($refMatches[1] as $u) {
            $urls[] = $u;
        }
    }

    // 3. HTML attributes (src, href, poster, data, data-src, xlink:href)
    if (preg_match_all('/\b(?:src|href|poster|data|data-src|xlink:href)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+))/i', $markdown, $attrMatches, PREG_SET_ORDER)) {
        foreach ($attrMatches as $m) {
            $val = $m[1] !== '' ? $m[1] : (($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? ''));
            if ($val !== '') {
                $urls[] = html_entity_decode($val, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }
    }

    // 4. CSS url(...) in inline HTML styles
    if (preg_match_all('/url\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^)\s"\']+))\s*\)/i', $markdown, $cssMatches, PREG_SET_ORDER)) {
        foreach ($cssMatches as $m) {
            $val = $m[1] !== '' ? $m[1] : (($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? ''));
            if ($val !== '') {
                $urls[] = html_entity_decode($val, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }
    }

    return $urls;
}

function storage_cleanup_collect_share_references(PDO $pdo, array $share, array $assetRows, ?string $uploadsRoot): array {
    $shareId = (int)$share['id'];
    $slug = (string)($share['slug'] ?? '');
    $exactAssets = [];
    $lowerAssets = [];
    foreach ($assetRows as $row) {
        $path = sanitize_asset_path((string)($row['asset_path'] ?? ''));
        if ($path === '') {
            continue;
        }
        $exactAssets[$path] = true;
        $lower = strtolower($path);
        if (!isset($lowerAssets[$lower])) {
            $lowerAssets[$lower] = $path;
        }
    }
    if (empty($exactAssets)) {
        return [];
    }

    $emojiIndex = storage_cleanup_build_share_emoji_index($shareId, $assetRows, $uploadsRoot);
    $referenced = [];

    $docStmt = $pdo->prepare('SELECT doc_id, icon, markdown FROM share_docs WHERE share_id = ?');
    $docStmt->execute([$shareId]);
    $docs = $docStmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($docs as $doc) {
        // 1. Document icon field
        $rawIcon = (string)($doc['icon'] ?? '');
        $icon = normalize_doc_icon_value($rawIcon);
        if ($icon !== '' && !preg_match('/^(?:data:image\/|https?:\/\/)/i', $icon)) {
            $matchedIcon = storage_cleanup_match_url_to_asset($icon, $shareId, $slug, $exactAssets, $lowerAssets);
            if ($matchedIcon !== '') {
                $referenced[$matchedIcon] = true;
            } elseif (is_doc_icon_image_value($icon)) {
                $cleanIcon = sanitize_asset_path($icon);
                $emojiName = str_starts_with(strtolower($cleanIcon), 'emojis/')
                    ? substr($cleanIcon, strlen('emojis/'))
                    : $cleanIcon;
                if (is_string($emojiName) && $emojiName !== '') {
                    $resolved = storage_cleanup_resolve_emoji_asset_path($emojiName, $emojiIndex, $exactAssets, $uploadsRoot, $shareId);
                    if ($resolved !== '' && isset($exactAssets[$resolved])) {
                        $referenced[$resolved] = true;
                    }
                }
            }
        }

        // 2. Markdown & HTML URLs
        $markdown = (string)($doc['markdown'] ?? '');
        if ($markdown === '') {
            continue;
        }
        foreach (storage_cleanup_extract_markdown_urls($markdown) as $url) {
            $matched = storage_cleanup_match_url_to_asset($url, $shareId, $slug, $exactAssets, $lowerAssets);
            if ($matched !== '') {
                $referenced[$matched] = true;
            }
        }

        // 3. Custom :emoji: tokens (matching replace_custom_emoji_tokens in markdown.php)
        if (str_contains($markdown, ':') && !empty($emojiIndex)) {
            $len = strlen($markdown);
            $inFence = false;
            $fenceMarker = '';
            $inInline = false;
            $inTag = false;
            $i = 0;
            while ($i < $len) {
                $fence = $inTag ? '' : get_fence_marker($markdown, $i);
                if (!$inFence && $fence !== '') {
                    $inFence = true;
                    $fenceMarker = $fence;
                    $i += 3;
                    continue;
                }
                if ($inFence && $fence !== '' && $fence === $fenceMarker) {
                    $inFence = false;
                    $fenceMarker = '';
                    $i += 3;
                    continue;
                }
                $ch = $markdown[$i];
                if (!$inFence) {
                    if ($ch === '<') {
                        $next = $markdown[$i + 1] ?? '';
                        if ($next === '!' || $next === '/' || ctype_alpha($next)) {
                            $inTag = true;
                            $i++;
                            continue;
                        }
                    }
                    if ($inTag) {
                        if ($ch === '>') {
                            $inTag = false;
                        }
                        $i++;
                        continue;
                    }
                    if ($ch === '`') {
                        $inInline = !$inInline;
                        $i++;
                        continue;
                    }
                    if ($ch === "\n") {
                        $inInline = false;
                    }
                    if (!$inInline && $ch === ':') {
                        $end = strpos($markdown, ':', $i + 1);
                        if ($end !== false && $end > $i + 1) {
                            $token = substr($markdown, $i, $end - $i + 1);
                            $name = sanitize_emoji_token_name($token);
                            if ($name !== '') {
                                $resolved = storage_cleanup_resolve_emoji_asset_path($name, $emojiIndex, $exactAssets, $uploadsRoot, $shareId);
                                if ($resolved !== '' && isset($exactAssets[$resolved])) {
                                    $referenced[$resolved] = true;
                                }
                            }
                            $i = $end + 1;
                            continue;
                        }
                    }
                }
                $i++;
            }
        }

        // 4. Conservative literal guard for edge-case syntax or legacy comment-files
        foreach ($exactAssets as $assetPath => $_) {
            if (isset($referenced[$assetPath])) {
                continue;
            }
            $encoded = encode_path_segments($assetPath);
            if (
                str_contains($markdown, $assetPath)
                || ($encoded !== $assetPath && str_contains($markdown, $encoded))
                || ($rawIcon !== '' && (str_contains($rawIcon, $assetPath) || ($encoded !== $assetPath && str_contains($rawIcon, $encoded))))
            ) {
                $referenced[$assetPath] = true;
                continue;
            }
            if (str_starts_with($assetPath, 'comment-files/')) {
                $baseName = basename($assetPath);
                if ($baseName !== '' && str_contains($markdown, $baseName)) {
                    $referenced[$assetPath] = true;
                }
            }
        }
    }

    return $referenced;
}

function storage_cleanup_scan_logical_and_health(PDO $pdo): array {
    $uploadsRoot = storage_cleanup_uploads_root();
    $shares = $pdo->query('SELECT id, user_id, title, slug, type, revision, size_bytes, deleted_at FROM shares ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);

    $softDeletedShares = [];
    $softDeletedBytes = 0;
    $unreferencedAssets = [];
    $brokenAssets = [];

    $assetStmt = $pdo->prepare('SELECT id, share_id, doc_id, asset_path, file_path, size_bytes, created_at FROM share_assets WHERE share_id = ? ORDER BY asset_path ASC, id ASC');

    foreach ($shares as $share) {
        $shareId = (int)$share['id'];
        $isDeleted = !empty($share['deleted_at']);
        if ($isDeleted) {
            $size = max(0, (int)($share['size_bytes'] ?? 0));
            $softDeletedBytes += $size;
            $softDeletedShares[] = [
                'id' => $shareId,
                'title' => (string)($share['title'] ?? ''),
                'slug' => (string)($share['slug'] ?? ''),
                'size_bytes' => $size,
                'deleted_at' => (string)$share['deleted_at'],
            ];
        }

        $assetStmt->execute([$shareId]);
        $assetRows = $assetStmt->fetchAll(PDO::FETCH_ASSOC);
        if (empty($assetRows)) {
            continue;
        }

        $existingOnDiskRows = [];
        foreach ($assetRows as $row) {
            $relFile = sanitize_asset_path((string)($row['file_path'] ?? ''));
            $resolved = ($uploadsRoot !== null && $relFile !== '') ? realpath($uploadsRoot . DIRECTORY_SEPARATOR . $relFile) : false;
            $exists = $resolved !== false && storage_cleanup_is_within_root($resolved, $uploadsRoot) && is_file($resolved);
            if (!$exists) {
                $brokenAssets[] = [
                    'id' => (int)$row['id'],
                    'share_id' => $shareId,
                    'share_title' => (string)($share['title'] ?? ''),
                    'share_slug' => (string)($share['slug'] ?? ''),
                    'share_revision' => (int)($share['revision'] ?? 0),
                    'share_deleted' => $isDeleted,
                    'asset_path' => (string)($row['asset_path'] ?? ''),
                    'file_path' => (string)($row['file_path'] ?? ''),
                    'size_bytes' => max(0, (int)($row['size_bytes'] ?? 0)),
                ];
            } else {
                $existingOnDiskRows[] = $row;
            }
        }

        if ($isDeleted || empty($existingOnDiskRows)) {
            continue;
        }

        $referenced = storage_cleanup_collect_share_references($pdo, $share, $assetRows, $uploadsRoot);
        foreach ($existingOnDiskRows as $row) {
            $assetPath = sanitize_asset_path((string)($row['asset_path'] ?? ''));
            if ($assetPath === '' || isset($referenced[$assetPath])) {
                continue;
            }
            $unreferencedAssets[] = [
                'id' => (int)$row['id'],
                'share_id' => $shareId,
                'share_title' => (string)($share['title'] ?? ''),
                'share_slug' => (string)($share['slug'] ?? ''),
                'share_revision' => (int)($share['revision'] ?? 0),
                'asset_path' => $assetPath,
                'file_path' => (string)($row['file_path'] ?? ''),
                'size_bytes' => max(0, (int)($row['size_bytes'] ?? 0)),
                'created_at' => (string)($row['created_at'] ?? ''),
            ];
        }
    }

    $unreferencedBytes = 0;
    foreach ($unreferencedAssets as $item) {
        $unreferencedBytes += (int)$item['size_bytes'];
    }
    $brokenBytes = 0;
    foreach ($brokenAssets as $item) {
        $brokenBytes += (int)$item['size_bytes'];
    }

    return [
        'unreferenced_assets' => $unreferencedAssets,
        'unreferenced_bytes' => $unreferencedBytes,
        'broken_assets' => $brokenAssets,
        'broken_bytes' => $brokenBytes,
        'soft_deleted_shares' => [
            'count' => count($softDeletedShares),
            'total_bytes' => $softDeletedBytes,
            'items' => $softDeletedShares,
        ],
    ];
}

function run_storage_cleanup_inspection(PDO $pdo, array $options = [], bool $persist = true): array {
    $overview = get_storage_cleanup_overview($pdo);
    $physical = storage_cleanup_scan_physical($pdo, $options);
    $logical = storage_cleanup_scan_logical_and_health($pdo);
    $report = [
        'inspected_at' => now(),
        'inspected_timestamp' => time(),
        'overview' => $overview,
        'physical' => $physical,
        'unreferenced_assets' => $logical['unreferenced_assets'],
        'unreferenced_bytes' => $logical['unreferenced_bytes'],
        'broken_assets' => $logical['broken_assets'],
        'broken_bytes' => $logical['broken_bytes'],
        'soft_deleted_shares' => $logical['soft_deleted_shares'],
    ];
    if ($persist) {
        storage_cleanup_save_report($report);
    }
    return $report;
}

function clean_storage_physical(PDO $pdo, array $options = []): array {
    $scan = storage_cleanup_scan_physical($pdo, $options);
    $uploadsRoot = storage_cleanup_uploads_root();
    $now = time();
    $grace = (int)$scan['grace_seconds'];
    $lockTtl = (int)$scan['lock_ttl_seconds'];
    $chunkTtl = (int)$scan['chunk_ttl_seconds'];
    $cutoff = date('Y-m-d H:i:s', $now - $chunkTtl);

    $deletedUploads = 0;
    $deletedTempDirs = 0;
    $deletedOrphanFiles = 0;
    $deletedLocks = 0;
    $freedBytes = 0;

    // 1. Expired upload sessions
    foreach ($scan['stale_uploads'] as $item) {
        $uploadId = sanitize_upload_id((string)$item['upload_id']);
        if ($uploadId === '') {
            continue;
        }
        $lock = lock_upload_session($uploadId, false);
        if ($lock === false) {
            continue;
        }
        $stale = false;
        try {
            $pdo->exec('BEGIN IMMEDIATE');
            $check = $pdo->prepare('SELECT 1 FROM share_uploads WHERE upload_id = ? AND updated_at < ?');
            $check->execute([$uploadId, $cutoff]);
            $stale = (bool)$check->fetchColumn();
            if ($stale) {
                $pdo->prepare('DELETE FROM share_upload_docs WHERE upload_id = ?')->execute([$uploadId]);
                $pdo->prepare('DELETE FROM share_uploads WHERE upload_id = ?')->execute([$uploadId]);
            }
            $pdo->exec('COMMIT');
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->exec('ROLLBACK');
            }
            fclose($lock);
            throw $error;
        }
        if ($stale) {
            $before = storage_cleanup_dir_stats(upload_chunks_dir($uploadId))['bytes']
                + storage_cleanup_dir_stats(upload_staging_dir($uploadId))['bytes'];
            purge_upload_session_files($uploadId);
            $deletedUploads++;
            $freedBytes += $before;
        }
        fclose($lock);
    }

    // 2. Stale temp / empty directories
    if ($uploadsRoot !== null) {
        $activeCheck = $pdo->prepare('SELECT 1 FROM share_uploads WHERE upload_id = ? LIMIT 1');
        $shareExistsCheck = $pdo->prepare('SELECT 1 FROM shares WHERE id = ? LIMIT 1');
        $assetPrefixCheck = $pdo->prepare('SELECT 1 FROM share_assets WHERE file_path LIKE ? LIMIT 1');

        foreach ($scan['stale_temp_dirs'] as $dirItem) {
            $rel = sanitize_asset_path((string)$dirItem['path']);
            $kind = (string)($dirItem['kind'] ?? '');
            if ($rel === '') {
                continue;
            }
            $full = realpath($uploadsRoot . DIRECTORY_SEPARATOR . $rel);
            if ($full === false || !storage_cleanup_is_within_root($full, $uploadsRoot) || is_link($full) || !is_dir($full)) {
                continue;
            }
            if (in_array($kind, ['chunks', 'staging'], true)) {
                $base = basename($full);
                $uid = sanitize_upload_id($base);
                if ($uid !== '') {
                    $activeCheck->execute([$uid]);
                    if ($activeCheck->fetchColumn()) {
                        continue;
                    }
                    $lock = lock_upload_session($uid, false);
                    if ($lock === false) {
                        continue;
                    }
                } else {
                    $lock = null;
                }
                try {
                    $mtime = latest_mtime($full);
                    if ($mtime > 0 && ($now - $mtime) >= $grace) {
                        $stats = storage_cleanup_dir_stats($full);
                        remove_dir($full);
                        if (!is_dir($full)) {
                            $deletedTempDirs++;
                            $freedBytes += $stats['bytes'];
                        }
                    }
                } finally {
                    if (is_resource($lock)) {
                        fclose($lock);
                    }
                }
            } elseif ($kind === 'orphan_share_dir') {
                $base = basename($full);
                if (ctype_digit($base)) {
                    $shareExistsCheck->execute([(int)$base]);
                    if ($shareExistsCheck->fetchColumn()) {
                        continue;
                    }
                }
                $assetPrefixCheck->execute([$rel . '/%']);
                if ($assetPrefixCheck->fetchColumn()) {
                    continue;
                }
                $mtime = latest_mtime($full);
                if ($mtime > 0 && ($now - $mtime) >= $grace && storage_cleanup_dir_is_empty($full)) {
                    if (@rmdir($full)) {
                        $deletedTempDirs++;
                    }
                }
            } elseif ($kind === 'empty_version_dir') {
                $genId = sanitize_upload_id(basename($full));
                $lock = $genId !== '' ? lock_upload_session($genId, false) : null;
                if ($genId !== '' && $lock === false) {
                    continue;
                }
                try {
                    $assetPrefixCheck->execute([$rel . '/%']);
                    if ($assetPrefixCheck->fetchColumn()) {
                        continue;
                    }
                    $mtime = latest_mtime($full);
                    if ($mtime > 0 && ($now - $mtime) >= $grace && storage_cleanup_dir_is_empty($full)) {
                        if (@rmdir($full)) {
                            storage_cleanup_prune_empty_dirs(dirname($full), $uploadsRoot);
                            $deletedTempDirs++;
                        }
                    }
                } finally {
                    if (is_resource($lock)) {
                        fclose($lock);
                    }
                }
            }
        }

        // 3. Orphan files on disk (recheck DB + generation lock + grace period)
        $assetExactCheck = $pdo->prepare('SELECT 1 FROM share_assets WHERE file_path = ? LIMIT 1');
        foreach ($scan['orphan_files'] as $fileItem) {
            $rel = sanitize_asset_path((string)$fileItem['path']);
            if ($rel === '') {
                continue;
            }
            $full = realpath($uploadsRoot . DIRECTORY_SEPARATOR . $rel);
            if ($full === false || !storage_cleanup_is_within_root($full, $uploadsRoot) || is_link($full) || !is_file($full)) {
                continue;
            }
            $genLock = null;
            if (preg_match('#^shares/\d+/versions/([a-f0-9]{32})/#', $rel, $m)) {
                $genLock = lock_upload_session($m[1], false);
                if ($genLock === false) {
                    continue;
                }
            }
            try {
                $assetExactCheck->execute([$rel]);
                if ($assetExactCheck->fetchColumn()) {
                    continue;
                }
                $mtime = (int)(@filemtime($full) ?: 0);
                if ($mtime <= 0 || ($now - $mtime) < $grace) {
                    continue;
                }
                $size = max(0, (int)(@filesize($full) ?: 0));
                if (@unlink($full)) {
                    $deletedOrphanFiles++;
                    $freedBytes += $size;
                    storage_cleanup_prune_empty_dirs(dirname($full), $uploadsRoot);
                }
            } finally {
                if (is_resource($genLock)) {
                    fclose($genLock);
                }
            }
        }

        // 4. Stale lock files
        foreach ($scan['stale_locks'] as $lockItem) {
            $rel = sanitize_asset_path((string)$lockItem['path']);
            if ($rel === '' || !str_starts_with($rel, '.locks/') || !str_ends_with($rel, '.lock')) {
                continue;
            }
            $lockId = sanitize_upload_id(substr(basename($rel), 0, -5));
            if ($lockId === '') {
                continue;
            }
            $activeCheck->execute([$lockId]);
            if ($activeCheck->fetchColumn()) {
                continue;
            }
            if (!empty(glob($uploadsRoot . '/shares/*/versions/' . $lockId, GLOB_ONLYDIR))) {
                continue;
            }
            $full = realpath($uploadsRoot . DIRECTORY_SEPARATOR . $rel);
            if ($full === false || !storage_cleanup_is_within_root($full, $uploadsRoot) || is_link($full) || !is_file($full)) {
                continue;
            }
            $mtime = (int)(@filemtime($full) ?: 0);
            if ($mtime <= 0 || ($now - $mtime) < $lockTtl) {
                continue;
            }
            $handle = @fopen($full, 'c');
            if ($handle === false) {
                continue;
            }
            if (!flock($handle, LOCK_EX | LOCK_NB)) {
                fclose($handle);
                continue;
            }
            $size = max(0, (int)(@filesize($full) ?: 0));
            $removed = false;
            if (PHP_OS_FAMILY === 'Windows') {
                flock($handle, LOCK_UN);
                fclose($handle);
                $removed = @unlink($full);
            } else {
                $removed = @unlink($full);
                flock($handle, LOCK_UN);
                fclose($handle);
            }
            if ($removed) {
                $deletedLocks++;
                $freedBytes += $size;
            }
        }
    }

    try {
        $pdo->exec('PRAGMA optimize');
    } catch (Throwable $ignored) {
    }

    $report = run_storage_cleanup_inspection($pdo, $options, true);
    return [
        'deleted_uploads' => $deletedUploads,
        'deleted_temp_dirs' => $deletedTempDirs,
        'deleted_orphan_files' => $deletedOrphanFiles,
        'deleted_locks' => $deletedLocks,
        'freed_bytes' => $freedBytes,
        'report' => $report,
    ];
}

function clean_storage_unreferenced_assets(PDO $pdo, array $assetIds, array $expectedRevisions = [], bool $persistReport = true): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $assetIds), static fn(int $id): bool => $id > 0)));
    if (empty($ids)) {
        return ['deleted_count' => 0, 'freed_bytes' => 0, 'skipped_referenced' => 0, 'skipped_conflict' => 0];
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT id, share_id, asset_path, file_path, size_bytes FROM share_assets WHERE id IN ({$placeholders}) ORDER BY share_id ASC, id ASC");
    $stmt->execute($ids);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $byShare = [];
    foreach ($rows as $row) {
        $byShare[(int)$row['share_id']][] = $row;
    }

    $uploadsRoot = storage_cleanup_uploads_root();
    $deletedCount = 0;
    $freedBytes = 0;
    $skippedReferenced = 0;
    $skippedConflict = 0;

    foreach ($byShare as $shareId => $shareRows) {
        $write = new ShareFileWrite($pdo);
        $committed = false;
        try {
            $shareStmt = $pdo->prepare('SELECT * FROM shares WHERE id = ? LIMIT 1');
            $shareStmt->execute([$shareId]);
            $share = $shareStmt->fetch(PDO::FETCH_ASSOC);
            if (!$share || !empty($share['deleted_at'])) {
                $skippedConflict += count($shareRows);
                $write->rollback();
                continue;
            }
            if (array_key_exists($shareId, $expectedRevisions) && (int)$share['revision'] !== (int)$expectedRevisions[$shareId]) {
                $skippedConflict += count($shareRows);
                $write->rollback();
                continue;
            }

            $allShareAssetsStmt = $pdo->prepare('SELECT id, share_id, doc_id, asset_path, file_path, size_bytes FROM share_assets WHERE share_id = ?');
            $allShareAssetsStmt->execute([$shareId]);
            $allShareAssets = $allShareAssetsStmt->fetchAll(PDO::FETCH_ASSOC);
            $byId = [];
            foreach ($allShareAssets as $asset) {
                $byId[(int)$asset['id']] = $asset;
            }

            $referenced = storage_cleanup_collect_share_references($pdo, $share, $allShareAssets, $uploadsRoot);
            $deleteStmt = $pdo->prepare('DELETE FROM share_assets WHERE id = ? AND share_id = ?');
            $shareDeleted = 0;
            foreach ($shareRows as $candidate) {
                $aid = (int)$candidate['id'];
                if (!isset($byId[$aid])) {
                    continue;
                }
                $current = $byId[$aid];
                $assetPath = sanitize_asset_path((string)($current['asset_path'] ?? ''));
                if ($assetPath !== '' && isset($referenced[$assetPath])) {
                    $skippedReferenced++;
                    continue;
                }
                $write->rememberFile((string)$current['file_path']);
                $deleteStmt->execute([$aid, $shareId]);
                $shareDeleted++;
                $deletedCount++;
                $freedBytes += max(0, (int)($current['size_bytes'] ?? 0));
            }

            if ($shareDeleted > 0) {
                $pdo->prepare('UPDATE shares SET revision = revision + 1, updated_at = ? WHERE id = ?')
                    ->execute([now(), $shareId]);
                recalculate_share_size($shareId);
                recalculate_user_storage((int)$share['user_id']);
                $write->commit();
                $committed = true;
            } else {
                $write->rollback();
            }
        } catch (Throwable $error) {
            if (!$committed) {
                $write->rollback();
            }
            throw $error;
        }
    }

    if ($persistReport) {
        run_storage_cleanup_inspection($pdo, [], true);
    }

    return [
        'deleted_count' => $deletedCount,
        'freed_bytes' => $freedBytes,
        'skipped_referenced' => $skippedReferenced,
        'skipped_conflict' => $skippedConflict,
    ];
}

function clean_storage_broken_assets(PDO $pdo, array $assetIds, array $expectedRevisions = [], bool $persistReport = true): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $assetIds), static fn(int $id): bool => $id > 0)));
    if (empty($ids)) {
        return ['deleted_count' => 0, 'freed_recorded_bytes' => 0, 'skipped_existing' => 0, 'skipped_conflict' => 0];
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $pdo->prepare("SELECT id, share_id, file_path, size_bytes FROM share_assets WHERE id IN ({$placeholders}) ORDER BY share_id ASC, id ASC");
    $stmt->execute($ids);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $byShare = [];
    foreach ($rows as $row) {
        $byShare[(int)$row['share_id']][] = $row;
    }

    $uploadsRoot = storage_cleanup_uploads_root();
    $deletedCount = 0;
    $freedRecordedBytes = 0;
    $skippedExisting = 0;
    $skippedConflict = 0;

    foreach ($byShare as $shareId => $shareRows) {
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            $shareStmt = $pdo->prepare('SELECT * FROM shares WHERE id = ? LIMIT 1');
            $shareStmt->execute([$shareId]);
            $share = $shareStmt->fetch(PDO::FETCH_ASSOC);
            if (!$share) {
                $skippedConflict += count($shareRows);
                $pdo->exec('ROLLBACK');
                continue;
            }
            if (array_key_exists($shareId, $expectedRevisions) && (int)$share['revision'] !== (int)$expectedRevisions[$shareId]) {
                $skippedConflict += count($shareRows);
                $pdo->exec('ROLLBACK');
                continue;
            }

            $checkRow = $pdo->prepare('SELECT id, file_path, size_bytes FROM share_assets WHERE id = ? AND share_id = ? LIMIT 1');
            $deleteRow = $pdo->prepare('DELETE FROM share_assets WHERE id = ? AND share_id = ?');
            $shareDeleted = 0;
            foreach ($shareRows as $candidate) {
                $aid = (int)$candidate['id'];
                $checkRow->execute([$aid, $shareId]);
                $current = $checkRow->fetch(PDO::FETCH_ASSOC);
                if (!$current) {
                    continue;
                }
                $relFile = sanitize_asset_path((string)($current['file_path'] ?? ''));
                $resolved = ($uploadsRoot !== null && $relFile !== '') ? realpath($uploadsRoot . DIRECTORY_SEPARATOR . $relFile) : false;
                $exists = $resolved !== false && storage_cleanup_is_within_root($resolved, $uploadsRoot) && is_file($resolved);
                if ($exists) {
                    $skippedExisting++;
                    continue;
                }
                $deleteRow->execute([$aid, $shareId]);
                $shareDeleted++;
                $deletedCount++;
                $freedRecordedBytes += max(0, (int)($current['size_bytes'] ?? 0));
            }

            if ($shareDeleted > 0) {
                $pdo->prepare('UPDATE shares SET revision = revision + 1, updated_at = ? WHERE id = ?')
                    ->execute([now(), $shareId]);
                recalculate_share_size($shareId);
                recalculate_user_storage((int)$share['user_id']);
                $pdo->exec('COMMIT');
            } else {
                $pdo->exec('ROLLBACK');
            }
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->exec('ROLLBACK');
            }
            throw $error;
        }
    }

    if ($persistReport) {
        run_storage_cleanup_inspection($pdo, [], true);
    }

    return [
        'deleted_count' => $deletedCount,
        'freed_recorded_bytes' => $freedRecordedBytes,
        'skipped_existing' => $skippedExisting,
        'skipped_conflict' => $skippedConflict,
    ];
}

function render_storage_cleanup_admin_section(): string {
    $pdo = db();
    $overview = get_storage_cleanup_overview($pdo);
    $report = storage_cleanup_load_report();
    $base = htmlspecialchars(base_path(), ENT_QUOTES, 'UTF-8');
    $escape = static fn($value): string => htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');

    $html = '<section class="card settings-section" id="storage-cleanup" aria-labelledby="storage-cleanup-heading">';
    $html .= '<h2 id="storage-cleanup-heading">Storage maintenance</h2>';
    $html .= '<p class="muted">Inspect disk uploads against database references to clean orphaned files, expired staging data, and unreferenced share attachments.</p>';

    $html .= '<dl class="image-compression-stats">';
    foreach ([
        'recorded' => ['Recorded attachments', format_bytes((float)$overview['asset_recorded_bytes'])],
        'disk' => ['Uploads on disk', format_bytes((float)$overview['disk_uploads_bytes'])],
        'overhead' => ['Disk overhead', format_bytes((float)$overview['disk_overhead_bytes'])],
        'trash' => ['Trash (deleted shares)', format_bytes((float)$overview['deleted_recorded_bytes'])],
    ] as $id => [$label, $value]) {
        $html .= '<div><dt>' . $label . '</dt><dd id="storage-stat-' . $id . '">' . $escape($value) . '</dd></div>';
    }
    $html .= '</dl>';

    $html .= '<div class="storage-cleanup-toolbar">';
    $html .= '<form class="inline-form" method="post" action="' . $base . '/admin/storage-cleanup/inspect">' . render_hidden_inputs(['csrf' => csrf_token()]);
    $html .= '<button class="button primary" type="submit">' . ($report ? 'Re-inspect storage' : 'Inspect storage') . '</button></form>';
    if ($report && !empty($report['inspected_at'])) {
        $html .= '<span class="muted">Last inspected ' . $escape($report['inspected_at']) . ' (UTC+8)</span>';
    }
    $html .= '</div>';

    if (!$report) {
        $html .= '<p class="field-hint">Run an inspection to list physical orphan files, unreferenced attachments, and broken records.</p>';
        $html .= '</section>';
        return $html;
    }

    $physical = is_array($report['physical'] ?? null) ? $report['physical'] : [];
    $orphanFiles = is_array($physical['orphan_files'] ?? null) ? $physical['orphan_files'] : [];
    $staleTempDirs = is_array($physical['stale_temp_dirs'] ?? null) ? $physical['stale_temp_dirs'] : [];
    $staleUploads = is_array($physical['stale_uploads'] ?? null) ? $physical['stale_uploads'] : [];
    $staleLocks = is_array($physical['stale_locks'] ?? null) ? $physical['stale_locks'] : [];
    $physicalCount = count($orphanFiles) + count($staleTempDirs) + count($staleUploads) + count($staleLocks);
    $physicalBytes = (int)($physical['reclaimable_bytes'] ?? 0);

    // Category A: Safe physical garbage
    $html .= '<div class="storage-cleanup-group" id="storage-cleanup-physical">';
    $html .= '<div class="storage-cleanup-group__header"><div><h3>Physical garbage &amp; expired staging</h3>';
    $html .= '<p class="muted">' . $physicalCount . ' item(s), ' . $escape(format_bytes((float)$physicalBytes)) . ' reclaimable · '
        . count($orphanFiles) . ' orphan file(s), '
        . (count($staleTempDirs) + count($staleUploads)) . ' expired staging/temp item(s), '
        . count($staleLocks) . ' stale lock(s).</p></div>';
    $confirmPhysical = 'Remove ' . $physicalCount . ' physical orphan/expired item(s) (' . format_bytes((float)$physicalBytes) . ')? Active uploads and recent files remain untouched.';
    $html .= '<form class="inline-form" method="post" action="' . $base . '/admin/storage-cleanup/clean-physical"'
        . ($physicalCount > 0 ? ' data-confirm-message="' . $escape($confirmPhysical) . '"' : '') . '>'
        . render_hidden_inputs(['csrf' => csrf_token()])
        . '<button class="button" type="submit"' . ($physicalCount === 0 ? ' disabled' : '') . '>Clean physical garbage</button></form>';
    $html .= '</div>';

    if ($physicalCount > 0) {
        $previewRows = [];
        foreach ($orphanFiles as $item) {
            $previewRows[] = ['Orphan file', (string)($item['path'] ?? ''), format_bytes((float)($item['size_bytes'] ?? 0))];
        }
        foreach ($staleTempDirs as $item) {
            $previewRows[] = ['Temp dir', (string)($item['path'] ?? ''), format_bytes((float)($item['size_bytes'] ?? 0))];
        }
        foreach ($staleUploads as $item) {
            $previewRows[] = ['Expired upload', (string)($item['upload_id'] ?? ''), format_bytes((float)($item['size_bytes'] ?? 0))];
        }
        foreach ($staleLocks as $item) {
            $previewRows[] = ['Stale lock', (string)($item['path'] ?? ''), format_bytes((float)($item['size_bytes'] ?? 0))];
        }
        $totalPreview = count($previewRows);
        $previewSlice = array_slice($previewRows, 0, 200);
        $html .= '<details class="settings-disclosure"><summary>Preview physical items (' . $totalPreview . ')</summary>';
        $html .= '<div class="storage-cleanup-table-box"><div class="storage-cleanup-scroll"><table class="storage-cleanup-table"><thead><tr><th>Kind</th><th>Path / ID</th><th class="num">Size</th></tr></thead><tbody>';
        foreach ($previewSlice as [$kindLabel, $pathLabel, $sizeLabel]) {
            $html .= '<tr><td>' . $escape($kindLabel) . '</td><td class="storage-cleanup-path"><code>' . $escape($pathLabel) . '</code></td><td class="num">' . $escape($sizeLabel) . '</td></tr>';
        }
        $html .= '</tbody></table></div></div>';
        if ($totalPreview > 200) {
            $html .= '<p class="field-hint">Showing first 200 of ' . $totalPreview . ' items.</p>';
        }
        $html .= '</details>';
    }
    $html .= '</div>';

    // Category B: Unreferenced active share attachments
    $unreferenced = is_array($report['unreferenced_assets'] ?? null) ? $report['unreferenced_assets'] : [];
    $unreferencedBytes = (int)($report['unreferenced_bytes'] ?? 0);
    $html .= '<div class="storage-cleanup-group" id="storage-cleanup-unreferenced">';
    $html .= '<div class="storage-cleanup-group__header"><div><h3>Unreferenced share attachments</h3>';
    $html .= '<p class="muted">' . count($unreferenced) . ' attachment(s) (' . $escape(format_bytes((float)$unreferencedBytes)) . ') not referenced by document body or icon in active shares.</p></div></div>';

    if (!empty($unreferenced)) {
        $revisions = [];
        foreach ($unreferenced as $item) {
            $sid = (int)($item['share_id'] ?? 0);
            if ($sid > 0 && !isset($revisions[$sid])) {
                $revisions[$sid] = (int)($item['share_revision'] ?? 0);
            }
        }
        $html .= '<form class="storage-cleanup-form" method="post" action="' . $base . '/admin/storage-cleanup/clean-unreferenced" data-storage-cleanup-form data-confirm-message="Permanently delete the selected unreferenced attachments from database and disk?">';
        $html .= render_hidden_inputs(['csrf' => csrf_token()]);
        foreach ($revisions as $sid => $rev) {
            $html .= '<input type="hidden" name="revisions[' . $sid . ']" value="' . $rev . '">';
        }
        $html .= '<div class="storage-cleanup-table-box"><div class="storage-cleanup-scroll"><table class="storage-cleanup-table"><thead><tr><th class="col-check"><span class="sr-only">Select</span></th><th>Share</th><th>Asset path</th><th class="num">Size</th></tr></thead><tbody>';
        foreach (array_slice($unreferenced, 0, 500) as $item) {
            $aid = (int)($item['id'] ?? 0);
            $html .= '<tr><td class="col-check"><input type="checkbox" name="asset_ids[]" value="' . $aid . '" aria-label="Select ' . $escape($item['asset_path'] ?? '') . '"></td>';
            $html .= '<td><strong>' . $escape($item['share_title'] ?? '') . '</strong><span class="storage-cleanup-sub">/s/' . $escape($item['share_slug'] ?? '') . '</span></td>';
            $html .= '<td class="storage-cleanup-path"><code>' . $escape($item['asset_path'] ?? '') . '</code></td>';
            $html .= '<td class="num">' . $escape(format_bytes((float)($item['size_bytes'] ?? 0))) . '</td></tr>';
        }
        $html .= '</tbody></table></div></div>';
        if (count($unreferenced) > 500) {
            $html .= '<p class="field-hint">Showing first 500 of ' . count($unreferenced) . ' unreferenced attachments.</p>';
        }
        $html .= '<div class="storage-cleanup-actions">';
        $html .= '<button class="button ghost" type="button" data-storage-cleanup-select-all>Select all</button>';
        $html .= '<button class="button ghost" type="button" data-storage-cleanup-clear>Clear</button>';
        $html .= '<span class="field-hint" data-storage-cleanup-count>0 selected</span>';
        $html .= '<button class="button danger" type="submit" data-storage-cleanup-submit>Delete selected attachments</button>';
        $html .= '</div></form>';
    }
    $html .= '</div>';

    // Category C: Health diagnostics (broken records & trash)
    $broken = is_array($report['broken_assets'] ?? null) ? $report['broken_assets'] : [];
    $brokenBytes = (int)($report['broken_bytes'] ?? 0);
    $trash = is_array($report['soft_deleted_shares'] ?? null) ? $report['soft_deleted_shares'] : ['count' => 0, 'total_bytes' => 0];
    $html .= '<div class="storage-cleanup-group" id="storage-cleanup-health">';
    $html .= '<div class="storage-cleanup-group__header"><div><h3>Health &amp; deleted shares</h3>';
    $html .= '<p class="muted">' . count($broken) . ' broken attachment record(s) missing on disk (' . $escape(format_bytes((float)$brokenBytes)) . ' recorded) · '
        . (int)($trash['count'] ?? 0) . ' deleted share(s) in trash (' . $escape(format_bytes((float)($trash['total_bytes'] ?? 0))) . ').</p></div>';
    if ((int)($trash['count'] ?? 0) > 0) {
        $html .= '<a class="button" href="' . $base . '/dashboard?status=deleted">Open trash</a>';
    }
    $html .= '</div>';

    if (!empty($broken)) {
        $brokenRevisions = [];
        foreach ($broken as $item) {
            $sid = (int)($item['share_id'] ?? 0);
            if ($sid > 0 && !isset($brokenRevisions[$sid])) {
                $brokenRevisions[$sid] = (int)($item['share_revision'] ?? 0);
            }
        }
        $html .= '<form class="storage-cleanup-form" method="post" action="' . $base . '/admin/storage-cleanup/clean-broken" data-storage-cleanup-form data-confirm-message="Remove the selected broken database records? Re-sync the share from SiYuan to re-upload missing files.">';
        $html .= render_hidden_inputs(['csrf' => csrf_token()]);
        foreach ($brokenRevisions as $sid => $rev) {
            $html .= '<input type="hidden" name="revisions[' . $sid . ']" value="' . $rev . '">';
        }
        $html .= '<div class="storage-cleanup-table-box"><div class="storage-cleanup-scroll"><table class="storage-cleanup-table"><thead><tr><th class="col-check"><span class="sr-only">Select</span></th><th>Share</th><th>Missing file</th><th class="num">Recorded size</th></tr></thead><tbody>';
        foreach (array_slice($broken, 0, 500) as $item) {
            $aid = (int)($item['id'] ?? 0);
            $deletedBadge = !empty($item['share_deleted']) ? ' (deleted)' : '';
            $html .= '<tr><td class="col-check"><input type="checkbox" name="asset_ids[]" value="' . $aid . '" aria-label="Select broken record ' . $escape($item['asset_path'] ?? '') . '"></td>';
            $html .= '<td><strong>' . $escape(($item['share_title'] ?? '') . $deletedBadge) . '</strong><span class="storage-cleanup-sub">/s/' . $escape($item['share_slug'] ?? '') . '</span></td>';
            $html .= '<td class="storage-cleanup-path"><code>' . $escape($item['asset_path'] ?? '') . '</code></td>';
            $html .= '<td class="num">' . $escape(format_bytes((float)($item['size_bytes'] ?? 0))) . '</td></tr>';
        }
        $html .= '</tbody></table></div></div>';
        $html .= '<div class="storage-cleanup-actions">';
        $html .= '<button class="button ghost" type="button" data-storage-cleanup-select-all>Select all</button>';
        $html .= '<button class="button ghost" type="button" data-storage-cleanup-clear>Clear</button>';
        $html .= '<span class="field-hint" data-storage-cleanup-count>0 selected</span>';
        $html .= '<button class="button danger" type="submit" data-storage-cleanup-submit>Remove selected broken records</button>';
        $html .= '</div></form>';
    }
    $html .= '</div>';

    $html .= '</section>';
    return $html;
}
