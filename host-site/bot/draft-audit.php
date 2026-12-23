<?php
/**
 * گزارش فقط‌خواندنی پیش‌نویس‌های واردشده از MyBia2Music.
 *
 *   /bot/draft-audit.php                         فهرست صفحه‌بندی‌شده + خلاصه‌ی موارد نیازمند بازبینی
 *   /bot/draft-audit.php?format=csv&scope=all     خروجی کامل CSV (فقط‌خواندنی)
 *   scope=verified | ambiguous                   جداکردن لینک‌های قطعی MyBia از پست‌هایی که فقط نشانگر Postsaz دارند
 *
 * پست‌های «قطعی» از متای _bm_source_url یا جدول wp_subcheck به دامنه‌ی mybia2music.com وصل‌اند.
 * نشانگر _postsaz_type بدون لینک مبدأ فقط «نیازمند تشخیص دستی» است و قطعی فرض نمی‌شود.
 * این فایل هیچ پست/متا/دسته‌ای را تغییر نمی‌دهد، شبکه را صدا نمی‌زند و پستی را منتشر نمی‌کند.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
bm_require_auth('AhangBan Draft Audit');

$bm_draft_root = dirname(__DIR__);
$bm_draft_wp   = is_file($bm_draft_root . '/wp-load.php') ? $bm_draft_root . '/wp-load.php' : '';
if ($bm_draft_wp === '' && !empty($_SERVER['DOCUMENT_ROOT'])) {
    $bm_draft_candidate = rtrim((string) $_SERVER['DOCUMENT_ROOT'], '/\\') . '/wp-load.php';
    if (is_file($bm_draft_candidate)) {
        $bm_draft_wp = $bm_draft_candidate;
    }
}
if ($bm_draft_wp === '') {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    exit('wp-load.php not found; this read-only audit must be deployed under the WordPress site.');
}
require_once $bm_draft_wp;

@set_time_limit(0);
if (function_exists('nocache_headers')) {
    nocache_headers();
}
header('X-Robots-Tag: noindex, nofollow', true);

$subcheck_table = isset($subcheck_table) ? (string) $subcheck_table : 'wp_subcheck';
$madahi_term = get_term_by('slug', 'madahi', 'category');
$madahi_category_id = ($madahi_term && !is_wp_error($madahi_term)) ? (int) $madahi_term->term_id : 0;

function bmd_h($value) {
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function bmd_scalar_meta($post_id, $key) {
    $value = get_post_meta((int) $post_id, (string) $key, true);
    return is_scalar($value) ? trim((string) $value) : '';
}

function bmd_has_value($value) {
    if (is_array($value)) {
        foreach ($value as $part) {
            if (bmd_has_value($part)) {
                return true;
            }
        }
        return false;
    }
    return is_scalar($value) && trim((string) $value) !== '';
}

function bmd_is_mybia_url($url) {
    $url  = trim((string) $url);
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    return preg_match('#^https?://#i', $url)
        && ($host === 'mybia2music.com' || $host === 'www.mybia2music.com' || substr($host, -16) === '.mybia2music.com');
}

/**
 * لینک قدیمیِ خودکارسازی را بر اساس post_id پیدا می‌کند، اگر جدول wp_subcheck موجود و ستون‌های لازم حاضر باشند.
 */
function bmd_subcheck_source_map(array $post_ids) {
    global $wpdb, $subcheck_table;
    $map   = [];
    $table = (string) $subcheck_table;
    if (!$post_ids || !preg_match('/^[A-Za-z0-9_]+$/', $table)) {
        return $map;
    }
    $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
    if ($exists !== $table) {
        return $map;
    }
    $columns = (array) $wpdb->get_col("SHOW COLUMNS FROM `{$table}`", 0);
    if (!in_array('post_id', $columns, true) || !in_array('url', $columns, true)) {
        return $map;
    }
    $order = in_array('id', $columns, true) ? ' ORDER BY id DESC' : ' ORDER BY post_id ASC';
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
                $map[$id] = (string) $row->url;
            }
        }
    }
    return $map;
}

