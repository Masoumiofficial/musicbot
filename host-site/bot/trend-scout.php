<?php
/**
 * Read-only trend discovery from owner-configured official RSS/JSON endpoints.
 * It never downloads/reuses audio or artwork and never creates a WordPress post.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
bm_require_auth('AhangBan Trend Scout');
require_once dirname(__DIR__) . '/wp-load.php';
require_once __DIR__ . '/source.php';
require_once __DIR__ . '/song-identity.php';

if (function_exists('nocache_headers')) {
    nocache_headers();
}
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');
header('X-Robots-Tag: noindex, nofollow, noarchive');

function bmts_h($value) {
    return esc_html((string) $value);
}

function bmts_scalar_text($value) {
    if (is_array($value)) {
        foreach (['name', 'title', 'value', 'url', 'text'] as $key) {
            if (isset($value[$key]) && is_scalar($value[$key])) {
                return trim(html_entity_decode(wp_strip_all_tags((string) $value[$key]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            }
        }
        return '';
    }
    return is_scalar($value)
        ? trim(html_entity_decode(wp_strip_all_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8'))
        : '';
}

function bmts_path_value($data, $path) {
    if ($path === '') {
        return $data;
    }
    $value = $data;
    foreach (explode('.', (string) $path) as $part) {
        if (is_array($value) && array_key_exists($part, $value)) {
            $value = $value[$part];
        } elseif (is_array($value) && ctype_digit($part) && array_key_exists((int) $part, $value)) {
            $value = $value[(int) $part];
        } else {
            return null;
        }
    }
    return $value;
}

function bmts_configured_sources() {
    global $bot_feed_urls;
    $raw = defined('AHANGBAN_TREND_SOURCES') ? constant('AHANGBAN_TREND_SOURCES') : [
        'musicdel' => [
            'label' => 'Musicdel · ترند آهنگ‌ها',
            'endpoint' => 'https://musicdel.ir/feed/',
            'format' => 'rss',
            'item_hosts' => ['https://musicdel.ir/'],
            'max_items' => 25,
        ],
        'musicsfa' => [
            'label' => 'Musics-fa · ترند آهنگ‌ها',
            'endpoint' => 'https://musics-fa.com/feed/',
            'format' => 'rss',
            'item_hosts' => ['https://musics-fa.com/'],
            'max_items' => 25,
        ],
    ];
    if (!is_array($raw)) {
        return [];
    }
    $sources = [];
    if (!isset($bot_feed_urls) || !is_array($bot_feed_urls)) {
        $bot_feed_urls = [];
    }
    foreach ($raw as $id => $row) {
        if (count($sources) >= 5 || !is_array($row)) {
            continue;
        }
        $id = sanitize_key((string) $id);
        $label = isset($row['label']) && is_string($row['label']) ? sanitize_text_field($row['label']) : '';
        $endpoint = isset($row['endpoint']) && is_string($row['endpoint']) ? trim($row['endpoint']) : '';
        $format = isset($row['format']) && is_string($row['format']) ? strtolower(trim($row['format'])) : 'json';
        if ($id === '' || $label === '' || strlen($label) > 80 || strlen($endpoint) > 2048
            || !preg_match('#^https://#i', $endpoint) || filter_var($endpoint, FILTER_VALIDATE_URL) === false
            || !in_array($format, ['json', 'rss'], true) || bm_source_host_key($endpoint) === '') {
            continue;
        }

        $fields = isset($row['fields']) && is_array($row['fields']) ? $row['fields'] : [];
        $clean_fields = [];
        foreach (['artist', 'song', 'artist_en', 'song_en', 'title', 'url', 'rank', 'isrc', 'version'] as $field) {
            if (isset($fields[$field]) && is_string($fields[$field]) && $fields[$field] !== '' && strlen($fields[$field]) <= 180
                && preg_match('/^[A-Za-z0-9_.-]+$/', $fields[$field])) {
                $clean_fields[$field] = $fields[$field];
            }
        }
        $items_path = isset($row['items_path']) && is_string($row['items_path']) && strlen($row['items_path']) <= 180
            && preg_match('/^[A-Za-z0-9_.-]+$/', $row['items_path']) ? $row['items_path'] : '';
        $item_hosts = [bm_source_host_key($endpoint)];
        foreach ((array) ($row['item_hosts'] ?? []) as $host_url) {
            if (is_string($host_url) && preg_match('#^https://#i', $host_url)) {
                $host_key = bm_source_host_key($host_url);
                if ($host_key !== '') {
                    $item_hosts[] = $host_key;
                    $bot_feed_urls[] = $host_url;
                }
            }
        }
        $token_constant = isset($row['token_constant']) && is_string($row['token_constant'])
            && preg_match('/^[A-Z][A-Z0-9_]{1,95}$/', $row['token_constant']) ? $row['token_constant'] : '';
        $token_header = isset($row['token_header']) && is_string($row['token_header']) ? trim($row['token_header']) : 'Authorization';
        if (!in_array(strtolower($token_header), ['authorization', 'x-api-key', 'x-api-token'], true)) {
            $token_header = 'Authorization';
        }
        $token_prefix = isset($row['token_prefix']) && is_string($row['token_prefix']) ? trim($row['token_prefix']) : 'Bearer ';
        if (strlen($token_prefix) > 40 || preg_match('/[\r\n\x00]/', $token_prefix)) {
            $token_prefix = 'Bearer ';
        }
        $title_order = isset($row['title_order']) && is_string($row['title_order']) ? sanitize_key($row['title_order']) : '';
        if (!in_array($title_order, ['', 'artist-song', 'song-artist'], true)) {
            $title_order = '';
        }
        $title_delimiter = isset($row['title_delimiter']) && is_string($row['title_delimiter']) ? trim($row['title_delimiter']) : ' – ';
        if ($title_delimiter === '' || strlen($title_delimiter) > 16) {
            $title_delimiter = ' – ';
        }

        $bot_feed_urls[] = $endpoint;
        $sources[] = [
            'id' => $id,
            'label' => $label,
            'endpoint' => $endpoint,
            'format' => $format,
            'items_path' => $items_path,
            'fields' => $clean_fields,
            'item_hosts' => array_values(array_unique($item_hosts)),
            'token_constant' => $token_constant,
            'token_header' => $token_header,
            'token_prefix' => $token_prefix,
            'title_order' => $title_order,
            'title_delimiter' => $title_delimiter,
            'max_items' => max(1, min(50, isset($row['max_items']) ? (int) $row['max_items'] : 25)),
        ];
    }
    $bot_feed_urls = array_values(array_unique(array_filter(array_map('strval', $bot_feed_urls), 'strlen')));
    return $sources;
}

function bmts_parse_title_names($title, array $source) {
    $title = trim(html_entity_decode(wp_strip_all_tags((string) $title), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($title === '') {
        return ['', ''];
    }
    if (preg_match('/^(?:دانلود\s+)?(?:آهنگ|ریمیکس|مداحی|پادکست)\s+(.+?)\s+از\s+(.+?)(?:\s+با\s+|\s*[|–—-]\s*|$)/u', $title, $match)) {
        return [trim($match[2]), trim($match[1])]; // artist, song
    }
    if (!empty($source['title_order']) && strpos($title, $source['title_delimiter']) !== false) {
        $parts = explode($source['title_delimiter'], $title, 2);
        if (count($parts) === 2) {
            return $source['title_order'] === 'artist-song'
                ? [trim($parts[0]), trim($parts[1])]
                : [trim($parts[1]), trim($parts[0])];
        }
    }
    return ['', $title];
}

function bmts_identity_title_with_version($title, $version) {
    $title = trim((string) $title);
    $version = trim((string) $version);
    if ($version === '') {
        return $title;
    }
    if ($title === '') {
        return $version;
    }
    $normalized_title = bm_song_identity_normalize_text($title);
    $normalized_version = bm_song_identity_normalize_text($version);
    if ($normalized_version === '' || $normalized_version === $normalized_title
        || strpos($normalized_title, $normalized_version) !== false) {
        return $title;
    }
    if ($normalized_title !== '' && strpos($normalized_version, $normalized_title) !== false) {
        return $version;
    }
    return trim($title . ' ' . $version);
}

function bmts_normalize_item(array $item, array $source, $default_url = '', $default_title = '') {
    $fields = $source['fields'];
    $get = function ($name) use ($item, $fields) {
        return isset($fields[$name]) ? bmts_scalar_text(bmts_path_value($item, $fields[$name])) : '';
    };
    $artist = $get('artist');
    $song = $get('song');
    $title = $get('title');
    if ($title === '') {
        $title = $default_title !== '' ? $default_title : trim($artist . ' – ' . $song);
    }
    if ($artist === '' || $song === '') {
        list($parsed_artist, $parsed_song) = bmts_parse_title_names($title, $source);
        $artist = $artist !== '' ? $artist : $parsed_artist;
        $song = $song !== '' ? $song : $parsed_song;
    }
    $url = $get('url');
    if ($url === '') {
        $url = (string) $default_url;
    } elseif (!preg_match('#^https://#i', $url)) {
        $url = bm_source_abs_url($url, $source['endpoint']);
    }
    $url_host = bm_source_host_key($url);
    if ($url_host === '' || !in_array($url_host, $source['item_hosts'], true) || !bm_source_url_is_allowed($url)) {
        $url = '';
    }
    $version = $get('version');
    $isrc = bm_song_identity_isrc($get('isrc'));
    $artist_en = $get('artist_en');
    $song_en = $get('song_en');
    $identity_song = bmts_identity_title_with_version($song, $version);
    $identity_song_en = bmts_identity_title_with_version($song_en, $version);
    $keys = bm_song_identity_keys($artist, $identity_song, $isrc, $artist_en, $identity_song_en);
    $rank_raw = $get('rank');
    $rank = preg_match('/^\d{1,6}$/', $rank_raw) ? (int) $rank_raw : 0;
    $rank_provided = $rank > 0;
    return [
        'artist' => $artist,
        'song' => $song,
        'artist_en' => $artist_en,
        'song_en' => $song_en,
        'title' => $title,
        'url' => $url,
        'rank' => $rank,
        'rank_provided' => $rank_provided,
        'isrc' => $isrc,
        'identity_keys' => $keys,
        'version' => $version,
    ];
}

function bmts_prefill_text($value, $limit = 120) {
    $value = is_scalar($value) ? trim(wp_strip_all_tags((string) $value)) : '';
    return function_exists('mb_substr')
        ? mb_substr($value, 0, (int) $limit, 'UTF-8')
        : substr($value, 0, (int) $limit);
}

/** لینک امنِ انتقال metadata به فرم تک‌آهنگ پست‌ساز؛ هیچ عملیاتی را ارسال/منتشر نمی‌کند. */
function bmts_postsaz_prefill_url(array $item, array $source) {
    $script_name = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/bot/trend-scout.php'));
    $bot_base = rtrim(str_replace('\\', '/', dirname($script_name)), '/');
    $root_base = rtrim(str_replace('\\', '/', dirname($bot_base)), '/');
    $target = ($root_base === '' ? '' : $root_base) . '/postsaz/index.php';
    $source_url = (string) $item['url'];
    if (strlen($source_url) > 1500) {
        $source_url = '';
    }
    $params = [
        'from_trend_scout' => '1',
        'trend_source_id' => sanitize_key((string) $source['id']),
        'trend_source_label' => bmts_prefill_text($source['label'], 80),
        'artist' => bmts_prefill_text($item['artist'], 120),
        'song' => bmts_prefill_text($item['song'] !== '' ? $item['song'] : $item['title'], 120),
        'artist_en' => bmts_prefill_text($item['artist_en'], 120),
        'song_en' => bmts_prefill_text($item['song_en'], 120),
        'isrc' => bmts_prefill_text($item['isrc'], 32),
        'trend_title' => bmts_prefill_text($item['title'], 160),
        'trend_version' => bmts_prefill_text($item['version'], 120),
        'trend_url' => $source_url,
        'trend_rank' => (int) $item['rank'] > 0 ? (string) (int) $item['rank'] : '',
        'trend_rank_kind' => !empty($item['rank_provided']) ? 'source' : 'position',
    ];
    return add_query_arg($params, $target);
}

