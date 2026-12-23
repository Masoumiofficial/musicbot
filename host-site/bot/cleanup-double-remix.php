<?php
/**
 * پیش‌نمایش و اصلاح نامک پست‌هایی که پسوند نوع (ریمیکس/آلبوم/ویدیو) در آن‌ها تکرار شده است
 *
 * آدرس: /bot/cleanup-double-remix.php
 * دسترسی فقط با همان Basic Auth ربات است. صفحه در ابتدا فقط فهرست می‌کند؛ اصلاح فقط با انتخاب پست‌ها،
 * nonce معتبر و نوشتن عبارت «اصلاح» انجام می‌شود. فقط post_name عوض می‌شود؛ خود پست حذف نمی‌شود.
 * بعد از پایان کار، این ابزار یک‌باره را از هاست پاک کنید.
 */
include_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
bm_require_auth('اصلاح نامک‌های تکراری');
require_once dirname(__DIR__) . '/wp-load.php';

nocache_headers();
header('Content-Type: text/html; charset=utf-8');

/** نوع پسوند تکراری در انتهای نامک را برمی‌گرداند؛ فقط suffixهای پست‌ساز */
function bmcr_duplicate_suffix($slug) {
    foreach (['remix', 'album', 'video'] as $suffix) {
        $quoted = preg_quote($suffix, '/');
        if (preg_match('/(?:^|-)'. $quoted . '(?:-' . $quoted . ')+(?:-\d+)?$/i', (string) $slug)) {
            return $suffix;
        }
    }
    return '';
}

/** فقط پست‌های فعال با پسوند انتهایی تکراریِ remix/album/video را پیدا می‌کند */
function bmcr_candidates() {
    global $wpdb;
    $like_remix = '%' . $wpdb->esc_like('remix-remix') . '%';
    $like_album = '%' . $wpdb->esc_like('album-album') . '%';
    $like_video = '%' . $wpdb->esc_like('video-video') . '%';
    $sql        = $wpdb->prepare(
        "SELECT ID, post_title, post_name, post_status, post_date, post_type, post_parent
         FROM {$wpdb->posts}
         WHERE post_type = %s
           AND post_status IN ('publish', 'draft', 'pending', 'future', 'private')
           AND (post_name LIKE %s OR post_name LIKE %s OR post_name LIKE %s)
         ORDER BY ID DESC",
        'post',
        $like_remix,
        $like_album,
        $like_video
    );
    $rows = (array) $wpdb->get_results($sql);
    $out  = [];
    foreach ($rows as $row) {
        $suffix = bmcr_duplicate_suffix($row->post_name);
        if ($suffix !== '') {
            $row->bmcr_suffix = $suffix;
            $out[] = $row;
        }
    }
    return $out;
}

/** یک پسوند تکراری را نگه می‌دارد و اگر مقصد گرفته شده باشد، نامک یکتای وردپرس را می‌دهد */
function bmcr_target_slug($post) {
    $suffix = bmcr_duplicate_suffix($post->post_name);
    if ($suffix === '') {
        return '';
    }
    $quoted = preg_quote($suffix, '/');
    $target = preg_replace('/(?:-' . $quoted . '){2,}(-\d+)?$/i', '-' . $suffix . '$1', (string) $post->post_name);
    if (!is_string($target) || $target === '' || $target === (string) $post->post_name) {
        return '';
    }
    return wp_unique_post_slug(
        $target,
        (int) $post->ID,
        (string) $post->post_status,
        (string) $post->post_type,
        (int) $post->post_parent
    );
}

function bmcr_h($value) {
    return esc_html((string) $value);
}

$bmcr_messages = [];
$bmcr_errors   = [];
$bmcr_method   = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
$bmcr_action   = isset($_POST['bmcr_action']) ? (string) wp_unslash($_POST['bmcr_action']) : '';

