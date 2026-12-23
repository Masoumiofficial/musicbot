<?php
/**
 * Safe, resumable migration that adds canonical track keys to existing WordPress posts.
 * It does not edit titles/content, remove media, publish posts, or delete records.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
bm_require_auth('AhangBan Song Identity Migration');
require_once dirname(__DIR__) . '/wp-load.php';
require_once __DIR__ . '/song-identity.php';

if (function_exists('nocache_headers')) {
    nocache_headers();
}
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');

function bmis_same_origin() {
    $request_host = strtolower((string) parse_url('http://' . (string) ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST));
    if ($request_host === '') {
        return false;
    }
    foreach (['HTTP_ORIGIN', 'HTTP_REFERER'] as $header) {
        if (empty($_SERVER[$header])) {
            continue;
        }
        $origin_host = strtolower((string) parse_url((string) $_SERVER[$header], PHP_URL_HOST));
        return $origin_host !== '' && hash_equals($request_host, $origin_host);
    }
    return false;
}

function bmis_state_default() {
    return [
        'cursor' => 0,
        'scanned' => 0,
        'updated' => 0,
        'skipped' => 0,
        'done' => false,
        'started' => 0,
        'last_batch' => 0,
    ];
}

function bmis_run_batch(array $state) {
    global $wpdb;
    $limit = 100;
    $statuses = ['publish', 'draft', 'pending', 'future', 'private'];
    $status_placeholders = implode(', ', array_fill(0, count($statuses), '%s'));
    $args = array_merge(['post', $state['cursor']], $statuses, [$limit]);
    $sql = "SELECT ID FROM {$wpdb->posts}
            WHERE post_type = %s AND ID > %d AND post_status IN ({$status_placeholders})
            ORDER BY ID ASC LIMIT %d";
    $ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare($sql, $args)));
    if (!$ids) {
        $state['done'] = true;
        $state['last_batch'] = 0;
        return $state;
    }

    if (function_exists('update_meta_cache')) {
        update_meta_cache('post', $ids);
    }
    foreach ($ids as $post_id) {
        $state['cursor'] = max((int) $state['cursor'], $post_id);
        $state['scanned']++;
        $artist = (string) get_post_meta($post_id, 'artist', true);
        $song = (string) get_post_meta($post_id, 'song', true);
        if ($artist === '' || $song === '') {
            $state['skipped']++;
            continue;
        }
        $type = sanitize_key((string) get_post_meta($post_id, '_postsaz_type', true));
        $acf_type = sanitize_key((string) get_post_meta($post_id, 'musics_type', true));
        $post_title = (string) get_the_title($post_id);
        if ($type === 'album' || $acf_type === 'album' || preg_match('/^\s*دانلود\s+آلبوم(?:\s|$)/u', $post_title)) {
            $state['skipped']++;
            continue; // نام آلبوم، قطعه‌ی منفرد نیست و نباید با تک‌آهنگ هم‌نام ادغام شود.
        }
        $artist_en = (string) get_post_meta($post_id, 'artist_en', true);
        $song_en = (string) get_post_meta($post_id, 'song_en', true);
        $isrc = bm_song_identity_isrc(get_post_meta($post_id, '_bm_isrc', true));
        if ($isrc === '') {
            $isrc = bm_song_identity_isrc(get_post_meta($post_id, 'isrc', true));
        }
        $identity_song = bm_song_identity_track_title($song, $type);
        $identity_song_en = bm_song_identity_track_title($song_en, $type);
        $keys = bm_song_identity_keys($artist, $identity_song, $isrc, $artist_en, $identity_song_en);
        if (!$keys) {
            $state['skipped']++;
            continue;
        }
        $before = array_map('strval', (array) get_post_meta($post_id, '_bm_song_identity', false));
        bm_song_identity_store($post_id, $keys, $isrc);
        $after = array_map('strval', (array) get_post_meta($post_id, '_bm_song_identity', false));
        if (count($after) > count($before)) {
            $state['updated']++;
        }
    }

    $state['last_batch'] = count($ids);
    if (count($ids) < $limit) {
        $state['done'] = true;
    }
    return $state;
}

$state = get_option('bm_song_identity_backfill_state', []);
$state = is_array($state) ? array_merge(bmis_state_default(), $state) : bmis_state_default();
$action = isset($_POST['bm_identity_action']) && is_string($_POST['bm_identity_action']) ? sanitize_key(wp_unslash($_POST['bm_identity_action'])) : '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && in_array($action, ['run_batch', 'reset'], true)) {
    $nonce = isset($_POST['_bm_identity_nonce']) && is_string($_POST['_bm_identity_nonce']) ? wp_unslash($_POST['_bm_identity_nonce']) : '';
    if (!bmis_same_origin() || !wp_verify_nonce($nonce, 'bm_song_identity_backfill')) {
        status_header(403);
        exit('درخواست معتبر نیست؛ صفحه را تازه کنید و دوباره تلاش کنید.');
    }
    if ($action === 'reset') {
        $state = bmis_state_default();
        $state['started'] = time();
    } elseif (empty($state['done'])) {
        if (empty($state['started'])) {
            $state['started'] = time();
        }
        $state = bmis_run_batch($state);
    }
    update_option('bm_song_identity_backfill_state', $state, false);
    $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '/bot/song-identity-backfill.php');
    wp_safe_redirect(add_query_arg('updated', '1', $script));
    exit;
}

$script = (string) ($_SERVER['SCRIPT_NAME'] ?? '/bot/song-identity-backfill.php');
$nonce = wp_create_nonce('bm_song_identity_backfill');
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#f6f5fb">
<title>تکمیل شناسه‌ی یکتای آهنگ‌ها | استودیو آهنگ‌بان</title>
<style>
@font-face{font-family:yekan;src:url("files/yekan.woff2") format("woff2");font-style:normal;font-weight:400;font-display:swap}*{box-sizing:border-box}body{margin:0;background:#f6f5fa;color:#202139;font:14px/1.9 yekan,Tahoma,sans-serif;padding:24px}.wrap{max-width:920px;margin:0 auto}.card{background:#fff;border:1px solid #eceaf3;border-radius:18px;padding:24px;box-shadow:0 14px 40px #271c4a0b}.head{display:flex;align-items:center;gap:14px}.mark{width:44px;height:44px;border-radius:14px;background:#eee9ff;color:#7255dc;display:grid;place-items:center;font-size:22px}.head h1{font-size:21px;margin:0}.head p{color:#73758c;margin:2px 0 0;font-size:12px}.safe{background:#effaf5;border:1px solid #cbeedd;color:#28684c;padding:12px 15px;border-radius:12px;margin:20px 0;font-size:12px}.stats{display:grid;grid-template-columns:repeat(4,1fr);gap:10px;margin:16px 0}.stat{background:#f8f8fc;border:1px solid #eeedf4;border-radius:12px;padding:13px}.stat b{display:block;font-size:22px}.stat span{color:#77798d;font-size:11px}.buttons{display:flex;gap:9px;flex-wrap:wrap;margin-top:18px}.buttons button{border:0;border-radius:10px;padding:11px 16px;font:700 12px yekan,Tahoma,sans-serif;cursor:pointer}.primary{background:#7255dc;color:white}.secondary{background:#f0eef8;color:#4d456b}.done{color:#20754e;font-weight:700}.pending{color:#8a641c;font-weight:700}.back{display:inline-block;margin-top:18px;color:#694fd0;text-decoration:none;font-size:12px}.updated{padding:9px 12px;border-radius:9px;background:#f1edff;color:#5b48a1;margin-top:14px;font-size:12px}@media(max-width:620px){body{padding:12px}.card{padding:17px}.stats{grid-template-columns:1fr 1fr}.head h1{font-size:18px}}
</style>
</head>
<body><main class="wrap"><section class="card">
    <header class="head"><span class="mark">♫</span><div><h1>تکمیل شناسه‌ی یکتای آرشیو آهنگ‌ها</h1><p>مرحله‌ی آماده‌سازی برای تشخیص قطعه‌ی یکسان از چند منبع</p></div></header>
    <div class="safe"><strong>ایمن و غیرمخرب:</strong> فقط متای داخلیِ ISRC/هویت آهنگ به حداکثر ۱۰۰ پست در هر اجرا اضافه می‌شود. عنوان، متن، وضعیت، تصویر و فایل‌های صوتی تغییر یا حذف نمی‌شوند.</div>
    <p>برای پست‌های تازه، کلیدهای نرمال‌شده خودکار ثبت می‌شوند. این ابزار همان کلیدها را به پست‌های قدیمیِ دارای متای خواننده/آهنگ اضافه می‌کند تا واردکردن تکراری از منبع دیگر بهتر تشخیص داده شود. پیشرفت پس از هر دسته ذخیره می‌شود و می‌توانید ادامه دهید.</p>
    <div class="stats">
        <div class="stat"><b><?php echo (int) $state['scanned']; ?></b><span>پست بررسی‌شده</span></div>
        <div class="stat"><b><?php echo (int) $state['updated']; ?></b><span>پست دارای کلید/به‌روزشده</span></div>
        <div class="stat"><b><?php echo (int) $state['skipped']; ?></b><span>بدون متای قطعه / آلبومِ ردشده</span></div>
        <div class="stat"><b><?php echo (int) $state['cursor']; ?></b><span>آخرین شناسه‌ی بررسی‌شده</span></div>
    </div>
    <p class="<?php echo !empty($state['done']) ? 'done' : 'pending'; ?>"><?php echo !empty($state['done']) ? 'پایان: همه‌ی پست‌های موجود تا انتهای شناسه‌ی فعلی بررسی شدند.' : 'وضعیت: هنوز دسته‌های دیگری برای بررسی باقی است.'; ?></p>
    <?php if (!empty($_GET['updated'])) : ?><div class="updated" role="status">عملیات انجام شد؛ آمار بالا تازه شده است.</div><?php endif; ?>
    <form method="post" action="<?php echo esc_url($script); ?>">
        <?php wp_nonce_field('bm_song_identity_backfill', '_bm_identity_nonce', false); ?>
        <div class="buttons">
            <?php if (empty($state['done'])) : ?><button class="primary" name="bm_identity_action" value="run_batch" type="submit">پردازش دسته‌ی بعدی (تا ۱۰۰ پست)</button><?php endif; ?>
            <button class="secondary" name="bm_identity_action" value="reset" type="submit" onclick="return confirm('شمارنده از ابتدا شروع شود؟ هیچ متایی پاک نمی‌شود.');">شروع دوباره از ابتدا</button>
        </div>
    </form>
    <a class="back" href="<?php echo esc_url(rtrim(dirname($script), '/') . '/dashboard.php'); ?>">← بازگشت به داشبورد</a>
</section></main></body></html>