function bmts_token_headers(array $source, &$error = '') {
    $error = '';
    if ($source['token_constant'] === '') {
        return [];
    }
    if (!defined($source['token_constant'])) {
        $error = 'توکن API در تنظیمات خصوصی سرور تعریف نشده است.';
        return [];
    }
    $token = constant($source['token_constant']);
    if (!is_string($token) || trim($token) === '' || strlen($token) > 2048 || preg_match('/[\r\n\x00]/', $token)) {
        $error = 'توکن API در تنظیمات سرور خالی یا نامعتبر است.';
        return [];
    }
    return [$source['token_header'] => $source['token_prefix'] . trim($token)];
}

function bmts_source_cache_key(array $source) {
    return 'bm_trend_v2_' . substr(hash('sha256', wp_json_encode($source)), 0, 32);
}

function bmts_fetch_source(array $source, $force = false) {
    $cache_key = bmts_source_cache_key($source);
    if (!$force) {
        $cached = get_transient($cache_key);
        if (is_array($cached)) {
            return $cached;
        }
    }
    $auth_error = '';
    $headers = bmts_token_headers($source, $auth_error);
    if ($auth_error !== '') {
        return ['items' => [], 'error' => $auth_error, 'cached' => false];
    }
    if (!bm_source_url_is_allowed($source['endpoint'])) {
        return ['items' => [], 'error' => 'endpoint فید در دامنه‌های مجاز منبع تعریف نشده است.', 'cached' => false];
    }
    $accept = $source['format'] === 'json'
        ? 'application/json,application/*+json;q=0.9,*/*;q=0.5'
        : 'application/rss+xml,application/atom+xml,application/xml,text/xml;q=0.9,*/*;q=0.5';
    $response = bm_source_http_get($source['endpoint'], 18, [
        'accept' => $accept,
        'headers' => $headers,
        'max_bytes' => 3145728,
        'memo' => false,
    ]);
    if ($response['body'] === '' || $response['code'] < 200 || $response['code'] >= 300 || $response['error'] !== '') {
        $message = $response['error'] !== '' ? $response['error'] : ('HTTP ' . (int) $response['code']);
        return ['items' => [], 'error' => 'فید منبع خوانده نشد (' . $message . ')', 'cached' => false];
    }

    $items = [];
    if ($source['format'] === 'json') {
        if ($source['items_path'] === '') {
            return ['items' => [], 'error' => 'مسیر آرایه‌ی آیتم‌ها (items_path) در تنظیمات سرور مشخص نشده است.', 'cached' => false];
        }
        $decoded = json_decode($response['body'], true);
        $rows = is_array($decoded) ? bmts_path_value($decoded, $source['items_path']) : null;
        if (!is_array($rows)) {
            return ['items' => [], 'error' => 'ساختار JSON با items_path تعریف‌شده هم‌خوان نیست.', 'cached' => false];
        }
        foreach (array_slice(array_values($rows), 0, $source['max_items']) as $index => $row) {
            if (!is_array($row)) {
                continue;
            }
            $items[] = bmts_normalize_item($row, $source);
            if ($items[count($items) - 1]['rank'] <= 0) {
                $items[count($items) - 1]['rank'] = $index + 1;
                $items[count($items) - 1]['rank_provided'] = false;
            }
        }
    } else {
        $feed_items = bm_source_parse_feed_xml($response['body'], $source['max_items']);
        if (!is_array($feed_items)) {
            return ['items' => [], 'error' => 'XML معتبر RSS/Atom نیست.', 'cached' => false];
        }
        $position = 0;
        foreach ($feed_items as $url => $title) {
            ++$position;
            list($artist, $song) = bmts_parse_title_names($title, $source);
            $items[] = bmts_normalize_item([
                'artist' => $artist,
                'song' => $song,
                'title' => (string) $title,
                'url' => (string) $url,
            ], [
                'endpoint' => $source['endpoint'],
                'item_hosts' => $source['item_hosts'],
                'fields' => ['artist' => 'artist', 'song' => 'song', 'title' => 'title', 'url' => 'url'],
                'title_order' => $source['title_order'],
                'title_delimiter' => $source['title_delimiter'],
            ], (string) $url, (string) $title);
            $items[count($items) - 1]['rank'] = $position;
            $items[count($items) - 1]['rank_provided'] = false;
        }
    }

    $out = ['items' => $items, 'error' => '', 'cached' => false, 'fetched_at' => time()];
    set_transient($cache_key, $out, 15 * MINUTE_IN_SECONDS);
    return $out;
}

