<?php
/**
 * بازگردانی امن کاور پست‌های منتشرشده‌ای که تصویر شاخص ندارند.
 *
 * آدرس: /bot/cover-repair.php
 * پست را از لینک مبدأ ذخیره‌شده در _bm_source_url یا wp_subcheck می‌خواند، کاور را فقط پیش‌نمایش می‌دهد
 * و پس از انتخاب مجدد و تأیید، همان تصویر را با مسیر معمول ربات (واترمارک/WebP/اندازه‌ها) به وردپرس می‌فرستد.
 * فقط پست‌های منتشرشده و بدون تصویر شاخص؛ پیش‌نمایش و ثبت دسته‌های حداکثر ۲۰تایی. هیچ کاور موجودی جایگزین نمی‌شود.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
bm_require_auth('بازگردانی کاور پست‌ها');
require_once dirname(__DIR__) . '/wp-load.php';

$bm_functions_only = true;
require_once __DIR__ . '/script.php'; // bm_source_read + bm_upload_featured_image_from_url؛ بدون اجرای ربات/ساخت پست

@set_time_limit(180);
if (function_exists('nocache_headers')) {
    nocache_headers();
}
header('X-Robots-Tag: noindex, nofollow', true);
header('Content-Type: text/html; charset=utf-8');

$subcheck_table = isset($subcheck_table) ? (string) $subcheck_table : 'wp_subcheck';

/** فقط صفحه‌ی پست MyBia2Music با شناسه‌ی عددی پذیرفته می‌شود. */
function bmcr_valid_source_post_url($url) {
    $url   = trim((string) $url);
    $parts = parse_url($url);
    $host  = strtolower((string) ($parts['host'] ?? ''));
    $path  = (string) ($parts['path'] ?? '');
    return in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
        && in_array($host, ['mybia2music.com', 'www.mybia2music.com'], true)
        && preg_match('#^/\d{4,}/[^/?\#]+/?$#', $path);
}

/** تصویر فقط از دامنه‌ی خود MyBia (یا زیر دامنه‌های آن) و با پسوند تصویری مجاز پذیرفته می‌شود. */
function bmcr_valid_cover_url($url) {
    $url   = trim((string) $url);
    $parts = parse_url($url);
    $host  = strtolower((string) ($parts['host'] ?? ''));
    $path  = (string) ($parts['path'] ?? '');
    $host_ok = $host === 'mybia2music.com'
        || $host === 'www.mybia2music.com'
        || (strlen($host) > strlen('.mybia2music.com') && substr($host, -strlen('.mybia2music.com')) === '.mybia2music.com');
    $extension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
    return in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
        && $host_ok
        && empty($parts['user'])
        && empty($parts['pass'])
        && empty($parts['port'])
        && in_array($extension, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)
        && strlen($url) <= 2000;
}

/** لینک قدیمی ارسال خودکار را از wp_subcheck پیدا می‌کند؛ خروجی [post_id => url]. */
function bmcr_legacy_source_map(array $post_ids) {
    global $wpdb, $subcheck_table;
    $table = (string) $subcheck_table;
    if (!$post_ids || !preg_match('/^[A-Za-z0-9_]+$/', $table)) {
        return [];
    }
    $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
    if ($exists !== $table) {
        return [];
    }
    $columns = (array) $wpdb->get_col("SHOW COLUMNS FROM `{$table}`", 0);
    if (!in_array('post_id', $columns, true) || !in_array('url', $columns, true)) {
        return [];
    }
    $order = in_array('id', $columns, true) ? ' ORDER BY id DESC' : ' ORDER BY post_id ASC';
    $map = [];
    foreach (array_chunk(array_map('intval', $post_ids), 250) as $chunk) {
        if (!$chunk) {
            continue;
        }
        $holders = implode(',', array_fill(0, count($chunk), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT post_id, url FROM `{$table}` WHERE post_id IN ({$holders}){$order}",
            $chunk
        ));
        foreach ((array) $rows as $row) {
            $id = (int) $row->post_id;
            if ($id > 0 && !isset($map[$id])) {
                $map[$id] = trim((string) $row->url);
            }
        }
    }
    return $map;
}

/**
 * فهرست پست‌های منتشرشده بدون شناسه‌ی تصویر شاخص و با لینک مبدأ قابل اعتماد.
 * خروجی: ['items' => [...], 'missing' => تعداد کل بدون تصویر، 'no_source' => فاقد منبع معتبر، 'error' => ...].
 */