if ($bmcr_method === 'POST' && $bmcr_action === 'fix') {
    $bmcr_nonce = isset($_POST['bmcr_nonce']) ? (string) wp_unslash($_POST['bmcr_nonce']) : '';
    $bmcr_word  = isset($_POST['bmcr_confirm']) ? trim((string) wp_unslash($_POST['bmcr_confirm'])) : '';
    if (!wp_verify_nonce($bmcr_nonce, 'bmcr_fix_double_kind_slugs')) {
        $bmcr_errors[] = 'فرم منقضی یا نامعتبر است؛ صفحه را تازه کنید و دوباره تلاش کنید.';
    } elseif ($bmcr_word !== 'اصلاح') {
        $bmcr_errors[] = 'برای تأیید، دقیقاً عبارت «اصلاح» را وارد کنید.';
    } else {
        $bmcr_candidates = bmcr_candidates();
        $bmcr_allowed    = [];
        foreach ($bmcr_candidates as $bmcr_row) {
            $bmcr_allowed[(int) $bmcr_row->ID] = $bmcr_row;
        }
        $bmcr_requested = isset($_POST['post_ids']) ? (array) wp_unslash($_POST['post_ids']) : [];
        $bmcr_ids       = [];
        foreach ($bmcr_requested as $bmcr_id) {
            $bmcr_id = (int) $bmcr_id;
            if ($bmcr_id > 0 && isset($bmcr_allowed[$bmcr_id])) {
                $bmcr_ids[$bmcr_id] = $bmcr_id;
            }
        }
        if (empty($bmcr_ids)) {
            $bmcr_errors[] = 'هیچ‌کدام از پست‌های انتخاب‌شده نامک تکراری ندارند.';
        } else {
            foreach ($bmcr_ids as $bmcr_id) {
                $bmcr_post   = $bmcr_allowed[$bmcr_id];
                $bmcr_target = bmcr_target_slug($bmcr_post);
                if ($bmcr_target === '') {
                    $bmcr_errors[] = 'نامک مقصد برای پست ID ' . $bmcr_id . ' ساخته نشد؛ تغییری اعمال نشد.';
                    continue;
                }
                $bmcr_result = wp_update_post([
                    'ID'        => $bmcr_id,
                    'post_name' => $bmcr_target,
                ], true);
                if (is_wp_error($bmcr_result) || !$bmcr_result) {
                    $bmcr_detail = is_wp_error($bmcr_result) ? ': ' . $bmcr_result->get_error_message() : '';
                    $bmcr_errors[] = 'اصلاح نامک پست ID ' . $bmcr_id . ' ناموفق بود' . $bmcr_detail . '؛ خود پست حذف نشد.';
                } else {
                    $bmcr_saved = get_post($bmcr_id);
                    $bmcr_saved_slug = $bmcr_saved ? (string) $bmcr_saved->post_name : $bmcr_target;
                    $bmcr_messages[] = 'نامک پست ID ' . $bmcr_id . ' اصلاح شد: ' . $bmcr_post->post_name . ' → ' . $bmcr_saved_slug;
                }
            }
        }
    }
}

