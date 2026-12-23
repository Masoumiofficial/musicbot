<?php
/**
 * Find likely duplicate music posts and duplicate MP3 copies on the download host.
 * Open: /bot/duplicate-songs.php (Basic Auth protected).
 * WordPress posts are moved to Trash; download-host files are permanently removed
 * only after exact SHA-256 comparison with the unsuffixed sibling file.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
bm_require_auth('AhangBan Duplicate Songs');
require_once dirname(__DIR__) . '/wp-load.php';

$bm_functions_only = true;
require_once __DIR__ . '/script.php';

if (function_exists('nocache_headers')) {
    nocache_headers();
}
header('X-Robots-Tag: noindex, nofollow', true);
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');
header('Content-Type: text/html; charset=utf-8');

function bmdu_h($value) {
    return esc_html((string) $value);
}

function bmdu_normalize_text($value) {
    $value = is_scalar($value) ? (string) $value : '';
    $value = html_entity_decode(wp_strip_all_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $value = str_replace(["ي", "ى", "ك", "\xE2\x80\x8C", "\xE2\x80\x8D"], ["ی", "ی", "ک", '', ''], $value);
    if (function_exists('mb_strtolower')) {
        $value = mb_strtolower($value, 'UTF-8');
    } else {
        $value = strtolower($value);
    }
    $value = preg_replace('/[\p{Z}\s\p{P}\p{S}_]+/u', '', $value);
    return is_string($value) ? trim($value) : '';
}

function bmdu_duplicate_audio_basename($name) {
    $name = (string) $name;
    $extension = '(?:mp3|m4a|flac|ogg|wav|aac)';
    if (preg_match('/^(.*?)(?:\s*\(\s*2\s*\)|[\s._-]+2|2)(\.'.$extension.')$/iu', $name, $match)) {
        return trim((string) $match[1]) !== '' ? (string) $match[1] . (string) $match[2] : '';
    }
    if (preg_match('/^(.+\.'. $extension . ')[\s._-]?2$/iu', $name, $match)) {
        return (string) $match[1];
    }
    return '';
}

function bmdu_url_parts($url) {
    $url = trim(html_entity_decode((string) $url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if (!preg_match('#^https?://#i', $url)) {
        return null;
    }
    $parts = @parse_url($url);
    if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
        return null;
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
    if (!in_array($scheme, ['http', 'https'], true)) {
        return null;
    }
    $host = strtolower((string) $parts['host']);
    $host = preg_replace('/^www\\./i', '', $host);
    $port = isset($parts['port']) ? (int) $parts['port'] : 0;
    if (($port < 1 || $port > 65535) && isset($parts['port'])) {
        return null;
    }
    if (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)) {
        $port = 0;
    }
    $authority = $scheme . '://' . $host . ($port > 0 ? ':' . $port : '');
    $path = isset($parts['path']) ? rawurldecode((string) $parts['path']) : '/';
    $path = preg_replace('#/+#', '/', $path);
    if (!is_string($path) || $path === '') {
        $path = '/';
    }
    return ['authority' => $authority, 'host' => $host, 'path' => $path];
}
function bmdu_audio_key($url) {
    $parts = bmdu_url_parts($url);
    if (!$parts) {
        return '';
    }
    return $parts['authority'] . $parts['path'];
}

function bmdu_duplicate_audio_info($url) {
    $parts = bmdu_url_parts($url);
    if (!$parts) {
        return null;
    }
    $path = $parts['path'];
    $base = bmdu_duplicate_audio_basename(basename($path));
    if ($base === '') {
        // Also handle a suffix added after the extension, for example song.mp3-2.
        return null;
    }
    $dir = dirname($path);
    $base_path = ($dir === '/' ? '' : rtrim($dir, '/')) . '/' . $base;
    return [
        'duplicate_key' => $parts['authority'] . $path,
        'base_key' => $parts['authority'] . $base_path,
        'duplicate_path' => $path,
        'base_path' => $base_path,
    ];
}

function bmdu_audio_path_after_extension_info($url) {
    $parts = bmdu_url_parts($url);
    if (!$parts || preg_match('/\.(?:mp3|m4a|flac|ogg|wav|aac)$/iu', $parts['path'])) {
        return bmdu_duplicate_audio_info($url);
    }
    $path = $parts['path'];
    $name = basename($path);
    if (!preg_match('/^(.+\.(?:mp3|m4a|flac|ogg|wav|aac))[\s._-]?2$/iu', $name, $match)) {
        return null;
    }
    $base_path = (dirname($path) === '/' ? '' : rtrim(dirname($path), '/')) . '/' . (string) $match[1];
    return [
        'duplicate_key' => $parts['authority'] . $path,
        'base_key' => $parts['authority'] . $base_path,
        'duplicate_path' => $path,
        'base_path' => $base_path,
    ];
}

function bmdu_known_download_hosts() {
    // The removal endpoint is on the currently configured host; a legacy alias may serve different files.
    $origin = function_exists('bm_dl_origin') ? (string) bm_dl_origin() : (string) ($GLOBALS['urldlhost'] ?? '');
    $parts = bmdu_url_parts(rtrim($origin, '/') . '/');
    return $parts ? [$parts['authority']] : [];
}
function bmdu_download_relative_path($url) {
    $parts = bmdu_url_parts($url);
    if (!$parts) {
        return '';
    }
    $known = bmdu_known_download_hosts();
    if (!in_array($parts['authority'], $known, true)) {
        return '';
    }
    $path = ltrim($parts['path'], '/');
    if (substr($path, 0, 6) !== 'music/') {
        return '';
    }
    $segments = explode('/', $path);
    foreach ($segments as $segment) {
        if ($segment === '' || $segment === '.' || $segment === '..') {
            return '';
        }
    }
    return implode('/', $segments);
}

function bmdu_load_posts(&$truncated, &$scan_error) {
    global $wpdb;
    $scan_error = '';
    $limit = 30000;
    $statuses = ['publish', 'draft', 'pending', 'future', 'private'];
    $placeholders = implode(',', array_fill(0, count($statuses), '%s'));
    $sql = $wpdb->prepare(
        "SELECT ID, post_title, post_name, post_status, post_date
         FROM {$wpdb->posts}
         WHERE post_type = %s AND post_status IN ({$placeholders})
         ORDER BY ID ASC LIMIT %d",
        array_merge(['post'], $statuses, [$limit + 1])
    );
    $base_posts = (array) $wpdb->get_results($sql);
    if (!empty($wpdb->last_error)) {
        $scan_error = 'query';
        $truncated = true;
        return [];
    }
    $truncated = count($base_posts) > $limit;
    if ($truncated) {
        $base_posts = array_slice($base_posts, 0, $limit);
    }
    $posts = [];
    $ids = [];
    foreach ($base_posts as $row) {
        $id = (int) $row->ID;
        $ids[] = $id;
        $posts[$id] = [
            'id' => $id,
            'title' => (string) $row->post_title,
            'slug' => (string) $row->post_name,
            'status' => (string) $row->post_status,
            'date' => (string) $row->post_date,
            'meta' => [],
            'source_identity' => '',
            'audio' => [],
        ];
    }
    $meta_keys = ['music320', 'music128', 'online', '_bm_source_key', '_bm_source_url', 'artist', 'artist_en', 'song', 'song_en'];
    $meta_placeholders = implode(',', array_fill(0, count($meta_keys), '%s'));
    foreach (array_chunk($ids, 500) as $chunk) {
        if (!$chunk) {
            continue;
        }
        $id_placeholders = implode(',', array_fill(0, count($chunk), '%d'));
        $meta_sql = $wpdb->prepare(
            "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta}
             WHERE post_id IN ({$id_placeholders}) AND meta_key IN ({$meta_placeholders})",
            array_merge($chunk, $meta_keys)
        );
        $meta_rows = (array) $wpdb->get_results($meta_sql);
        if (!empty($wpdb->last_error)) {
            $scan_error = 'meta';
            $truncated = true;
            return $posts;
        }
        foreach ($meta_rows as $meta) {
            $id = (int) $meta->post_id;
            $key = (string) $meta->meta_key;
            if (!isset($posts[$id])) {
                continue;
            }
            $value = is_scalar($meta->meta_value) ? trim((string) $meta->meta_value) : '';
            if ($value !== '' && (!isset($posts[$id]['meta'][$key]) || $posts[$id]['meta'][$key] === '')) {
                $posts[$id]['meta'][$key] = $value;
            }
        }
    }
    foreach ($posts as &$post) {
        $saved_key = trim((string) ($post['meta']['_bm_source_key'] ?? ''));
        $source_url = trim((string) ($post['meta']['_bm_source_url'] ?? ''));
        if ($saved_key !== '') {
            $post['source_identity'] = $saved_key;
        } elseif ($source_url !== '' && function_exists('bm_source_identity')) {
            $post['source_identity'] = bm_source_identity($source_url);
        }
        foreach (['music320', 'music128', 'online'] as $key) {
            $url = trim((string) ($post['meta'][$key] ?? ''));
            if ($url === '') {
                continue;
            }
            $audio_key = bmdu_audio_key($url);
            if ($audio_key !== '') {
                $post['audio'][$audio_key] = ['url' => $url, 'key' => $audio_key, 'relative' => bmdu_download_relative_path($url)];
            }
        }
    }
    unset($post);
    return $posts;
}

function bmdu_same_song(array $left, array $right) {
    $left_song = bmdu_normalize_text($left['meta']['song'] ?? ($left['meta']['song_en'] ?? ''));
    $right_song = bmdu_normalize_text($right['meta']['song'] ?? ($right['meta']['song_en'] ?? ''));
    $left_artist = bmdu_normalize_text($left['meta']['artist'] ?? ($left['meta']['artist_en'] ?? ''));
    $right_artist = bmdu_normalize_text($right['meta']['artist'] ?? ($right['meta']['artist_en'] ?? ''));
    if ($left_song !== '' && $right_song !== '' && $left_song !== $right_song) {
        return false;
    }
    if ($left_artist !== '' && $right_artist !== '' && $left_artist !== $right_artist) {
        return false;
    }
    $same_song = $left_song !== '' && $right_song !== '' && $left_song === $right_song
        && ($left_artist === '' || $right_artist === '' || $left_artist === $right_artist);
    $left_title = bmdu_normalize_text($left['title'] ?? '');
    $right_title = bmdu_normalize_text($right['title'] ?? '');
    $same_title = $left_title !== '' && $left_title === $right_title
        && ($left_artist === '' || $right_artist === '' || $left_artist === $right_artist);
    return $same_song || $same_title;
}

function bmdu_post_has_marker(array $post) {
    if (preg_match('/-2$/u', (string) $post['slug'])) {
        return true;
    }
    foreach ((array) $post['audio'] as $audio) {
        if (bmdu_duplicate_audio_info((string) $audio['url']) || bmdu_audio_path_after_extension_info((string) $audio['url'])) {
            return true;
        }
    }
    return false;
}

function bmdu_host_file_map(array $host_scan) {
    $map = [];
    foreach ((array) ($host_scan['files'] ?? []) as $file) {
        if (is_array($file) && !empty($file['path'])) {
            $map[(string) $file['path']] = $file;
        }
    }
    return $map;
}

function bmdu_wordpress_report(array $posts, array $host_scan, $truncated) {
    $source_groups = [];
    $slug_groups = [];
    $audio_groups = [];
    $relative_audio_groups = [];
    $candidates = [];
    $host_files = bmdu_host_file_map($host_scan);
    foreach ($posts as $id => $post) {
        if (!empty($post['source_identity'])) {
            $source_groups[$post['source_identity']][] = (int) $id;
        }
        $slug_groups[(string) $post['slug']][] = (int) $id;
        foreach ((array) $post['audio'] as $audio) {
            $audio_groups[(string) $audio['key']][] = (int) $id;
            if (!empty($audio['relative'])) {
                $relative_audio_groups[(string) $audio['relative']][] = (int) $id;
            }
        }
        if (bmdu_post_has_marker($post)) {
            $candidates[(int) $id] = $post;
        }
    }
    $safe = [];
    $review = [];
    foreach ($candidates as $id => $candidate) {
        $partners = [];
        $source = (string) ($candidate['source_identity'] ?? '');
        if ($source !== '' && !empty($source_groups[$source])) {
            foreach ($source_groups[$source] as $peer_id) {
                if ($peer_id !== (int) $id && isset($posts[$peer_id]) && bmdu_same_song($candidate, $posts[$peer_id])) {
                    $partners[$peer_id] = 'شناسه‌ی منبع یکسان';
                }
            }
        }
        foreach ((array) $candidate['audio'] as $audio) {
            $info = bmdu_duplicate_audio_info((string) $audio['url']);
            if (!$info) {
                $info = bmdu_audio_path_after_extension_info((string) $audio['url']);
            }
            if (!$info) {
                continue;
            }
            $duplicate_relative = bmdu_download_relative_path((string) $audio['url']);
            $host_file = $duplicate_relative !== '' && isset($host_files[$duplicate_relative]) ? $host_files[$duplicate_relative] : null;
            $host_exact = is_array($host_file) && !empty($host_file['exact']);
            $base_relative = $host_exact ? (string) ($host_file['base_path'] ?? '') : '';
            $peer_ids = [];
            if (!empty($audio_groups[$info['base_key']])) {
                $peer_ids = array_merge($peer_ids, $audio_groups[$info['base_key']]);
            }
            if ($base_relative !== '' && !empty($relative_audio_groups[$base_relative])) {
                $peer_ids = array_merge($peer_ids, $relative_audio_groups[$base_relative]);
            }
            foreach (array_unique($peer_ids) as $peer_id) {
                if ($peer_id === (int) $id || !isset($posts[$peer_id]) || !bmdu_same_song($candidate, $posts[$peer_id])) {
                    continue;
                }
                // A suffixed URL is not enough by itself; require a matching base URL and
                // identical host bytes before treating it as a removable WordPress duplicate.
                if ($host_exact) {
                    $partners[$peer_id] = 'لینک پایه و فایل MP3 با SHA-256 یکسان';
                }
            }
        }
        $slug_base = preg_replace('/-2$/u', '', (string) $candidate['slug']);
        if ($slug_base !== (string) $candidate['slug'] && !empty($slug_groups[$slug_base])) {
            foreach ($slug_groups[$slug_base] as $peer_id) {
                if ($peer_id === (int) $id || !isset($posts[$peer_id])) {
                    continue;
                }
                $same_source = !empty($candidate['source_identity'])
                    && !empty($posts[$peer_id]['source_identity'])
                    && hash_equals((string) $candidate['source_identity'], (string) $posts[$peer_id]['source_identity']);
                $same_audio = false;
                foreach ((array) $candidate['audio'] as $audio_key => $audio) {
                    if (isset($posts[$peer_id]['audio'][$audio_key])) {
                        $same_audio = true;
                        break;
                    }
                }
                if (($same_source || $same_audio) && bmdu_same_song($candidate, $posts[$peer_id])) {
                    $partners[$peer_id] = $same_source ? 'نامک -2 و منبع یکسان' : 'نامک -2 و لینک صوتی یکسان';
                }
            }
        }
        if ($partners) {
            $partner_ids = array_keys($partners);
            usort($partner_ids, function ($a, $b) use ($posts, $id) {
                $a_unmarked = bmdu_post_has_marker($posts[$a]) ? 1 : 0;
                $b_unmarked = bmdu_post_has_marker($posts[$b]) ? 1 : 0;
                if ($a_unmarked !== $b_unmarked) {
                    return $a_unmarked - $b_unmarked;
                }
                return (int) $a - (int) $b;
            });
            $base_id = (int) $partner_ids[0];
            $row = [
                'duplicate_id' => (int) $id,
                'duplicate_title' => (string) $candidate['title'],
                'duplicate_slug' => (string) $candidate['slug'],
                'duplicate_status' => (string) $candidate['status'],
                'duplicate_url' => get_permalink((int) $id),
                'base_id' => $base_id,
                'base_title' => (string) $posts[$base_id]['title'],
                'base_slug' => (string) $posts[$base_id]['slug'],
                'base_url' => get_permalink($base_id),
                'reason' => (string) $partners[$base_id],
                'can_trash' => !$truncated,
            ];
            $safe[] = $row;
        } else {
            $review[] = [
                'id' => (int) $id,
                'title' => (string) $candidate['title'],
                'slug' => (string) $candidate['slug'],
                'status' => (string) $candidate['status'],
                'url' => get_permalink((int) $id),
            ];
        }
    }
    return ['safe' => $safe, 'review' => $review, 'post_count' => count($posts), 'truncated' => (bool) $truncated];
}

function bmdu_remote_request(array $payload, $timeout = 300) {
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'error' => 'cURL روی هاست سایت فعال نیست.', 'data' => null];
    }
    $origin = function_exists('bm_dl_origin') ? rtrim((string) bm_dl_origin(), '/') : '';
    $scheme = strtolower((string) parse_url($origin, PHP_URL_SCHEME));
    $host = (string) parse_url($origin, PHP_URL_HOST);
    if ($origin === '' || $host === '' || $scheme !== 'https') {
        return ['ok' => false, 'error' => 'هاست دانلود تنظیم نشده یا HTTPS ندارد؛ برای جلوگیری از ارسال رمز روی HTTP، درخواست متوقف شد.', 'data' => null];
    }
    $userpwd = function_exists('bm_auth_userpwd') ? (string) bm_auth_userpwd() : '';
    if ($userpwd === '' || strpos($userpwd, ':') === false) {
        return ['ok' => false, 'error' => 'اعتبار Basic Auth برای اتصال به هاست دانلود در دسترس نیست؛ با ورود معتبر دوباره صفحه را باز کنید.', 'data' => null];
    }
    $json = wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
        return ['ok' => false, 'error' => 'ساخت درخواست JSON ناموفق بود.', 'data' => null];
    }
    $endpoint_url = $origin . '/duplicate-audio.php';
    $ch = curl_init($endpoint_url);
    if (!curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $json,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 20,
        CURLOPT_TIMEOUT => max(30, (int) $timeout),
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
        CURLOPT_USERPWD => $userpwd,
        CURLOPT_USERAGENT => 'AhangBan-Duplicate-Audit/1.0',
        CURLOPT_HTTPHEADER => ['Content-Type: application/json; charset=utf-8', 'Accept: application/json'],
    ])) {
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch);
        }
        return ['ok' => false, 'error' => 'تنظیمات امن cURL اعمال نشد؛ اعتبارنامه ارسال نشد.', 'data' => null];
    }
    if (!function_exists('bm_source_pin_curl') || !bm_source_pin_curl($ch, $endpoint_url, true)) {
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch);
        }
        return ['ok' => false, 'error' => 'هاست دانلود عمومی HTTPS با DNS قابل pin نیست؛ درخواست و اعتبارنامه ارسال نشد.', 'data' => null];
    }
    $body = curl_exec($ch);
    $error = curl_error($ch);
    $errno = curl_errno($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    if (PHP_VERSION_ID < 80000) {
        curl_close($ch);
    }
    if ($body === false || $errno !== 0) {
        return ['ok' => false, 'error' => 'ارتباط با هاست دانلود برقرار نشد: ' . ($error !== '' ? $error : 'cURL ' . $errno), 'data' => null, 'status' => $status];
    }
    $data = json_decode((string) $body, true);
    if (!is_array($data)) {
        return ['ok' => false, 'error' => 'هاست دانلود پاسخ JSON معتبر نداد (HTTP ' . $status . ').', 'data' => null, 'status' => $status];
    }
    if ($status < 200 || $status >= 300 || empty($data['ok'])) {
        return ['ok' => false, 'error' => (string) ($data['error'] ?? ('پاسخ HTTP ' . $status)), 'data' => $data, 'status' => $status];
    }
    return ['ok' => true, 'error' => '', 'data' => $data, 'status' => $status];
}

function bmdu_remote_scan() {
    return bmdu_remote_request(['action' => 'scan', 'max_files' => 50000, 'max_results' => 300], 300);
}

function bmdu_host_file_size($bytes) {
    $bytes = max(0, (int) $bytes);
    if (function_exists('size_format')) {
        return size_format($bytes, 1);
    }
    return number_format_i18n($bytes) . ' بایت';
}

function bmdu_active_path_reference($relative, array $posts, $truncated, array $ignored_post_ids = []) {
    global $wpdb;
    if ($truncated) {
        return 'فهرست پست‌ها به سقف اسکن رسیده است؛ حذف فایل برای جلوگیری از قطع لینک متوقف شد.';
    }
    $ignored = array_fill_keys(array_map('intval', $ignored_post_ids), true);
    foreach ($posts as $post) {
        if (isset($ignored[(int) $post['id']])) {
            continue;
        }
        foreach ((array) $post['audio'] as $audio) {
            if ((string) ($audio['relative'] ?? '') === (string) $relative) {
                return 'پست فعال ID ' . (int) $post['id'] . ' (' . (string) $post['title'] . ') هنوز به فایل وصل است.';
            }
        }
    }
    $path_variants = array_unique([
        (string) $relative,
        rawurlencode((string) $relative),
        implode('/', array_map('rawurlencode', explode('/', (string) $relative))),
        implode('/', array_map('urlencode', explode('/', (string) $relative))),
    ]);
    $likes = [];
    foreach ($path_variants as $path_variant) {
        $likes[] = '%' . $wpdb->esc_like($path_variant) . '%';
    }
    $status_sql = "('publish','draft','pending','future','private','inherit')";
    $meta_conditions = implode(' OR ', array_fill(0, count($likes), 'm.meta_value LIKE %s'));
    $post_id = $wpdb->get_var($wpdb->prepare(
        "SELECT p.ID FROM {$wpdb->posts} p
         INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
         WHERE p.post_status IN {$status_sql} AND p.post_type <> 'revision'
           AND ({$meta_conditions})
         LIMIT 1",
        $likes
    ));
    if (!empty($wpdb->last_error)) {
        return 'بررسی پیوندهای فعال در متا با خطا روبه‌رو شد؛ فایل حذف نشد.';
    }
    if ($post_id) {
        return 'متای یک پست فعال ID ' . (int) $post_id . ' هنوز این مسیر را نگه داشته است.';
    }
    $content_conditions = [];
    $content_args = [];
    foreach ($likes as $like) {
        $content_conditions[] = 'post_content LIKE %s';
        $content_conditions[] = 'post_excerpt LIKE %s';
        $content_args[] = $like;
        $content_args[] = $like;
    }
    $content_id = $wpdb->get_var($wpdb->prepare(
        "SELECT ID FROM {$wpdb->posts}
         WHERE post_status IN {$status_sql} AND post_type <> 'revision'
           AND (" . implode(' OR ', $content_conditions) . ")
         LIMIT 1",
        $content_args
    ));
    if (!empty($wpdb->last_error)) {
        return 'بررسی پیوندهای فعال در محتوای پست‌ها با خطا روبه‌رو شد؛ فایل حذف نشد.';
    }
    if ($content_id) {
        return 'محتوای پست فعال ID ' . (int) $content_id . ' هنوز این مسیر را دارد.';
    }
    return '';
}

$bmdu_messages = [];
$bmdu_errors = [];
$bmdu_action = isset($_POST['bmdu_action']) && is_scalar($_POST['bmdu_action']) ? (string) wp_unslash($_POST['bmdu_action']) : '';
$bmdu_scan_requested = $bmdu_action === 'scan';
$bmdu_post_truncated = false;
$bmdu_post_scan_error = '';
$bmdu_posts = [];
$bmdu_report = ['safe' => [], 'review' => [], 'post_count' => 0, 'truncated' => false];
$bmdu_remote = null;
$bmdu_host_scan = ['ok' => false, 'files' => []];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $nonce = isset($_POST['bmdu_nonce']) && is_scalar($_POST['bmdu_nonce']) ? (string) wp_unslash($_POST['bmdu_nonce']) : '';
    if (!wp_verify_nonce($nonce, 'bmdu_duplicate_songs')) {
        $bmdu_errors[] = 'فرم منقضی یا نامعتبر است؛ صفحه را تازه کنید و دوباره تلاش کنید.';
        status_header(403);
    } elseif ($bmdu_action === 'scan') {
        $bmdu_posts = bmdu_load_posts($bmdu_post_truncated, $bmdu_post_scan_error);
        $bmdu_remote = bmdu_remote_scan();
        if (!empty($bmdu_remote['ok'])) {
            $bmdu_host_scan = $bmdu_remote['data'];
        } else {
            $bmdu_errors[] = 'اسکن وردپرس انجام شد، اما هاست دانلود پاسخ نداد: ' . (string) ($bmdu_remote['error'] ?? 'خطای نامشخص');
        }
        $bmdu_report = bmdu_wordpress_report($bmdu_posts, $bmdu_host_scan, $bmdu_post_truncated);
    } elseif ($bmdu_action === 'cleanup') {
        $confirm = isset($_POST['bmdu_confirm']) && is_scalar($_POST['bmdu_confirm']) ? trim((string) wp_unslash($_POST['bmdu_confirm'])) : '';
        if ($confirm !== 'حذف') {
            $bmdu_errors[] = 'برای تأیید، دقیقاً عبارت «حذف» را وارد کنید؛ هیچ تغییری اعمال نشد.';
        } else {
            $bmdu_posts = bmdu_load_posts($bmdu_post_truncated, $bmdu_post_scan_error);
            $bmdu_remote = bmdu_remote_scan();
            if (!empty($bmdu_remote['ok'])) {
                $bmdu_host_scan = $bmdu_remote['data'];
            } else {
                $bmdu_errors[] = 'اسکن هاست دانلود برای تأیید فایل‌ها ناموفق بود: ' . (string) ($bmdu_remote['error'] ?? 'خطای نامشخص');
            }
            $bmdu_report = bmdu_wordpress_report($bmdu_posts, $bmdu_host_scan, $bmdu_post_truncated);
            $safe_posts = [];
            foreach ((array) $bmdu_report['safe'] as $row) {
                if (!empty($row['can_trash'])) {
                    $safe_posts[(int) $row['duplicate_id']] = $row;
                }
            }
            $requested_posts = isset($_POST['post_ids']) && is_array($_POST['post_ids']) ? (array) wp_unslash($_POST['post_ids']) : [];
            $selected_post_ids = [];
            foreach ($requested_posts as $raw_id) {
                $id = is_scalar($raw_id) ? (int) $raw_id : 0;
                if ($id > 0 && isset($safe_posts[$id])) {
                    $selected_post_ids[$id] = $id;
                }
            }
            $trashed_ids = [];
            if ($requested_posts && $bmdu_post_truncated) {
                $bmdu_errors[] = $bmdu_post_scan_error !== ''
                    ? 'خواندن کامل پست‌ها/متا ناموفق بود؛ انتقال پست به زباله‌دان برای جلوگیری از تصمیم ناقص متوقف شد.'
                    : 'تعداد پست‌ها از سقف ۳۰٬۰۰۰ عبور کرده؛ انتقال پست به زباله‌دان برای جلوگیری از تصمیم ناقص متوقف شد.';
            } else {
                foreach ($selected_post_ids as $id) {
                    $result = wp_trash_post((int) $id);
                    if ($result) {
                        $trashed_ids[] = (int) $id;
                        $bmdu_messages[] = 'پست وردپرس ID ' . (int) $id . ' به زباله‌دان منتقل شد (قابل‌بازگردانی).';
                    } else {
                        $bmdu_errors[] = 'انتقال پست ID ' . (int) $id . ' به زباله‌دان ناموفق بود.';
                    }
                }
            }

            $selected_host_indexes = isset($_POST['host_selected']) && is_array($_POST['host_selected']) ? (array) wp_unslash($_POST['host_selected']) : [];
            $submitted_host_files = isset($_POST['host_files']) && is_array($_POST['host_files']) ? (array) wp_unslash($_POST['host_files']) : [];
            $host_by_path = bmdu_host_file_map($bmdu_host_scan);
            $files_to_delete = [];
            foreach ($selected_host_indexes as $raw_index => $selected) {
                if (!is_scalar($selected) || (string) $selected !== '1') {
                    continue;
                }
                $index = (int) $raw_index;
                $submitted = isset($submitted_host_files[$index]) && is_array($submitted_host_files[$index]) ? $submitted_host_files[$index] : [];
                $path = isset($submitted['path']) && is_scalar($submitted['path']) ? (string) $submitted['path'] : '';
                $sha = isset($submitted['sha256']) && is_scalar($submitted['sha256']) ? strtolower((string) $submitted['sha256']) : '';
                $base_sha = isset($submitted['base_sha256']) && is_scalar($submitted['base_sha256']) ? strtolower((string) $submitted['base_sha256']) : '';
                $current = isset($host_by_path[$path]) ? $host_by_path[$path] : null;
                if (!$current || empty($current['exact']) || !preg_match('/^[a-f0-9]{64}$/', $sha) || !preg_match('/^[a-f0-9]{64}$/', $base_sha)
                    || !hash_equals((string) ($current['sha256'] ?? ''), $sha) || !hash_equals((string) ($current['base_sha256'] ?? ''), $base_sha)) {
                    $bmdu_errors[] = 'فایل انتخابی دیگر یکسان و امن تأیید نشد؛ از گزارش تازه انتخاب کنید.';
                    continue;
                }
                $reference = bmdu_active_path_reference($path, $bmdu_posts, $bmdu_post_truncated, $trashed_ids);
                if ($reference !== '') {
                    $bmdu_errors[] = 'فایل ' . $path . ' حذف نشد: ' . $reference;
                    continue;
                }
                $files_to_delete[] = ['path' => $path, 'sha256' => $sha, 'base_sha256' => $base_sha];
            }
            if ($selected_host_indexes && $bmdu_post_truncated) {
                $files_to_delete = [];
                $bmdu_errors[] = 'فهرست پست‌ها ناقص است؛ حذف هیچ فایلی از هاست دانلود مجاز نیست.';
            }
            if (count($files_to_delete) > 50) {
                $files_to_delete = [];
                $bmdu_errors[] = 'در هر نوبت حداکثر ۵۰ فایل از هاست دانلود حذف می‌شود؛ لطفاً حداکثر ۵۰ مورد را انتخاب و دوباره اسکن کنید.';
            }
            if ($files_to_delete) {
                $delete_result = bmdu_remote_request([
                    'action' => 'delete',
                    'confirm' => 'DELETE_DUPLICATE_AUDIO',
                    'files' => $files_to_delete,
                ], 180);
                if (!empty($delete_result['ok'])) {
                    foreach ((array) ($delete_result['data']['results'] ?? []) as $result) {
                        if (!empty($result['ok'])) {
                            $bmdu_messages[] = 'فایل تکراری ' . (string) ($result['path'] ?? '') . ' از هاست دانلود حذف شد؛ نسخه‌ی اصلی باقی ماند.';
                        } else {
                            $bmdu_errors[] = 'حذف فایل ' . (string) ($result['path'] ?? '') . ' ناموفق بود: ' . (string) ($result['error'] ?? 'خطای نامشخص');
                        }
                    }
                } else {
                    $bmdu_errors[] = 'حذف فایل از هاست دانلود انجام نشد: ' . (string) ($delete_result['error'] ?? 'خطای نامشخص');
                }
            }
            if (!$selected_post_ids && !$selected_host_indexes) {
                $bmdu_errors[] = 'هیچ پست یا فایل تکراری انتخاب نشده است.';
            }
        }
        // The results above were revalidated for this action. A fresh scan is required before another change.
        $bmdu_scan_requested = false;
    }
}

?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>شناسایی آهنگ‌های تکراری</title>
<style>
:root{color-scheme:light;--ink:#182334;--muted:#64748b;--line:#dce4ee;--blue:#155f9a;--red:#b42318;--green:#087443}*{box-sizing:border-box}body{font-family:Tahoma,Arial,sans-serif;background:#f3f6fa;color:var(--ink);margin:0;padding:24px;line-height:1.9}main{max-width:1280px;margin:0 auto;background:#fff;border:1px solid var(--line);border-radius:16px;padding:24px;box-shadow:0 12px 35px #17324d12}h1{font-size:23px;margin:0 0 8px}.intro{color:var(--muted);margin:0 0 16px}.note{background:#edf6ff;border:1px solid #c8def5;border-radius:10px;padding:14px;margin:14px 0}.warn{background:#fff8e7;border:1px solid #f2d38b;border-radius:9px;padding:11px;margin:10px 0}.good{background:#ecfdf3;border:1px solid #a7e0bb;padding:10px;border-radius:8px;margin:8px 0}.bad{background:#fff1f0;border:1px solid #f3b2ad;padding:10px;border-radius:8px;margin:8px 0}.actions{display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin:18px 0}.btn{display:inline-block;border:0;border-radius:8px;padding:11px 17px;color:#fff;background:var(--blue);font-weight:bold;cursor:pointer;text-decoration:none}.btn-danger{background:#a32723}.btn:hover{filter:brightness(.94)}input[type=text]{padding:10px;border:1px solid #bdc8d6;border-radius:7px;min-width:150px}table{width:100%;border-collapse:collapse;margin:15px 0 28px}th,td{border-bottom:1px solid #e7ebf1;padding:9px;text-align:right;vertical-align:top}th{background:#f7f9fc;white-space:nowrap}code{direction:ltr;unicode-bidi:embed;background:#eef1f5;padding:2px 5px;border-radius:4px;overflow-wrap:anywhere}.table-wrap{overflow-x:auto}.section-title{margin:24px 0 4px;font-size:18px}.muted,small{color:var(--muted)}.count{font-weight:bold;color:var(--blue)}.inline{display:inline}.danger-text{color:var(--red);font-weight:bold}.good-text{color:var(--green);font-weight:bold}.empty{padding:14px;background:#f8fafc;border-radius:8px}.confirm-row{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin:16px 0}.check{text-align:center}.check label{display:inline-flex;align-items:center;justify-content:center;gap:6px;cursor:pointer;white-space:nowrap;font-weight:400}.check input[type=checkbox]{accent-color:var(--blue);vertical-align:middle}.check input[type=checkbox]:disabled{cursor:not-allowed}.url{max-width:300px;overflow-wrap:anywhere}.guide{font-size:13px;color:var(--muted)}.bulk-select{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin:14px 0}.btn:disabled{opacity:.55;cursor:not-allowed}
</style>
</head>
<body>
<main>
<h1>شناسایی و پاک‌سازی آهنگ‌های تکراری</h1>
<p class="intro">این ابزار هم پست‌های وردپرس را بررسی می‌کند و هم فایل‌های MP3 زیر پوشه‌ی <code>music/</code> هاست دانلود را.</p>
<div class="note"><strong>معیار ایمنی:</strong> پسوند <code>2</code> یا <code>-2</code> به‌تنهایی برای حذف کافی نیست. ابزار برای فایل هاست، فایل پایه و فایل مشکوک را با SHA-256 مقایسه می‌کند و فقط نسخه‌های دقیقاً یکسان را قابل‌حذف می‌داند. پست وردپرس فقط وقتی پیشنهاد حذف می‌شود که منبع یا لینک/محتوای صوتی با پست اصلی تأیید شود. پست انتخابی به زباله‌دان (قابل‌بازگردانی) می‌رود؛ حذف فایل هاست دائمی است.</div>
<div class="warn"><strong>پیش از اجرا از پایگاه داده و هاست دانلود پشتیبان بگیرید.</strong> فایل اصلی بدون پسوند «2» نگه داشته می‌شود. فایل هاست تا وقتی پست فعال یا محتوای دیگری به آن لینک دارد حذف نمی‌شود.</div>
<?php foreach ($bmdu_messages as $message) : ?><div class="good"><?php echo bmdu_h($message); ?></div><?php endforeach; ?>
<?php foreach ($bmdu_errors as $error) : ?><div class="bad"><?php echo bmdu_h($error); ?></div><?php endforeach; ?>
<form method="post" class="actions">
<?php wp_nonce_field('bmdu_duplicate_songs', 'bmdu_nonce'); ?>
<input type="hidden" name="bmdu_action" value="scan">
<button class="btn" type="submit">اسکن وردپرس و هاست دانلود</button>
<span class="guide">اسکن فقط‌خواندنی است؛ هیچ پست یا فایلی تغییر نمی‌کند.</span>
</form>
<?php if ($bmdu_scan_requested) : ?>
  <?php if ($bmdu_post_scan_error !== '') : ?><div class="warn">خواندن فهرست پست‌ها/متا از وردپرس ناموفق بود؛ برای ایمنی، حذف پست و فایل غیرفعال است.</div><?php elseif ($bmdu_post_truncated) : ?><div class="warn">تعداد پست‌ها از سقف ۳۰٬۰۰۰ بیشتر است. گزارش محدود است و برای ایمنی، حذف پست یا فایل از این صفحه غیرفعال می‌شود.</div><?php endif; ?>
  <?php if (!empty($bmdu_remote['ok']) && (!empty($bmdu_host_scan['truncated']) || !empty($bmdu_host_scan['files_truncated']))) : ?><div class="warn">اسکن هاست دانلود محدود شده است؛ ممکن است بعضی فایل‌های تکراری در فهرست نباشند.</div><?php endif; ?>
  <p>پست‌های بررسی‌شده: <span class="count"><?php echo number_format_i18n((int) $bmdu_report['post_count']); ?></span> — پست‌های تکراری با تطبیق مطمئن: <span class="count"><?php echo number_format_i18n(count($bmdu_report['safe'])); ?></span> — فایل‌های MP3 دقیقاً یکسان: <span class="count"><?php echo number_format_i18n(count(array_filter((array) ($bmdu_host_scan['files'] ?? []), function ($file) { return !empty($file['exact']); }))); ?></span></p>
  <?php if (!empty($bmdu_report['safe']) || !empty($bmdu_report['review']) || (!empty($bmdu_remote['ok']) && !empty($bmdu_host_scan['files']))) : ?>
  <form method="post" onsubmit="return confirm('فقط مواردی که خودتان تیک زده‌اید پردازش شوند؟ پست‌ها به زباله‌دان می‌روند و حذف فایل هاست دائمی است.');">
    <?php wp_nonce_field('bmdu_duplicate_songs', 'bmdu_nonce'); ?>
    <input type="hidden" name="bmdu_action" value="cleanup">
    <div class="bulk-select">
      <button class="btn" type="button" id="bmdu_select_all_eligible">انتخاب همه‌ی موارد مجاز</button>
      <span class="guide">همه‌ی پست‌های قابل‌حذف و حداکثر ۵۰ فایل تکراریِ دقیقاً یکسان برای این نوبت تیک می‌خورند؛ بعد از انتخاب می‌توانید هر مورد را جداگانه لغو کنید.</span>
    </div>
    <?php if (!empty($bmdu_report['safe'])) : ?>
      <h2 class="section-title">پست‌های تکراری تأییدشده در وردپرس</h2>
      <p class="guide">فقط پست تکراری انتخاب می‌شود؛ پست پایه نگه داشته می‌شود. پست‌های مبهم پایین‌تر فقط برای بررسی‌اند و قابل حذف نیستند.</p>
      <div class="table-wrap"><table data-selectable>
      <thead><tr><th class="check"><label for="bmdu_select_all_posts"><input id="bmdu_select_all_posts" type="checkbox" data-select-all> انتخاب همه‌ی موارد مجاز</label></th><th>پست تکراری</th><th>پست پایه که می‌ماند</th><th>تطبیق</th><th>وضعیت</th></tr></thead><tbody>
      <?php foreach ($bmdu_report['safe'] as $row) : ?>
      <tr>
        <td class="check"><input type="checkbox" data-select-item name="post_ids[]" value="<?php echo (int) $row['duplicate_id']; ?>" <?php disabled(empty($row['can_trash'])); ?>></td>
        <td><strong>ID <?php echo (int) $row['duplicate_id']; ?> — <?php echo bmdu_h($row['duplicate_title']); ?></strong><br><small><code><?php echo bmdu_h($row['duplicate_slug']); ?></code> · <?php echo bmdu_h($row['duplicate_status']); ?></small><br><a href="<?php echo esc_url($row['duplicate_url']); ?>" target="_blank" rel="noopener">بازکردن پست ↗</a></td>
        <td>ID <?php echo (int) $row['base_id']; ?> — <?php echo bmdu_h($row['base_title']); ?><br><small><code><?php echo bmdu_h($row['base_slug']); ?></code></small><br><a href="<?php echo esc_url($row['base_url']); ?>" target="_blank" rel="noopener">بازکردن پست اصلی ↗</a></td>
        <td><?php echo bmdu_h($row['reason']); ?></td><td><?php echo empty($row['can_trash']) ? '<span class="danger-text">اسکن ناقص؛ حذف غیرفعال</span>' : '<span class="good-text">قابل انتقال به زباله‌دان</span>'; ?></td>
      </tr>
      <?php endforeach; ?>
      </tbody></table></div>
    <?php else : ?><h2 class="section-title">پست تکراری مطمئن در وردپرس پیدا نشد.</h2><?php endif; ?>
    <?php if (!empty($bmdu_remote['ok']) && !empty($bmdu_host_scan['files'])) : ?>
      <h2 class="section-title">فایل‌های دارای پسوند 2 در هاست دانلود</h2>
      <p class="guide">نام‌هایی مثل <code>song2.mp3</code>، <code>song-2.mp3</code>، <code>song (2).mp3</code> و <code>song.mp3-2</code> بررسی می‌شوند. تیک حذف فقط برای جفت‌هایی فعال است که اندازه و SHA-256 آن‌ها دقیقاً برابر باشد. در هر نوبت حداکثر ۵۰ فایل حذف می‌شود.</p>
      <div class="table-wrap"><table data-selectable>
      <thead><tr><th class="check"><label for="bmdu_select_all_host"><input id="bmdu_select_all_host" type="checkbox" data-select-all> انتخاب تا ۵۰ فایل</label></th><th>فایل مشکوک</th><th>فایل پایه</th><th>اندازه</th><th>نتیجه‌ی مقایسه</th></tr></thead><tbody>
      <?php foreach ((array) $bmdu_host_scan['files'] as $index => $file) : ?>
      <tr>
        <td class="check">
          <?php if (!empty($file['exact']) && !$bmdu_post_truncated && !empty($file['sha256']) && !empty($file['base_sha256'])) : ?>
            <input type="checkbox" data-select-item name="host_selected[<?php echo (int) $index; ?>]" value="1">
            <input type="hidden" name="host_files[<?php echo (int) $index; ?>][path]" value="<?php echo esc_attr((string) $file['path']); ?>">
            <input type="hidden" name="host_files[<?php echo (int) $index; ?>][sha256]" value="<?php echo esc_attr((string) $file['sha256']); ?>">
            <input type="hidden" name="host_files[<?php echo (int) $index; ?>][base_sha256]" value="<?php echo esc_attr((string) $file['base_sha256']); ?>">
          <?php else : ?><span class="muted">—</span><?php endif; ?>
        </td>
        <td><code><?php echo bmdu_h($file['path'] ?? ''); ?></code></td>
        <td><code><?php echo bmdu_h($file['base_path'] ?? ''); ?></code></td>
        <td><?php echo bmdu_h(bmdu_host_file_size($file['size'] ?? 0)); ?></td>
        <td><?php if (!empty($file['exact'])) : ?><span class="good-text">هم‌اندازه و SHA-256 یکسان</span><?php elseif (empty($file['base_exists'])) : ?><span class="muted">فایل پایه پیدا نشد؛ حذف غیرفعال</span><?php else : ?><span class="danger-text">محتوا متفاوت است؛ حذف غیرفعال</span><?php endif; ?></td>
      </tr>
      <?php endforeach; ?>
      </tbody></table></div>
    <?php elseif (empty($bmdu_remote['ok'])) : ?><div class="warn">فهرست فایل‌های هاست دانلود در دسترس نیست؛ بخش حذف فایل تا نصب <code>hostdl/duplicate-audio.php</code> و اتصال HTTPS غیرفعال است.</div><?php else : ?><h2 class="section-title">فایل مشکوک به پسوند 2 در هاست دانلود پیدا نشد.</h2><?php endif; ?>
    <?php if (!empty($bmdu_report['review'])) : ?>
      <h2 class="section-title">موارد نیازمند بررسی دستی</h2>
      <p class="guide">وجود <code>-2</code> در نامک پست به‌تنهایی اثبات تکراری‌بودن نیست؛ برای همین این موارد قابل حذف نیستند.</p>
      <div class="table-wrap"><table><thead><tr><th>ID</th><th>عنوان</th><th>نامک</th><th>وضعیت</th><th>لینک</th></tr></thead><tbody>
      <?php foreach ($bmdu_report['review'] as $row) : ?><tr><td><?php echo (int) $row['id']; ?></td><td><?php echo bmdu_h($row['title']); ?></td><td><code><?php echo bmdu_h($row['slug']); ?></code></td><td><?php echo bmdu_h($row['status']); ?></td><td><a href="<?php echo esc_url($row['url']); ?>" target="_blank" rel="noopener">بازکردن ↗</a></td></tr><?php endforeach; ?>
      </tbody></table></div>
    <?php endif; ?>
    <div class="confirm-row"><label for="bmdu_confirm">برای اجرای انتخاب‌ها، عبارت <code>حذف</code> را دقیق وارد کنید:</label><input id="bmdu_confirm" type="text" name="bmdu_confirm" autocomplete="off" required><button class="btn btn-danger" type="submit">اجرای موارد انتخاب‌شده</button></div>
  </form>
  <?php else : ?><div class="empty">پستی یا فایلی برای گزارش پیدا نشد. اگر هاست دانلود پاسخ نداده، پس از نصب endpoint دوباره اسکن کنید.</div><?php endif; ?>
<?php endif; ?>
<p class="guide">نکته: اگر پستی را به زباله‌دان بردید، از «نوشته‌ها ← زباله‌دان» امکان بازگردانی دارید. فایل حذف‌شده از هاست دانلود قابل‌بازگردانی از این ابزار نیست؛ فقط وقتی نسخه‌ی پایه دقیقاً همان بایت‌ها را دارد و لینک فعالی باقی نمانده حذف می‌شود. پس از استقرار، برای دسترسی سریع از داشبورد ربات هم لینک ابزار اضافه شده است.</p>
</main>
<script>
(function () {
    var groups = [];
    var selectAllEligible = document.getElementById('bmdu_select_all_eligible');
    document.querySelectorAll('table[data-selectable]').forEach(function (table) {
        var master = table.querySelector('[data-select-all]');
        var items = Array.prototype.slice.call(table.querySelectorAll('[data-select-item]:not(:disabled)'));
        if (!master) return;
        var isHostFiles = items.length > 0 && items[0].name.indexOf('host_selected[') === 0;
        var updateMaster = function () {
            var selected = items.filter(function (item) { return item.checked; }).length;
            master.checked = items.length > 0 && selected === items.length;
            master.indeterminate = selected > 0 && selected < items.length;
            master.disabled = items.length === 0;
        };
        master.addEventListener('change', function () {
            var remaining = 50;
            items.forEach(function (item) {
                item.checked = master.checked && (!isHostFiles || remaining > 0);
                if (master.checked && isHostFiles && remaining > 0) remaining--;
            });
            updateMaster();
        });
        items.forEach(function (item) { item.addEventListener('change', updateMaster); });
        groups.push({items: items, isHostFiles: isHostFiles, updateMaster: updateMaster});
        updateMaster();
    });
    if (selectAllEligible) {
        var eligibleCount = groups.reduce(function (total, group) { return total + group.items.length; }, 0);
        selectAllEligible.disabled = eligibleCount === 0;
        selectAllEligible.addEventListener('click', function () {
            var remainingHostFiles = 50;
            groups.forEach(function (group) {
                group.items.forEach(function (item) {
                    if (group.isHostFiles) {
                        item.checked = remainingHostFiles > 0;
                        if (remainingHostFiles > 0) remainingHostFiles--;
                    } else {
                        item.checked = true;
                    }
                });
                group.updateMaster();
            });
        });
    }
})();
</script>
</body>
</html>