function bmcr_missing_posts() {
    global $wpdb;
    $out = ['items' => [], 'missing' => 0, 'no_source' => 0, 'error' => ''];
    $posts = (array) $wpdb->get_results(
        "SELECT p.ID, p.post_title, p.post_name, p.post_date
         FROM {$wpdb->posts} AS p
         WHERE p.post_type = 'post'
           AND p.post_status = 'publish'
           AND NOT EXISTS (
               SELECT 1 FROM {$wpdb->postmeta} AS thumb
               WHERE thumb.post_id = p.ID
                 AND thumb.meta_key = '_thumbnail_id'
                 AND CAST(thumb.meta_value AS UNSIGNED) > 0
           )
         ORDER BY p.ID DESC"
    );
    if (!empty($wpdb->last_error)) {
        $out['error'] = 'خواندن پست‌ها از وردپرس ناموفق بود: ' . $wpdb->last_error;
        return $out;
    }
    $out['missing'] = count($posts);
    if (!$posts) {
        return $out;
    }
    $ids = array_map(function ($post) { return (int) $post->ID; }, $posts);
    if (function_exists('update_meta_cache')) {
        update_meta_cache('post', $ids);
    }
    $legacy = bmcr_legacy_source_map($ids);
    foreach ($posts as $post) {
        $post_id = (int) $post->ID;
        $source  = trim((string) get_post_meta($post_id, '_bm_source_url', true));
        $via     = '_bm_source_url';
        if (!bmcr_valid_source_post_url($source) && isset($legacy[$post_id])) {
            $source = (string) $legacy[$post_id];
            $via    = 'wp_subcheck';
        }
        if (!bmcr_valid_source_post_url($source)) {
            $out['no_source']++;
            continue;
        }
        $post->bmcr_source_url = $source;
        $post->bmcr_source_via = $via;
        $out['items'][] = $post;
    }
    return $out;
}

function bmcr_h($value) {
    return esc_html((string) $value);
}

/** شناسه‌های معتبر و یکتا؛ انتخاب هر درخواست تا ۵۰ مورد (یک صفحه) محدود می‌شود. */
function bmcr_normalize_post_ids($values, $limit = 50) {
    $out = [];
    $seen = [];
    foreach ((array) $values as $value) {
        if (!is_scalar($value)) {
            continue;
        }
        $id = (int) $value;
        if ($id < 1 || isset($seen[$id])) {
            continue;
        }
        $seen[$id] = true;
        $out[] = $id;
        if (count($out) >= max(1, (int) $limit)) {
            break;
        }
    }
    return $out;
}

/** یک درخواست کوتاه؛ شناسه‌های باقی‌مانده برای درخواست بعدی نگه داشته می‌شوند. */
function bmcr_split_post_batch(array $ids, $batch_size = 20) {
    $batch_size = max(1, (int) $batch_size);
    return [array_slice($ids, 0, $batch_size), array_slice($ids, $batch_size)];
}

/** HMAC برای اینکه URL تصویر/منبعِ دیده‌شده در پیش‌نمایش در فرم دستکاری نشود. */
function bmcr_preview_signature($post_id, $source_url, $image_url, $title_hash, $issued_at) {
    $payload = implode("\n", [(int) $post_id, (string) $source_url, (string) $image_url, (string) $title_hash, (int) $issued_at]);
    return hash_hmac('sha256', $payload, wp_salt('auth'));
}

/** آدرس نمایشی کاور؛ برای پیش‌نمایش https امتحان می‌شود، URL اصلیِ امضاشده برای آپلود دست نمی‌خورد. */
function bmcr_preview_image_url($url) {
    $parts = parse_url((string) $url);
    if (strtolower((string) ($parts['scheme'] ?? '')) !== 'http') {
        return (string) $url;
    }
    $host = strtolower((string) ($parts['host'] ?? ''));
    if ($host === 'mybia2music.com' || $host === 'www.mybia2music.com' || substr($host, -strlen('.mybia2music.com')) === '.mybia2music.com') {
        return 'https://' . $host . (isset($parts['path']) ? $parts['path'] : '/')
            . (!empty($parts['query']) ? '?' . $parts['query'] : '');
    }
    return (string) $url;
}

/** خواندن حداکثر ۲۰ صفحه در چند گروه هم‌زمان؛ برای جلوگیری از فشار زیاد، هر گروه حداکثر ۵ اتصال دارد. */
function bmcr_read_source_batch(array $posts, $timeout = 20) {
    $urls = [];
    foreach ($posts as $post_id => $post) {
        $url = isset($post->bmcr_source_url) ? trim((string) $post->bmcr_source_url) : '';
        if ($url !== '') {
            $urls[(int) $post_id] = $url;
        }
    }
    if (!$urls) {
        return [];
    }
    $responses = [];
    $unique_urls = array_values(array_unique(array_values($urls)));
    $supports_parallel = function_exists('curl_multi_init');
    $group_size = $supports_parallel ? 5 : 1;
    $request_timeout = $supports_parallel ? max(1, (int) $timeout) : min(5, max(1, (int) $timeout));
    foreach (array_chunk($unique_urls, $group_size) as $url_group) {
        $responses += bm_source_http_get_many($url_group, $request_timeout);
    }
    $out = [];
    foreach ($urls as $post_id => $url) {
        $response = isset($responses[$url]) && is_array($responses[$url]) ? $responses[$url] : [];
        $body = isset($response['body']) ? (string) $response['body'] : '';
        $code = isset($response['code']) ? (int) $response['code'] : 0;
        $error = isset($response['error']) ? trim((string) $response['error']) : '';
        if ($body === '' || $code >= 400) {
            $out[$post_id] = [
                'result' => null,
                'kind'   => '',
                'error'  => 'صفحه‌ی مبدأ خوانده نشد (' . ($error !== '' ? 'cURL: ' . $error : 'HTTP ' . $code) . ')',
                'notes'  => [],
            ];
            continue;
        }
        $final_url = isset($response['url']) && (string) $response['url'] !== '' ? (string) $response['url'] : $url;
        $out[$post_id] = bm_source_parse($body, $final_url);
    }
    return $out;
}

