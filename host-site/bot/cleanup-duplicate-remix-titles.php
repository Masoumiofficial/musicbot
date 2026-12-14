<?php
/**
 * بازبینی و حذف واژه‌ی تکراری «ریمیکس / Remix» از عنوان پست‌های دسته‌ی remix.
 *
 * آدرس: /bot/cleanup-duplicate-remix-titles.php
 * این ابزار فقط پست‌های منتشرشده‌ی دسته‌ی موجود با نامک remix را بررسی می‌کند.
 * ابتدا نام فعلی و پیشنهاد را نشان می‌دهد؛ هیچ تغییری تا انتخاب موردها، nonce معتبر
 * و نوشتن دقیق عبارت «اصلاح» انجام نمی‌شود. فقط post_title و متای عنوان SEO (اگر تکراری باشد)
 * اصلاح می‌شوند؛ پست، نامک، محتوا، دسته‌ها، رسانه‌ها و سایر متاها حذف یا ویرایش نمی‌شوند.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
bm_require_auth('اصلاح عنوان ریمیکس‌های تکراری');
require_once dirname(__DIR__) . '/wp-load.php';

if (function_exists('nocache_headers')) {
    nocache_headers();
}
header('X-Robots-Tag: noindex, nofollow', true);
header('Content-Type: text/html; charset=utf-8');

/** الگوی واژه‌های فارسی/انگلیسیِ تکراری و مجاور؛ نشانه‌گذاری میانشان هم پذیرفته می‌شود. */
function bmrt_duplicate_remix_pattern() {
    return '/(?<![\p{L}\p{N}])(?<word>ریمیکس|remix)(?:[\s\p{Z}\x{200C}\x{200D}\p{P}]+(?:ریمیکس|remix))+(?![\p{L}\p{N}])(?<tail>[\s\p{Z}]*)/iu';
}

/** عنوان پیشنهادی؛ اگر تکراری نبود null برمی‌گرداند. */
function bmrt_corrected_title($title) {
    $title   = (string) $title;
    $pattern = bmrt_duplicate_remix_pattern();
    if (!preg_match($pattern, $title)) {
        return null;
    }
    $clean = preg_replace_callback($pattern, function ($match) {
        return $match['word'] . (!empty($match['tail']) ? ' ' : '');
    }, $title);
    return is_string($clean) ? trim($clean) : null;
}

/** متاهای عنوان SEO که اسکریپت پست‌ساز/افزونه‌های متداول سایت استفاده می‌کنند. */
function bmrt_seo_title_meta_keys() {
    return ['rank_math_title' => 'Rank Math', '_yoast_wpseo_title' => 'Yoast'];
}

/** عنوان‌های SEO دارای همان تکرار را برای پیش‌نمایش و اصلاح می‌خواند. */
function bmrt_seo_title_changes($post_id) {
    $changes = [];
    foreach (bmrt_seo_title_meta_keys() as $key => $label) {
        $value = get_post_meta((int) $post_id, $key, true);
        if (!is_scalar($value) || trim((string) $value) === '') {
            continue;
        }
        $value = (string) $value;
        $next  = bmrt_corrected_title($value);
        if ($next !== null && $next !== $value) {
            $changes[$key] = ['label' => $label, 'before' => $value, 'after' => $next];
        }
    }
    return $changes;
}

/** اثرانگشت عنوان و متاهای SEO؛ از اعمال فرم قدیمی روی داده‌ای که عوض شده جلوگیری می‌کند. */
function bmrt_record_fingerprint($post_id, $title) {
    $values = [(string) $title];
    foreach (bmrt_seo_title_meta_keys() as $key => $label) {
        $value = get_post_meta((int) $post_id, $key, true);
        $values[] = $key . "\0" . (is_scalar($value) ? (string) $value : '');
    }
    return hash('sha256', implode("\0", $values));
}