function bmd_csv_cell($value) {
    $value = (string) $value;
    // جلوی تفسیر عنوان/نامکِ شروع‌شده با =، +، - یا @ به‌عنوان فرمول در نرم‌افزار صفحه‌گسترده را می‌گیرد.
    if (preg_match('/^[\\s\\x00-\\x1f]*[=+\\-@]/u', $value)) {
        $value = "'" . $value;
    }
    return $value;
}

$drafts = (array) $wpdb->get_results(
    "SELECT ID, post_title, post_content, post_status, post_date, post_modified
     FROM {$wpdb->posts}
     WHERE post_type = 'post' AND post_status = 'draft'
     ORDER BY ID ASC"
);
$draft_ids = [];
foreach ($drafts as $draft) {
    $draft_ids[] = (int) $draft->ID;
}
if ($draft_ids) {
    update_meta_cache('post', $draft_ids);
    update_object_term_cache($draft_ids, 'post');
}
$legacy_sources = bmd_subcheck_source_map($draft_ids);

$rows       = [];
$all_titles = [];
$counts     = ['drafts' => count($drafts), 'verified' => 0, 'ambiguous' => 0, 'unmatched' => 0];
$issue_totals = [];

foreach ($drafts as $draft) {
    $post_id = (int) $draft->ID;
    $raw_source = bmd_scalar_meta($post_id, '_bm_source_url');
    $table_source = isset($legacy_sources[$post_id]) ? trim((string) $legacy_sources[$post_id]) : '';
    $type = bmd_scalar_meta($post_id, '_postsaz_type');

    $source_url = '';
    $source_via = '';
    $confidence = '';
    if (bmd_is_mybia_url($raw_source)) {
        $source_url = $raw_source;
        $source_via = '_bm_source_url';
        $confidence = 'verified';
    } elseif (bmd_is_mybia_url($table_source)) {
        $source_url = $table_source;
        $source_via = 'wp_subcheck';
        $confidence = 'verified';
    } elseif ($raw_source !== '' || $table_source !== '' || $type !== '') {
        $source_url = $raw_source !== '' ? $raw_source : $table_source;
        $source_via = $raw_source !== '' ? '_bm_source_url (host review)' : ($table_source !== '' ? 'wp_subcheck (host review)' : 'Postsaz type only');
        $confidence = 'ambiguous';
    } else {
        // Keep every draft in the report; absence of source metadata is not proof that it is unrelated.
        $source_url = '';
        $source_via = 'No MyBia source marker';
        $confidence = 'unmatched';
    }

    $all_meta = get_post_meta($post_id);
    $has_audio = false;
    $has_video = false;
    $has_album_meta = false;
    foreach ((array) $all_meta as $meta_key => $meta_values) {
        $value = is_array($meta_values) ? $meta_values : [$meta_values];
        if (preg_match('/^(?:music320|music128|online)$/i', (string) $meta_key)) {
            $has_audio = $has_audio || bmd_has_value($value);
        }
        if (preg_match('/^(?:album320|album128)$/i', (string) $meta_key)
            || preg_match('/^album_.+_albumlink(?:320|128)$/i', (string) $meta_key)) {
            $has_album_meta = $has_album_meta || bmd_has_value($value);
            $has_audio = $has_audio || bmd_has_value($value);
        }
        if (preg_match('/^video(?:\\d{2,4}|_|$)/i', (string) $meta_key)) {
            $has_video = $has_video || bmd_has_value($value);
        }
    }

    $terms = wp_get_object_terms($post_id, 'category', ['fields' => 'all']);
    if (is_wp_error($terms)) {
        $terms = [];
    }
    $category_labels = [];
    $category_slugs  = [];
    foreach ((array) $terms as $term) {
        $category_slugs[] = (string) $term->slug;
        $category_labels[] = (string) $term->slug . ' (' . (int) $term->term_id . ')';
    }
    $artist = bmd_scalar_meta($post_id, 'artist');
    $song   = bmd_scalar_meta($post_id, 'song');
    $source_path = strtolower((string) parse_url($source_url, PHP_URL_PATH));
    $source_slug = strtolower((string) basename($source_path));
    $derived_type = '';
    if (preg_match('#/genre/religious(?:/|$)#i', $source_path)
        || preg_match('/(?:^|-)(?:madahi|noheh|nohe)(?:-|$)/i', $source_slug)) {
        $derived_type = 'madahi';
    } elseif (preg_match('/(?:^|-)(?:video|music-video)(?:-|$)/i', $source_slug) || $has_video) {
        $derived_type = 'video';
    } elseif (preg_match('/(?:^|-)(?:album)(?:-|$)/i', $source_slug) || $has_album_meta) {
        $derived_type = 'album';
    } elseif (preg_match('/(?:^|-)(?:remix)(?:-|$)/i', $source_slug)) {
        $derived_type = 'remix';
    } elseif (preg_match('/(?:^|-)(?:podcast)(?:-|$)/i', $source_slug)) {
        $derived_type = 'podcast';
    } elseif ($has_audio) {
        $derived_type = 'music';
    }
    $display_type = $type !== '' ? $type : ($derived_type !== '' ? $derived_type : 'unknown');
    $is_madahi = $type === 'madahi' || $derived_type === 'madahi' || in_array('madahi', $category_slugs, true);
    $music320 = bmd_scalar_meta($post_id, 'music320');
    $music128 = bmd_scalar_meta($post_id, 'music128');
    $thumb_id = (int) get_post_thumbnail_id($post_id);
    $plain_content = function_exists('wp_strip_all_tags') ? wp_strip_all_tags((string) $draft->post_content) : strip_tags((string) $draft->post_content);
    $content_chars = function_exists('mb_strlen') ? mb_strlen($plain_content, 'UTF-8') : strlen($plain_content);
    $title = trim((string) $draft->post_title);
    $madahi_title_hint = $confidence !== 'unmatched' && (bool) preg_match('/(?:مداحی|نوحه)/u', $title);
    if ($madahi_title_hint) {
        $is_madahi = true; // فقط یک علامت برای بازبینی، نه طبقه‌بندی یا تغییر خودکار
    }

    $issues = [];
    if ($title === '') {
        $issues[] = 'missing_title';
    }
    if (trim((string) $plain_content) === '') {
        $issues[] = 'empty_content';
    }
    if (!$category_labels) {
        $issues[] = 'no_category';
    }
    if (!$thumb_id) {
        $issues[] = 'no_featured_image';
    }
    if (!$has_audio && !$has_video) {
        $issues[] = 'no_known_media_meta';
    }
    if ($artist === '' || $song === '') {
        $issues[] = 'artist_or_song_meta_missing';
    }
    if ($madahi_title_hint) {
        $issues[] = 'madahi_title_candidate';
    }
    if ($is_madahi && !in_array('madahi', $category_slugs, true)) {
        $issues[] = $madahi_category_id ? 'madahi_category_slug_missing' : 'madahi_category_missing_sitewide';
    }
    if ($type !== '' && $type !== 'madahi' && in_array('madahi', $category_slugs, true)) {
        $issues[] = 'madahi_type_category_conflict';
    }
    if ($confidence === 'ambiguous') {
        $issues[] = 'source_needs_review';
    } elseif ($confidence === 'unmatched') {
        $issues[] = 'source_unresolved';
    }
    $recommendation_map = [
        'missing_title' => 'عنوان را با صفحه‌ی مبدأ تطبیق دهید؛ خودکار بازنویسی نشود.',
        'empty_content' => 'متن را از الگوی نوع درست بازسازی و پیش‌نمایش کنید.',
        'no_category' => 'فقط دسته‌ی موجود و مناسب نوع اثر را پس از تأیید اختصاص دهید.',
        'no_featured_image' => 'کاور مبدأ/کتابخانه‌ی رسانه را بررسی و تصویر شاخص را بازیابی کنید.',
        'no_known_media_meta' => 'کلیدهای رسانه و لینک واقعی فایل را بررسی کنید؛ لینک نامعتبر نسازید.',
        'artist_or_song_meta_missing' => 'نام فارسی خواننده و اثر را از مبدأ بازیابی و دستی تأیید کنید.',
        'madahi_title_candidate' => 'عنوان واژه‌ی مداحی/نوحه دارد؛ نوع و صفحه‌ی مبدأ را دستی تطبیق دهید و خودکار طبقه‌بندی نکنید.',
        'madahi_category_slug_missing' => 'اگر مبدأ تأیید می‌کند مداحی است، دسته‌ی موجود با نامک madahi را (بدون ساخت یا جایگزین) به‌عنوان دسته‌ی اصلی تعیین کنید.',
        'madahi_category_missing_sitewide' => 'توقف: دسته‌ی madahi پیدا نشد؛ دسته نسازید و هیچ جایگزینی اعمال نکنید.',
        'madahi_type_category_conflict' => 'نوع متای پست با دسته‌ی madahi هم‌خوان نیست؛ صفحه‌ی مبدأ و نوع را پیش از هر تغییر دستی تطبیق دهید.',
        'source_needs_review' => 'منبع را دستی باز کنید و پیش از اصلاح، انتساب به MyBia2Music را تأیید کنید.',
        'source_unresolved' => 'فعلاً وارد دسته‌ی اصلاحات MyBia نشود؛ اگر عنوان/متا نشانه‌ای دارد، لینک مبدأ را دستی پیدا کنید.',
        'duplicate_candidate_title' => 'شناسه‌ی منبع و فایل‌های رسانه را مقایسه کنید؛ ادغام/حذف خودکار نشود.',
    ];
    $recommendations = [];
    if ($confidence === 'unmatched') {
        $recommendations[] = $recommendation_map['source_unresolved'];
    } else {
        foreach ($issues as $issue) {
            if (isset($recommendation_map[$issue])) {
                $recommendations[] = $recommendation_map[$issue];
            }
        }
        if (!$recommendations) {
            $recommendations[] = 'گزارش مورد آشکاری نیافت؛ قبل از هر اصلاح، پست و لینک رسانه را همچنان بازبینی کنید.';
        }
    }
    $normal_title = function_exists('mb_strtolower') ? mb_strtolower($title, 'UTF-8') : strtolower($title);
    $normal_title = trim((string) preg_replace('/\\s+/u', ' ', $normal_title));
    if ($normal_title !== '' && $confidence !== 'unmatched') {
        $all_titles[$normal_title][] = count($rows);
    }

    $row = [
        'id'              => $post_id,
        'title'           => $title,
        'status'          => (string) $draft->post_status,
        'source_confidence' => $confidence,
        'source_via'      => $source_via,
        'source_url'      => $source_url,
        'type'            => $display_type,
        'postsaz_type'    => $type,
        'derived_type'    => $derived_type,
        'categories'      => implode(', ', $category_labels),
        'artist'          => $artist,
        'song'            => $song,
        'has_featured_image' => $thumb_id > 0 ? 'yes' : 'no',
        'has_audio_meta'  => $has_audio ? 'yes' : 'no',
        'has_video_meta'  => $has_video ? 'yes' : 'no',
        'music320'        => $music320,
        'music128'        => $music128,
        'content_chars'   => (int) $content_chars,
        'issues'          => $issues,
        'recommendations' => $recommendations,
        'post_date'       => (string) $draft->post_date,
        'post_modified'   => (string) $draft->post_modified,
        'permalink'       => (string) get_permalink($post_id),
        'edit_link'       => (string) get_edit_post_link($post_id, 'raw'),
    ];
    $rows[] = $row;
    $counts[$confidence]++;
    foreach ($issues as $issue) {
        $issue_totals[$issue] = isset($issue_totals[$issue]) ? $issue_totals[$issue] + 1 : 1;
    }
}