$bmcr_candidates = bmcr_candidates();
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>اصلاح نامک‌های تکراری ریمیکس، آلبوم و ویدیو</title>
<style>
body{font-family:Tahoma,Arial,sans-serif;background:#f5f6fa;color:#1d2433;margin:0;padding:24px;line-height:1.8}
main{max-width:1100px;margin:0 auto;background:#fff;border:1px solid #e2e6ef;border-radius:14px;padding:24px;box-shadow:0 8px 28px #1725540d}
h1{font-size:22px;margin:0 0 12px}.note{background:#eaf4ff;border:1px solid #b8d7f4;border-radius:9px;padding:12px;margin:14px 0}
.good{background:#ecfdf3;border:1px solid #a7e0bb;padding:10px;border-radius:8px;margin:8px 0}.bad{background:#fff1f0;border:1px solid #f3b2ad;padding:10px;border-radius:8px;margin:8px 0}
table{width:100%;border-collapse:collapse;margin:18px 0}th,td{border-bottom:1px solid #e6e8ee;padding:9px;text-align:right;vertical-align:top}th{background:#f8f9fc}
code{direction:ltr;unicode-bidi:embed;background:#f0f2f6;padding:2px 5px;border-radius:4px}.confirm{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-top:16px}
input[type=text]{padding:10px;border:1px solid #cbd1dc;border-radius:7px;min-width:160px}button{padding:10px 16px;border:0;border-radius:7px;background:#1762a8;color:#fff;font-weight:bold;cursor:pointer}button:hover{background:#124a80}
a{color:#175fc1}small{color:#606879}
</style>
</head>
<body>
<main>
<h1>اصلاح نامک‌های تکراری ریمیکس، آلبوم و ویدیو</h1>
<p>این ابزار فقط نامک‌هایی را نشان می‌دهد که با دو یا چند <code>-remix</code>، <code>-album</code> یا <code>-video</code> پشت سر هم تمام می‌شوند. ابتدا فهرست و نامک مقصد را بررسی کنید؛ هیچ تغییری خودکار اعمال نمی‌شود.</p>
<div class="note">با تأیید، فقط نامک URL همان پست اصلاح می‌شود؛ شناسه، عنوان، متن، دسته‌ها، فایل‌ها و متاها باقی می‌مانند (زمان ویرایش وردپرس ممکن است به‌روز شود). اگر نامکِ بدون تکرار قبلاً استفاده شده باشد، وردپرس برای یکتا ماندن URL عددی مثل <code>-2</code> اضافه می‌کند.</div>
<?php foreach ($bmcr_messages as $bmcr_message) : ?>
<div class="good"><?php echo bmcr_h($bmcr_message); ?></div>
<?php endforeach; ?>
<?php foreach ($bmcr_errors as $bmcr_error) : ?>
<div class="bad"><?php echo bmcr_h($bmcr_error); ?></div>
<?php endforeach; ?>
<?php if (empty($bmcr_candidates)) : ?>
<p><strong>نامک تکراری برای ریمیکس، آلبوم یا ویدیو پیدا نشد.</strong></p>
<?php else : ?>
<p><strong><?php echo (int) count($bmcr_candidates); ?></strong> پست پیدا شد. فقط مواردی را که می‌خواهید نامک‌شان اصلاح شود تیک بزنید:</p>
<form method="post" onsubmit="return confirm('فقط نامک URL پست‌های انتخاب‌شده اصلاح شود؟ خود پست حذف نمی‌شود.');">
<input type="hidden" name="bmcr_action" value="fix">
<?php wp_nonce_field('bmcr_fix_double_kind_slugs', 'bmcr_nonce'); ?>
<table>
<thead><tr><th><label for="bmcr_select_all"><input id="bmcr_select_all" type="checkbox"> انتخاب همه</label></th><th>ID</th><th>نوع پسوند</th><th>عنوان</th><th>نامک فعلی</th><th>نامک مقصد</th><th>وضعیت / تاریخ</th><th>لینک فعلی</th></tr></thead>
<tbody>
<?php foreach ($bmcr_candidates as $bmcr_row) : $bmcr_preview_slug = bmcr_target_slug($bmcr_row); ?>
<tr>
<td><input type="checkbox" name="post_ids[]" value="<?php echo (int) $bmcr_row->ID; ?>"></td>
<td><?php echo (int) $bmcr_row->ID; ?></td>
<td><?php echo bmcr_h($bmcr_row->bmcr_suffix); ?></td>
<td><?php echo bmcr_h($bmcr_row->post_title); ?></td>
<td><code><?php echo bmcr_h($bmcr_row->post_name); ?></code></td>
<td><code><?php echo bmcr_h($bmcr_preview_slug !== '' ? $bmcr_preview_slug : 'نامک مقصد ساخته نشد'); ?></code></td>
<td><?php echo bmcr_h($bmcr_row->post_status . ' / ' . $bmcr_row->post_date); ?></td>
<td><a href="<?php echo esc_url(get_permalink((int) $bmcr_row->ID)); ?>" target="_blank" rel="noopener">باز کردن</a></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<div class="confirm">
<label for="bmcr_confirm">برای تأیید عبارت <code>اصلاح</code> را بنویسید:</label>
<input id="bmcr_confirm" type="text" name="bmcr_confirm" autocomplete="off" required>
<button type="submit">اصلاح نامک موارد انتخاب‌شده</button>
</div>
</form>
<?php endif; ?>
<script>
(function () {
    var all = document.getElementById('bmcr_select_all');
    if (!all) {
        return;
    }
    var rows = Array.prototype.slice.call(document.querySelectorAll('input[name="post_ids[]"]'));
    function syncAll() {
        var selected = rows.filter(function (row) { return row.checked; }).length;
        all.checked = rows.length > 0 && selected === rows.length;
        all.indeterminate = selected > 0 && selected < rows.length;
    }
    all.addEventListener('change', function () {
        rows.forEach(function (row) { row.checked = all.checked; });
        all.indeterminate = false;
    });
    rows.forEach(function (row) { row.addEventListener('change', syncAll); });
})();
</script>
<p><small>فقط پست‌های منتشرشده یا در حال ویرایش بررسی می‌شوند؛ پست‌های زباله‌دان دست‌نخورده می‌مانند. پس از پایان، فایل این ابزار یک‌باره را از هاست پاک کنید.</small></p>
</main>
</body>
</html>