/** پست‌های منتشرشده‌ی دسته‌ی remix که عنوان یا عنوان SEO آن‌ها واژه‌ی ریمیکس را تکرار می‌کند. */
function bmrt_candidates($term_id) {
    global $wpdb;
    $sql = $wpdb->prepare(
        "SELECT DISTINCT p.ID, p.post_title, p.post_name, p.post_status, p.post_date
         FROM {$wpdb->posts} AS p
         INNER JOIN {$wpdb->term_relationships} AS tr ON tr.object_id = p.ID
         INNER JOIN {$wpdb->term_taxonomy} AS tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
         WHERE p.post_type = %s
           AND p.post_status = %s
           AND tt.taxonomy = %s
           AND tt.term_id = %d
         ORDER BY p.ID DESC",
        'post',
        'publish',
        'category',
        (int) $term_id
    );
    $posts = (array) $wpdb->get_results($sql);
    if ($posts && function_exists('update_meta_cache')) {
        update_meta_cache('post', array_map(function ($post) { return (int) $post->ID; }, $posts));
    }
    $out = [];
    foreach ($posts as $post) {
        $corrected = bmrt_corrected_title($post->post_title);
        $seo_changes = bmrt_seo_title_changes((int) $post->ID);
        if (($corrected === null || $corrected === (string) $post->post_title) && !$seo_changes) {
            continue;
        }
        $post->bmrt_corrected_title = ($corrected !== null && $corrected !== (string) $post->post_title)
            ? $corrected
            : (string) $post->post_title;
        $post->bmrt_seo_changes = $seo_changes;
        $out[] = $post;
    }
    return $out;
}

function bmrt_h($value) {
    return esc_html((string) $value);
}

$bmrt_term = get_term_by('slug', 'remix', 'category');
$bmrt_term_id = ($bmrt_term && !is_wp_error($bmrt_term)) ? (int) $bmrt_term->term_id : 0;
$bmrt_errors = [];
$bmrt_messages = [];
$bmrt_method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
$bmrt_action = isset($_POST['bmrt_action']) && is_scalar($_POST['bmrt_action'])
    ? (string) wp_unslash($_POST['bmrt_action'])
    : '';

$bmrt_requested_page = 1;
if (isset($_POST['page']) && is_scalar($_POST['page'])) {
    $bmrt_requested_page = max(1, (int) wp_unslash($_POST['page']));
} elseif (isset($_GET['page']) && is_scalar($_GET['page'])) {
    $bmrt_requested_page = max(1, (int) wp_unslash($_GET['page']));
}