// تکرار عنوان فقط علامت بازبینی است؛ خودکار ادغام/حذف نمی‌شود.
foreach ($all_titles as $indexes) {
    if (count($indexes) > 1) {
        foreach ($indexes as $index) {
            $rows[$index]['issues'][] = 'duplicate_candidate_title';
            $rows[$index]['recommendations'] = array_values(array_filter($rows[$index]['recommendations'], function ($recommendation) {
                return strpos($recommendation, 'گزارش مورد آشکاری نیافت') !== 0;
            }));
            $rows[$index]['recommendations'][] = 'شناسه‌ی منبع و فایل‌های رسانه را مقایسه کنید؛ ادغام/حذف خودکار نشود.';
        }
        $issue_totals['duplicate_candidate_title'] = isset($issue_totals['duplicate_candidate_title'])
            ? $issue_totals['duplicate_candidate_title'] + count($indexes)
            : count($indexes);
    }
}

$scope = isset($_GET['scope']) && is_scalar($_GET['scope']) ? sanitize_key((string) $_GET['scope']) : 'all';
if (!in_array($scope, ['all', 'verified', 'ambiguous', 'unmatched'], true)) {
    $scope = 'all';
}
$filtered = array_values(array_filter($rows, function ($row) use ($scope) {
    return $scope === 'all' || $row['source_confidence'] === $scope;
}));