$bmcr_errors = [];
$bmcr_messages = [];
$bmcr_preview = [];
$bmcr_remaining_ids = [];
$bmcr_preview_batch_size = 20;
$bmcr_restore_batch_size = 20;
$bmcr_method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
$bmcr_action = isset($_POST['bmcr_action']) && is_scalar($_POST['bmcr_action'])
    ? (string) wp_unslash($_POST['bmcr_action'])
    : '';
$bmcr_requested_page = 1;
if (isset($_POST['page']) && is_scalar($_POST['page'])) {
    $bmcr_requested_page = max(1, (int) wp_unslash($_POST['page']));
} elseif (isset($_GET['page']) && is_scalar($_GET['page'])) {
    $bmcr_requested_page = max(1, (int) wp_unslash($_GET['page']));
}

if ($bmcr_method === 'POST' && in_array($bmcr_action, ['preview', 'restore'], true)) {
    $bmcr_nonce = isset($_POST['bmcr_nonce']) && is_scalar($_POST['bmcr_nonce'])
        ? (string) wp_unslash($_POST['bmcr_nonce'])
        : '';
    if ($bmcr_action === 'restore') {
        $bmcr_pending_posted = isset($_POST['pending_ids']) && is_array($_POST['pending_ids'])
            ? (array) wp_unslash($_POST['pending_ids'])
            : [];
        $bmcr_remaining_ids = bmcr_normalize_post_ids($bmcr_pending_posted, 50);
    }
    if (!wp_verify_nonce($bmcr_nonce, 'bmcr_restore_missing_covers')) {
        $bmcr_errors[] = 'فرم منقضی یا نامعتبر است؛ صفحه را تازه کنید و دوباره تلاش کنید.';
    } else {
        $bmcr_current = bmcr_missing_posts();
        $bmcr_allowed = [];
        foreach ($bmcr_current['items'] as $bmcr_row) {
            $bmcr_allowed[(int) $bmcr_row->ID] = $bmcr_row;
        }
        $bmcr_posted_ids = isset($_POST['post_ids']) && is_array($_POST['post_ids'])
            ? (array) wp_unslash($_POST['post_ids'])
            : [];
        $bmcr_requested_ids = bmcr_normalize_post_ids($bmcr_posted_ids, 50);
        if ($bmcr_action === 'preview' && count($bmcr_requested_ids) > $bmcr_preview_batch_size) {
            $bmcr_selected_count = count($bmcr_requested_ids);
            list($bmcr_requested_ids, $bmcr_remaining_ids) = bmcr_split_post_batch($bmcr_requested_ids, $bmcr_preview_batch_size);
            $bmcr_messages[] = 'از ' . number_format_i18n($bmcr_selected_count) . ' انتخاب، این نوبت ' . number_format_i18n($bmcr_preview_batch_size) . ' مورد پیش‌نمایش می‌شود؛ برای بقیه از دکمه‌ی «پیش‌نمایش دسته‌ی بعدی» استفاده کنید.';
        }
        if ($bmcr_action === 'restore' && count($bmcr_requested_ids) > $bmcr_restore_batch_size) {
            $bmcr_errors[] = 'در هر بار ثبت حداکثر ' . number_format_i18n($bmcr_restore_batch_size) . ' کاور انتخاب کنید؛ بقیه در صف می‌مانند.';
        } elseif (!$bmcr_requested_ids) {
            $bmcr_errors[] = 'ابتدا حداقل یک پست را انتخاب کنید.';
        } elseif ($bmcr_action === 'preview') {
            $bmcr_posts_to_read = [];
            foreach ($bmcr_requested_ids as $bmcr_id) {
                if (isset($bmcr_allowed[$bmcr_id]) && !get_post_thumbnail_id($bmcr_id)) {
                    $bmcr_posts_to_read[$bmcr_id] = $bmcr_allowed[$bmcr_id];
                }
            }
            $bmcr_source_reads = bmcr_read_source_batch($bmcr_posts_to_read, 20);
            foreach ($bmcr_requested_ids as $bmcr_id) {
                if (!isset($bmcr_allowed[$bmcr_id])) {
                    $bmcr_preview[] = ['id' => $bmcr_id, 'error' => 'این پست دیگر منتشرشده و بدون کاور نیست؛ صفحه را تازه کنید.'];
                    continue;
                }
                $bmcr_post = $bmcr_allowed[$bmcr_id];
                if (get_post_thumbnail_id($bmcr_id)) {
                    $bmcr_preview[] = ['id' => $bmcr_id, 'title' => $bmcr_post->post_title, 'error' => 'پست اکنون کاور دارد؛ تغییری نمی‌شود.'];
                    continue;
                }
                $bmcr_read = isset($bmcr_source_reads[$bmcr_id])
                    ? $bmcr_source_reads[$bmcr_id]
                    : ['result' => null, 'error' => 'پاسخی برای صفحه‌ی مبدأ دریافت نشد'];
                if (!empty($bmcr_read['error']) || !is_array($bmcr_read['result'])) {
                    $bmcr_read_error = isset($bmcr_read['error']) && (string) $bmcr_read['error'] !== ''
                        ? (string) $bmcr_read['error']
                        : 'اطلاعات آهنگ/هنرمند از صفحه پیدا نشد';
                    $bmcr_preview[] = ['id' => $bmcr_id, 'title' => $bmcr_post->post_title, 'source_url' => $bmcr_post->bmcr_source_url, 'error' => 'صفحه‌ی مبدأ خوانده نشد: ' . $bmcr_read_error];
                    continue;
                }
                $bmcr_image = trim((string) ($bmcr_read['result']['image'] ?? ''));
                if (!bmcr_valid_cover_url($bmcr_image)) {
                    $bmcr_preview[] = ['id' => $bmcr_id, 'title' => $bmcr_post->post_title, 'source_url' => $bmcr_post->bmcr_source_url, 'error' => $bmcr_image === '' ? 'در صفحه‌ی مبدأ کاوری پیدا نشد.' : 'دامنه یا قالب URL کاور مجاز نیست؛ تصویر دانلود نشد.'];
                    continue;
                }
                $bmcr_issued = time();
                $bmcr_title_hash = hash('sha256', (string) $bmcr_post->post_title);
                $bmcr_preview[] = [
                    'id'         => $bmcr_id,
                    'title'      => (string) $bmcr_post->post_title,
                    'source_url' => (string) $bmcr_post->bmcr_source_url,
                    'source_via' => (string) $bmcr_post->bmcr_source_via,
                    'image_url'  => $bmcr_image,
                    'image_view' => bmcr_preview_image_url($bmcr_image),
                    'issued_at'  => $bmcr_issued,
                    'title_hash' => $bmcr_title_hash,
                    'signature'  => bmcr_preview_signature($bmcr_id, $bmcr_post->bmcr_source_url, $bmcr_image, $bmcr_title_hash, $bmcr_issued),
                    'error'      => '',
                ];
            }
        } else {
            $bmcr_image_urls = isset($_POST['image_url']) && is_array($_POST['image_url']) ? (array) wp_unslash($_POST['image_url']) : [];
            $bmcr_source_urls = isset($_POST['source_url']) && is_array($_POST['source_url']) ? (array) wp_unslash($_POST['source_url']) : [];
            $bmcr_title_hashes = isset($_POST['title_hash']) && is_array($_POST['title_hash']) ? (array) wp_unslash($_POST['title_hash']) : [];
            $bmcr_issued_values = isset($_POST['issued_at']) && is_array($_POST['issued_at']) ? (array) wp_unslash($_POST['issued_at']) : [];
            $bmcr_signatures = isset($_POST['signature']) && is_array($_POST['signature']) ? (array) wp_unslash($_POST['signature']) : [];
            $bmcr_confirm = isset($_POST['bmcr_confirm']) && is_scalar($_POST['bmcr_confirm']) ? trim((string) wp_unslash($_POST['bmcr_confirm'])) : '';
            if ($bmcr_confirm !== 'بازگردانی') {
                $bmcr_errors[] = 'برای ثبت کاور، دقیقاً عبارت «بازگردانی» را وارد کنید.';
            } else {
                $bmcr_remaining_ids = array_values(array_diff($bmcr_remaining_ids, $bmcr_requested_ids));
                // دانلود هر کاور مهلت محدود دارد تا دسته‌ی ۲۰تایی از مهلت کل درخواست عبور نکند.
                $bmcr_upload_context = [
                    'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
                    'http' => ['timeout' => 6],
                ];
                foreach ($bmcr_requested_ids as $bmcr_id) {
                    if (!isset($bmcr_allowed[$bmcr_id])) {
                        $bmcr_errors[] = 'پست ID ' . $bmcr_id . ' دیگر بدون کاور/منتشرشده نیست؛ از فهرست تازه انتخاب کنید.';
                        continue;
                    }
                    $bmcr_post = $bmcr_allowed[$bmcr_id];
                    if (get_post_thumbnail_id($bmcr_id)) {
                        $bmcr_errors[] = 'پست ID ' . $bmcr_id . ' اکنون کاور دارد؛ برای جلوگیری از جایگزینی رد شد.';
                        continue;
                    }
                    $bmcr_image = isset($bmcr_image_urls[$bmcr_id]) && is_scalar($bmcr_image_urls[$bmcr_id]) ? (string) $bmcr_image_urls[$bmcr_id] : '';
                    $bmcr_source = isset($bmcr_source_urls[$bmcr_id]) && is_scalar($bmcr_source_urls[$bmcr_id]) ? (string) $bmcr_source_urls[$bmcr_id] : '';
                    $bmcr_title_hash = isset($bmcr_title_hashes[$bmcr_id]) && is_scalar($bmcr_title_hashes[$bmcr_id]) ? (string) $bmcr_title_hashes[$bmcr_id] : '';
                    $bmcr_issued = isset($bmcr_issued_values[$bmcr_id]) && is_scalar($bmcr_issued_values[$bmcr_id]) ? (string) $bmcr_issued_values[$bmcr_id] : '';
                    $bmcr_sig = isset($bmcr_signatures[$bmcr_id]) && is_scalar($bmcr_signatures[$bmcr_id]) ? (string) $bmcr_signatures[$bmcr_id] : '';
                    $bmcr_now = time();
                    $bmcr_expected = bmcr_preview_signature($bmcr_id, $bmcr_source, $bmcr_image, $bmcr_title_hash, $bmcr_issued);
                    if (!bmcr_valid_source_post_url($bmcr_source)
                        || !hash_equals((string) $bmcr_post->bmcr_source_url, $bmcr_source)
                        || !bmcr_valid_cover_url($bmcr_image)
                        || $bmcr_title_hash === ''
                        || !hash_equals(hash('sha256', (string) $bmcr_post->post_title), $bmcr_title_hash)
                        || !ctype_digit($bmcr_issued)
                        || (int) $bmcr_issued > $bmcr_now
                        || $bmcr_now - (int) $bmcr_issued > 900
                        || $bmcr_sig === ''
                        || !hash_equals($bmcr_expected, $bmcr_sig)) {
                        $bmcr_errors[] = 'پیش‌نمایش پست ID ' . $bmcr_id . ' نامعتبر یا منقضی است؛ دوباره پیش‌نمایش بگیرید.';
                        continue;
                    }
                    $bmcr_file_name = sanitize_file_name(
                        'cover-repair-' . $bmcr_id . '-' . gmdate('YmdHis') . '-' . wp_generate_password(5, false, false)
                    );
                    $bmcr_title = trim((string) $bmcr_post->post_title);
                    $bmcr_result = bm_upload_featured_image_from_url(
                        $bmcr_image,
                        $bmcr_id,
                        $bmcr_file_name,
                        $bmcr_title,
                        $bmcr_title,
                        'کاور بازیابی‌شده از MyBia2Music: ' . $bmcr_source,
                        $bmcr_upload_context,
                        isset($bot_cover_size) ? (int) $bot_cover_size : 1080
                    );
                    $bmcr_has_thumbnail = (bool) get_post_thumbnail_id($bmcr_id);
                    if (function_exists('maybe_serialize')) {
                        update_post_meta($bmcr_id, '_bm_featured_image_result', maybe_serialize($bmcr_result));
                    }
                    if (!empty($bmcr_result['success']) && $bmcr_has_thumbnail) {
                        $bmcr_messages[] = 'کاور پست ID ' . $bmcr_id . ' با موفقیت ثبت شد؛ وضعیت انتشار و URL پست تغییر نکرد.';
                    } elseif ($bmcr_has_thumbnail) {
                        $bmcr_messages[] = 'برای پست ID ' . $bmcr_id . ' تصویر شاخص ثبت شد؛ پاسخ آپلود نیازمند بازبینی است.';
                    } else {
                        $bmcr_errors[] = 'کاور پست ID ' . $bmcr_id . ' ثبت نشد: ' . (string) ($bmcr_result['message'] ?? 'خطای نامشخص');
                    }
                }
            }
        }
    }
}