function bmts_post_by_titles($artist, $song, $candidate_isrc = '') {
    global $wpdb, $bot_title_template, $bot_title_legacy;
    $templates = [];
    if (isset($bot_title_template) && is_string($bot_title_template) && $bot_title_template !== '') {
        $templates[] = $bot_title_template;
    }
    foreach ((array) ($bot_title_legacy ?? []) as $template) {
        if (is_string($template) && $template !== '') {
            $templates[] = $template;
        }
    }
    if (!$templates) {
        $templates = ['دانلود آهنگ {song} از {artist}', 'دانلود آهنگ {artist} {song}'];
    }
    $titles = [];
    foreach (array_unique($templates) as $template) {
        $title = trim((string) preg_replace('/\s+/u', ' ', strtr($template, ['{artist}' => $artist, '{song}' => $song])));
        if ($title !== '') {
            $titles[] = $title;
        }
    }
    $titles = array_values(array_unique($titles));
    if (!$titles) {
        return 0;
    }
    $placeholders = implode(', ', array_fill(0, count($titles), '%s'));
    $found = $wpdb->get_col($wpdb->prepare(
        "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'post'
         AND post_status IN ('publish', 'draft', 'pending', 'future', 'private')
         AND post_title IN ({$placeholders}) ORDER BY ID ASC",
        $titles
    ));
    $candidate_isrc = bm_song_identity_isrc($candidate_isrc);
    foreach ((array) $found as $post_id) {
        $post_id = (int) $post_id;
        $stored_isrc = bm_song_identity_isrc(get_post_meta($post_id, '_bm_isrc', true));
        if ($candidate_isrc !== '' && $stored_isrc !== '' && !hash_equals($candidate_isrc, $stored_isrc)) {
            continue;
        }
        return $post_id;
    }
    return 0;
}

