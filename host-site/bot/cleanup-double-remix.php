<?php
/**
 * پیش‌نمایش و انتقال پست‌هایی که نامک‌شان پسوند «-remix» را چند بار پشت سر هم دارد به زباله‌دان
 *
 * آدرس: /bot/cleanup-double-remix.php
 * دسترسی فقط با همان Basic Auth ربات است. صفحه در ابتدا فقط فهرست می‌کند؛ حذف فقط با انتخاب پست‌ها،
 * nonce معتبر و نوشتن عبارت «انتقال» انجام می‌شود. پست‌ها دائمی پاک نمی‌شوند و در زباله‌دان می‌مانند.
 * بعد از پایان کار، این ابزار یک‌باره را از هاست پاک کنید.
 */
include_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
bm_require_auth('پاک‌سازی نامک ریمیکس');
require_once dirname(__DIR__) . '/wp-load.php';

nocache_headers();
header('Content-Type: text/html; charset=utf-8');

/** فقط پست‌های فعال با دو یا چند پسوند انتهایی -remix را پیدا می‌کند */
function bmcr_candidates() {
    global $wpdb;
    $like = '%' . $wpdb->esc_like('remix-remix') . '%';
    $sql  = $wpdb->prepare(
        "SELECT ID, post_title, post_name, post_status, post_date
         FROM {$wpdb->posts}
         WHERE post_type = %s
           AND post_status IN ('publish', 'draft', 'pending', 'future', 'private')
           AND post_name LIKE %s
         ORDER BY ID DESC",
        'post',
        $like
    );
    $rows = (array) $wpdb->get_results($sql);
    $out  = [];
    foreach ($rows as $row) {
        // بررسی دوباره در PHP؛ فقط تکرار واقعیِ پسوند در انتهای نامک پذیرفته می‌شود.
        if (preg_match('/(?:^|-)remix(?:-remix)+(?:-\d+)?$/i', (string) $row->post_name)) {
            $out[] = $row;
        }
    }
    return $out;
}

function bmcr_h($value) {
    return esc_html((string) $value);
}

$bmcr_messages = [];
$bmcr_errors   = [];
$bmcr_method   = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
$bmcr_action   = isset($_POST['bmcr_action']) ? (string) wp_unslash($_POST['bmcr_action']) : '';