$bmcr_data = bmcr_missing_posts();
$bmcr_candidates = $bmcr_data['items'];
$bmcr_per_page = 50;
$bmcr_total_pages = max(1, (int) ceil(count($bmcr_candidates) / $bmcr_per_page));
$bmcr_page = min($bmcr_requested_page, $bmcr_total_pages);
$bmcr_page_candidates = array_slice($bmcr_candidates, ($bmcr_page - 1) * $bmcr_per_page, $bmcr_per_page);
// فرم‌ها را با مسیر همین فایل و روی مبدأ فعلی بفرست؛ REQUEST_URI در بعضی پراکسی‌ها URL نادرست می‌دهد.
$bmcr_request_uri = isset($_SERVER['SCRIPT_NAME']) ? (string) $_SERVER['SCRIPT_NAME'] : '';
if ($bmcr_request_uri === '' || $bmcr_request_uri[0] !== '/' || substr($bmcr_request_uri, 0, 2) === '//' || strpos($bmcr_request_uri, '://') !== false || strpos($bmcr_request_uri, "\0") !== false) {
    $bmcr_request_uri = '/bot/cover-repair.php';
}
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>بازیابی کاور پست‌های بدون تصویر</title>
<style>
body{font-family:Tahoma,Arial,sans-serif;background:#f5f6fa;color:#1d2433;margin:0;padding:24px;line-height:1.9}main{max-width:1250px;margin:0 auto;background:#fff;border:1px solid #e2e6ef;border-radius:14px;padding:24px;box-shadow:0 8px 28px #1725540d}h1{font-size:22px;margin:0 0 12px}.note{background:#eaf4ff;border:1px solid #b8d7f4;border-radius:9px;padding:12px;margin:14px 0}.good{background:#ecfdf3;border:1px solid #a7e0bb;padding:10px;border-radius:8px;margin:8px 0}.bad{background:#fff1f0;border:1px solid #f3b2ad;padding:10px;border-radius:8px;margin:8px 0}.stats{display:flex;flex-wrap:wrap;gap:10px}.stat{background:#f7f8fb;border-radius:9px;padding:10px 14px;min-width:180px}.stat b{font-size:20px;display:block}table{width:100%;border-collapse:collapse;margin:18px 0}th,td{border-bottom:1px solid #e6e8ee;padding:9px;text-align:right;vertical-align:top}th{background:#f8f9fc}code{direction:ltr;unicode-bidi:embed;background:#f0f2f6;padding:2px 5px;border-radius:4px}.confirm,.pager{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-top:16px}input[type=text]{padding:10px;border:1px solid #cbd1dc;border-radius:7px;min-width:160px}button,.page-link{padding:10px 16px;border:0;border-radius:7px;background:#1762a8;color:#fff;font-weight:bold;cursor:pointer;text-decoration:none}button:hover,.page-link:hover{background:#124a80}.pager{justify-content:space-between}a{color:#175fc1}small{color:#606879}.table-wrap{overflow-x:auto}img.cover-preview{width:100px;height:100px;object-fit:cover;border:1px solid #ddd;border-radius:8px;background:#eee}
</style>
</head>
<body>
<main>
<h1>بازیابی کاور پست‌های بدون تصویر</h1>
<p>پست‌های منتشرشده‌ی بدون تصویر شاخص را پیدا می‌کند و کاور را از صفحه‌ی مبدأ MyBia2Music می‌خواند.</p>
<div class="note"><strong>ایمن و مرحله‌ای:</strong> ابتدا کاور فقط پیش‌نمایش می‌شود؛ برای ثبت باید همان مورد را دوباره انتخاب و عبارت «بازگردانی» را تأیید کنید. فقط پست‌های بدون کاور بررسی می‌شوند، کاور موجود هرگز جایگزین نمی‌شود، و متن، عنوان، دسته، URL و وضعیت انتشار پست تغییر نمی‌کنند. پیش‌نمایش هر درخواست تا <?php echo number_format_i18n($bmcr_preview_batch_size); ?> مورد را بررسی می‌کند و برای بقیه دکمه‌ی ادامه می‌دهد؛ برای ثبت، در هر بار حداکثر <?php echo number_format_i18n($bmcr_restore_batch_size); ?> کاور را انتخاب کنید.</div>
<div class="stats"><div class="stat">پست منتشرشده‌ی بدون تصویر شاخص<b><?php echo number_format_i18n((int) $bmcr_data['missing']); ?></b></div><div class="stat">منبع MyBia معتبر برای بازیابی<b><?php echo number_format_i18n(count($bmcr_data['items'])); ?></b></div><div class="stat">بدون لینک مبدأ قابل استفاده<b><?php echo number_format_i18n((int) $bmcr_data['no_source']); ?></b></div></div>
<?php if ($bmcr_data['error'] !== '') : ?><div class="bad"><?php echo bmcr_h($bmcr_data['error']); ?></div><?php endif; ?>
<?php foreach ($bmcr_messages as $bmcr_message) : ?><div class="good"><?php echo bmcr_h($bmcr_message); ?></div><?php endforeach; ?>
<?php foreach ($bmcr_errors as $bmcr_error) : ?><div class="bad"><?php echo bmcr_h($bmcr_error); ?></div><?php endforeach; ?>

<?php if ($bmcr_preview) : ?>
<section class="note"><h2>پیش‌نمایش منبع کاور — هنوز چیزی آپلود نشده</h2>
<form id="bmcr_restore_form" method="post" action="<?php echo esc_url($bmcr_request_uri); ?>" onsubmit="return confirm('فقط کاور موارد تیک‌خورده به کتابخانه‌ی رسانه افزوده و به‌عنوان تصویر شاخص ثبت شود؟');">
<input type="hidden" name="bmcr_action" value="restore"><input type="hidden" name="page" value="<?php echo (int) $bmcr_page; ?>">
<?php wp_nonce_field('bmcr_restore_missing_covers', 'bmcr_nonce'); ?>
<?php foreach ($bmcr_preview as $bmcr_pending_item) : ?><?php if (empty($bmcr_pending_item['error'])) : ?><input type="hidden" name="pending_ids[]" value="<?php echo (int) $bmcr_pending_item['id']; ?>"><?php endif; ?><?php endforeach; ?>
<?php foreach ($bmcr_remaining_ids as $bmcr_pending_id) : ?><input type="hidden" name="pending_ids[]" value="<?php echo (int) $bmcr_pending_id; ?>"><?php endforeach; ?>
<table><thead><tr><th>ثبت؟</th><th>ID / عنوان پست</th><th>کاور مبدأ</th><th>منبع</th></tr></thead><tbody>
<?php foreach ($bmcr_preview as $bmcr_item) : ?>
<tr>
<td><?php if (empty($bmcr_item['error'])) : ?><input type="checkbox" name="post_ids[]" value="<?php echo (int) $bmcr_item['id']; ?>"><input type="hidden" name="image_url[<?php echo (int) $bmcr_item['id']; ?>]" value="<?php echo esc_attr($bmcr_item['image_url']); ?>"><input type="hidden" name="source_url[<?php echo (int) $bmcr_item['id']; ?>]" value="<?php echo esc_attr($bmcr_item['source_url']); ?>"><input type="hidden" name="title_hash[<?php echo (int) $bmcr_item['id']; ?>]" value="<?php echo esc_attr($bmcr_item['title_hash']); ?>"><input type="hidden" name="issued_at[<?php echo (int) $bmcr_item['id']; ?>]" value="<?php echo (int) $bmcr_item['issued_at']; ?>"><input type="hidden" name="signature[<?php echo (int) $bmcr_item['id']; ?>]" value="<?php echo esc_attr($bmcr_item['signature']); ?>"><?php else : ?>—<?php endif; ?></td>
<td><?php echo number_format_i18n((int) $bmcr_item['id']); ?><br><?php echo bmcr_h($bmcr_item['title'] ?? ''); ?><?php if (!empty($bmcr_item['error'])) : ?><br><span class="bad"><?php echo bmcr_h($bmcr_item['error']); ?></span><?php endif; ?></td>
<td><?php if (empty($bmcr_item['error'])) : ?><a href="<?php echo esc_url($bmcr_item['image_view']); ?>" target="_blank" rel="noopener"><img class="cover-preview" src="<?php echo esc_url($bmcr_item['image_view']); ?>" alt="پیش‌نمایش کاور"></a><br><small><?php echo bmcr_h($bmcr_item['image_url']); ?></small><?php else : ?>—<?php endif; ?></td>
<td><?php if (!empty($bmcr_item['source_url'])) : ?><a href="<?php echo esc_url($bmcr_item['source_url']); ?>" target="_blank" rel="noopener">صفحه‌ی مبدأ ↗</a><?php else : ?>—<?php endif; ?></td>
</tr>
<?php endforeach; ?>
</tbody></table>
<div class="confirm"><label for="bmcr_confirm">برای آپلود عبارت <code>بازگردانی</code> را بنویسید:</label><input id="bmcr_confirm" type="text" name="bmcr_confirm" autocomplete="off" required><button type="submit">ثبت حداکثر <?php echo number_format_i18n($bmcr_restore_batch_size); ?> کاور انتخاب‌شده</button></div>
</form></section>
<?php endif; ?>

<?php if ($bmcr_remaining_ids) : ?>
<section class="note">
<p><strong><?php echo number_format_i18n(count($bmcr_remaining_ids)); ?></strong> مورد دیگر در صف پیش‌نمایش است. برای حفظ زمان پاسخ، هر درخواست حداکثر <?php echo number_format_i18n($bmcr_preview_batch_size); ?> مورد را بررسی می‌کند. پیش‌نمایش فعلی با رفتن به دسته‌ی بعدی جایگزین می‌شود.</p>
<form method="post" action="<?php echo esc_url($bmcr_request_uri); ?>">
<input type="hidden" name="bmcr_action" value="preview"><input type="hidden" name="page" value="<?php echo (int) $bmcr_page; ?>">
<?php wp_nonce_field('bmcr_restore_missing_covers', 'bmcr_nonce'); ?>
<?php foreach ($bmcr_remaining_ids as $bmcr_pending_id) : ?><input type="hidden" name="post_ids[]" value="<?php echo (int) $bmcr_pending_id; ?>"><?php endforeach; ?>
<button type="submit">پیش‌نمایش دسته‌ی بعدی (تا <?php echo number_format_i18n($bmcr_preview_batch_size); ?> مورد)</button>
</form>
</section>
<?php endif; ?>

<?php if (!$bmcr_candidates) : ?>
<p><strong><?php echo $bmcr_data['missing'] ? 'پست بدون کاور با لینک مبدأ معتبر پیدا نشد.' : 'همه‌ی پست‌های منتشرشده تصویر شاخص دارند.'; ?></strong></p>
<?php else : ?>
<p><strong><?php echo number_format_i18n(count($bmcr_candidates)); ?></strong> پست بدون کاور و دارای منبع معتبر. صفحه‌ی <?php echo number_format_i18n($bmcr_page); ?> از <?php echo number_format_i18n($bmcr_total_pages); ?>:</p>
<div class="table-wrap"><form method="post" action="<?php echo esc_url($bmcr_request_uri); ?>">
<input type="hidden" name="bmcr_action" value="preview"><input type="hidden" name="page" value="<?php echo (int) $bmcr_page; ?>">
<?php wp_nonce_field('bmcr_restore_missing_covers', 'bmcr_nonce'); ?>
<table><thead><tr><th><label for="bmcr_select_all"><input id="bmcr_select_all" type="checkbox"> انتخاب همه‌ی این صفحه</label></th><th>ID / عنوان</th><th>تاریخ</th><th>لینک مبدأ</th></tr></thead><tbody>
<?php foreach ($bmcr_page_candidates as $bmcr_row) : ?>
<tr><td><input type="checkbox" name="post_ids[]" value="<?php echo (int) $bmcr_row->ID; ?>"></td><td><?php echo number_format_i18n((int) $bmcr_row->ID); ?> — <a href="<?php echo esc_url(get_permalink((int) $bmcr_row->ID)); ?>" target="_blank" rel="noopener"><?php echo bmcr_h($bmcr_row->post_title); ?></a></td><td><?php echo bmcr_h($bmcr_row->post_date); ?></td><td><a href="<?php echo esc_url($bmcr_row->bmcr_source_url); ?>" target="_blank" rel="noopener"><?php echo bmcr_h($bmcr_row->bmcr_source_via); ?> ↗</a></td></tr>
<?php endforeach; ?>
</tbody></table>
<button type="submit">بررسی و پیش‌نمایش کاورهای انتخاب‌شده</button>
</form></div>
<div class="pager">
<?php if ($bmcr_page > 1) : ?><a class="page-link" href="<?php echo esc_url(add_query_arg('page', $bmcr_page - 1, $bmcr_request_uri)); ?>">صفحه‌ی قبل</a><?php else : ?><span></span><?php endif; ?>
<span>صفحه‌ی <?php echo number_format_i18n($bmcr_page); ?> از <?php echo number_format_i18n($bmcr_total_pages); ?></span>
<?php if ($bmcr_page < $bmcr_total_pages) : ?><a class="page-link" href="<?php echo esc_url(add_query_arg('page', $bmcr_page + 1, $bmcr_request_uri)); ?>">صفحه‌ی بعد</a><?php else : ?><span></span><?php endif; ?>
</div>
<?php endif; ?>
<p><small>کاورهای آپلودشده از مسیر ربات (برش اندازه، واترمارک و WebP طبق تنظیم سایت) ثبت می‌شوند. فایل‌های موجود در رسانه یا کاور سایر پست‌ها پاک/جایگزین نمی‌شوند.</small></p>
</main>
<script>
(function () {
    var all = document.getElementById('bmcr_select_all');
    if (all) {
        var listForm = all.closest('form');
        if (listForm) {
            var rows = Array.prototype.slice.call(listForm.querySelectorAll('input[name="post_ids[]"]'));
            all.addEventListener('change', function () {
                rows.forEach(function (row) { row.checked = all.checked; });
            });
        }
    }

    var restoreForm = document.getElementById('bmcr_restore_form');
    if (restoreForm) {
        var maxRestore = <?php echo (int) $bmcr_restore_batch_size; ?>;
        var restoreChecks = Array.prototype.slice.call(restoreForm.querySelectorAll('input[name="post_ids[]"]'));
        restoreChecks.forEach(function (checkbox) {
            checkbox.addEventListener('change', function () {
                var selectedCount = restoreChecks.filter(function (item) { return item.checked; }).length;
                if (selectedCount > maxRestore) {
                    checkbox.checked = false;
                    window.alert('برای ثبت هر بار حداکثر ' + maxRestore + ' کاور انتخاب کنید.');
                }
            });
        });
    }
})();
</script>
</body>
</html>
