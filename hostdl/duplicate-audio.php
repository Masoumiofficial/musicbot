<?php
/**
 * Private JSON endpoint used by host-site/bot/duplicate-songs.php.
 * It only removes a /music/... MP3 when the adjacent basename-"2" copy and
 * its base file still have the same SHA-256 hash. Never accepts an arbitrary path.
 */
$is_https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
    || (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443);
if (!$is_https) {
    http_response_code(426);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    exit(json_encode(['ok' => false, 'error' => 'این endpoint فقط روی HTTPS کار می‌کند.'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
bm_require_auth('AhangBan Duplicate Audio Cleanup');

header('X-Robots-Tag: noindex, nofollow', true);
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');

function bmad_reply(array $data, $status = 200) {
    http_response_code((int) $status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function bmad_base_name($name) {
    $name = (string) $name;
    if (preg_match('/^(.*?)(?:\s*\(\s*2\s*\)|[\s._-]+2|2)(\.mp3)$/iu', $name, $match)) {
        return trim((string) $match[1]) !== '' ? (string) $match[1] . (string) $match[2] : '';
    }
    if (preg_match('/^(.+\.mp3)[\s._-]?2$/iu', $name, $match)) {
        return (string) $match[1];
    }
    return '';
}

function bmad_relative_path($value) {
    if (!is_string($value) || $value === '' || strlen($value) > 1200 || strpos($value, "\0") !== false) {
        return '';
    }
    $value = str_replace('\\', '/', $value);
    if (substr($value, 0, 6) !== 'music/') {
        return '';
    }
    $parts = explode('/', $value);
    if (count($parts) < 2 || $parts[0] !== 'music') {
        return '';
    }
    foreach ($parts as $part) {
        if ($part === '' || $part === '.' || $part === '..') {
            return '';
        }
    }
    return implode('/', $parts);
}

function bmad_resolve_file($relative, $music_root) {
    $relative = bmad_relative_path($relative);
    if ($relative === '' || !is_string($music_root) || $music_root === '') {
        return '';
    }
    $inside = substr($relative, strlen('music/'));
    $parts = explode('/', $inside);
    $path = $music_root;
    foreach ($parts as $part) {
        $path .= DIRECTORY_SEPARATOR . $part;
        if (is_link($path)) {
            return '';
        }
    }
    $real = realpath($path);
    $prefix = rtrim($music_root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    if ($real === false || strpos($real, $prefix) !== 0 || !is_file($real) || is_link($real)) {
        return '';
    }
    return $real;
}

function bmad_hash_file($path) {
    if ($path === '' || !is_readable($path)) {
        return '';
    }
    $hash = @hash_file('sha256', $path);
    return is_string($hash) ? strtolower($hash) : '';
}

function bmad_candidate_base($relative) {
    $relative = bmad_relative_path($relative);
    if ($relative === '') {
        return '';
    }
    $dir = dirname($relative);
    $base = bmad_base_name(basename($relative));
    if ($base === '') {
        return '';
    }
    return ($dir === '.' ? 'music' : $dir) . '/' . $base;
}

function bmad_scan($music_root, $max_files, $max_results) {
    if ($music_root === '' || !is_dir($music_root) || !is_readable($music_root)) {
        return ['ok' => false, 'error' => 'پوشه‌ی music در ریشه‌ی هاست دانلود پیدا نشد یا خواندنی نیست.'];
    }
    $out = [];
    $visited = 0;
    $candidate_count = 0;
    $truncated = false;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($music_root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );
    foreach ($iterator as $info) {
        if ($visited >= $max_files) {
            $truncated = true;
            break;
        }
        $visited++;
        $filename = (string) $info->getFilename();
        $is_mp3 = strtolower((string) $info->getExtension()) === 'mp3';
        $has_post_extension_marker = preg_match('/\.mp3[\s._-]?2$/iu', $filename) === 1;
        if ($info->isLink() || !$info->isFile() || (!$is_mp3 && !$has_post_extension_marker)) {
            continue;
        }
        $absolute = $info->getPathname();
        $prefix = rtrim($music_root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (strpos($absolute, $prefix) !== 0) {
            continue;
        }
        $relative = 'music/' . str_replace(DIRECTORY_SEPARATOR, '/', substr($absolute, strlen($prefix)));
        $base_relative = bmad_candidate_base($relative);
        if ($base_relative === '') {
            continue;
        }
        $candidate_count++;
        if (count($out) >= $max_results) {
            continue;
        }
        $base_file = bmad_resolve_file($base_relative, $music_root);
        $candidate_size = (int) @filesize($absolute);
        $base_size = $base_file !== '' ? (int) @filesize($base_file) : 0;
        $candidate_hash = '';
        $base_hash = '';
        $same = false;
        if ($base_file !== '' && $candidate_size > 0 && $base_size > 0 && $candidate_size === $base_size) {
            $candidate_hash = bmad_hash_file($absolute);
            $base_hash = bmad_hash_file($base_file);
            $same = $candidate_hash !== '' && $base_hash !== '' && hash_equals($base_hash, $candidate_hash);
        }
        $out[] = [
            'path' => $relative,
            'base_path' => $base_relative,
            'size' => max(0, $candidate_size),
            'base_size' => max(0, $base_size),
            'base_exists' => $base_file !== '',
            'sha256' => $candidate_hash,
            'base_sha256' => $base_hash,
            'exact' => $same,
        ];
    }
    return [
        'ok' => true,
        'scanned_files' => $visited,
        'candidate_count' => $candidate_count,
        'truncated' => $truncated,
        'files_truncated' => $candidate_count > count($out),
        'files' => $out,
    ];
}

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
    bmad_reply(['ok' => false, 'error' => 'فقط POST پذیرفته می‌شود.'], 405);
}
$content_type = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? ''));
if (strpos($content_type, 'application/json') === false) {
    bmad_reply(['ok' => false, 'error' => 'بدنه‌ی درخواست باید JSON باشد.'], 415);
}
$raw = file_get_contents('php://input');
if (!is_string($raw) || $raw === '' || strlen($raw) > 1048576) {
    bmad_reply(['ok' => false, 'error' => 'درخواست خالی یا بیش از اندازه بزرگ است.'], 400);
}
$request = json_decode($raw, true);
if (!is_array($request)) {
    bmad_reply(['ok' => false, 'error' => 'JSON درخواست معتبر نیست.'], 400);
}
$document_root = rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), '/\\');
$music_path = $document_root !== '' ? $document_root . DIRECTORY_SEPARATOR . 'music' : '';
$music_root = $music_path !== '' && !is_link($music_path) ? realpath($music_path) : false;
$music_root = is_string($music_root) ? $music_root : '';
$action = isset($request['action']) && is_string($request['action']) ? $request['action'] : '';

if ($action === 'scan') {
    @set_time_limit(0);
    @ignore_user_abort(true);
    $max_files = isset($request['max_files']) ? max(1000, min(100000, (int) $request['max_files'])) : 50000;
    $max_results = isset($request['max_results']) ? max(1, min(500, (int) $request['max_results'])) : 300;
    bmad_reply(bmad_scan($music_root, $max_files, $max_results));
}

if ($action !== 'delete') {
    bmad_reply(['ok' => false, 'error' => 'عملیات ناشناخته است.'], 400);
}
if (!isset($request['confirm']) || !is_string($request['confirm']) || $request['confirm'] !== 'DELETE_DUPLICATE_AUDIO') {
    bmad_reply(['ok' => false, 'error' => 'تأیید حذف معتبر نیست.'], 403);
}
$files = isset($request['files']) && is_array($request['files']) ? $request['files'] : [];
if (count($files) > 50) {
    bmad_reply(['ok' => false, 'error' => 'در هر درخواست حداکثر ۵۰ فایل پذیرفته می‌شود.'], 400);
}
if (!$files) {
    bmad_reply(['ok' => false, 'error' => 'فایلی برای حذف انتخاب نشده است.'], 400);
}
@set_time_limit(0);
@ignore_user_abort(true);
$results = [];
foreach ($files as $item) {
    if (!is_array($item)) {
        $results[] = ['ok' => false, 'error' => 'ردیف درخواست معتبر نیست.'];
        continue;
    }
    $relative = bmad_relative_path(isset($item['path']) ? $item['path'] : '');
    $base_relative = $relative !== '' ? bmad_candidate_base($relative) : '';
    $expected_hash = isset($item['sha256']) && is_string($item['sha256']) ? strtolower($item['sha256']) : '';
    $expected_base_hash = isset($item['base_sha256']) && is_string($item['base_sha256']) ? strtolower($item['base_sha256']) : '';
    if ($relative === '' || $base_relative === '' || !preg_match('/^[a-f0-9]{64}$/', $expected_hash) || !preg_match('/^[a-f0-9]{64}$/', $expected_base_hash)) {
        $results[] = ['path' => $relative, 'ok' => false, 'error' => 'مسیر یا اثرانگشت فایل معتبر نیست.'];
        continue;
    }
    $candidate_file = bmad_resolve_file($relative, $music_root);
    $base_file = bmad_resolve_file($base_relative, $music_root);
    if ($candidate_file === '' || $base_file === '') {
        $results[] = ['path' => $relative, 'ok' => false, 'error' => 'فایل تکراری یا فایل اصلی دیگر در همان مسیر امن موجود نیست.'];
        continue;
    }
    $candidate_size = (int) @filesize($candidate_file);
    $base_size = (int) @filesize($base_file);
    $candidate_hash = $candidate_size > 0 && $candidate_size === $base_size ? bmad_hash_file($candidate_file) : '';
    $base_hash = $candidate_hash !== '' ? bmad_hash_file($base_file) : '';
    if ($candidate_hash === '' || $base_hash === '' || !hash_equals($expected_hash, $candidate_hash) || !hash_equals($expected_base_hash, $base_hash) || !hash_equals($base_hash, $candidate_hash)) {
        $results[] = ['path' => $relative, 'ok' => false, 'error' => 'محتوا از زمان اسکن تغییر کرده یا فایل با نسخه‌ی اصلی دقیقاً یکسان نیست؛ حذف نشد.'];
        continue;
    }
    if (!@unlink($candidate_file)) {
        $results[] = ['path' => $relative, 'ok' => false, 'error' => 'هاست اجازه‌ی حذف فایل را نداد.'];
        continue;
    }
    $results[] = ['path' => $relative, 'ok' => true, 'error' => 'فایل تکراری حذف شد؛ فایل اصلی باقی ماند.'];
}

bmad_reply(['ok' => true, 'results' => $results]);