if ($bmrt_method === 'POST' && $bmrt_action === 'fix') {
    $bmrt_nonce = isset($_POST['bmrt_nonce']) && is_scalar($_POST['bmrt_nonce'])
        ? (string) wp_unslash($_POST['bmrt_nonce'])
        : '';
    $bmrt_confirm = isset($_POST['bmrt_confirm']) && is_scalar($_POST['bmrt_confirm'])
        ? trim((string) wp_unslash($_POST['bmrt_confirm']))
        : '';

    if (!$bmrt_term_id) {
        $bmrt_errors[] = 'دسته‌ی موجود با نامک remix پیدا نشد؛ هیچ تغییری اعمال نشد.';
    } elseif (!wp_verify_nonce($bmrt_nonce, 'bmrt_fix_duplicate_remix_titles')) {
        $bmrt_errors[] = 'فرم منقضی یا نامعتبر است؛ صفحه را تازه کنید و دوباره تلاش کنید.';
    } elseif ($bmrt_confirm !== 'اصلاح') {
        $bmrt_errors[] = 'برای تأیید، دقیقاً عبارت «اصلاح» را وارد کنید.';
    } else {
        $bmrt_fresh_candidates = bmrt_candidates($bmrt_term_id);
        $bmrt_allowed = [];
        foreach ($bmrt_fresh_candidates as $bmrt_row) {
            $bmrt_allowed[(int) $bmrt_row->ID] = $bmrt_row;
        }

        $bmrt_requested_ids = isset($_POST['post_ids']) && is_array($_POST['post_ids'])
            ? (array) wp_unslash($_POST['post_ids'])
            : [];
        $bmrt_title_hashes = isset($_POST['title_hash']) && is_array($_POST['title_hash'])
            ? (array) wp_unslash($_POST['title_hash'])
            : [];
        $bmrt_ids = [];
        foreach ($bmrt_requested_ids as $bmrt_raw_id) {
            $bmrt_id = (int) $bmrt_raw_id;
            if ($bmrt_id > 0 && isset($bmrt_allowed[$bmrt_id])) {
                $bmrt_ids[$bmrt_id] = $bmrt_id;
            }
        }

        if (!$bmrt_ids) {
            $bmrt_errors[] = 'هیچ‌کدام از پست‌های انتخاب‌شده هنوز عنوان یا عنوان SEO تکراری ندارند.';
        } else {
            foreach ($bmrt_ids as $bmrt_id) {
                $bmrt_post = $bmrt_allowed[$bmrt_id];
                $bmrt_sent_hash = isset($bmrt_title_hashes[$bmrt_id]) && is_scalar($bmrt_title_hashes[$bmrt_id])
                    ? (string) $bmrt_title_hashes[$bmrt_id]
                    : '';
                $bmrt_live_hash = bmrt_record_fingerprint($bmrt_id, (string) $bmrt_post->post_title);
                if ($bmrt_sent_hash === '' || !hash_equals($bmrt_live_hash, $bmrt_sent_hash)) {
                    $bmrt_errors[] = 'عنوان پست ID ' . $bmrt_id . ' از زمان بازشدن فرم تغییر کرده است؛ صفحه را تازه کنید.';
                    continue;
                }
                $bmrt_target_title = bmrt_corrected_title($bmrt_post->post_title);
                $bmrt_title_changed = $bmrt_target_title !== null && $bmrt_target_title !== (string) $bmrt_post->post_title;
                if ($bmrt_title_changed) {
                    $bmrt_result = wp_update_post([
                        'ID'         => $bmrt_id,
                        'post_title' => $bmrt_target_title,
                        'post_name'  => (string) $bmrt_post->post_name,
                    ], true);
                    if (is_wp_error($bmrt_result) || !$bmrt_result) {
                        $bmrt_detail = is_wp_error($bmrt_result) ? ': ' . $bmrt_result->get_error_message() : '';
                        $bmrt_errors[] = 'اصلاح عنوان پست ID ' . $bmrt_id . ' ناموفق بود' . $bmrt_detail . '؛ متاهای SEO تغییر نکردند و پست حذف نشد.';
                        continue;
                    }
                }

                $bmrt_changed_fields = [];
                if ($bmrt_title_changed) {
                    $bmrt_changed_fields[] = 'عنوان پست';
                }
                foreach (bmrt_seo_title_changes($bmrt_id) as $bmrt_meta_key => $bmrt_change) {
                    update_post_meta($bmrt_id, $bmrt_meta_key, $bmrt_change['after']);
                    $bmrt_saved_meta = get_post_meta($bmrt_id, $bmrt_meta_key, true);
                    if ((string) $bmrt_saved_meta === (string) $bmrt_change['after']) {
                        $bmrt_changed_fields[] = 'عنوان SEO ' . $bmrt_change['label'];
                    } else {
                        $bmrt_errors[] = 'عنوان پست ID ' . $bmrt_id . ' اصلاح شد، اما ذخیره‌ی ' . $bmrt_change['label'] . ' تأیید نشد.';
                    }
                }
                if (!$bmrt_changed_fields) {
                    $bmrt_errors[] = 'برای پست ID ' . $bmrt_id . ' مورد تکراری باقی نمانده بود؛ تغییری اعمال نشد.';
                    continue;
                }
                $bmrt_saved = get_post($bmrt_id);
                $bmrt_saved_title = $bmrt_saved ? (string) $bmrt_saved->post_title : (string) ($bmrt_target_title !== null ? $bmrt_target_title : $bmrt_post->post_title);
                $bmrt_messages[] = 'پست ID ' . $bmrt_id . ': ' . implode(' و ', $bmrt_changed_fields) . ' اصلاح شد؛ عنوان اکنون «' . $bmrt_saved_title . '» است. پست حذف نشد.';
            }
        }
    }
}