$format = isset($_GET['format']) && is_scalar($_GET['format']) ? (string) $_GET['format'] : '';
if ($format === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="mybia-draft-audit-' . gmdate('Ymd-His') . '.csv"');
    $stream = fopen('php://output', 'w');
    fwrite($stream, "\xEF\xBB\xBF");
    $headers = ['post_id', 'status', 'source_confidence', 'source_via', 'source_url', 'display_type', 'postsaz_type', 'derived_type', 'categories_slug_id', 'artist_meta', 'song_meta', 'featured_image', 'audio_meta', 'video_meta', 'music320', 'music128', 'content_chars', 'issues', 'recommended_actions', 'post_date', 'post_modified', 'permalink', 'edit_link'];
    fputcsv($stream, array_map('bmd_csv_cell', $headers));
    foreach ($filtered as $row) {
        $csv_row = [
            $row['id'], $row['status'], $row['source_confidence'], $row['source_via'], $row['source_url'], $row['type'], $row['postsaz_type'], $row['derived_type'],
            $row['categories'], $row['artist'], $row['song'], $row['has_featured_image'], $row['has_audio_meta'], $row['has_video_meta'],
            $row['music320'], $row['music128'], $row['content_chars'], implode(';', $row['issues']), implode(' | ', $row['recommendations']), $row['post_date'], $row['post_modified'],
            $row['permalink'], $row['edit_link'],
        ];
        fputcsv($stream, array_map('bmd_csv_cell', $csv_row));
    }
    fclose($stream);
    exit;
}