if ($bmcr_method === 'POST' && $bmcr_action === 'trash') {
    $bmcr_nonce = isset($_POST['bmcr_nonce']) ? (string) wp_unslash($_POST['bmcr_nonce']) : '';
    $bmcr_word  = isset($_POST['bmcr_confirm']) ? trim((string) wp_unslash($_POST['bmcr_confirm'])) : '';
    if (!wp_verify_nonce($bmcr_nonce, 'bmcr_trash_double_remix')) {
        $bmcr_errors[] = 'فرم منقضی یا نامعتبر است؛ صفحه را تازه کنید و دوباره تلاش کنید.';
    } elseif ($bmcr_word !== 'انتقال') {
        $bmcr_errors[] = 'برای تأیید، دقیقاً عبارت «انتقال» را وارد کنید.';
    } elseif (defined('EMPTY_TRASH_DAYS') && (int) EMPTY_TRASH_DAYS <= 0) {
        $bmcr_errors[] = 'زباله‌دان وردپرس غیرفعال است؛ برای جلوگیری از حذف دائمی، هیچ پستی منتقل نشد.';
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
            $bmcr_errors[] = 'هیچ‌کدام از پست‌های انتخاب‌شده در فهرست نامک‌های دوگانه نیستند.';
        } else {
            foreach ($bmcr_ids as $bmcr_id) {
                $bmcr_result = wp_trash_post($bmcr_id);
                if ($bmcr_result) {
                    $bmcr_messages[] = 'پست ID ' . $bmcr_id . ' به زباله‌دان منتقل شد: ' . $bmcr_allowed[$bmcr_id]->post_name;
                } else {
                    $bmcr_errors[] = 'انتقال پست ID ' . $bmcr_id . ' ناموفق بود.';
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
<title>پاک‌سازی نامک‌های دوگانه‌ی ریمیکس</title>
<style>
body{font-family:Tahoma,Arial,sans-serif;background:#f5f6fa;color:#1d2433;margin:0;padding:24px;line-height:1.8}
main{max-width:1100px;margin:0 auto;background:#fff;border:1px solid #e2e6ef;border-radius:14px;padding:24px;box-shadow:0 8px 28px #1725540d}
h1{font-size:22px;margin:0 0 12px}.note{background:#fff8e6;border:1px solid #f0d890;border-radius:9px;padding:12px;margin:14px 0}
.good{background:#ecfdf3;border:1px solid #a7e0bb;padding:10px;border-radius:8px;margin:8px 0}.bad{background:#fff1f0;border:1px solid #f3b2ad;padding:10px;border-radius:8px;margin:8px 0}
table{width:100%;border-collapse:collapse;margin:18px 0}th,td{border-bottom:1px solid #e6e8ee;padding:9px;text-align:right;vertical-align:top}th{background:#f8f9fc}
code{direction:ltr;unicode-bidi:embed;background:#f0f2f6;padding:2px 5px;border-radius:4px}.confirm{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-top:16px}
input[type=text]{padding:10px;border:1px solid #cbd1dc;border-radius:7px;min-width:160px}button{padding:10px 16px;border:0;border-radius:7px;background:#a12828;color:#fff;font-weight:bold;cursor:pointer}button:hover{background:#801f1f}
a{color:#175fc1}small{color:#606879}
</style>
</head>
<body>
<main>
<h1>پاک‌سازی نامک‌های دوگانه‌ی ریمیکس</h1>
<p>این ابزار فقط پست‌هایی را نشان می‌دهد که نامک‌شان با دو یا چند <code>-remix</code> پشت سر هم تمام می‌شود. ابتدا فهرست را بررسی کنید؛ هیچ پستی خودکار پاک نمی‌شود.</p>
<div class="note">پست انتخاب‌شده از سایت عمومی برداشته و به زباله‌دان وردپرس منتقل می‌شود؛ حذف دائمی نیست و از بخش «زباله‌دان» قابل‌بازیابی است. پس از پایان، فایل این ابزار را از هاست پاک کنید.</div>
<?php foreach ($bmcr_messages as $bmcr_message) : ?>
<div class="good"><?php echo bmcr_h($bmcr_message); ?></div>
<?php endforeach; ?>
<?php foreach ($bmcr_errors as $bmcr_error) : ?>
<div class="bad"><?php echo bmcr_h($bmcr_error); ?></div>
<?php endforeach; ?>
<?php if (empty($bmcr_candidates)) : ?>
<p><strong>پستی با نامک دوگانه‌ی «-remix-remix» پیدا نشد.</strong></p>
<?php else : ?>
<p><strong><?php echo (int) count($bmcr_candidates); ?></strong> پست پیدا شد. مواردی را که می‌خواهید از سایت برداشته شوند تیک بزنید:</p>
<form method="post" onsubmit="return confirm('پست‌های انتخاب‌شده از سایت عمومی برداشته و به زباله‌دان منتقل شوند؟');">
<input type="hidden" name="bmcr_action" value="trash">
<?php wp_nonce_field('bmcr_trash_double_remix', 'bmcr_nonce'); ?>
<table>
<thead><tr><th>انتخاب</th><th>ID</th><th>عنوان</th><th>نامک</th><th>وضعیت / تاریخ</th><th>لینک فعلی</th></tr></thead>
<tbody>
<?php foreach ($bmcr_candidates as $bmcr_row) : ?>
<tr>
<td><input type="checkbox" name="post_ids[]" value="<?php echo (int) $bmcr_row->ID; ?>"></td>
<td><?php echo (int) $bmcr_row->ID; ?></td>
<td><?php echo bmcr_h($bmcr_row->post_title); ?></td>
<td><code><?php echo bmcr_h($bmcr_row->post_name); ?></code></td>
<td><?php echo bmcr_h($bmcr_row->post_status . ' / ' . $bmcr_row->post_date); ?></td>
<td><a href="<?php echo esc_url(get_permalink((int) $bmcr_row->ID)); ?>" target="_blank" rel="noopener">باز کردن</a></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<div class="confirm">
<label for="bmcr_confirm">برای تأیید عبارت <code>انتقال</code> را بنویسید:</label>
<input id="bmcr_confirm" type="text" name="bmcr_confirm" autocomplete="off" required>
<button type="submit">انتقال موارد انتخاب‌شده به زباله‌دان</button>
</div>
</form>
<?php endif; ?>
<p><small>فقط پست‌های منتشرشده یا در حال ویرایش بررسی می‌شوند؛ مواردی که از قبل در زباله‌دان‌اند دست‌نخورده می‌مانند.</small></p>
</main>
</body>
</html>
