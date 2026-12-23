<?php
/**
 * Unified music-publication dashboard. Existing publishing and maintenance tools stay independent;
 * this page provides a secure, searchable launchpad and an allow-listed settings editor.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/dashboard-settings.php';
require_once __DIR__ . '/auth.php';
bm_require_auth('AhangBan Music Studio');
require_once dirname(__DIR__) . '/wp-load.php';

if (function_exists('nocache_headers')) {
    nocache_headers();
}
header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');

function bm_dashboard_h($value) {
    return esc_html((string) $value);
}

function bm_dashboard_request_is_same_origin() {
    $request_host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    $request_host = strtolower((string) parse_url('http://' . $request_host, PHP_URL_HOST));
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

function bm_dashboard_render_switch($key, $label, $description, $values) {
    $checked = !empty($values[$key]);
    echo '<div class="setting-row setting-row--switch">';
    echo '<div class="setting-copy"><label for="setting-' . bm_dashboard_h($key) . '">' . bm_dashboard_h($label) . '</label>';
    echo '<p>' . bm_dashboard_h($description) . '</p></div>';
    echo '<span class="switch-wrap"><input type="hidden" name="settings[' . bm_dashboard_h($key) . ']" value="0">';
    echo '<input class="switch-input" id="setting-' . bm_dashboard_h($key) . '" type="checkbox" name="settings[' . bm_dashboard_h($key) . ']" value="1"' . checked($checked, true, false) . '>';
    echo '<label class="switch" for="setting-' . bm_dashboard_h($key) . '"><span class="screen-reader-text">' . bm_dashboard_h($label) . '</span></label></span></div>';
}

function bm_dashboard_render_number($key, $label, $description, $values, $min, $max, $suffix = '') {
    $value = array_key_exists($key, $values) ? $values[$key] : '';
    echo '<div class="setting-row"><div class="setting-copy"><label for="setting-' . bm_dashboard_h($key) . '">' . bm_dashboard_h($label) . '</label>';
    echo '<p>' . bm_dashboard_h($description) . '</p></div><div class="setting-control setting-control--number">';
    echo '<input id="setting-' . bm_dashboard_h($key) . '" name="settings[' . bm_dashboard_h($key) . ']" type="number" min="' . (int) $min . '" max="' . (int) $max . '" value="' . bm_dashboard_h($value) . '" inputmode="numeric" required>';
    if ($suffix !== '') {
        echo '<span>' . bm_dashboard_h($suffix) . '</span>';
    }
    echo '</div></div>';
}

function bm_dashboard_render_text($key, $label, $description, $values, $max_length = 220) {
    $value = array_key_exists($key, $values) ? $values[$key] : '';
    echo '<div class="setting-row setting-row--text"><div class="setting-copy"><label for="setting-' . bm_dashboard_h($key) . '">' . bm_dashboard_h($label) . '</label>';
    echo '<p>' . bm_dashboard_h($description) . '</p></div><div class="setting-control">';
    echo '<input id="setting-' . bm_dashboard_h($key) . '" name="settings[' . bm_dashboard_h($key) . ']" type="text" maxlength="' . (int) $max_length . '" value="' . bm_dashboard_h($value) . '" dir="auto" required>';
    echo '<small>جای‌نگهدارهای لازم: <code>{song}</code> و <code>{artist}</code></small></div></div>';
}

function bm_dashboard_render_select($key, $label, $description, $values, $options) {
    $value = array_key_exists($key, $values) ? (string) $values[$key] : '';
    echo '<div class="setting-row"><div class="setting-copy"><label for="setting-' . bm_dashboard_h($key) . '">' . bm_dashboard_h($label) . '</label>';
    echo '<p>' . bm_dashboard_h($description) . '</p></div><div class="setting-control">';
    echo '<select id="setting-' . bm_dashboard_h($key) . '" name="settings[' . bm_dashboard_h($key) . ']" required>';
    foreach ($options as $option_value => $option_label) {
        echo '<option value="' . bm_dashboard_h($option_value) . '"' . selected($value, (string) $option_value, false) . '>' . bm_dashboard_h($option_label) . '</option>';
    }
    echo '</select></div></div>';
}

$script_name = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/bot/dashboard.php'));
$bot_base = rtrim(str_replace('\\', '/', dirname($script_name)), '/');
$root_base = rtrim(str_replace('\\', '/', dirname($bot_base)), '/');
$bot_url = rtrim($bot_base, '/');
$dashboard_url = ($bot_url === '' ? '' : $bot_url) . '/dashboard.php';
$bot_href = function ($path) use ($bot_url) {
    return ($bot_url === '' ? '' : $bot_url) . '/' . ltrim((string) $path, '/');
};
$site_href = function ($path) use ($root_base) {
    return ($root_base === '' ? '' : $root_base) . '/' . ltrim((string) $path, '/');
};

$settings_form = bm_panel_current_settings();
$settings_errors = [];
$settings_saved = false;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['_bm_panel_action']) && $_POST['_bm_panel_action'] === 'save-settings') {
    $nonce = isset($_POST['_bm_panel_nonce']) && is_string($_POST['_bm_panel_nonce']) ? $_POST['_bm_panel_nonce'] : '';
    if (!wp_verify_nonce($nonce, 'bm_panel_settings')) {
        $settings_errors[] = 'اعتبار فرم پایان یافته یا نامعتبر است. صفحه را تازه کنید و دوباره ذخیره کنید.';
        status_header(403);
    } elseif (!bm_dashboard_request_is_same_origin()) {
        $settings_errors[] = 'درخواست ذخیره از مبدأ همین سایت ارسال نشده است؛ برای امنیت، ذخیره انجام نشد.';
        status_header(403);
    } else {
        list($settings_form, $settings_errors) = bm_panel_validate_settings(isset($_POST['settings']) ? $_POST['settings'] : []);
        if (!$settings_errors) {
            $write_error = null;
            if (bm_panel_write_settings($settings_form, $write_error)) {
                foreach ($settings_form as $key => $value) {
                    $GLOBALS[$key] = $value;
                }
                wp_safe_redirect($dashboard_url . '?saved=1#settings');
                exit;
            }
            $settings_errors[] = $write_error ? $write_error : 'ذخیره‌ی تنظیمات انجام نشد.';
        }
    }
}

$icon = [
    'spark' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m12 3 1.9 5.8L20 11l-6.1 2.2L12 19l-2-5.8L4 11l6-2.2L12 3Z"/><path d="m19 15 .9 2.1L22 18l-2.1.9L19 21l-.9-2.1L16 18l2.1-.9L19 15Z"/></svg>',
    'note' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M9 18V5l12-2v13"/><circle cx="6" cy="18" r="3"/><circle cx="18" cy="16" r="3"/></svg>',
    'link' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M10 13a5 5 0 0 0 7.1 0l3-3A5 5 0 0 0 13 2.9l-1.7 1.7"/><path d="M14 11a5 5 0 0 0-7.1 0l-3 3A5 5 0 0 0 11 21.1l1.7-1.7"/></svg>',
    'archive' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 4h16v4H4zM6 8v12h12V8M10 12h4"/><path d="M3 4h18"/></svg>',
    'layers' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="m12 3 9 5-9 5-9-5 9-5Z"/><path d="m3 12 9 5 9-5M3 16l9 5 9-5"/></svg>',
    'scan' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 8V5a1 1 0 0 1 1-1h3M16 4h3a1 1 0 0 1 1 1v3M20 16v3a1 1 0 0 1-1 1h-3M8 20H5a1 1 0 0 1-1-1v-3"/><circle cx="12" cy="12" r="3"/></svg>',
    'check' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 7 10 17l-5-5"/><path d="M12 3a9 9 0 1 0 9 9"/></svg>',
    'image' => '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="8.5" cy="9" r="1.5"/><path d="m21 15-5-5L5 20"/></svg>',
    'download' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3v12m0 0 4-4m-4 4-4-4"/><path d="M5 16v4h14v-4"/></svg>',
    'palette' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3a9 9 0 0 0 0 18h1.2a2 2 0 0 0 1.4-3.4 1.8 1.8 0 0 1 1.3-3.1H18a3 3 0 0 0 3-3c0-4.7-4-8.5-9-8.5Z"/><circle cx="7.5" cy="11" r="1"/><circle cx="10" cy="7.5" r="1"/><circle cx="15" cy="8" r="1"/></svg>',
    'settings' => '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="3"/><path d="m19.4 15 .1.1 1.1.9-1.1 1.9-1.4-.6a7.8 7.8 0 0 1-1.5.9l-.2 1.5h-2.2l-.3-1.5a7.8 7.8 0 0 1-1.5-.9l-1.4.6-1.1-1.9 1.1-.9a6.7 6.7 0 0 1 0-1.8l-1.1-.9 1.1-1.9 1.4.6a7.8 7.8 0 0 1 1.5-.9l.3-1.5h2.2l.2 1.5a7.8 7.8 0 0 1 1.5.9l1.4-.6 1.1 1.9-1.1.9a6.7 6.7 0 0 1-.1 1.7Z" transform="translate(-2 -2)"/></svg>',
    'shield' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 22s8-4 8-11V5l-8-3-8 3v6c0 7 8 11 8 11Z"/><path d="m9 12 2 2 4-4"/></svg>',
    'clock' => '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/></svg>',
    'search' => '<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-4-4"/></svg>',
    'arrow' => '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14m-6-6 6 6-6 6"/></svg>',
];

$groups = [
    [
        'id' => 'publish', 'title' => 'انتشار و آرشیو', 'kicker' => 'PUBLISH',
        'description' => 'از انتشار دستی تا آرشیو هنرمندان؛ هر مسیر مستقل مانده و همان موتور آشنای خودش را اجرا می‌کند.',
        'modules' => [
            ['file' => dirname(__DIR__) . '/postsaz/index.php', 'title' => 'پست‌ساز آهنگ‌بان', 'desc' => 'ثبت تک‌آهنگ، مداحی، موزیک‌ویدیو، آلبوم و فایل؛ فرم کامل با پیش‌نمایش و گزارش.', 'href' => $site_href('postsaz/'), 'icon' => 'note', 'badge' => 'مسیر اصلی', 'tone' => 'violet', 'cta' => 'باز کردن پست‌ساز', 'search' => 'تک آهنگ آهنگ مداحی موزیک ویدیو آلبوم آپلود دستی'],
            ['file' => __DIR__ . '/robo.php', 'title' => 'ارسال سریع با لینک', 'desc' => 'برای ثبت سریع یک صفحه‌ی منبع، بدون ورود به همه‌ی گزینه‌های پست‌ساز.', 'href' => $bot_href('robo.php'), 'icon' => 'link', 'badge' => 'دستی', 'tone' => 'blue', 'cta' => 'ثبت یک لینک', 'search' => 'لینک منبع ارسال دستی robo'],
            ['file' => dirname(__DIR__) . '/archive/index.php', 'title' => 'آرشیو هنرمندان', 'desc' => 'پیدا کردن هنرمند و انتخاب تک‌آهنگ، ریمیکس، آلبوم، پادکست یا موزیک‌ویدیو.', 'href' => $site_href('archive/'), 'icon' => 'archive', 'badge' => 'چند نوع محتوا', 'tone' => 'teal', 'cta' => 'رفتن به آرشیو', 'search' => 'هنرمند آرشیو artists آلبوم ریمیکس پادکست'],
            ['file' => dirname(__DIR__) . '/full-archive/index.php', 'title' => 'فول‌آرشیو سایت مبدأ', 'desc' => 'مرور فهرست گسترده‌ی پست‌ها و هنرمندان سایت منبع و انتخاب محتوای قدیمی‌تر.', 'href' => $site_href('full-archive/'), 'icon' => 'layers', 'badge' => 'آرشیو کامل', 'tone' => 'indigo', 'cta' => 'باز کردن فول‌آرشیو', 'search' => 'فهرست sitemap هنرمند پست‌های قدیمی'],
            ['file' => __DIR__ . '/auto.php', 'title' => 'ارسال خودکار زمان‌بندی‌شده', 'desc' => 'auto.php با کران سرور اجرا می‌شود و در هر نوبت حداکثر یک آیتم را می‌سازد. این پنل عمداً آن را اجرا نمی‌کند.', 'href' => $bot_href('source-test.php?feed=1'), 'icon' => 'clock', 'badge' => 'یک آیتم در هر نوبت', 'tone' => 'amber', 'cta' => 'بررسی فهرست ورودی', 'search' => 'کران cron خودکار auto feed ورودی ویدیو آلبوم'],
        ],
    ],
    [
        'id' => 'trend', 'title' => 'ترند موزیک', 'kicker' => 'MUSIC TRENDS',
        'description' => 'بخش مستقل برای خواندن دو RSS معرفی‌شده و تطبیق ترندها با آرشیو؛ فقط‌خواندنی است و پست، فایل یا کاور نمی‌سازد.',
        'modules' => [
            ['file' => __DIR__ . '/trend-scout.php', 'title' => 'رصد ترند موزیک', 'desc' => 'خواندن RSSهای Musicdel و Musics-fa، تطبیق آهنگ‌های آرشیو و نمایش موارد احتمالی تکراری؛ بدون انتشار خودکار یا کپی فایل و کاور.', 'href' => $bot_href('trend-scout.php'), 'icon' => 'spark', 'badge' => 'RSS · فقط‌خواندنی', 'tone' => 'teal', 'cta' => 'باز کردن ترند موزیک', 'search' => 'musicdel musics-fa ترند موزیک music trend trends API فید رتبه‌بندی منبع جدید'],
        ],
    ],
    [
        'id' => 'review', 'title' => 'بازبینی و ترمیم', 'kicker' => 'REVIEW & REPAIR',
        'description' => 'ابزارهای خواندنی و تعمیرات مرحله‌ای؛ پیش از نوشتن، صفحه‌ی هر ابزار را بخوانید و پیش‌نمایش را بررسی کنید.',
        'modules' => [
            ['file' => __DIR__ . '/source-test.php', 'title' => 'آزمایش منبع و فید', 'desc' => 'خواندن صفحه یا فهرست‌های تازه‌ی منبع، بدون ساخت پست؛ برای عیب‌یابی داده‌های ورودی.', 'href' => $bot_href('source-test.php'), 'icon' => 'scan', 'badge' => 'فقط‌خواندنی', 'tone' => 'blue', 'cta' => 'آزمایش منبع', 'search' => 'feed فید لینک آهنگ منبع بدون نوشتن'],
            ['file' => __DIR__ . '/draft-audit.php', 'title' => 'ممیزی پیش‌نویس‌ها', 'desc' => 'گزارش فقط‌خواندنی پیش‌نویس‌های واردشده؛ برای مرور قبل از انتشار.', 'href' => $bot_href('draft-audit.php'), 'icon' => 'check', 'badge' => 'فقط‌خواندنی', 'tone' => 'teal', 'cta' => 'دیدن گزارش', 'search' => 'draft audit پیش نویس گزارش بررسی'],
            ['file' => __DIR__ . '/backfill.php', 'title' => 'تکمیل اطلاعات پست‌های قبلی', 'desc' => 'بررسی تاریخ انتشار، ژانر، حال‌وهوا و عوامل؛ ابتدا فهرست و پیش‌نمایش، سپس انتخاب و اجرا.', 'href' => $bot_href('backfill.php'), 'icon' => 'layers', 'badge' => 'انتخابی', 'tone' => 'indigo', 'cta' => 'مرور موارد ناقص', 'search' => 'تاریخ انتشار ترانه سرا آهنگساز تنظیم ژانر حال و هوا backfill'],
            ['file' => __DIR__ . '/cover-repair.php', 'title' => 'بازگردانی کاورهای جاافتاده', 'desc' => 'فقط پست منتشرشده‌ی بدون تصویر شاخص؛ پیش‌نمایش و تأیید مجدد، حداکثر ۲۰ مورد در هر دسته.', 'href' => $bot_href('cover-repair.php'), 'icon' => 'image', 'badge' => 'ایمن · تا ۲۰ مورد', 'tone' => 'teal', 'cta' => 'بازبینی کاورها', 'search' => 'featured image تصویر شاخص کاور repair restore ترمیم'],
            ['file' => __DIR__ . '/dl-repair.php', 'title' => 'سلامت فایل‌های دانلود', 'desc' => 'بررسی وضعیت فایل روی هاست دانلود؛ انتقال مجدد فقط برای مواردی که خودتان انتخاب و تأیید می‌کنید.', 'href' => $bot_href('dl-repair.php'), 'icon' => 'download', 'badge' => 'بازبینی قبل از اجرا', 'tone' => 'amber', 'cta' => 'بررسی فایل‌ها', 'search' => 'download host دانلود 320 128 repair انتقال فایل'],
        ],
    ],
    [
        'id' => 'media', 'title' => 'کاور و کیفیت رسانه', 'kicker' => 'MEDIA',
        'description' => 'ابزارهای گروهی کاورها را جدا از انتشار نگه دارید؛ هر دو روند پیش‌نمایش/بازگشت خودشان را دارند.',
        'modules' => [
            ['file' => __DIR__ . '/cover-studio.php', 'title' => 'طراح کاور اختصاصی آهنگ‌بان', 'desc' => 'ساخت PNG انتزاعی از نام اصلی خواننده و آهنگ؛ پیش‌نمایش زنده و ثبت اختیاری، بدون حذف کاور قبلی.', 'href' => $bot_href('cover-studio.php'), 'icon' => 'palette', 'badge' => '۱۰۸۰×۱۰۸۰ · قابل‌بازگشت', 'tone' => 'violet', 'cta' => 'ساخت کاور اختصاصی', 'search' => 'cover artwork کاور طراحی اختصاصی آهنگ خواننده png'],
            ['file' => __DIR__ . '/watermark-batch.php', 'title' => 'واترمارک دسته‌ای', 'desc' => 'پیش‌نمایش تنظیمات و پردازش مرحله‌ای؛ نسخه‌ی اصلی کاور برای بازگشت نگه داشته می‌شود.', 'href' => $bot_href('watermark-batch.php'), 'icon' => 'palette', 'badge' => 'قابل‌بازگشت', 'tone' => 'violet', 'cta' => 'باز کردن ابزار واترمارک', 'search' => 'logo watermark لوگو کاور نسخه اصلی'],
            ['file' => __DIR__ . '/webp-batch.php', 'title' => 'WebP دسته‌ای', 'desc' => 'ساخت دوباره‌ی اندازه‌های نمایشی از تصویر اصلی؛ امکان برگشت به JPEG در همان ابزار.', 'href' => $bot_href('webp-batch.php'), 'icon' => 'image', 'badge' => 'قابل‌بازگشت', 'tone' => 'blue', 'cta' => 'مدیریت WebP', 'search' => 'webp jpeg تصویر حجم بهینه سازی'],
        ],
    ],
    [
        'id' => 'maintenance', 'title' => 'مدیریت و نگه‌داری', 'kicker' => 'MAINTENANCE',
        'description' => 'ابزارهای کم‌کاربردتر و یک‌باره؛ تغییرات فقط بعد از انتخاب و تأیید داخل همان ماژول انجام می‌شوند.',
        'modules' => [
            ['file' => __DIR__ . '/domain-tool.php', 'title' => 'مدیریت دامنه‌ی لینک‌ها', 'desc' => 'پیدا کردن یا اصلاح دسته‌ای لینک‌ها؛ پیش‌نمایش را با دقت بررسی و از اجرای واقعی جدا کنید.', 'href' => $bot_href('domain-tool.php'), 'icon' => 'link', 'badge' => 'احتیاط', 'tone' => 'amber', 'cta' => 'باز کردن ابزار دامنه', 'search' => 'domain دامنه لینک داخلی تغییر هاست'],
            ['file' => __DIR__ . '/duplicate-songs.php', 'title' => 'پاک‌سازی آهنگ‌های تکراری', 'desc' => 'شناسایی پست‌های تکراری وردپرس و فایل‌های MP3 با پسوند 2؛ پیش از حذف، تطبیق هش و لینک‌های فعال بررسی می‌شوند.', 'href' => $bot_href('duplicate-songs.php'), 'icon' => 'download', 'badge' => 'پیش‌نمایش و تأیید', 'tone' => 'amber', 'cta' => 'اسکن آهنگ‌های تکراری', 'search' => 'duplicate آهنگ تکراری فایل 2 mp3 هاست دانلود حذف وردپرس trash'],
            ['file' => __DIR__ . '/song-identity-backfill.php', 'title' => 'آماده‌سازی آرشیو برای تشخیص آهنگ تکراری', 'desc' => 'درج کلید یکتای ISRC/خواننده/آهنگ روی ۱۰۰ پست در هر مرحله؛ فقط متای داخلی عوض می‌شود و محتوای پست دست‌نخورده می‌ماند.', 'href' => $bot_href('song-identity-backfill.php'), 'icon' => 'scan', 'badge' => '۱۰۰تایی · غیرمخرب', 'tone' => 'teal', 'cta' => 'ادامه‌ی آماده‌سازی', 'search' => 'identity fingerprint isrc شناسه یکتا backfill duplicate تشخیص منبع'],
            ['file' => __DIR__ . '/cleanup-duplicate-remix-titles.php', 'title' => 'اصلاح عنوان ریمیکس تکراری', 'desc' => 'فهرست پیشنهادها را مرور کنید؛ فقط موردهای انتخاب‌شده با تأیید ابزار اصلاح می‌شوند.', 'href' => $bot_href('cleanup-duplicate-remix-titles.php'), 'icon' => 'check', 'badge' => 'یک‌باره', 'tone' => 'violet', 'cta' => 'مرور عنوان‌ها', 'search' => 'duplicate title remix عنوان تکراری'],
            ['file' => __DIR__ . '/cleanup-double-remix.php', 'title' => 'اصلاح نامک نوع تکراری', 'desc' => 'پیدا کردن پسوند تکراری ریمیکس، آلبوم یا ویدیو؛ فقط نامک پست‌های انتخابی عوض می‌شود.', 'href' => $bot_href('cleanup-double-remix.php'), 'icon' => 'check', 'badge' => 'یک‌باره', 'tone' => 'violet', 'cta' => 'مرور نامک‌ها', 'search' => 'slug permalink نامک ریمیکس آلبوم ویدیو تکراری'],
            ['file' => __DIR__ . '/merge-artist.php', 'title' => 'ادغام هنرمندان', 'desc' => 'ابزار پیش‌نمایش و ادغام ترم‌های هنرمند؛ شناسه‌ی مبدأ و مقصد را با دقت کنترل کنید.', 'href' => $bot_href('merge-artist.php'), 'icon' => 'layers', 'badge' => 'تغییر داده', 'tone' => 'amber', 'cta' => 'راهنمای ادغام', 'search' => 'merge artist هنرمند ترم taxonomy ادغام'],
            ['file' => __DIR__ . '/meta-compare.php', 'title' => 'مقایسه و عیب‌یابی متا', 'desc' => 'مقایسه‌ی اطلاعات دو پست و بررسی فیلدها؛ ابزار فقط اطلاعات را می‌خواند.', 'href' => $bot_href('meta-compare.php'), 'icon' => 'scan', 'badge' => 'فقط‌خواندنی', 'tone' => 'blue', 'cta' => 'باز کردن مقایسه', 'search' => 'meta compare acf post پست فیلد عیب یابی'],
        ],
    ],
];

$published_count = 0;
$draft_count = 0;
if (function_exists('wp_count_posts')) {
    $post_counts = wp_count_posts('post');
    if (is_object($post_counts)) {
        $published_count = isset($post_counts->publish) ? (int) $post_counts->publish : 0;
        $draft_count = isset($post_counts->draft) ? (int) $post_counts->draft : 0;
    }
}
$site_name = function_exists('get_bloginfo') ? get_bloginfo('name') : 'AhangBan';
$wp_version = isset($GLOBALS['wp_version']) ? (string) $GLOBALS['wp_version'] : '';
$auto_last = function_exists('get_option') ? get_option('bm_auto_last', []) : [];
$auto_last_label = 'هنوز گزارشی از کران ثبت نشده';
$auto_last_time = '';
if (is_array($auto_last) && !empty($auto_last['time'])) {
    $auto_last_time = function_exists('date_i18n') ? date_i18n('j F، H:i', (int) $auto_last['time']) : date('Y-m-d H:i', (int) $auto_last['time']);
    $auto_last_label = !empty($auto_last['text']) ? (string) $auto_last['text'] : 'اجرای زمان‌بندی‌شده ثبت شده است.';
}
$settings_file = bm_panel_settings_path();
$settings_mtime = is_file($settings_file) ? (int) @filemtime($settings_file) : 0;
$settings_saved_at = $settings_mtime > 0
    ? (function_exists('date_i18n') ? date_i18n('j F، H:i', $settings_mtime) : date('Y-m-d H:i', $settings_mtime))
    : 'بدون تغییر؛ مقدارهای config.php فعال‌اند';
$backup_url = 'https://raw.githubusercontent.com/Masoumiofficial/musicbot/2c7fb709176523f33b2e27baf54cf98e34b82248/backups/music-publication-scripts-pre-panel-2026-10-18.zip';

?><!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#f6f5fb">
<title>استودیو انتشار آهنگ‌بان | <?php echo bm_dashboard_h($site_name); ?></title>
<link rel="stylesheet" href="<?php echo esc_url($bot_href('files/dashboard.css')); ?>?v=1.0.1">
<script defer src="<?php echo esc_url($bot_href('files/dashboard.js')); ?>?v=1.0.0"></script>
</head>
<body>
<div class="app-shell">
    <aside class="sidebar">
        <a class="brand" href="#top" aria-label="استودیو انتشار آهنگ‌بان">
            <span class="brand-mark"><svg viewBox="0 0 32 32" aria-hidden="true"><path d="M20.5 5.2v15.1a5.2 5.2 0 1 1-2.8-4.6V9.1l9-2v10.5a5.2 5.2 0 1 1-2.8-4.6V3.6l-3.4.8Z"/></svg></span>
            <span class="brand-copy"><strong>استودیو آهنگ‌بان</strong><small>MUSIC STUDIO</small></span>
        </a>
        <div class="sidebar-site"><span class="site-dot"></span><span><?php echo bm_dashboard_h($site_name); ?></span><small>پنل خصوصی</small></div>
        <div class="side-label">فضای کار</div>
        <nav class="side-nav" aria-label="ناوبری پنل">
            <a class="side-link is-active" href="#top"><span class="side-icon"><?php echo $icon['spark']; ?></span><span>نمای کلی</span></a>
            <a class="side-link" href="#publish"><span class="side-icon"><?php echo $icon['note']; ?></span><span>انتشار و آرشیو</span></a>
            <a class="side-link" href="#trend"><span class="side-icon"><?php echo $icon['spark']; ?></span><span>ترند موزیک</span></a>
            <a class="side-link" href="#review"><span class="side-icon"><?php echo $icon['check']; ?></span><span>بازبینی و ترمیم</span></a>
            <a class="side-link" href="#media"><span class="side-icon"><?php echo $icon['image']; ?></span><span>کاور و رسانه</span></a>
            <a class="side-link" href="#maintenance"><span class="side-icon"><?php echo $icon['settings']; ?></span><span>نگه‌داری</span></a>
            <a class="side-link" href="#settings"><span class="side-icon"><?php echo $icon['settings']; ?></span><span>تنظیمات و راهنما</span><span class="nav-count">۱۹</span></a>
        </nav>
        <div class="sidebar-spacer"></div>
        <div class="sidebar-note">
            <span class="note-icon"><?php echo $icon['shield']; ?></span>
            <strong>هسته‌ی اصلی محفوظ است</strong>
            <p>هر ابزار جداگانه اجرا می‌شود؛ این صفحه فقط یک ورودی منظم و تنظیمات مجاز فراهم می‌کند.</p>
        </div>
        <a class="sidebar-backup" href="<?php echo esc_url($backup_url); ?>" download>
            <span><?php echo $icon['download']; ?></span><span>دانلود پشتیبان پیش از پنل</span>
        </a>
        <div class="sidebar-foot">نسخه‌ی داشبورد <b>1.0</b><?php if ($wp_version !== '') : ?> <span>·</span> وردپرس <?php echo bm_dashboard_h($wp_version); ?><?php endif; ?></div>
    </aside>

    <main class="main-content" id="top">
        <header class="topbar">
            <div class="breadcrumb"><span>استودیو</span><b>/</b><strong>نمای کلی</strong></div>
            <div class="topbar-actions">
                <span class="secure-pill"><i></i><?php echo $icon['shield']; ?> ورود امن</span>
                <a class="top-settings" href="#settings" aria-label="رفتن به تنظیمات"><?php echo $icon['settings']; ?></a>
            </div>
        </header>

        <section class="hero-panel" aria-labelledby="hero-title">
            <div class="hero-copy">
                <div class="eyebrow"><span class="eyebrow-line"></span> MUSIC PUBLICATION WORKSPACE</div>
                <h1 id="hero-title">همه‌ی مسیرهای انتشار،<br><em>در یک میز کار.</em></h1>
                <p>از ثبت یک تک‌آهنگ تا مراقبت از آرشیو؛ ابزارهای آشنا، مرتب و آماده‌ی کار — بدون دست‌کاری در هسته‌ی فعلی.</p>
                <div class="hero-actions">
                    <a class="button button-primary" href="<?php echo esc_url($site_href('postsaz/')); ?>"><span><?php echo $icon['note']; ?></span> شروع انتشار <b>←</b></a>
                    <a class="button button-quiet" href="#modules">مرور ماژول‌ها</a>
                </div>
                <div class="hero-footnote"><span class="hero-pulse"></span> متصل به <?php echo bm_dashboard_h($site_name); ?> <i>·</i> ابزارها مستقل باقی مانده‌اند</div>
            </div>
            <div class="hero-art" aria-hidden="true">
                <div class="art-ring ring-one"></div><div class="art-ring ring-two"></div>
                <div class="vinyl"><div class="vinyl-groove groove-one"></div><div class="vinyl-groove groove-two"></div><div class="vinyl-groove groove-three"></div><div class="vinyl-label"><span>AHANG</span><b>♫</b><small>STUDIO · 01</small></div></div>
                <div class="art-note note-a">♪</div><div class="art-note note-b">♫</div>
                <div class="art-chip chip-live"><span></span> ON AIR</div>
                <div class="art-chip chip-quality"><?php echo $icon['spark']; ?><span>کیفیتِ هر مرحله</span></div>
            </div>
            <div class="hero-orb orb-one"></div><div class="hero-orb orb-two"></div>
        </section>

        <section class="overview-strip" aria-label="نمای کلی سایت">
            <div class="overview-heading"><span class="overview-icon"><?php echo $icon['layers']; ?></span><div><strong>وضعیت میز کار</strong><small>نمای کلی از محتوای سایت</small></div></div>
            <div class="overview-stat"><span>پست‌های منتشرشده</span><strong><?php echo number_format_i18n($published_count); ?></strong><i class="stat-dot stat-dot--green"></i></div>
            <div class="overview-stat"><span>پیش‌نویس‌ها</span><strong><?php echo number_format_i18n($draft_count); ?></strong><i class="stat-dot stat-dot--amber"></i></div>
            <div class="overview-last"><span class="last-icon"><?php echo $icon['clock']; ?></span><div><small>آخرین اجرای خودکار</small><strong><?php echo $auto_last_time !== '' ? bm_dashboard_h($auto_last_time) : 'در انتظار کران'; ?></strong><span title="<?php echo esc_attr($auto_last_label); ?>"><?php echo bm_dashboard_h($auto_last_label); ?></span></div></div>
        </section>

        <section class="modules-section" id="modules" aria-labelledby="modules-title">
            <div class="section-heading section-heading--modules">
                <div><div class="eyebrow eyebrow--soft">YOUR TOOLKIT</div><h2 id="modules-title">ماژول‌های کاری</h2><p>هر کارت، همان ابزار مستقل خودش را باز می‌کند.</p></div>
                <label class="module-search"><span><?php echo $icon['search']; ?></span><input type="search" id="module-search" placeholder="جست‌وجو در ابزارها…" autocomplete="off" aria-label="جست‌وجو در ماژول‌ها"><kbd>⌕</kbd></label>
            </div>
            <div class="search-result" id="search-result" aria-live="polite"></div>
            <?php foreach ($groups as $group) : ?>
                <section class="module-group" id="<?php echo esc_attr($group['id']); ?>" aria-labelledby="group-<?php echo esc_attr($group['id']); ?>">
                    <div class="group-heading"><div><span class="group-kicker"><?php echo esc_html($group['kicker']); ?></span><h3 id="group-<?php echo esc_attr($group['id']); ?>"><?php echo esc_html($group['title']); ?></h3></div><p><?php echo esc_html($group['description']); ?></p></div>
                    <div class="module-grid">
                        <?php foreach ($group['modules'] as $module) : ?>
                            <?php if (!is_file($module['file'])) { continue; } ?>
                            <article class="module-card" data-search="<?php echo esc_attr($module['title'] . ' ' . $module['desc'] . ' ' . $module['search']); ?>">
                                <div class="module-card-top"><span class="module-icon module-icon--<?php echo esc_attr($module['tone']); ?>"><?php echo $icon[$module['icon']]; ?></span><span class="module-badge module-badge--<?php echo esc_attr($module['tone']); ?>"><?php echo esc_html($module['badge']); ?></span></div>
                                <h4><?php echo esc_html($module['title']); ?></h4>
                                <p><?php echo esc_html($module['desc']); ?></p>
                                <a class="module-action" href="<?php echo esc_url($module['href']); ?>"><span><?php echo esc_html($module['cta']); ?></span><i><?php echo $icon['arrow']; ?></i></a>
                            </article>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endforeach; ?>
            <div class="no-results" id="no-results" hidden><span><?php echo $icon['search']; ?></span><strong>ابزاری پیدا نشد</strong><p>عبارت دیگری را جست‌وجو کنید.</p></div>
        </section>

        <section class="settings-section" id="settings" aria-labelledby="settings-title">
            <div class="settings-heading">
                <div><div class="eyebrow eyebrow--soft">CONTROL ROOM</div><h2 id="settings-title">تنظیمات و راهنمای کار</h2><p>فقط گزینه‌های مجازِ موجود در پیکربندی ربات؛ ذخیره، از درخواست بعدی فعال می‌شود.</p></div>
                <span class="settings-safe"><?php echo $icon['shield']; ?> هسته‌ی اصلی دست‌نخورده</span>
            </div>

            <?php if (!empty($_GET['saved'])) : ?>
                <div class="notice notice--success" role="status"><span><?php echo $icon['check']; ?></span><div><strong>تنظیمات ذخیره شد</strong><small>مقادیر تازه در اجرای بعدی ماژول‌ها اعمال می‌شود.</small></div></div>
            <?php endif; ?>
            <?php if ($settings_errors) : ?>
                <div class="notice notice--error" role="alert"><span>!</span><div><strong>تنظیمات ذخیره نشد</strong><ul><?php foreach ($settings_errors as $error) : ?><li><?php echo esc_html($error); ?></li><?php endforeach; ?></ul></div></div>
            <?php endif; ?>

            <div class="settings-layout">
                <form class="settings-form" id="settings-form" method="post" action="<?php echo esc_url($dashboard_url . '#settings'); ?>">
                    <?php wp_nonce_field('bm_panel_settings', '_bm_panel_nonce', false); ?>
                    <input type="hidden" name="_bm_panel_action" value="save-settings">
                    <div class="settings-card">
                        <div class="settings-card-heading"><span class="settings-card-icon settings-card-icon--violet"><?php echo $icon['clock']; ?></span><div><h3>ارسال خودکار</h3><p>فهرست محتوا در هر اجرای کران بررسی می‌شود؛ شروع اولیه برای جلوگیری از ورود انبوه قدیمی‌هاست.</p></div></div>
                        <div class="settings-card-body">
                            <?php bm_dashboard_render_switch('bot_auto_video', 'ارسال خودکار موزیک‌ویدیو', 'اگر روشن باشد و فهرست آهنگ تازه خالی باشد، هر بار یک ویدیو هم بررسی می‌شود.', $settings_form); ?>
                            <?php bm_dashboard_render_switch('bot_auto_album', 'ارسال خودکار آلبوم', 'آلبوم‌ها با همان موتور پست‌ساز ثبت می‌شوند؛ این گزینه روی ارسال دستی اثر ندارد.', $settings_form); ?>
                            <?php bm_dashboard_render_number('bot_auto_media_items', 'تعداد آیتم‌های قابل بررسی در هر فهرست', 'حداکثر تعداد ردیف‌های جدیدترین ویدیوها یا آلبوم‌ها که هر اجرا می‌خواند.', $settings_form, 1, 50, 'آیتم'); ?>
                            <?php bm_dashboard_render_number('bot_auto_media_first', 'شروع اولیه‌ی فهرست تازه', 'بار اول فقط این تعداد ثبت می‌شود؛ بقیه‌ی ردیف‌های قدیمی کنار گذاشته می‌شوند.', $settings_form, 0, 50, 'آیتم'); ?>
                        </div>
                    </div>

                    <div class="settings-card">
                        <div class="settings-card-heading"><span class="settings-card-icon settings-card-icon--blue"><?php echo $icon['note']; ?></span><div><h3>ثبت و عنوان</h3><p>پیش‌فرض‌های کم‌ریسک حفظ می‌شوند؛ تصمیم نهایی برای هر ارسال دستی همچنان در فرم همان ماژول است.</p></div></div>
                        <div class="settings-card-body">
                            <?php bm_dashboard_render_text('bot_title_template', 'الگوی عنوان آهنگ', 'برای عنوان پست و متای سئو استفاده می‌شود. جای دو بخش را می‌توانید جابه‌جا کنید.', $settings_form, 220); ?>
                            <?php bm_dashboard_render_select('bot_same_title', 'برخورد با عنوان تکراری', 'وقتی لینک مبدأ متفاوت باشد اما نام آهنگ یکی باشد؛ همان لینک تکراری در هر حالت رد می‌شود.', $settings_form, ['skip' => 'رد کردن مورد تکراری (پیشنهادی)', 'number' => 'افزودن شماره‌ی تمایز']); ?>
                            <?php bm_dashboard_render_switch('bot_publish_without_files', 'انتشار بدون فایل دانلود', 'روشن کردن این مورد ممکن است لینک دانلود خراب منتشر کند؛ خاموش بودن پیش‌فرض امن‌تر است.', $settings_form); ?>
                            <?php bm_dashboard_render_select('bot_dl_transport', 'روش ارتباط با هاست دانلود', 'حالت خودکار، قالب‌های فرم را به‌ترتیب امتحان می‌کند. multipart قدیمی است و ممکن است با WAF مسدود شود.', $settings_form, ['auto' => 'خودکار (پیشنهادی)', 'form' => 'فرم ساده', 'wrapped' => 'بسته‌بندی‌شده', 'multipart' => 'multipart قدیمی']); ?>
                        </div>
                    </div>

                    <div class="settings-card">
                        <div class="settings-card-heading"><span class="settings-card-icon settings-card-icon--teal"><?php echo $icon['image']; ?></span><div><h3>کاور و کیفیت تصویر</h3><p>این گزینه‌ها برای کاورهای پست‌های تازه‌ی ربات و پست‌ساز است؛ ابزار دسته‌ای آرشیو مستقل می‌ماند.</p></div></div>
                        <div class="settings-card-body">
                            <?php bm_dashboard_render_number('bot_cover_size', 'حداکثر ضلع کاور', '۰ یعنی تغییر اندازه نده؛ مقادیر بزرگ‌تر سقف ضلع مربعی کاور را بر حسب پیکسل تعیین می‌کند.', $settings_form, 0, 3000, 'px'); ?>
                            <?php bm_dashboard_render_switch('bot_webp', 'ساخت WebP برای اندازه‌های نمایشی', 'فایل اصلی JPEG/PNG باقی می‌ماند؛ فقط اندازه‌های کوچک‌تر در صورت پشتیبانی هاست WebP می‌شوند.', $settings_form); ?>
                            <?php bm_dashboard_render_number('bot_webp_quality', 'کیفیت WebP', 'مقدار پیش‌فرض ۸۲ تعادل مناسبی میان کیفیت و حجم فایل دارد.', $settings_form, 1, 100, '%'); ?>
                            <?php bm_dashboard_render_switch('bot_watermark', 'افزودن واترمارک به کاور تازه', 'لوگوی تنظیم‌شده روی کاور پست‌های تازه می‌نشیند؛ ویرایش آرشیو قدیمی از ماژول واترمارک دسته‌ای است.', $settings_form); ?>
                            <?php bm_dashboard_render_select('bot_watermark_position', 'جایگاه لوگو', 'گوشه‌ی قرارگیری لوگو روی تصویر.', $settings_form, ['bottom-right' => 'پایین راست', 'bottom-left' => 'پایین چپ', 'top-right' => 'بالا راست', 'top-left' => 'بالا چپ']); ?>
                            <?php bm_dashboard_render_number('bot_watermark_width', 'عرض لوگو', 'درصدی از عرض کاور؛ پلاک مستطیلی به‌صورت خودکار با لوگو هماهنگ می‌شود.', $settings_form, 5, 40, '%'); ?>
                            <?php bm_dashboard_render_number('bot_watermark_opacity', 'شفافیت لوگو', 'میزان وضوح خود لوگو.', $settings_form, 10, 100, '%'); ?>
                            <?php bm_dashboard_render_switch('bot_watermark_shadow', 'سایه‌ی نرم لوگو', 'به خوانایی لوگو روی کاورهای روشن یا شلوغ کمک می‌کند.', $settings_form); ?>
                            <?php bm_dashboard_render_select('bot_watermark_plate', 'پلاک پشت لوگو', 'حالت خودکار شکل مناسب را بر اساس لوگو انتخاب می‌کند؛ «بدون پلاک» فقط سایه می‌گذارد.', $settings_form, ['auto' => 'خودکار', 'square' => 'مربع', 'rect' => 'مستطیل', 'none' => 'بدون پلاک']); ?>
                            <?php bm_dashboard_render_select('bot_watermark_plate_style', 'نمای پلاک', 'شیشه‌ای محتوای زیر لوگو را نرم می‌کند؛ ساده سطح یک‌دست دارد.', $settings_form, ['glass' => 'شیشه‌ای', 'solid' => 'ساده و یک‌دست']); ?>
                            <?php bm_dashboard_render_number('bot_watermark_plate_opacity', 'پُری پلاک', 'درصد پوشانندگی پلاک پشت لوگو.', $settings_form, 10, 100, '%'); ?>
                        </div>
                    </div>
                    <div class="save-bar">
                        <div><strong>آخرین ذخیره</strong><span><?php echo bm_dashboard_h($settings_saved_at); ?></span><small>تنظیمات به‌صورت فایل خصوصی JSON ذخیره می‌شود؛ رمز ورود در این صفحه ذخیره نمی‌شود.</small></div>
                        <button class="button button-primary save-button" type="submit"><span><?php echo $icon['check']; ?></span> ذخیره‌ی تنظیمات</button>
                    </div>
                </form>

                <aside class="guide-column" aria-label="راهنمای استفاده">
                    <div class="guide-card guide-card--intro"><span class="guide-spark"><?php echo $icon['spark']; ?></span><div class="eyebrow eyebrow--soft">QUICK GUIDE</div><h3>یک روند آرام،<br>انتشار مطمئن.</h3><p>برای مسیر تازه از پست‌ساز استفاده کنید؛ برای ابزارهای نگه‌داری، اول پیش‌نمایش را ببینید.</p></div>
                    <div class="guide-card guide-card--steps"><h3>شروع سریع</h3><ol><li><b>۱</b><span>نوع محتوا را در پست‌ساز انتخاب کنید.</span></li><li><b>۲</b><span>اطلاعات و لینک منبع را وارد و پیش‌نمایش را مرور کنید.</span></li><li><b>۳</b><span>گزارش ثبت را بخوانید؛ برای عیب‌یابی، ماژول مربوط را باز کنید.</span></li></ol><a href="<?php echo esc_url($site_href('postsaz/')); ?>">رفتن به پست‌ساز <i><?php echo $icon['arrow']; ?></i></a></div>
                    <div class="guide-card guide-card--safety"><span class="safety-icon"><?php echo $icon['shield']; ?></span><h3>یادآوری ایمنی</h3><p>بازگردانی کاور فقط برای تصویر شاخصِ خالی است و هر دو مرحله تا ۲۰ مورد را می‌پذیرند؛ پیش‌نمایش و تأیید لازم است و کاور موجود هرگز جایگزین نمی‌شود.</p></div>
                    <div class="guide-card guide-card--cron"><span class="cron-icon"><?php echo $icon['clock']; ?></span><div><h3>ارسال خودکار</h3><p>worker خودکار با کران سرور اجرا می‌شود؛ هر نوبت حداکثر یک آیتم. دکمه‌ی اجرای ناخواسته در این داشبورد وجود ندارد.</p></div></div>
                    <details class="guide-details"><summary>ماژول‌ها و تنظیمات چطور کار می‌کنند؟</summary><div><p>فایل‌های موجود در <code>bot/</code> و <code>postsaz/</code> موتورهای مستقل‌اند. این داشبورد آن‌ها را ادغام یا بازنویسی نمی‌کند؛ فقط لینک‌های مرتب و تعداد محدودی تنظیم قابل‌اعتبارسنجی ارائه می‌دهد.</p><p>ذخیره‌ی تنظیمات، فایل اصلی <code>config.php</code> را تغییر نمی‌دهد. مقدارهای ذخیره‌شده در فایل خصوصی <code>bot/panel-data/settings.json</code> قرار می‌گیرند و در درخواست بعدی روی گزینه‌های مجاز اعمال می‌شوند.</p><p>برای تغییر نام کاربری یا رمز Basic Auth، از تنظیمات موجود سرور استفاده کنید؛ این اطلاعات در فایل تنظیمات داشبورد قرار نمی‌گیرند.</p><a href="<?php echo esc_url($backup_url); ?>" download>دریافت ZIP پشتیبان پیش از تغییرات</a></div></details>
                </aside>
            </div>
        </section>

        <footer class="page-footer"><span>ساخته‌شده برای انتشار دقیق‌تر، نه پیچیده‌تر.</span><span class="page-credit">طراحی و توسعه: <a href="https://etehadwp.com" target="_blank" rel="noopener noreferrer">اتحاد وردپرس</a></span><span><i></i> محیط خصوصی · احراز هویت ربات</span></footer>
    </main>
</div>
</body>
</html>
