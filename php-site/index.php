<?php
declare(strict_types=1);

$exampleVersion = null;
if (file_exists(__DIR__ . '/config.example.php')) {
    $exampleConfig = require __DIR__ . '/config.example.php';
    if (is_array($exampleConfig)) {
        if (array_key_exists('site_version', $exampleConfig)) {
            $exampleVersion = trim((string)($exampleConfig['site_version'] ?? ''));
        }
    }
}

$config = [
    'app_name' => 'SiYuan Share',
    'site_version' => '',
    'db_path' => __DIR__ . '/storage/app.db',
    'uploads_dir' => __DIR__ . '/uploads',
    'default_storage_limit_mb' => 1024,
    'session_lifetime_days' => 30,
    'github_oauth_config' => '/run/siyuan-share/github-oauth.json',
    'chunk_ttl_seconds' => 7200,
    'chunk_cleanup_probability' => 0.05,
    'chunk_cleanup_limit' => 20,
    'min_chunk_size_kb' => 256,
    'max_chunk_size_mb' => 8,
];

if (file_exists(__DIR__ . '/config.php')) {
    $local = require __DIR__ . '/config.php';
    if (is_array($local)) {
        $config = array_merge($config, $local);
    }
}
if ($exampleVersion !== null) {
    $config['site_version'] = $exampleVersion;
}
// Existing installations retain config.php during upgrades.
if (in_array($config['app_name'], ['思源分享', '思源笔记分享'], true)) {
    $config['app_name'] = 'SiYuan Share';
}

$sessionDays = (int)($config['session_lifetime_days'] ?? 30);
if ($sessionDays <= 0) {
    $sessionDays = 30;
}
$sessionLifetime = $sessionDays * 86400;
ini_set('session.gc_maxlifetime', (string)$sessionLifetime);
ini_set('session.cookie_lifetime', (string)$sessionLifetime);
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
date_default_timezone_set('Asia/Shanghai');

require_once __DIR__ . '/vendor/Parsedown.php';
require_once __DIR__ . '/pdf-export.php';
require_once __DIR__ . '/legacy-cleanup.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/github-auth.php';
require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/upload-safety.php';
require_once __DIR__ . '/image-compression.php';
require_once __DIR__ . '/storage-cleanup.php';
require_once __DIR__ . '/sync.php';
require_once __DIR__ . '/markdown.php';
require_once __DIR__ . '/share-access.php';
require_once __DIR__ . '/share-assets.php';
require_once __DIR__ . '/reader.php';
require_once __DIR__ . '/celebration.php';
require_once __DIR__ . '/mcp-content.php';
require_once __DIR__ . '/mcp-oauth.php';
require_once __DIR__ . '/mcp-server.php';

function request_is_https(): bool {
    global $config;
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    if (!empty($config['github_oauth_config']) && is_file((string)$config['github_oauth_config'])) {
        return true;
    }
    $proto = strtolower(trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''), 2)[0]));
    if ($proto === 'https') {
        $peer = (string)($_SERVER['REMOTE_ADDR'] ?? '');
        $packedPeer = @inet_pton($peer);
        if ($packedPeer !== false) {
            try {
                $trusted = array_map('inet_pton', pdf_export_settings()['trusted_proxies']);
                if (in_array($packedPeer, $trusted, true)) {
                    return true;
                }
            } catch (Throwable $ignored) {
            }
        }
    }
    return false;
}