$bmrt_candidates = [];
if ($bmrt_term_id) {
    $bmrt_candidates = bmrt_candidates($bmrt_term_id);
    if (!empty($wpdb->last_error)) {
        $bmrt_errors[] = 'خواندن فهرست نامزدها از وردپرس ناموفق بود: ' . $wpdb->last_error;
        $bmrt_candidates = [];
    }
}
$bmrt_per_page = 50;
$bmrt_total_pages = max(1, (int) ceil(count($bmrt_candidates) / $bmrt_per_page));
$bmrt_page = min($bmrt_requested_page, $bmrt_total_pages);
$bmrt_page_candidates = array_slice($bmrt_candidates, ($bmrt_page - 1) * $bmrt_per_page, $bmrt_per_page);
$bmrt_request_uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : 'cleanup-duplicate-remix-titles.php';
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>بازبینی عنوان‌های ریمیکس تکراری</title>
<style>
body{font-family:Tahoma,Arial,sans-serif;background:#f5f6fa;color:#1d2433;margin:0;padding:24px;line-height:1.9}main{max-width:1250px;margin:0 auto;background:#fff;border:1px solid #e2e6ef;border-radius:14px;padding:24px;box-shadow:0 8px 28px #1725540d}h1{font-size:22px;margin:0 0 12px}.note{background:#eaf4ff;border:1px solid #b8d7f4;border-radius:9px;padding:12px;margin:14px 0}.good{background:#ecfdf3;border:1px solid #a7e0bb;padding:10px;border-radius:8px;margin:8px 0}.bad{background:#fff1f0;border:1px solid #f3b2ad;padding:10px;border-radius:8px;margin:8px 0}table{width:100%;border-collapse:collapse;margin:18px 0}th,td{border-bottom:1px solid #e6e8ee;padding:9px;text-align:right;vertical-align:top}th{background:#f8f9fc}code{direction:ltr;unicode-bidi:embed;background:#f0f2f6;padding:2px 5px;border-radius:4px}.old{color:#9b2c2c}.new{color:#087443}.confirm,.pager{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-top:16px}input[type=text]{padding:10px;border:1px solid #cbd1dc;border-radius:7px;min-width:160px}button,.page-link{padding:10px 16px;border:0;border-radius:7px;background:#1762a8;color:#fff;font-weight:bold;cursor:pointer;text-decoration:none}button:hover,.page-link:hover{background:#124a80}.pager{justify-content:space-between}a{color:#175fc1}small{color:#606879}.table-wrap{overflow-x:auto}
</style>
</head>
<body>
<main>
<h1>بازبینی عنوان‌های ریمیکس تکراری</h1>
<p>این ابزار فقط پست‌های <strong>منتشرشده</strong> در دسته‌ی موجود با نامک <code>remix</code> را بررسی می‌کند و عنوان‌هایی را نشان می‌دهد که «ریمیکس ریمیکس» یا «Remix Remix» در آن‌ها پشت‌سرهم آمده است.</p>
<div class="note"><strong>فقط عنوان پست و عنوان متای SEO که خودش تکرار دارد اصلاح می‌شود؛ پست حذف نمی‌شود.</strong> نامک و نشانی پست، متن، دسته‌ها، فایل‌ها و سایر متاها دست‌نخورده می‌مانند. هر پیشنهاد را جداگانه بررسی کنید؛ تا انتخاب موارد و تأیید صریح شما هیچ تغییری انجام نمی‌شود.</div>
<?php foreach ($bmrt_messages as $bmrt_message) : ?><div class="good"><?php echo bmrt_h($bmrt_message); ?></div><?php endforeach; ?>
<?php foreach ($bmrt_errors as $bmrt_error) : ?><div class="bad"><?php echo bmrt_h($bmrt_error); ?></div><?php endforeach; ?>
<?php if (!$bmrt_term_id) : ?>
<div class="bad">دسته‌ی موجود با نامک <code>remix</code> پیدا نشد؛ ابزار برای جلوگیری از تغییر دسته‌ی اشتباه متوقف شده است.</div>
<?php elseif (empty($bmrt_candidates)) : ?>
<p><strong>عنوان تکراری در پست‌های منتشرشده‌ی دسته‌ی remix پیدا نشد.</strong></p>
<?php else : ?>
<p><strong><?php echo number_format_i18n(count($bmrt_candidates)); ?></strong> عنوان نیازمند بازبینی پیدا شد. صفحه‌ی <?php echo number_format_i18n($bmrt_page); ?> از <?php echo number_format_i18n($bmrt_total_pages); ?>:</p>
<div class="table-wrap">
<form method="post" action="<?php echo esc_url($bmrt_request_uri); ?>" onsubmit="return confirm('فقط عنوان موارد انتخاب‌شده اصلاح شود؟ خود پست‌ها حذف نمی‌شوند.');">
<input type="hidden" name="bmrt_action" value="fix">
<input type="hidden" name="page" value="<?php echo (int) $bmrt_page; ?>">
<?php wp_nonce_field('bmrt_fix_duplicate_remix_titles', 'bmrt_nonce'); ?>
<table>
<thead><tr><th><label for="bmrt_select_all"><input id="bmrt_select_all" type="checkbox"> انتخاب همه‌ی این صفحه</label></th><th>ID / تاریخ</th><th>عنوان فعلی</th><th>پیشنهاد عنوان پست</th><th>عنوان SEO ذخیره‌شده</th><th>لینک فعلی</th></tr></thead>
<tbody>
<?php foreach ($bmrt_page_candidates as $bmrt_row) : ?>
<tr>
<td><input type="checkbox" name="post_ids[]" value="<?php echo (int) $bmrt_row->ID; ?>"><input type="hidden" name="title_hash[<?php echo (int) $bmrt_row->ID; ?>]" value="<?php echo esc_attr(bmrt_record_fingerprint((int) $bmrt_row->ID, (string) $bmrt_row->post_title)); ?>"></td>
<td><?php echo number_format_i18n((int) $bmrt_row->ID); ?><br><small><?php echo bmrt_h($bmrt_row->post_date); ?></small></td>
<td class="old"><?php echo bmrt_h($bmrt_row->post_title); ?></td>
<td class="new"><?php echo bmrt_h($bmrt_row->bmrt_corrected_title); ?><?php if ($bmrt_row->bmrt_corrected_title === (string) $bmrt_row->post_title) : ?><br><small>عنوان پست بدون تغییر می‌ماند</small><?php endif; ?></td>
<td><?php if (!empty($bmrt_row->bmrt_seo_changes)) : ?><?php foreach ($bmrt_row->bmrt_seo_changes as $bmrt_key => $bmrt_change) : ?><strong><?php echo bmrt_h($bmrt_change['label']); ?>:</strong> <span class="old"><?php echo bmrt_h($bmrt_change['before']); ?></span> ← <span class="new"><?php echo bmrt_h($bmrt_change['after']); ?></span><br><?php endforeach; ?><?php else : ?><small>عنوان SEO تکراری ندارد</small><?php endif; ?></td>
<td><a href="<?php echo esc_url(get_permalink((int) $bmrt_row->ID)); ?>" target="_blank" rel="noopener">باز کردن ↗</a></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<div class="confirm"><label for="bmrt_confirm">برای تأیید عبارت <code>اصلاح</code> را بنویسید:</label><input id="bmrt_confirm" type="text" name="bmrt_confirm" autocomplete="off" required><button type="submit">اصلاح عنوان‌های انتخاب‌شده</button></div>
</form>
</div>
<div class="pager">
<?php if ($bmrt_page > 1) : ?><a class="page-link" href="<?php echo esc_url(add_query_arg('page', $bmrt_page - 1, $bmrt_request_uri)); ?>">صفحه‌ی قبل</a><?php else : ?><span></span><?php endif; ?>
<span>صفحه‌ی <?php echo number_format_i18n($bmrt_page); ?> از <?php echo number_format_i18n($bmrt_total_pages); ?></span>
<?php if ($bmrt_page < $bmrt_total_pages) : ?><a class="page-link" href="<?php echo esc_url(add_query_arg('page', $bmrt_page + 1, $bmrt_request_uri)); ?>">صفحه‌ی بعد</a><?php else : ?><span></span><?php endif; ?>
</div>
<?php endif; ?>
<p><small>فهرست فقط پیشنهاد می‌دهد؛ پست حذف یا URL تغییر نمی‌کند، و هر تغییر عنوان/عنوان SEO فقط برای موارد انتخاب‌شده انجام می‌شود. پس از استقرار، ابتدا نمونه‌ها را بازبینی کنید.</small></p>
</main>
<script>
(function () {
    var all = document.getElementById('bmrt_select_all');
    if (!all) return;
    var rows = Array.prototype.slice.call(document.querySelectorAll('input[name="post_ids[]"]'));
    all.addEventListener('change', function () {
        rows.forEach(function (row) { row.checked = all.checked; });
    });
})();
</script>
</body>
</html>