$per_page = 50;
$page = isset($_GET['page']) && is_scalar($_GET['page']) ? max(1, (int) $_GET['page']) : 1;
$total_pages = max(1, (int) ceil(count($filtered) / $per_page));
$page = min($page, $total_pages);
$page_rows = array_slice($filtered, ($page - 1) * $per_page, $per_page);
$request_uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : 'draft-audit.php';
$issue_labels = [
    'missing_title' => 'عنوان خالی',
    'empty_content' => 'متن خالی',
    'no_category' => 'بدون دسته',
    'no_featured_image' => 'بدون تصویر شاخص',
    'no_known_media_meta' => 'متای رسانه‌ی شناخته‌شده ندارد',
    'artist_or_song_meta_missing' => 'متای خواننده/اثر ناقص',
    'madahi_title_candidate' => 'عنوان نشانه‌ی احتمالی مداحی دارد — تأیید دستی',
    'madahi_category_slug_missing' => 'دسته‌ی madahi ندارد',
    'madahi_category_missing_sitewide' => 'دسته‌ی madahi در سایت پیدا نشد — توقف',
    'madahi_type_category_conflict' => 'نوع متا با دسته‌ی madahi هم‌خوان نیست',
    'source_needs_review' => 'منبع باید دستی تأیید شود',
    'source_unresolved' => 'نشانگر منبع ثبت نشده؛ احتمال تعلق نامعلوم است',
    'duplicate_candidate_title' => 'عنوان تکراری بین نامزدها',
];
header('Content-Type: text/html; charset=UTF-8');
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>بازبینی پیش‌نویس‌های MyBia2Music</title>
<style>
body{margin:0;background:#f4f6fa;color:#1d2939;font:14px/1.9 Tahoma,Arial,sans-serif}main{max-width:1500px;margin:24px auto;padding:0 18px}.card{background:#fff;border:1px solid #e1e6ef;border-radius:14px;padding:18px;margin:0 0 16px;box-shadow:0 4px 16px #1822300b}.notice{border-right:4px solid #d97706;background:#fffbeb}.summary{display:flex;flex-wrap:wrap;gap:10px}.metric{min-width:145px;flex:1;background:#f7f8fb;border-radius:10px;padding:12px}.metric b{display:block;font-size:20px}.filters,.downloads{display:flex;flex-wrap:wrap;gap:8px;align-items:center}.filters a,.downloads a,.pager a{display:inline-block;padding:7px 11px;border-radius:8px;background:#eef2ff;color:#3730a3;text-decoration:none}.filters a.active{background:#3730a3;color:#fff}.downloads a{background:#ecfdf3;color:#047857}table{width:100%;border-collapse:collapse;background:#fff}th,td{padding:9px 8px;border-bottom:1px solid #edf0f5;text-align:right;vertical-align:top}th{background:#f8fafc;position:sticky;top:0;white-space:nowrap}.table-wrap{overflow:auto;max-height:72vh}.title{min-width:190px}.small{color:#667085;font-size:12px}.issues{color:#9a3412}.verified{color:#047857;font-weight:bold}.ambiguous{color:#b45309;font-weight:bold}.yes{color:#047857}.no{color:#b42318}.pager{display:flex;justify-content:space-between;margin-top:12px}.pager a.disabled{opacity:.45;pointer-events:none}a{color:#175cd3}code{direction:ltr;unicode-bidi:plaintext}
</style>
</head>
<body>
<main>
    <section class="card">
        <h1>بازبینی پیش‌نویس‌های واردشده از MyBia2Music</h1>
        <p class="small">گزارش محلی و فقط‌خواندنی است؛ هیچ عنوان، محتوا، دسته، متا یا وضعیتی را تغییر نمی‌دهد و هیچ پستی را منتشر نمی‌کند. لینک رسانه‌ها در این گزارش فقط از روی متا بررسی شده‌اند؛ سالم‌بودن لینک‌ها نیازمند بازبینی جداگانه است.</p>
        <div class="card notice"><b>منبع قطعی</b>: لینک <code>mybia2music.com</code> در <code>_bm_source_url</code> یا جدول <code><?php echo bmd_h($subcheck_table); ?></code>. پست‌هایی که فقط <code>_postsaz_type</code> دارند «مبهم» هستند؛ بدون نشانگرها هم در گزارش می‌مانند تا خطای منفی پنهان نشود. هیچ‌کدام از این دو گروه تا تأیید دستی وارد اصلاح قطعی نمی‌شوند.</div>
        <div class="card <?php echo $madahi_category_id ? '' : 'notice'; ?>"><b>دسته‌ی مداحی</b>: <?php if ($madahi_category_id) : ?>نامک <code>madahi</code> در این پایگاه‌داده موجود است (شناسه‌ی فعلی <?php echo number_format_i18n($madahi_category_id); ?><?php echo $madahi_category_id === 80 ? '' : '؛ قبلاً شناسه‌ی ۸۰ تأیید شده بود، پیش از هر تغییر دوباره بررسی شود'; ?>). گزارش هیچ دسته‌ای را ایجاد یا تغییر نمی‌دهد.<?php else : ?>نامک موجود <code>madahi</code> پیدا نشد؛ هر اصلاح مداحی باید متوقف بماند و نباید دسته‌ی تازه یا جایگزین ساخته شود.<?php endif; ?></div>
        <div class="summary">
            <div class="metric"><span>همه‌ی پیش‌نویس‌های سایت</span><b><?php echo number_format_i18n($counts['drafts']); ?></b></div>
            <div class="metric"><span>منبع MyBia تأییدشده</span><b><?php echo number_format_i18n($counts['verified']); ?></b></div>
            <div class="metric"><span>نامزد مبهم برای بازبینی</span><b><?php echo number_format_i18n($counts['ambiguous']); ?></b></div>
            <div class="metric"><span>بدون نشانگر منبع/نوع</span><b><?php echo number_format_i18n($counts['unmatched']); ?></b></div>
        </div>
    </section>

    <section class="card">
        <div class="filters">
            <b>نمایش:</b>
            <?php foreach (['all' => 'همه‌ی پیش‌نویس‌ها', 'verified' => 'منبع تأییدشده', 'ambiguous' => 'نیازمند تشخیص', 'unmatched' => 'بدون نشانگر منبع'] as $key => $label) : ?>
                <a class="<?php echo $scope === $key ? 'active' : ''; ?>" href="<?php echo esc_url(add_query_arg(['scope' => $key, 'page' => 1, 'format' => false], $request_uri)); ?>"><?php echo bmd_h($label); ?></a>
            <?php endforeach; ?>
        </div>
        <div class="downloads" style="margin-top:12px">
            <b>دانلود CSV:</b>
            <?php foreach (['all' => 'همه‌ی پیش‌نویس‌ها', 'verified' => 'قطعی', 'ambiguous' => 'مبهم', 'unmatched' => 'بدون نشانگر'] as $key => $label) : ?>
                <a href="<?php echo esc_url(add_query_arg(['format' => 'csv', 'scope' => $key, 'page' => false], $request_uri)); ?>"><?php echo bmd_h($label); ?></a>
            <?php endforeach; ?>
            <span class="small">همه‌ی پست‌های <code>post</code> با وضعیت <code>draft</code> بررسی شده‌اند؛ بدون نشانگر به معنی رد قطعیِ منبع نیست.</span>
        </div>
        <p class="small">در گزارش محلی، «بدون متای رسانه» یعنی یکی از کلیدهای شناخته‌شده پیدا نشده؛ لینک ممکن است در فیلد سفارشی دیگری باشد. «عنوان تکراری» فقط هشدار بررسی است، نه پیشنهاد ادغام یا حذف.</p>
    </section>

    <section class="card table-wrap">
        <table>
            <thead><tr><th>ID / عنوان</th><th>منبع</th><th>نوع</th><th>دسته‌ها</th><th>خواننده / اثر</th><th>رسانه</th><th>موارد بازبینی</th><th>پیشنهاد برای بازبینی (نه اجرا)</th><th>ویرایش</th></tr></thead>
            <tbody>
            <?php if (!$page_rows) : ?>
                <tr><td colspan="9">برای این فیلتر نامزدی پیدا نشد.</td></tr>
            <?php endif; ?>
            <?php foreach ($page_rows as $row) : ?>
                <tr>
                    <td class="title"><b><?php echo number_format_i18n($row['id']); ?></b><br><?php echo bmd_h($row['title']); ?><br><span class="small">وضعیت: <?php echo bmd_h($row['status']); ?> · تغییر: <?php echo bmd_h($row['post_modified']); ?></span></td>
                    <td><span class="<?php echo bmd_h($row['source_confidence']); ?>"><?php echo $row['source_confidence'] === 'verified' ? 'تأییدشده' : ($row['source_confidence'] === 'ambiguous' ? 'مبهم' : 'بدون نشانگر'); ?></span><br><span class="small"><?php echo bmd_h($row['source_via']); ?></span><br>
                        <?php if ($row['source_url'] !== '' && bmd_is_mybia_url($row['source_url'])) : ?><a href="<?php echo esc_url($row['source_url']); ?>" target="_blank" rel="noopener">صفحه‌ی مبدأ ↗</a><?php elseif ($row['source_url'] !== '') : ?><span class="small"><?php echo bmd_h($row['source_url']); ?></span><?php else : ?><span class="small">لینک مبدأ ثبت نشده</span><?php endif; ?>
                    </td>
                    <td><?php echo bmd_h($row['type']); ?><?php if ($row['derived_type'] !== '' && $row['derived_type'] !== $row['type']) : ?><br><span class="small">تشخیص از لینک/متا: <?php echo bmd_h($row['derived_type']); ?></span><?php endif; ?><?php if ($row['postsaz_type'] !== '') : ?><br><span class="small">_postsaz_type: <?php echo bmd_h($row['postsaz_type']); ?></span><?php endif; ?></td>
                    <td><?php echo bmd_h($row['categories'] !== '' ? $row['categories'] : '—'); ?></td>
                    <td><?php echo bmd_h(trim($row['artist'] . ' / ' . $row['song'], ' /') ?: '—'); ?></td>
                    <td><span class="<?php echo $row['has_featured_image'] === 'yes' ? 'yes' : 'no'; ?>">تصویر: <?php echo $row['has_featured_image'] === 'yes' ? 'دارد' : 'ندارد'; ?></span><br><span class="<?php echo $row['has_audio_meta'] === 'yes' ? 'yes' : 'no'; ?>">صوت: <?php echo $row['has_audio_meta'] === 'yes' ? 'متا دارد' : 'متای شناخته‌شده ندارد'; ?></span><br><span class="small">متن: <?php echo number_format_i18n($row['content_chars']); ?> نویسه</span></td>
                    <td class="issues"><?php echo $row['issues'] ? bmd_h(implode('، ', array_map(function ($issue) use ($issue_labels) { return isset($issue_labels[$issue]) ? $issue_labels[$issue] : $issue; }, $row['issues']))) : '—'; ?></td>
                    <td><?php echo bmd_h(implode(' ', $row['recommendations'])); ?></td>
                    <td><?php if ($row['edit_link'] !== '') : ?><a href="<?php echo esc_url($row['edit_link']); ?>" target="_blank" rel="noopener">ویرایش ↗</a><?php endif; ?><br><?php if ($row['permalink'] !== '') : ?><a class="small" href="<?php echo esc_url($row['permalink']); ?>" target="_blank" rel="noopener">پیش‌نمایش</a><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <div class="pager">
            <a class="<?php echo $page <= 1 ? 'disabled' : ''; ?>" href="<?php echo esc_url(add_query_arg(['scope' => $scope, 'page' => max(1, $page - 1), 'format' => false], $request_uri)); ?>">← قبلی</a>
            <span>صفحه‌ی <?php echo number_format_i18n($page); ?> از <?php echo number_format_i18n($total_pages); ?> · <?php echo number_format_i18n(count($filtered)); ?> نامزد</span>
            <a class="<?php echo $page >= $total_pages ? 'disabled' : ''; ?>" href="<?php echo esc_url(add_query_arg(['scope' => $scope, 'page' => min($total_pages, $page + 1), 'format' => false], $request_uri)); ?>">بعدی →</a>
        </div>
    </section>
</main>
</body>
</html>