function bmts_duplicate_status(array $item) {
    static $memo = [];
    $memo_key = hash('sha256', implode("\n", (array) $item['identity_keys']) . "\0" . $item['isrc'] . "\0" . $item['artist'] . "\0" . $item['song']);
    if (isset($memo[$memo_key])) {
        return $memo[$memo_key];
    }
    if (!$item['identity_keys']) {
        $status = ['kind' => 'review', 'label' => 'نام خواننده/آهنگ برای تطبیق کامل نشده', 'post_id' => 0];
    } else {
        $post_id = bm_song_identity_find_post($item['identity_keys'], $item['isrc']);
        if ($post_id) {
            $status = ['kind' => 'duplicate', 'label' => 'شناسه‌ی آهنگ با پست موجود یکی است', 'post_id' => $post_id];
        } else {
            $post_id = ($item['artist'] !== '' && $item['song'] !== '')
                ? bmts_post_by_titles($item['artist'], $item['song'], $item['isrc'])
                : 0;
            $status = $post_id
                ? ['kind' => 'possible', 'label' => 'عنوان پستِ هم‌نام پیدا شد؛ ISRC/نسخه را دستی بازبینی کنید', 'post_id' => $post_id]
                : ['kind' => 'unknown', 'label' => 'تطبیق دقیقی پیدا نشد؛ پیش از ثبت دستی بررسی شود', 'post_id' => 0];
        }
    }
    $memo[$memo_key] = $status;
    return $status;
}

