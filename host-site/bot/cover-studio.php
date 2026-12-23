<?php
/**
 * Ahangban original cover studio. A browser Canvas renderer handles Persian shaping;
 * the server only accepts a size-limited, validated 1080x1080 PNG from this protected page.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
bm_require_auth('AhangBan Cover Studio');
require_once dirname(__DIR__) . '/wp-load.php';

if (function_exists('nocache_headers')) {
    nocache_headers();
}
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');

function bmcs_h($value) {
    return esc_html((string) $value);
}

function bmcs_request_is_same_origin() {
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

function bmcs_json($status, array $payload) {
    status_header((int) $status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private, max-age=0');
    echo wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function bmcs_text_field($key, $max_length = 120) {
    $value = isset($_POST[$key]) && is_string($_POST[$key]) ? wp_unslash($_POST[$key]) : '';
    $value = sanitize_text_field($value);
    if (function_exists('mb_substr')) {
        return trim(mb_substr($value, 0, (int) $max_length, 'UTF-8'));
    }
    return trim(substr($value, 0, (int) $max_length));
}

function bmcs_resolve_author_id($post_id = 0) {
    global $bot_post_author, $bot_auth_user;
    if ((int) $post_id > 0) {
        $target_author = (int) get_post_field('post_author', (int) $post_id);
        if ($target_author > 0 && get_user_by('id', $target_author)) {
            return $target_author;
        }
    }
    foreach ([$bot_post_author ?? '', $bot_auth_user ?? ''] as $candidate) {
        if ($candidate === '' || $candidate === null) {
            continue;
        }
        $user = is_numeric($candidate) ? get_user_by('id', (int) $candidate) : get_user_by('login', (string) $candidate);
        if (!$user && is_string($candidate) && strpos($candidate, '@') !== false) {
            $user = get_user_by('email', $candidate);
        }
        if ($user && !empty($user->ID)) {
            return (int) $user->ID;
        }
    }
    $admins = get_users(['role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'order' => 'ASC', 'fields' => 'ID']);
    return !empty($admins[0]) ? (int) $admins[0] : 0;
}

function bmcs_save_cover() {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        bmcs_json(405, ['success' => false, 'message' => 'این عملیات فقط با POST انجام می‌شود.']);
    }
    if (!bmcs_request_is_same_origin()) {
        bmcs_json(403, ['success' => false, 'message' => 'درخواست ذخیره از مبدأ همین سایت ارسال نشده است.']);
    }
    $nonce = isset($_POST['_bm_cover_nonce']) && is_string($_POST['_bm_cover_nonce']) ? wp_unslash($_POST['_bm_cover_nonce']) : '';
    if (!wp_verify_nonce($nonce, 'bm_cover_studio_save')) {
        bmcs_json(403, ['success' => false, 'message' => 'اعتبار فرم پایان یافته یا نامعتبر است؛ صفحه را تازه کنید.']);
    }
    $content_length = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
    if ($content_length > 6 * 1024 * 1024) {
        bmcs_json(413, ['success' => false, 'message' => 'حجم تصویر از سقف ۶ مگابایت بیشتر است.']);
    }

    $artist = bmcs_text_field('artist');
    $song = bmcs_text_field('song');
    if ($artist === '' || $song === '') {
        bmcs_json(422, ['success' => false, 'message' => 'نام خواننده و نام اصلی آهنگ را وارد کنید.']);
    }
    $promo_enabled = isset($_POST['promo_enabled']) && is_string($_POST['promo_enabled'])
        && wp_unslash($_POST['promo_enabled']) === '1';
    $promo_label = bmcs_text_field('promo_label', 48);
    $promo_cta = bmcs_text_field('promo_cta', 48);

    $palette = isset($_POST['palette']) && is_string($_POST['palette']) ? sanitize_key(wp_unslash($_POST['palette'])) : 'auto';
    if (!in_array($palette, ['auto', 'midnight', 'sunset', 'mint', 'rose', 'mono'], true)) {
        $palette = 'auto';
    }
    $variation = isset($_POST['variation']) && is_string($_POST['variation']) ? (int) wp_unslash($_POST['variation']) : 1;
    $variation = max(1, min(6, $variation));
    $post_id = isset($_POST['post_id']) && is_string($_POST['post_id']) ? absint(wp_unslash($_POST['post_id'])) : 0;
    $attach = isset($_POST['attach']) && (string) wp_unslash($_POST['attach']) === '1';
    $replace = isset($_POST['replace']) && (string) wp_unslash($_POST['replace']) === '1';

    $target_post = null;
    $previous_thumbnail = 0;
    if ($post_id > 0) {
        $target_post = get_post($post_id);
        if (!$target_post || $target_post->post_type !== 'post' || in_array($target_post->post_status, ['trash', 'auto-draft'], true)) {
            bmcs_json(404, ['success' => false, 'message' => 'پست انتخاب‌شده معتبر یا قابل ویرایش نیست.']);
        }
        $previous_thumbnail = (int) get_post_thumbnail_id($post_id);
    }
    if ($attach && $post_id <= 0) {
        bmcs_json(422, ['success' => false, 'message' => 'برای ثبت تصویر شاخص، ابتدا یک پست را انتخاب کنید.']);
    }
    if ($attach && $previous_thumbnail > 0 && !$replace) {
        bmcs_json(409, ['success' => false, 'message' => 'این پست اکنون کاور دارد. صفحه را تازه کنید و پیام تأیید جایگزینی را بپذیرید؛ تصویر قبلی حذف نمی‌شود.']);
    }

    if (!isset($_FILES['cover']) || !is_array($_FILES['cover'])) {
        bmcs_json(422, ['success' => false, 'message' => 'تصویر PNG به درخواست نرسید؛ دوباره پیش‌نمایش را بسازید.']);
    }
    $file = $_FILES['cover'];
    if (!isset($file['error'], $file['tmp_name'], $file['size']) || (int) $file['error'] !== UPLOAD_ERR_OK
        || !is_string($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
        bmcs_json(422, ['success' => false, 'message' => 'آپلود تصویر معتبر نیست.']);
    }
    $file_size = (int) $file['size'];
    if ($file_size < 1024 || $file_size > 5 * 1024 * 1024) {
        bmcs_json(413, ['success' => false, 'message' => 'حجم PNG باید بین ۱ کیلوبایت و ۵ مگابایت باشد.']);
    }
    $image_info = @getimagesize($file['tmp_name']);
    if (!is_array($image_info) || (int) ($image_info[0] ?? 0) !== 1080 || (int) ($image_info[1] ?? 0) !== 1080
        || (int) ($image_info[2] ?? 0) !== IMAGETYPE_PNG || strtolower((string) ($image_info['mime'] ?? '')) !== 'image/png') {
        bmcs_json(415, ['success' => false, 'message' => 'فقط PNG مربعیِ واقعی با اندازه‌ی دقیق ۱۰۸۰×۱۰۸۰ پذیرفته می‌شود.']);
    }

    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';

    $author_id = bmcs_resolve_author_id($attach ? $post_id : 0);
    if ($author_id > 0) {
        wp_set_current_user($author_id);
    }

    $stem = sanitize_file_name($artist . ' - ' . $song . ' - Ahangban');
    if ($stem === '') {
        $stem = 'ahangban-original-cover';
    }
    $file['name'] = $stem . '.png';
    $description = 'کاور انتزاعی اختصاصی آهنگ‌بان برای ' . $song . ' از ' . $artist;
    $attachment_id = media_handle_sideload($file, $attach ? $post_id : 0, $description);
    if (is_wp_error($attachment_id)) {
        bmcs_json(500, ['success' => false, 'message' => 'ثبت تصویر در کتابخانه‌ی رسانه ناموفق بود: ' . $attachment_id->get_error_message()]);
    }

    wp_update_post([
        'ID' => (int) $attachment_id,
        'post_title' => sanitize_text_field($artist . ' – ' . $song . ' | کاور آهنگ‌بان'),
        'post_author' => $author_id,
    ]);
    update_post_meta($attachment_id, '_wp_attachment_image_alt', sanitize_text_field('کاور اختصاصی آهنگ ' . $song . ' از ' . $artist . '، طراحی آهنگ‌بان'));
    update_post_meta($attachment_id, '_bm_cover_generated', wp_json_encode([
        'engine' => 'ahangban-promo-v3',
        'artist' => $artist,
        'song' => $song,
        'palette' => $palette,
        'variation' => $variation,
        'promo_enabled' => $promo_enabled,
        'promo_label' => $promo_label,
        'promo_cta' => $promo_cta,
        'created_gmt' => gmdate('c'),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    $featured = false;
    if ($attach) {
        if ($previous_thumbnail > 0) {
            // Keep the previous media attachment intact so the change can be reversed manually.
            update_post_meta($attachment_id, '_bm_cover_previous_thumbnail', $previous_thumbnail);
        }
        $featured = set_post_thumbnail($post_id, (int) $attachment_id);
    }

    $attachment_url = wp_get_attachment_url((int) $attachment_id);
    bmcs_json(200, [
        'success' => true,
        'attachment_id' => (int) $attachment_id,
        'attachment_url' => $attachment_url ? esc_url_raw($attachment_url) : '',
        'post_id' => $attach ? $post_id : 0,
        'featured' => (bool) $featured,
        'previous_thumbnail_kept' => (bool) ($attach && $previous_thumbnail > 0),
        'message' => $attach
            ? ($featured ? 'کاور ذخیره و به‌عنوان تصویر شاخص ثبت شد.' . ($previous_thumbnail > 0 ? ' کاور قبلی در کتابخانه باقی ماند.' : '') : 'تصویر در رسانه‌ها ذخیره شد، اما تنظیم تصویر شاخص تأیید نشد.')
            : 'کاور در کتابخانه‌ی رسانه ذخیره شد؛ به هیچ پستی متصل نشد.',
    ]);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['bm_cover_action']) && $_POST['bm_cover_action'] === 'save') {
    bmcs_save_cover();
}

$bot_base = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/bot/cover-studio.php'))), '/');
$cover_url = ($bot_base === '' ? '' : $bot_base) . '/cover-studio.php';
$posts = get_posts([
    'post_type' => 'post',
    'post_status' => ['publish', 'draft', 'pending', 'future'],
    'numberposts' => 120,
    'orderby' => 'date',
    'order' => 'DESC',
    'suppress_filters' => true,
]);
$prefill_artist = isset($_GET['artist']) && is_string($_GET['artist']) ? sanitize_text_field(wp_unslash($_GET['artist'])) : '';
$prefill_song = isset($_GET['song']) && is_string($_GET['song']) ? sanitize_text_field(wp_unslash($_GET['song'])) : '';
if (function_exists('mb_substr')) {
    $prefill_artist = mb_substr($prefill_artist, 0, 120, 'UTF-8');
    $prefill_song = mb_substr($prefill_song, 0, 120, 'UTF-8');
} else {
    $prefill_artist = substr($prefill_artist, 0, 120);
    $prefill_song = substr($prefill_song, 0, 120);
}
$nonce = wp_create_nonce('bm_cover_studio_save');
$site_name = get_bloginfo('name');
?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#101321">
<title>طراح کاور اختصاصی | استودیو آهنگ‌بان</title>
<link rel="stylesheet" href="<?php echo esc_url($bot_base . '/files/cover-studio.css'); ?>?v=2.1.0">
<script defer src="<?php echo esc_url($bot_base . '/files/cover-studio.js'); ?>?v=2.1.0"></script>
</head>
<body>
<main class="cover-app" id="cover-app" data-endpoint="<?php echo esc_url($cover_url); ?>" data-nonce="<?php echo esc_attr($nonce); ?>" data-font="<?php echo esc_url($bot_base . '/files/yekan.woff2'); ?>">
    <header class="cover-header">
        <a class="cover-brand" href="<?php echo esc_url($bot_base . '/dashboard.php'); ?>" aria-label="بازگشت به استودیو آهنگ‌بان">
            <span class="brand-mark" aria-hidden="true">♫</span>
            <span><strong>استودیو آهنگ‌بان</strong><small>ORIGINAL COVER DESIGNER</small></span>
        </a>
        <div class="site-label"><span class="online-dot"></span><?php echo bmcs_h($site_name); ?> · پنل خصوصی</div>
    </header>

    <section class="intro">
        <p class="eyebrow">AHANGBAN · COVER STUDIO</p>
        <h1>کاور حرفه‌ای با پیام تبلیغاتی هدفمند</h1>
        <p>نام خواننده و آهنگ را وارد کنید، رنگ و ترکیب‌بندی را انتخاب کنید و پیام کوتاه تبلیغاتی را برای همان کمپین ویرایش کنید. برچسب و دعوت به شنیدن روی طرح می‌نشینند، بی‌آنکه نام اثر و هنرمند را تحت‌الشعاع قرار دهند.</p>
    </section>

    <section class="studio-grid" aria-label="طراحی و پیش‌نمایش کاور">
        <form class="control-card" id="cover-form" action="<?php echo esc_url($cover_url); ?>" method="post" enctype="multipart/form-data">
            <div class="card-title">
                <span class="step-number">01</span>
                <div><h2>ساخت کاور</h2><p>هر تغییر را بی‌درنگ در پیش‌نمایش ببینید.</p></div>
            </div>

            <section class="field-section post-section" aria-labelledby="post-section-title">
                <div class="field-heading">
                    <label class="field-label" id="post-section-title" for="post-search">جست‌وجو در پست‌ها <small>اختیاری</small></label>
                    <span class="target-state" id="target-state" aria-live="polite">بدون پست مقصد</span>
                </div>
                <div class="search-wrap">
                    <span aria-hidden="true">⌕</span>
                    <input id="post-search" name="post_search" type="search" autocomplete="off" placeholder="نام آهنگ، خواننده یا شمارهٔ پست" aria-controls="target-post">
                </div>
                <label class="field-label select-label" for="target-post">پست مقصد</label>
                <select id="target-post" name="post_id" aria-describedby="target-help no-post-results">
                    <option value="0" data-artist="" data-song="" data-thumb="0" data-search="">فقط در کتابخانهٔ رسانه ذخیره شود</option>
                    <?php foreach ($posts as $post) :
                        $post_id = (int) $post->ID;
                        $artist = (string) get_post_meta($post_id, 'artist', true);
                        $song = (string) get_post_meta($post_id, 'song', true);
                        $thumb = (int) get_post_thumbnail_id($post_id);
                        $title = (string) get_the_title($post_id);
                        $search_text = trim($artist . ' ' . $song . ' ' . $title . ' ' . $post_id);
                        $status_label = $post->post_status === 'publish' ? 'منتشرشده' : 'پیش‌نویس/زمان‌بندی';
                        ?>
                        <option value="<?php echo $post_id; ?>" data-artist="<?php echo esc_attr($artist); ?>" data-song="<?php echo esc_attr($song); ?>" data-thumb="<?php echo $thumb; ?>" data-search="<?php echo esc_attr($search_text); ?>">
                            #<?php echo $post_id; ?> · <?php echo esc_html(wp_trim_words($title, 9, '…')); ?> · <?php echo $thumb ? 'کاور دارد' : 'بدون کاور'; ?> · <?php echo esc_html($status_label); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <p class="field-help" id="no-post-results" hidden>پستی با این جست‌وجو پیدا نشد؛ عبارت را کوتاه‌تر یا متفاوت بنویسید.</p>
                <p class="field-help" id="target-help">با انتخاب پست، نام خواننده و آهنگ از اطلاعات همان پست پیش‌پر می‌شود. تصویر قبلی هنگام جایگزینی حذف نمی‌شود.</p>
            </section>

            <section class="field-section" aria-label="نام‌های روی کاور">
                <div class="two-fields">
                    <div class="text-field">
                        <div class="field-heading"><label class="field-label" for="artist">خواننده / هنرمند</label><span class="char-count" id="artist-count">0/120</span></div>
                        <input id="artist" name="artist" type="text" maxlength="120" autocomplete="off" dir="auto" placeholder="مثلاً محسن یگانه" aria-describedby="artist-count" value="<?php echo esc_attr($prefill_artist); ?>" required>
                    </div>
                    <div class="text-field">
                        <div class="field-heading"><label class="field-label" for="song">نام اصلی آهنگ</label><span class="char-count" id="song-count">0/120</span></div>
                        <input id="song" name="song" type="text" maxlength="120" autocomplete="off" dir="auto" placeholder="مثلاً بهت قول میدم" aria-describedby="song-count" value="<?php echo esc_attr($prefill_song); ?>" required>
                    </div>
                </div>
            </section>

            <section class="field-section promo-section" aria-label="پیام تبلیغاتی روی کاور">
                <div class="field-heading">
                    <span class="field-label">پیام تبلیغاتی روی کاور</span>
                    <label class="promo-toggle" for="promo-enabled"><input id="promo-enabled" type="checkbox" name="promo_enabled" value="1" checked><span>نمایش روی طرح</span></label>
                </div>
                <div class="two-fields">
                    <div class="text-field">
                        <label class="field-label" for="promo-label">برچسب کوتاه</label>
                        <input id="promo-label" name="promo_label" type="text" maxlength="48" autocomplete="off" dir="auto" list="promo-label-options" value="پیشنهاد آهنگ‌بان" aria-describedby="promo-help">
                    </div>
                    <div class="text-field">
                        <label class="field-label" for="promo-cta">دعوت به شنیدن</label>
                        <input id="promo-cta" name="promo_cta" type="text" maxlength="48" autocomplete="off" dir="auto" list="promo-cta-options" value="همین حالا گوش دهید" aria-describedby="promo-help">
                    </div>
                </div>
                <datalist id="promo-label-options">
                    <option value="پیشنهاد آهنگ‌بان"></option>
                    <option value="تازه منتشر شد"></option>
                    <option value="منتخب امروز"></option>
                    <option value="حس خوب این لحظه"></option>
                </datalist>
                <datalist id="promo-cta-options">
                    <option value="همین حالا گوش دهید"></option>
                    <option value="به فهرستتان اضافه کنید"></option>
                    <option value="با هدفون گوش کنید"></option>
                    <option value="کشف صدای تازه"></option>
                </datalist>
                <p class="field-help" id="promo-help">پیشنهادها قابل ویرایش‌اند؛ ادعاهای زمان‌مند، محبوبیت یا انتخاب سردبیر را فقط وقتی به‌کار ببرید که تأیید شده باشند.</p>
            </section>

            <section class="field-section" aria-label="رنگ‌بندی">
                <div class="field-heading"><span class="field-label">رنگ‌بندی</span><span class="section-note">خودکار یا انتخاب دستی</span></div>
                <div class="palette-options" role="group" aria-label="انتخاب رنگ‌بندی">
                    <button class="palette-option is-active" type="button" data-palette="auto" aria-pressed="true"><span class="palette-swatch" aria-hidden="true"></span><span>هوشمند</span></button>
                    <button class="palette-option" type="button" data-palette="midnight" aria-pressed="false"><span class="palette-swatch" aria-hidden="true"></span><span>نیمه‌شب</span></button>
                    <button class="palette-option" type="button" data-palette="sunset" aria-pressed="false"><span class="palette-swatch" aria-hidden="true"></span><span>غروب</span></button>
                    <button class="palette-option" type="button" data-palette="mint" aria-pressed="false"><span class="palette-swatch" aria-hidden="true"></span><span>زمردی</span></button>
                    <button class="palette-option" type="button" data-palette="rose" aria-pressed="false"><span class="palette-swatch" aria-hidden="true"></span><span>رز</span></button>
                    <button class="palette-option" type="button" data-palette="mono" aria-pressed="false"><span class="palette-swatch" aria-hidden="true"></span><span>نقره‌ای</span></button>
                </div>
                <input id="palette" name="palette" type="hidden" value="auto">
            </section>

            <section class="field-section" aria-label="ترکیب‌بندی">
                <div class="field-heading"><span class="field-label">ترکیب‌بندی</span><span class="section-note">۶ چیدمان متفاوت</span></div>
                <div class="layout-options" role="group" aria-label="انتخاب ترکیب‌بندی">
                    <button class="layout-option is-active" type="button" data-variation="1" aria-pressed="true"><span class="layout-number">01</span><span><strong>هاله</strong><small>تمرکز مرکزی</small></span></button>
                    <button class="layout-option" type="button" data-variation="2" aria-pressed="false"><span class="layout-number">02</span><span><strong>قطری</strong><small>حرکت نرم</small></span></button>
                    <button class="layout-option" type="button" data-variation="3" aria-pressed="false"><span class="layout-number">03</span><span><strong>مدار</strong><small>فرم دایره‌ای</small></span></button>
                    <button class="layout-option" type="button" data-variation="4" aria-pressed="false"><span class="layout-number">04</span><span><strong>خطوط</strong><small>مینیمال</small></span></button>
                    <button class="layout-option" type="button" data-variation="5" aria-pressed="false"><span class="layout-number">05</span><span><strong>موج</strong><small>سیال</small></span></button>
                    <button class="layout-option" type="button" data-variation="6" aria-pressed="false"><span class="layout-number">06</span><span><strong>آزاد</strong><small>انتزاعی</small></span></button>
                </div>
                <input id="variation" name="variation" type="hidden" value="1">
            </section>

            <section class="attach-box" aria-label="ذخیره و اتصال به پست">
                <div class="attach-heading"><strong>ثبت در پست</strong><span class="optional-tag">اختیاری</span></div>
                <label class="check-row"><input id="attach-cover" type="checkbox" name="attach" value="1"><span><strong>استفاده به‌عنوان تصویر شاخص</strong><small>با انتخاب پست بدون کاور، این گزینه خودکار فعال می‌شود. جایگزینی کاور موجود نیازمند تأیید است.</small></span></label>
            </section>

            <div class="action-row">
                <button class="button button-primary" id="save-cover" type="submit"><span aria-hidden="true">✓</span> ذخیره در رسانه‌ها</button>
                <button class="button button-secondary" id="download-cover" type="button">دریافت PNG</button>
            </div>
            <p class="live-status" id="cover-status" role="status" aria-live="polite">نام‌ها را وارد کنید تا طرح ساخته شود.</p>
            <input type="hidden" name="bm_cover_action" value="save">
            <?php wp_nonce_field('bm_cover_studio_save', '_bm_cover_nonce', false); ?>
            <p class="privacy-note">خروجی PNG با اندازهٔ ۱۰۸۰×۱۰۸۰ است. پیام تبلیغاتی کوتاه اختیاری و قابل‌ویرایش است تا با کمپین هماهنگ شود؛ نام آهنگ و هنرمند همچنان محور طرح‌اند. فایل قبلی هنگام جایگزینی در رسانه‌ها محفوظ می‌ماند.</p>
        </form>

        <section class="preview-card" aria-labelledby="preview-title">
            <div class="preview-heading">
                <div class="card-title"><span class="step-number step-number--accent">02</span><div><h2 id="preview-title">پیش‌نمایش زنده</h2><p>ترکیب‌بندی و تایپ فارسی را قبل از ذخیره بررسی کنید.</p></div></div>
                <span class="preview-live"><i></i> LIVE</span>
            </div>
            <div class="canvas-frame"><canvas id="cover-canvas" width="1080" height="1080" role="img" aria-label="پیش‌نمایش کاور آهنگ"></canvas><div class="canvas-empty" id="canvas-empty"><span aria-hidden="true">♫</span><strong>پیش‌نمایش این‌جا ساخته می‌شود</strong><small>نام خواننده و آهنگ را وارد کنید.</small></div></div>
            <div class="preview-foot"><span><i></i> PNG · ۱۰۸۰ × ۱۰۸۰</span><span>هندسهٔ نور · موج صوتی</span></div>
            <div class="result-link" id="result-link" hidden></div>
        </section>
    </section>

    <footer class="cover-footer"><a href="<?php echo esc_url($bot_base . '/dashboard.php'); ?>">← بازگشت به داشبورد استودیو</a><span>کاور قبلی هر پست با ذخیره‌ی طرح تازه حذف نمی‌شود.</span></footer>
</main>
</body>
</html>