$earlyRequestPath = PHP_SAPI === 'cli' && empty($_SERVER['REQUEST_URI'])
    ? '/'
    : (parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
$earlyScriptDir = rtrim(str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? ''))), '/');
if ($earlyScriptDir !== '' && $earlyScriptDir !== '/' && strpos($earlyRequestPath, $earlyScriptDir) === 0) {
    $earlyRequestPath = substr($earlyRequestPath, strlen($earlyScriptDir)) ?: '/';
}
$isStatelessMcpRoute = (bool)preg_match('#^/(mcp|oauth/(token|revoke)|\.well-known/(oauth-|openid-))#', $earlyRequestPath);
if (!$isStatelessMcpRoute && !(PHP_SAPI === 'cli' && defined('SIYUAN_CLI_BOOTSTRAP_ONLY'))) {
    session_set_cookie_params([
        'lifetime' => $sessionLifetime,
        'path' => '/',
        'secure' => request_is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function trusted_client_ip_hex(): string {
    $settings = pdf_export_settings();
    $peer = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    // Never accept an arbitrary client's X-Forwarded-For/CF-Connecting-IP.
    // Only use one proxy-overwritten header from explicitly trusted peers.
    $trusted = array_map('inet_pton', $settings['trusted_proxies']);
    $header = $settings['ip_header'];
    $packedPeer = @inet_pton($peer);
    if ($packedPeer !== false && in_array($packedPeer, $trusted, true)) {
        $candidate = (string)($_SERVER[$header] ?? '');
        if (filter_var($candidate, FILTER_VALIDATE_IP)) {
            $peer = $candidate;
        }
    }
    $packed = @inet_pton($peer);
    if ($packed === false) {
        return 'unknown';
    }
    if (strlen($packed) === 16) {
        $packed = substr($packed, 0, 8) . str_repeat("\0", 8);
    }
    return bin2hex($packed);
}

function trusted_client_ip_hash(): string {
    return hash('sha256', trusted_client_ip_hex());
}

function rate_limit_is_blocked(string $bucketKey, int $limit, int $windowSeconds): array {
    $now = time();
    $stmt = db()->prepare('SELECT window_start, count FROM oauth_rate_limits WHERE bucket_key = :k LIMIT 1');
    $stmt->execute([':k' => $bucketKey]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return ['blocked' => false, 'retry_after' => 0];
    }
    $windowStart = (int)$row['window_start'];
    if (($now - $windowStart) >= $windowSeconds) {
        return ['blocked' => false, 'retry_after' => 0];
    }
    $count = (int)$row['count'];
    if ($count >= $limit) {
        return ['blocked' => true, 'retry_after' => max(1, ($windowStart + $windowSeconds) - $now)];
    }
    return ['blocked' => false, 'retry_after' => 0];
}

function rate_limit_hit(string $bucketKey, int $limit, int $windowSeconds = 60, int $cost = 1): array {
    return mcp_rate_limit_check($bucketKey, $limit, $windowSeconds, $cost);
}

function base_path(): string {
    $script = $_SERVER['SCRIPT_NAME'] ?? '';
    $dir = str_replace('\\', '/', dirname($script));
    $dir = rtrim($dir, '/');
    return $dir === '/' ? '' : $dir;
}

function base_url(): string {
    static $customBaseUrl = null;
    if ($customBaseUrl === null) {
        $customBaseUrl = trim((string)get_setting('site_base_url', ''));
        if ($customBaseUrl !== '') {
            $customBaseUrl = rtrim($customBaseUrl, '/');
        }
    }
    if ($customBaseUrl !== null && $customBaseUrl !== '') {
        return $customBaseUrl;
    }
    $scheme = request_is_https() ? 'https' : 'http';
    $rawHost = trim((string)($_SERVER['HTTP_HOST'] ?? ''));
    $host = preg_match('/^(?:\[[0-9a-fA-F:]+\]|[a-zA-Z0-9.-]+)(?::\d{1,5})?$/D', $rawHost) ? $rawHost : 'localhost';
    return $scheme . '://' . $host . base_path();
}

function redirect(string $path): void {
    header('Location: ' . base_path() . $path);
    exit;
}

function now(): string {
    return date('Y-m-d H:i:s');
}

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf'];
}

function check_csrf(): void {
    $token = $_POST['csrf'] ?? '';
    if (!$token || !hash_equals($_SESSION['csrf'] ?? '', $token)) {
        http_response_code(400);
        echo 'Page verification expired. Reload and retry.';
        exit;
    }
}

function flash(string $key, ?string $value = null): ?string {
    if ($value !== null) {
        $_SESSION['flash'][$key] = $value;
        return null;
    }
    $val = $_SESSION['flash'][$key] ?? null;
    if (isset($_SESSION['flash'][$key])) {
        unset($_SESSION['flash'][$key]);
    }
    return $val;
}

function get_setting(string $key, ?string $default = null): ?string {
    $pdo = db();
    $stmt = $pdo->prepare('SELECT value FROM settings WHERE key = :key LIMIT 1');
    $stmt->execute([':key' => $key]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row && array_key_exists('value', $row)) {
        return $row['value'];
    }
    return $default;
}

function set_setting(string $key, string $value): void {
    $pdo = db();
    $stmt = $pdo->prepare('INSERT INTO settings (key, value, updated_at) VALUES (:key, :value, :updated_at)
        ON CONFLICT(key) DO UPDATE SET value = :value_update, updated_at = :updated_at_update');
    $stmt->execute([
        ':key' => $key,
        ':value' => $value,
        ':updated_at' => now(),
        ':value_update' => $value,
        ':updated_at_update' => now(),
    ]);
}

function get_bool_setting(string $key, bool $default = false): bool {
    $value = get_setting($key, $default ? '1' : '0');
    return (int)$value === 1;
}

function default_storage_limit_bytes(): int {
    $value = (int)get_setting('default_storage_limit_bytes', '0');
    return max(0, $value);
}

function parse_expires_at($raw): ?int {
    if ($raw === null || $raw === '' || $raw === false) {
        return null;
    }
    if (is_numeric($raw)) {
        $ts = (int)$raw;
        if ($ts > 1000000000000) {
            $ts = (int)floor($ts / 1000);
        }
        return $ts > 0 ? $ts : null;
    }
    $ts = strtotime((string)$raw);
    return $ts ? $ts : null;
}

function extract_front_matter(string $markdown): array {
    $meta = [];
    $body = $markdown;
    if (preg_match('/\A---\s*\R(.*?)\R---\s*\R/s', $markdown, $matches)) {
        $raw = trim((string)$matches[1]);
        $body = substr($markdown, strlen($matches[0]));
        foreach (preg_split('/\R/', $raw) as $line) {
            if (strpos($line, ':') === false) {
                continue;
            }
            [$key, $value] = array_map('trim', explode(':', $line, 2));
            if ($key === '') {
                continue;
            }
            $meta[strtolower($key)] = trim($value, " \t\"'");
        }
    }
    return ['meta' => $meta, 'body' => $body];
}

function format_bytes(float $bytes): string {
    if ($bytes <= 0) {
        return '0 B';
    }
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $idx = 0;
    $val = (float)$bytes;
    while ($val >= 1024 && $idx < count($units) - 1) {
        $val /= 1024;
        $idx++;
    }
    return sprintf('%.2f %s', $val, $units[$idx]);
}

function normalize_page_size($raw, int $default = 10): int {
    $allowed = [10, 50, 200, 1000];
    $size = (int)$raw;
    if (!in_array($size, $allowed, true)) {
        $size = $default;
    }
    return $size;
}

function paginate(int $total, int $page, int $size): array {
    $pages = max(1, (int)ceil($total / max(1, $size)));
    $page = max(1, min($page, $pages));
    $offset = ($page - 1) * $size;
    return [$page, $size, $pages, $offset];
}

function build_dashboard_query_url(array $overrides = []): string {
    $query = array_merge($_GET, $overrides);
    foreach ($query as $key => $value) {
        if ($value === null || $value === '') {
            unset($query[$key]);
        }
    }
    $qs = http_build_query($query);
    return base_path() . '/dashboard' . ($qs ? '?' . $qs : '') . '#shares';
}

function render_hidden_inputs(array $values): string {
    $html = '';
    foreach ($values as $key => $value) {
        if ($value === null || $value === '') {
            continue;
        }
        $html .= '<input type="hidden" name="' . htmlspecialchars((string)$key) . '" value="' . htmlspecialchars((string)$value) . '">';
    }
    return $html;
}

function bytes_from_mb(int $mb): int {
    if ($mb <= 0) {
        return 0;
    }
    return $mb * 1024 * 1024;
}

function mb_from_bytes(int $bytes): int {
    if ($bytes <= 0) {
        return 0;
    }
    return (int)floor($bytes / 1024 / 1024);
}

function render_share_icon_defs(): string {
    return <<<'SVG'
<svg class="kb-icon-defs" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" style="position:absolute;width:0;height:0;overflow:hidden">
  <symbol id="sps-tree-arrow-collapsed" viewBox="0 0 24 24" fill="none">
    <path d="M9 18L15 12L9 6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
  </symbol>
  <symbol id="sps-tree-arrow-expanded" viewBox="0 0 24 24" fill="none">
    <path d="M6 9L12 15L18 9" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
  </symbol>
  <symbol id="sps-tree-collapse-all" viewBox="0 0 24 24" fill="none">
    <path d="M4 20L11 13M11 13V17M11 13H7" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
    <path d="M20 4L13 11M13 11V7M13 11H17" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
  </symbol>
  <symbol id="sps-tree-expand-all" viewBox="0 0 24 24" fill="none">
    <path d="M11 13L4 20M4 20V16M4 20H8" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
    <path d="M13 11L20 4M20 4V8M20 4H16" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
  </symbol>
</svg>
SVG;
}

function site_asset_version(string $path): string {
    static $versions = null;
    if ($versions === null) {
        $manifest = @file_get_contents(__DIR__ . '/assets/.asset-versions.json');
        $versions = is_string($manifest) ? json_decode($manifest, true) : [];
        if (!is_array($versions)) $versions = [];
    }
    if (!isset($versions[$path])) {
        $file = __DIR__ . '/assets/' . $path;
        $versions[$path] = is_file($file) ? substr(hash_file('sha256', $file), 0, 16) : 'missing';
    }
    return $versions[$path];
}

function site_asset_url(string $path): string {
    return base_path() . '/assets/' . $path . '?v=' . site_asset_version($path);
}

// Hints are conservative: false positives cost a download; the renderer remains authoritative.
function diagram_preload_files(string $content): array {
    if (!preg_match_all('~<textarea\b[^>]*class="[^"]*markdown-source[^"]*"[^>]*>(.*?)</textarea>~is', $content, $matches)) return [];
    $source = html_entity_decode(implode("\n", $matches[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $files = [];
    if (preg_match('/(?:```|~~~)\s*(?:mermaid|mindmap|flowchart)\b|(?:```|~~~)\s*\R\s*(?:graph|flowchart|sequenceDiagram|classDiagram|stateDiagram|erDiagram|journey|gantt|gitGraph|mindmap|timeline|pie|quadrantChart|requirementDiagram|c4Context|c4Container|c4Component|c4Dynamic|zenuml|xychart)\b/i', $source)) $files[] = 'mermaid.min.js';
    if (preg_match('/(?:```|~~~)\s*echarts\b/i', $source)) $files[] = 'echarts.min.js';
    if (preg_match('/(?:```|~~~)\s*abc\b/i', $source)) $files[] = 'abcjs-basic-min.js';
    if (preg_match('/(?:```|~~~)\s*(?:graphviz|dot)\b/i', $source)) array_push($files, 'viz.js', 'full.render.js');
    if (preg_match('/(?:```|~~~)\s*flowchart\b/i', $source)) array_push($files, 'raphael.min.js', 'flowchart.min.js');
    return $files;
}

function render_share_footer(): string {
    return "<footer class='share-footer'><span class='footer-credit'>Maintained by <a class='footer-owner' href='https://github.com/Chen017/siyuan-plugin-share' target='_blank' rel='noopener noreferrer'>Chen017</a></span></footer>";
}

function render_page(string $title, string $content, ?array $user = null, string $baseHref = '', array $options = []): void {
    global $config;
    $base = base_path();
    $app = htmlspecialchars($config['app_name']);
    $pageTitle = htmlspecialchars($title);
    $userName = $user ? htmlspecialchars($user['username']) : '';
    $layout = isset($options['layout']) ? (string)$options['layout'] : ($user ? 'app' : 'public');
    $titleHtml = $pageTitle;
    if (!empty($options['title_html'])) {
        $titleHtml = (string)$options['title_html'];
    }
    $layoutClass = 'layout-' . preg_replace('/[^a-z0-9_-]+/i', '', $layout);
    $includeMarkdown = !empty($options['markdown']);
    if (!empty($options['pdf_export']) && $includeMarkdown) $layoutClass .= ' pdf-export-preview';
    if (!empty($options['pdf_embedded'])) $layoutClass .= ' pdf-export-embedded';
    $navKey = (string)($options['nav'] ?? '');
    $showCelebration = celebration_should_render($layout, $options);
    $celebrationPreview = $showCelebration && celebration_is_preview_request();
    if (!headers_sent()) {
        header('X-Content-Type-Options: nosniff');
        if ($layout === 'auth' || ($user !== null && $layout !== 'share')) {
            header('X-Frame-Options: DENY');
            header("Content-Security-Policy: frame-ancestors 'none'");
        }
    }
    echo "<!doctype html>";
    $pageLanguage = 'en';
    echo "<html lang='{$pageLanguage}'>";
    echo "<head>";
    echo "<meta charset='utf-8'>";
    echo "<meta name='viewport' content='width=device-width, initial-scale=1'>";
    echo "<title>{$pageTitle} - {$app}</title>";
    $description = htmlspecialchars(mb_substr($title . ' - ' . $config['app_name'] . '. Read and share notes, course materials and learning journals online.', 0, 160), ENT_QUOTES, 'UTF-8');
    echo "<meta name='description' content='{$description}'>";
    echo "<link rel='icon' type='image/svg+xml' href='" . htmlspecialchars(site_asset_url('favicon.svg'), ENT_QUOTES, 'UTF-8') . "'>";
    echo "<link rel='icon' type='image/png' sizes='32x32' href='" . htmlspecialchars(site_asset_url('favicon-32x32.png'), ENT_QUOTES, 'UTF-8') . "'>";
    echo "<link rel='apple-touch-icon' sizes='180x180' href='" . htmlspecialchars(site_asset_url('apple-touch-icon.png'), ENT_QUOTES, 'UTF-8') . "'>";
    if ($baseHref !== '') {
        $safeBase = htmlspecialchars($baseHref);
        echo "<base href='{$safeBase}'>";
    }
    if ($includeMarkdown) {
        foreach (diagram_preload_files($content) as $file) {
            echo "<link rel='preload' as='script' href='" . htmlspecialchars(site_asset_url('vendor/' . $file), ENT_QUOTES, 'UTF-8') . "'>";
        }
    }
    if ($includeMarkdown) {
        echo "<link rel='stylesheet' href='" . htmlspecialchars(site_asset_url('vendor/github-markdown.min.css'), ENT_QUOTES, 'UTF-8') . "'>";
    }
    echo "<link rel='stylesheet' href='" . htmlspecialchars(site_asset_url('controls.css'), ENT_QUOTES, 'UTF-8') . "'>";
    $styleUrl = htmlspecialchars(site_asset_url($layout === 'share' ? 'reader-style.css' : 'style.css'), ENT_QUOTES, 'UTF-8');
    echo "<link rel='stylesheet' href='{$styleUrl}'>";
    if (in_array($layout, ['share', 'public'], true)) {
        $siteHeadHtml = (string)get_setting('site_head_html', '');
        if ($siteHeadHtml !== '') {
            echo $siteHeadHtml;
        }
    }
    if ($layout === 'share') {
        echo "<style id='sps-share-font-force'>body.layout-share .markdown-body,body.layout-share .markdown-body :where(p,li,a,strong,em,del,mark,h1,h2,h3,h4,h5,h6,blockquote,td,th){font-family:var(--font-markdown) !important;}</style>";
    }
    if ($layout === 'share' && !empty($options['pdf_export'])) {
        $pdfStyleUrl = htmlspecialchars(site_asset_url('pdf-export.css'), ENT_QUOTES, 'UTF-8');
        echo "<link rel='stylesheet' href='{$pdfStyleUrl}'>";
    }
    if ($showCelebration) {
        echo render_celebration_head();
    }
    echo "</head>";
    echo "<body class='{$layoutClass}'>";

    if ($layout === 'auth') {
        echo "<div class='auth-shell' role='main'>";
        echo $content;
        echo "</div>";
    } elseif ($layout === 'share') {
        echo "<div class='share-page'>";
        echo render_share_icon_defs();
        if (empty($options['pdf_export'])) {
            $widthCookie = $_COOKIE['sps_reader_sidebar_width'] ?? '';
            $width = is_string($widthCookie) && preg_match('/^[0-9]{3}$/D', $widthCookie) ? (int)$widthCookie : 0;
            $frameStyle = $width >= 220 && $width <= 640 ? " style='--sidebar-width:clamp(256px,{$width}px,min(640px,calc(100vw - 410px)))'" : '';
            $collapsed = ($_COOKIE['sps_reader_sidebar_collapsed'] ?? '') === '1' && str_contains($content, 'data-share-sidebar');
            $frameClass = 'reader-frame' . ($collapsed ? ' reader-sidebar-collapsed' : '');
            if ($collapsed) echo "<noscript><style>@media(min-width:961px){.reader-frame.reader-sidebar-collapsed{--reader-column:max(var(--sidebar-width),256px)!important}.reader-sidebar-collapsed .kb-sidebar{display:flex!important}}</style></noscript>";
            echo "<div class='{$frameClass}'{$frameStyle}>";
        }
        echo "<header class='reader-mobile-bar'><button class='reader-nav-button' type='button' data-share-drawer-open aria-label='Open navigation' aria-expanded='false'><svg viewBox='0 0 24 24' aria-hidden='true'><path fill='currentColor' d='M4 6h16v2H4zM4 11h16v2H4zM4 16h16v2H4z'/></svg><span>Navigation</span></button><span class='reader-mobile-title' data-reader-mobile-title>{$pageTitle}</span></header>";
        echo $content;
        if (empty($options['footer_in_shell'])) echo render_share_footer();
        if (empty($options['pdf_export'])) echo "</div>";
        echo "<div class='share-side-backdrop' data-share-drawer-close></div>";
        echo "<p class='reader-status sr-only' data-reader-status role='status' aria-live='polite'></p>";
        echo "<div class='reader-floating-actions' data-reader-floating-actions>";
        echo "<button class='scroll-top' type='button' data-scroll-top aria-label='Back to top'><svg viewBox='0 0 24 24' aria-hidden='true'><path fill='none' stroke='currentColor' stroke-width='1.8' stroke-linecap='round' stroke-linejoin='round' d='m6 12 6-6 6 6M12 6v13'/></svg></button>";
        echo "<button class='reader-fab-nav' type='button' data-share-drawer-open data-share-drawer-fab aria-label='Open navigation' aria-expanded='false' hidden><svg viewBox='0 0 24 24' aria-hidden='true'><path fill='currentColor' d='M4 6h16v2H4zM4 11h16v2H4zM4 16h16v2H4z'/></svg></button>";
        echo "</div>";
        echo "</div>";
    } elseif ($user) {
        $navItems = [
            ['key' => 'dashboard', 'label' => 'Shares', 'href' => $base . '/dashboard'],
            ['key' => 'admin-settings', 'label' => 'Site settings', 'href' => $base . '/admin#settings'],
            ['key' => 'account', 'label' => 'Password', 'href' => $base . '/account'],
        ];
        if (github_only()) $navItems = array_values(array_filter($navItems, static fn($item) => $item['key'] !== 'account'));
        echo "<div class='app-shell app-shell--compact'><header class='admin-header'><div class='admin-header-inner'>";
        echo "<a class='admin-brand' href='{$base}/dashboard'>" . render_reader_icon('book') . "<span>{$app}</span></a>";
        echo "<nav class='app-nav' aria-label='Administration'>";
        foreach ($navItems as $item) {
            $active = $navKey === $item['key'] ? ' is-active' : '';
            $current = $active !== '' ? " aria-current='page'" : '';
            $href = htmlspecialchars($item['href'], ENT_QUOTES, 'UTF-8');
            $label = htmlspecialchars($item['label']);
            echo "<a class='nav-item{$active}' href='{$href}'{$current}>{$label}</a>";
        }
        echo "</nav><div class='admin-account'><span class='admin-identity'>{$userName}</span>";
        echo "<form method='post' action='{$base}/logout' class='inline-form'><input type='hidden' name='csrf' value='" . csrf_token() . "'><button class='button ghost' type='submit'>Sign out</button></form>";
        echo "</div></div></header><div class='app-main'>";
        echo "<main class='app-content'>";
        echo $content;
        echo "</main>";
        echo "<footer class='app-footer'><span class='footer-credit'>Maintained by <a class='footer-owner' href='https://github.com/Chen017/siyuan-plugin-share' target='_blank' rel='noopener noreferrer'>Chen017</a></span></footer>";
        echo "</div>";
        echo "</div>";
    } else {
        echo "<div class='public-shell' role='main'>";
        echo $content;
        echo "</div>";
    }


    // Core Markdown is ready before app.js; large diagram engines load only on demand.
    if ($includeMarkdown) {
        if (is_file(__DIR__ . '/assets/vendor/markdown-bundle.min.js')) {
            echo "<script defer src='" . htmlspecialchars(site_asset_url('vendor/markdown-bundle.min.js'), ENT_QUOTES, 'UTF-8') . "'></script>";
        } else {
            echo "<script defer src='" . htmlspecialchars(site_asset_url('vendor/markdown-it.min.js'), ENT_QUOTES, 'UTF-8') . "'></script>";
            echo "<script defer src='" . htmlspecialchars(site_asset_url('vendor/markdown-it-task-lists.min.js'), ENT_QUOTES, 'UTF-8') . "'></script>";
            echo "<script defer src='" . htmlspecialchars(site_asset_url('vendor/markdown-it-emoji.min.js'), ENT_QUOTES, 'UTF-8') . "'></script>";
            echo "<script defer src='" . htmlspecialchars(site_asset_url('vendor/markdown-it-footnote.min.js'), ENT_QUOTES, 'UTF-8') . "'></script>";
            echo "<script defer src='" . htmlspecialchars(site_asset_url('vendor/markdown-it-deflist.min.js'), ENT_QUOTES, 'UTF-8') . "'></script>";
            echo "<script defer src='" . htmlspecialchars(site_asset_url('vendor/markdown-it-mark.min.js'), ENT_QUOTES, 'UTF-8') . "'></script>";
            echo "<script defer src='" . htmlspecialchars(site_asset_url('vendor/markdown-it-sub.min.js'), ENT_QUOTES, 'UTF-8') . "'></script>";
            echo "<script defer src='" . htmlspecialchars(site_asset_url('vendor/markdown-it-sup.min.js'), ENT_QUOTES, 'UTF-8') . "'></script>";
            echo "<script defer src='" . htmlspecialchars(site_asset_url('vendor/markdown-it-abbr.min.js'), ENT_QUOTES, 'UTF-8') . "'></script>";
            echo "<script defer src='" . htmlspecialchars(site_asset_url('vendor/markdown-it-ins.min.js'), ENT_QUOTES, 'UTF-8') . "'></script>";
            echo "<script defer src='" . htmlspecialchars(site_asset_url('vendor/markdown-it-container.min.js'), ENT_QUOTES, 'UTF-8') . "'></script>";
            echo "<script defer src='" . htmlspecialchars(site_asset_url('vendor/markdown-it-anchor.min.js'), ENT_QUOTES, 'UTF-8') . "'></script>";
        }
    }
    echo "<script defer src='" . htmlspecialchars(site_asset_url('controls.js'), ENT_QUOTES, 'UTF-8') . "'></script>";
    $appJsUrl = htmlspecialchars(site_asset_url('app.js'), ENT_QUOTES, 'UTF-8');
    $diagramVersions = [];
    foreach (['mermaid.min.js', 'echarts.min.js', 'abcjs-basic-min.js', 'viz.js', 'full.render.js', 'raphael.min.js', 'flowchart.min.js', 'katex.min.js', 'highlight.min.js', 'katex.min.css', 'highlight.min.css'] as $file) {
        $diagramVersions[$file] = site_asset_version('vendor/' . $file);
    }
    $versionJson = htmlspecialchars(json_encode($diagramVersions, JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8');
    echo "<script defer src='{$appJsUrl}' data-diagram-versions='{$versionJson}'></script>";
    if ($layout === 'share') {
        $pdfJsUrl = htmlspecialchars(site_asset_url('pdf-export.js'), ENT_QUOTES, 'UTF-8');
        $pdfCssUrl = htmlspecialchars(site_asset_url('pdf-export.css'), ENT_QUOTES, 'UTF-8');
        echo "<script defer src='{$pdfJsUrl}' data-pdf-css='{$pdfCssUrl}'></script>";
    }
    if ($showCelebration) {
        echo render_celebration_footer($celebrationPreview);
    }
    echo "</body>";
    echo "</html>";
    exit;
}

function render_404_page(): void {
    http_response_code(404);
    $base = base_path();
    $content = '<div class="error-page">';
    $content .= '<div class="error-page__scene">';
    $content .= '<div class="error-page__stars"><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i></div>';
    $content .= '<div class="error-page__planet"><div class="error-page__planet-body"></div><div class="error-page__planet-ring"></div></div>';
    $content .= '<div class="error-page__satellite"></div>';
    $content .= '<div class="error-page__comet"></div>';
    $content .= '</div>';
    $content .= '<h1 class="error-page__code">404</h1>';
    $content .= '<h2 class="error-page__title">Page not found</h2>';
    $content .= '<p class="error-page__desc">This page does not exist. It may have been removed or the address may be incorrect.</p>';
    $content .= '<a class="error-page__back" href="' . $base . '/">';
    $content .= '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5"/><path d="M12 19l-7-7 7-7"/></svg>';
    $content .= 'Home</a>';
    $content .= '</div>';
    render_page('Page not found', $content, null);
}

function render_share_not_found_page(): void {
    http_response_code(404);
    $base = base_path();
    $content = '<div class="error-page">';
    $content .= '<div class="error-page__scene">';
    $content .= '<div class="error-page__stars"><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i></div>';
    $content .= '<div class="error-page__signal"><i></i><i></i><i></i><i></i><div class="error-page__signal-core"></div></div>';
    $content .= '</div>';
    $content .= '<h2 class="error-page__title">Share not found</h2>';
    $content .= '<p class="error-page__desc">This share does not exist or has been deleted by its owner.</p>';
    $content .= '<a class="error-page__back" href="' . $base . '/">';
    $content .= '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 12H5"/><path d="M12 19l-7-7 7-7"/></svg>';
    $content .= 'Home</a>';
    $content .= '</div>';
    render_page('Share not found', $content, null);
}

const SHARE_SLUG_MIN_LENGTH = 6;
const SHARE_SLUG_MAX_LENGTH = 32;

function sanitize_slug(string $slug): string {
    return strtolower(trim($slug));
}

function share_slug_validation_key(string $slug): string {
    if ($slug === '') return '';
    if (!preg_match('/^[a-z0-9]+$/D', $slug)) return 'share.slug.invalid_chars';
    if (strlen($slug) < SHARE_SLUG_MIN_LENGTH || strlen($slug) > SHARE_SLUG_MAX_LENGTH) return 'share.slug.invalid_length';
    return '';
}

function parse_requested_share_slug_or_fail($raw): string {
    $slug = sanitize_slug((string)$raw);
    if ($slug === '') {
        return '';
    }
    if (share_slug_validation_key($slug) === 'share.slug.invalid_chars') {
        api_response(400, [
            'errorKey' => 'share.slug.invalid_chars',
            'min' => SHARE_SLUG_MIN_LENGTH,
            'max' => SHARE_SLUG_MAX_LENGTH,
        ], 'Invalid share link suffix');
    }
    if (share_slug_validation_key($slug) === 'share.slug.invalid_length') {
        api_response(400, [
            'errorKey' => 'share.slug.invalid_length',
            'min' => SHARE_SLUG_MIN_LENGTH,
            'max' => SHARE_SLUG_MAX_LENGTH,
        ], 'Invalid share link suffix length');
    }
    return $slug;
}

function share_slug_exists(PDO $pdo, string $slug, int $excludeShareId = 0): bool {
    if ($slug === '') {
        return false;
    }
    if ($excludeShareId > 0) {
        $stmt = $pdo->prepare('SELECT id FROM shares WHERE slug = :slug AND id != :id LIMIT 1');
        $stmt->execute([
            ':slug' => $slug,
            ':id' => $excludeShareId,
        ]);
        return !!$stmt->fetchColumn();
    }
    $stmt = $pdo->prepare('SELECT id FROM shares WHERE slug = :slug LIMIT 1');
    $stmt->execute([':slug' => $slug]);
    return !!$stmt->fetchColumn();
}

function ensure_share_slug_available_or_fail(PDO $pdo, string $slug, int $excludeShareId = 0): void {
    if (!share_slug_exists($pdo, $slug, $excludeShareId)) {
        return;
    }
    api_response(409, [
        'errorKey' => 'share.slug.conflict',
        'min' => SHARE_SLUG_MIN_LENGTH,
        'max' => SHARE_SLUG_MAX_LENGTH,
    ], 'Share link already exists');
}

function allocate_random_share_slug_or_fail(PDO $pdo): string {
    for ($i = 0; $i < 20; $i++) {
        $slug = sanitize_slug(bin2hex(random_bytes(4)));
        if (!share_slug_exists($pdo, $slug)) {
            return $slug;
        }
    }
    api_response(500, [
        'errorKey' => 'share.slug.generate_failed',
        'min' => SHARE_SLUG_MIN_LENGTH,
        'max' => SHARE_SLUG_MAX_LENGTH,
    ], 'Unable to allocate unique share link');
}

function generate_api_key(): array {
    $raw = bin2hex(random_bytes(24));
    $hash = password_hash($raw, PASSWORD_DEFAULT);
    $prefix = substr($raw, 0, 8);
    $last4 = substr($raw, -4);
    return [$raw, $hash, $prefix, $last4];
}

function get_user_limit_bytes(array $user): int {
    $userLimit = isset($user['storage_limit_bytes']) ? (int)$user['storage_limit_bytes'] : 0;
    if ($userLimit > 0) {
        return $userLimit;
    }
    return default_storage_limit_bytes();
}

function recalculate_user_storage(int $userId): int {
    $pdo = db();
    $stmt = $pdo->prepare('SELECT COALESCE(SUM(size_bytes), 0) AS total FROM shares WHERE user_id = :uid AND deleted_at IS NULL');
    $stmt->execute([':uid' => $userId]);
    $shareTotal = (int)($stmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);
    $total = $shareTotal;
    $update = $pdo->prepare('UPDATE users SET storage_used_bytes = :total WHERE id = :id');
    $update->execute([':total' => $total, ':id' => $userId]);
    return $total;
}

function min_chunk_size_bytes(): int {
    global $config;
    $kb = (int)($config['min_chunk_size_kb'] ?? 256);
    if ($kb <= 0) {
        $kb = 256;
    }
    return $kb * 1024;
}

function max_chunk_size_bytes(): int {
    global $config;
    $mb = (int)($config['max_chunk_size_mb'] ?? 8);
    if ($mb <= 0) {
        $mb = 8;
    }
    return $mb * 1024 * 1024;
}

function chunk_size_limits(): array {
    $min = min_chunk_size_bytes();
    $max = max_chunk_size_bytes();
    if ($max < $min) {
        $max = $min;
    }
    return [$min, $max];
}

function site_version(): string {
    global $config;
    return trim((string)($config['site_version'] ?? ''));
}

function handle_share_search(string $slug): void {
    $share = find_share_by_slug($slug);
    if (!$share) {
        api_response(404, null, 'Share not found');
    }
    if (share_is_expired($share)) {
        api_response(403, null, 'This share is closed');
    }
    if (share_requires_password($share) && !share_access_granted((int)$share['id'])) {
        api_response(403, null, 'Enter the share password first');
    }
    $q = trim((string)($_GET['q'] ?? ''));
    if (mb_strlen($q, 'UTF-8') < 1) {
        api_response(200, ['results' => []]);
    }
    $searchLimit = rate_limit_hit('share_search:' . trusted_client_ip_hash(), 60, 60);
    if (!$searchLimit['allowed']) {
        header('Retry-After: ' . (string)$searchLimit['retry_after']);
        api_response(429, null, 'Too many search requests. Please wait a moment and try again.');
    }
    if (!share_read_access_allowed((int)$share['id'])) {
        api_response(403, null, 'Share access changed');
    }
    $q = mb_substr($q, 0, 200, 'UTF-8');
    $pdo = db();
    $shareId = (int)$share['id'];
    $words = preg_split('/\s+/u', $q, -1, PREG_SPLIT_NO_EMPTY);
    if (empty($words)) {
        api_response(200, ['results' => []]);
    }
    $words = array_slice($words, 0, 8);
    $wordConditions = [];
    $params = [':sid' => $shareId];
    foreach ($words as $i => $word) {
        $pk = ':qw' . $i;
        $likeVal = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $word) . '%';
        $wordConditions[] = "(title LIKE {$pk} ESCAPE '\\' OR markdown LIKE {$pk} ESCAPE '\\')";
        $params[$pk] = $likeVal;
    }
    $firstWord = $words[0];
    $whereWords = implode(' AND ', $wordConditions);
    $stmt = $pdo->prepare("
        SELECT doc_id, title, hpath, markdown AS snippet_raw
        FROM share_docs
        WHERE share_id = :sid
          AND {$whereWords}
        ORDER BY sort_order ASC, id ASC
        LIMIT 30
    ");
    $stmt->execute($params);
    $results = [];
    while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
        $snippet = search_summary((string)($row['snippet_raw'] ?? ''), $firstWord);
        $results[] = [
            'docId'   => $row['doc_id'],
            'title'   => $row['title'],
            'hpath'   => $row['hpath'] ?? '',
            'snippet' => $snippet,
        ];
    }
    api_response(200, ['results' => $results]);
}

function current_user(): ?array {
    if (empty($_SESSION['user_id'])) {
        return null;
    }
    $pdo = db();
    $stmt = $pdo->prepare('SELECT * FROM users WHERE id = :id');
    $stmt->execute([':id' => $_SESSION['user_id']]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row || $row['role'] !== 'admin' || (int)$row['disabled'] === 1) {
        return null;
    }
    $githubSession = ($_SESSION['auth_method'] ?? '') === 'github';
    $valid = $githubSession ? github_session_valid($row) : (!github_only() && !empty($_SESSION['password_hash']) && hash_equals((string)$row['password_hash'], (string)$_SESSION['password_hash']));
    if (!$valid) {
        $_SESSION = [];
        session_regenerate_id(true);
        return null;
    }
    return $row;
}

function require_admin(bool $allowPasswordChange = false): array {
    // current_user() already rejects disabled/non-admin accounts and stale sessions.
    $user = current_user();
    if (!$user) {
        redirect('/login');
    }
    if (!$allowPasswordChange && (int)$user['must_change_password'] === 1) {
        redirect('/account');
    }
    return $user;
}

function api_user_from_key(string $key): ?array {
    if ($key === '') {
        return null;
    }
    $prefix = substr($key, 0, 8);
    $pdo = db();
    $stmt = $pdo->prepare('SELECT * FROM users WHERE api_key_prefix = :prefix AND role = "admin" AND disabled = 0');
    $stmt->execute([':prefix' => $prefix]);
    $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($users as $user) {
        if ((int)$user['must_change_password'] !== 1 && !empty($user['api_key_hash']) && password_verify($key, $user['api_key_hash'])) {
            return $user;
        }
    }
    return null;
}

function require_api_user(): array {
    $key = $_SERVER['HTTP_X_API_KEY'] ?? '';
    if (!$key) {
        $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (stripos($auth, 'bearer ') === 0) {
            $key = trim(substr($auth, 7));
        }
    }
    $user = api_user_from_key($key);
    if (!$user) {
        api_response(401, null, 'The API key is invalid or expired. Generate a new key in administration.');
    }
    return $user;
}

function api_response(int $status, $data, string $msg = ''): void {
    header('Content-Type: application/json');
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Headers: Content-Type, X-Api-Key, Authorization');
    header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
    http_response_code($status);
    echo json_encode([
        'code' => $status === 200 ? 0 : $status,
        'msg' => $msg,
        'data' => $data,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

function parse_json_body(): array {
    $raw = file_get_contents('php://input');
    if (!$raw) {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function build_share_redirect_path(string $slug, ?string $docId, string $anchor): string {
    $path = '/s/' . $slug;
    if ($docId !== null && $docId !== '') {
        $path .= '/' . rawurlencode($docId);
    }
    if ($anchor !== '') {
        $path .= '#' . $anchor;
    }
    return $path;
}

function share_url(string $slug): string {
    return base_url() . '/s/' . rawurlencode($slug);
}

function find_share_by_slug(string $slug): ?array {
    $pdo = db();
    $stmt = $pdo->prepare('SELECT * FROM shares WHERE slug = :slug AND deleted_at IS NULL LIMIT 1');
    $stmt->execute([':slug' => $slug]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function find_share_by_id(int $shareId): ?array {
    if ($shareId <= 0) {
        return null;
    }
    $pdo = db();
    $stmt = $pdo->prepare('SELECT * FROM shares WHERE id = :id AND deleted_at IS NULL LIMIT 1');
    $stmt->execute([':id' => $shareId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function find_share_asset_row(int $shareId, string $assetPath): ?array {
    if ($shareId <= 0 || $assetPath === '') {
        return null;
    }
    $pdo = db();
    $stmt = $pdo->prepare('SELECT asset_path, file_path, size_bytes FROM share_assets WHERE share_id = :sid AND asset_path = :asset_path LIMIT 1');
    $stmt->execute([
        ':sid' => $shareId,
        ':asset_path' => $assetPath,
    ]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

if (PHP_SAPI === 'cli' && defined('SIYUAN_CLI_BOOTSTRAP_ONLY')) {
    return;
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
$base = base_path();
if ($base && strpos($path, $base) === 0) {
    $path = substr($path, strlen($base));
    if ($path === '') {
        $path = '/';
    }
}

if (strpos($path, '/api/v1/') === 0) {
    handle_api($path);
}

if (in_array($path, [
    '/.well-known/oauth-protected-resource',
    '/.well-known/oauth-protected-resource/mcp',
    '/.well-known/oauth-authorization-server',
    '/.well-known/openid-configuration',
], true)) {
    mcp_handle_well_known($path);
}

if ($path === '/oauth/authorize') {
    mcp_handle_oauth_authorize();
}

if ($path === '/oauth/token') {
    mcp_handle_oauth_token();
}

if ($path === '/oauth/revoke') {
    mcp_handle_oauth_revoke();
}

if ($path === '/mcp') {
    handle_mcp_request();
}

if (preg_match('#^/s/([a-zA-Z0-9_-]+)/export(?:/(verify|release|claim|document|check|quota|captcha|captcha-verify))?$#', $path, $matches)) {
    route_pdf_export($matches[1], $matches[2] ?? '');
}

if (preg_match('#^/s/([a-zA-Z0-9_-]+)/res/(.+)$#', $path, $matches)) {
    handle_share_asset_request($matches[1], $matches[2]);
}

if (str_starts_with($path, '/uploads/')) {
    handle_legacy_upload_asset_request($path);
}

if (preg_match('#^/s/([a-zA-Z0-9_-]+)/search$#', $path, $matches) && $_SERVER['REQUEST_METHOD'] === 'GET') {
    handle_share_search($matches[1]);
}

if (preg_match('#^/s/([a-zA-Z0-9_-]+)(?:/([^/]+))?$#', $path, $matches)) {
    route_share($matches[1], $matches[2] ?? null);
}

require __DIR__ . '/admin.php';
render_404_page();