$sources = bmts_configured_sources();
$force_refresh = isset($_GET['refresh']) && (string) $_GET['refresh'] === '1';
$source_results = [];
foreach ($sources as $source) {
    $source_results[] = ['source' => $source, 'result' => bmts_fetch_source($source, $force_refresh)];
}
$script_url = (string) ($_SERVER['SCRIPT_NAME'] ?? '/bot/trend-scout.php');
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#f6f5fb">
<title>رصد ترند آهنگ‌ها | استودیو آهنگ‌بان</title>
<style>
@font-face{font-family:yekan;src:url("files/yekan.woff2") format("woff2");font-style:normal;font-weight:400;font-display:swap}*{box-sizing:border-box}body{margin:0;background:#f6f5fa;color:#202139;font:14px/1.9 yekan,Tahoma,sans-serif;padding:24px}.wrap{max-width:1180px;margin:0 auto}.head{display:flex;justify-content:space-between;align-items:center;gap:16px;margin-bottom:18px}.brand{display:flex;align-items:center;gap:12px}.mark{width:46px;height:46px;border-radius:15px;background:#eee9ff;color:#7054dc;display:grid;place-items:center;font-size:25px}.head h1{font-size:22px;margin:0}.head p{font-size:12px;color:#77798e;margin:2px 0 0}.actions{display:flex;gap:8px}.button{border:0;border-radius:10px;padding:10px 14px;background:#7054dc;color:#fff;text-decoration:none;font:700 11px yekan,Tahoma,sans-serif}.button.secondary{background:#ece9f6;color:#4e456c}.notice{background:#fff7e8;border:1px solid #f2dfb7;color:#745720;border-radius:14px;padding:13px 16px;margin-bottom:16px;font-size:12px}.source-card{background:#fff;border:1px solid #e9e7f0;border-radius:16px;margin:14px 0;padding:17px;box-shadow:0 12px 34px #271c4a08}.source-head{display:flex;align-items:center;justify-content:space-between;gap:12px;border-bottom:1px solid #f0eff5;padding-bottom:10px;margin-bottom:9px}.source-head h2{font-size:16px;margin:0}.source-head small{color:#77798d}.source-error{background:#fff1f0;color:#913f39;border:1px solid #f1c6c1;border-radius:10px;padding:10px 12px;font-size:12px}.empty{background:#fff;border:1px dashed #d8d4e7;border-radius:16px;padding:25px;color:#696a80;text-align:center}.table-wrap{overflow-x:auto}table{width:100%;border-collapse:collapse;min-width:850px}th,td{padding:10px 9px;border-bottom:1px solid #efedf4;text-align:right;vertical-align:top;font-size:12px}th{color:#77798d;font-size:10px;font-weight:700}td strong{font-size:13px}td small{display:block;color:#808296;font-size:10px}.rank{width:40px;font-size:17px;font-weight:800;color:#7255dc}.tag{display:inline-block;padding:3px 8px;border-radius:20px;font-size:10px;line-height:1.7}.tag--duplicate{background:#ffe7e8;color:#a53f49}.tag--possible{background:#fff3d7;color:#8a641a}.tag--unknown{background:#e9f6ef;color:#2d7150}.tag--review{background:#efedf5;color:#666276}.row-link{color:#644bc4;text-decoration:none}.row-link:hover{text-decoration:underline}.source-foot{display:flex;justify-content:space-between;gap:10px;margin-top:8px;color:#89899b;font-size:10px}.row-action{white-space:nowrap}.button.compact{padding:7px 10px;font-size:10px}.rank small{display:block;font-size:9px;font-weight:400;line-height:1.5;color:#85859a;min-width:112px}.back{display:inline-block;margin-top:17px;color:#684ed0;text-decoration:none;font-size:12px}.safety{margin-top:14px;color:#74768c;font-size:11px}@media(max-width:620px){body{padding:12px}.head{align-items:flex-start;flex-direction:column}.source-card{padding:12px}.head h1{font-size:19px}}
</style>
</head>
<body><main class="wrap">
<header class="head"><div class="brand"><span class="mark">♫</span><div><h1>رصد ترند آهنگ‌ها</h1><p>RSS فقط‌خواندنی · کنترل تکراری · بدون انتشار خودکار</p></div></div><div class="actions"><a class="button" href="<?php echo esc_url(add_query_arg('refresh', '1', $script_url)); ?>">تازه‌سازی منابع</a><a class="button secondary" href="<?php echo esc_url(rtrim(dirname($script_url), '/') . '/dashboard.php'); ?>">داشبورد</a></div></header>
<div class="notice"><strong>ترتیب فید، آمار بازدید نیست:</strong> این صفحه فقط متادیتای منابع معرفی‌شده را می‌خواند. عدد RSS جایگاه آهنگ در همان فید است؛ در JSON، رتبه‌ی صریحِ منبع هم تا وقتی تعریفش تأیید نشده آمار بازدید/پخش محسوب نمی‌شود. این ابزار چیزی منتشر یا دانلود نمی‌کند؛ فایل صوتی و تصویر فقط از مسیری استفاده شود که مجوزش را دارید.</div>
<?php if (!$sources) : ?>
    <section class="empty"><strong>هیچ منبع ترند معتبری فعال نیست.</strong><p>به‌طور پیش‌فرض RSSهای <code dir="ltr">https://musicdel.ir/feed/</code> و <code dir="ltr">https://musics-fa.com/feed/</code> فعال‌اند. اگر <code>AHANGBAN_TREND_SOURCES</code> را در wp-config.php تعریف کرده‌اید، ساختار آن را بررسی کنید؛ تنظیمات و فایل‌های قبلی جایگزین نمی‌شوند.</p><small>راهنما: bot/TREND-SOURCES-SETUP-FA.md</small></section>
<?php endif; ?>
<?php foreach ($source_results as $entry) : $source = $entry['source']; $result = $entry['result']; ?>
    <section class="source-card">
        <div class="source-head"><div><h2><?php echo bmts_h($source['label']); ?></h2><small><?php echo (int) count((array) ($result['items'] ?? [])); ?> نامزد در این فید</small></div><small><?php echo $source['format'] === 'json' ? 'API JSON' : 'RSS / Atom'; ?> · حداکثر <?php echo (int) $source['max_items']; ?> مورد</small></div>
        <?php if (!empty($result['error'])) : ?>
            <div class="source-error"><?php echo bmts_h($result['error']); ?></div>
        <?php elseif (empty($result['items'])) : ?>
            <div class="source-error">فید خوانده شد اما آیتم قابل نمایش نداشت.</div>
        <?php else : ?>
            <div class="table-wrap"><table><thead><tr><th>رتبه / ردیف</th><th>خواننده / آهنگ اصلی</th><th>ISRC / نسخه</th><th>وضعیت آرشیو</th><th>صفحه‌ی منبع</th><th>پست‌ساز</th></tr></thead><tbody>
            <?php foreach ($result['items'] as $item) : $duplicate = bmts_duplicate_status($item); $kind_class = 'tag--' . $duplicate['kind']; $rank_note = !empty($item['rank_provided']) ? 'رتبه‌ی گزارش‌شده؛ معیارش تأیید نشده' : ($source['format'] === 'rss' ? 'جایگاه فید؛ نه بازدید' : 'ردیف پاسخ؛ نه بازدید'); ?>
                <tr>
                    <td class="rank"><?php echo (int) $item['rank']; ?><small><?php echo bmts_h($rank_note); ?></small></td>
                    <td><strong><?php echo bmts_h($item['song'] !== '' ? $item['song'] : $item['title']); ?></strong><small><?php echo bmts_h($item['artist'] !== '' ? $item['artist'] : 'نام خواننده از فید خوانده نشد'); ?><?php echo $item['artist_en'] !== '' ? ' · ' . bmts_h($item['artist_en']) : ''; ?></small></td>
                    <td><?php echo $item['isrc'] !== '' ? '<code dir="ltr">' . bmts_h($item['isrc']) . '</code>' : '—'; ?><?php if ($item['version'] !== '') : ?><small><?php echo bmts_h($item['version']); ?></small><?php endif; ?></td>
                    <td><span class="tag <?php echo esc_attr($kind_class); ?>"><?php echo bmts_h($duplicate['label']); ?></span><?php if (!empty($duplicate['post_id'])) : ?><small><a class="row-link" href="<?php echo esc_url(get_edit_post_link((int) $duplicate['post_id'], '')); ?>" target="_blank" rel="noopener noreferrer">پست #<?php echo (int) $duplicate['post_id']; ?></a></small><?php endif; ?></td>
                    <td><?php if ($item['url'] !== '') : ?><a class="row-link" href="<?php echo esc_url($item['url']); ?>" target="_blank" rel="noopener noreferrer">باز کردن منبع ↗</a><?php else : ?>لینک مجاز/معتبر در فید نبود<?php endif; ?></td>
                    <td class="row-action"><a class="button secondary compact" href="<?php echo esc_url(bmts_postsaz_prefill_url($item, $source)); ?>" target="_blank" rel="noopener noreferrer">انتقال به پست‌ساز</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody></table></div>
            <div class="source-foot"><span>نتیجه با زمان ۱۵ دقیقه‌ای cache می‌شود.</span><span>هیچ پستی خودکار ساخته نمی‌شود.</span></div>
        <?php endif; ?>
    </section>
<?php endforeach; ?>
<p class="safety">وضعیت «تطبیق دقیقی پیدا نشد» به‌معنی تضمین تازه‌بودن نیست؛ آرشیو را ابتدا با ابزار شناسه‌ی آهنگ آماده کنید و نام/نسخه را دستی بازبینی کنید.</p>
<a class="back" href="<?php echo esc_url(rtrim(dirname($script_url), '/') . '/dashboard.php'); ?>">← بازگشت به داشبورد استودیو</a>
</main></body></html>
