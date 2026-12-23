<?php
/**
 * ارسال خودکار از سایت مبدأ — در هر اجرا یک آیتم جدید (تک‌آهنگ، موزیک ویدیو یا آلبوم) ثبت می‌شود (نسخه ۵)
 *
 * منبع آیتم‌های جدید:
 *   - تک‌آهنگ: $bot_feed_urls در config.php (به ترتیب امتحان می‌شود؛ RSS، Atom یا نقشه‌ی سایت). بیاتوموزیک آذر ۱۴۰۵ فید /feed را
 *     حذف کرد؛ آیتم‌ها حالا از نقشه‌ی سایت «آهنگ‌های تازه» (new-sitemap.xml) خوانده می‌شود و خود صفحه‌ی هر آهنگ مستقیم خوانده
 *     می‌شود (bot/source.php) — API قدیمی فقط پشتیبان است.
 *   - موزیک ویدیو و آلبوم: نقشه‌ی سایت فقط تک‌آهنگ دارد؛ این‌ها از فهرست‌های عمومی «ویدیوها» و «آلبوم‌ها»ی سایت مبدأ
 *     ($bot_auto_video_url / $bot_auto_album_url؛ جدیدترین اول) خوانده و با موتور پست‌ساز ثبت می‌شوند (bot/media.php +
 *     postsaz/engine.php — همان مسیر تب‌های ویدیو/آلبوم آرشیو هنرمندان: عنوان «دانلود موزیک ویدیو … از …» / «دانلود آلبوم … از …»،
 *     انتقال فایل‌ها به هاست دانلود، متای _bm_source_url). با $bot_auto_video / $bot_auto_album در config.php خاموش می‌شود؛
 *     بدون پوشه‌ی postsaz هم خودبه‌خود خاموش است. اولویت با تک‌آهنگ‌های جدید است؛ ویدیو/آلبوم وقتی نوبت می‌گیرد که تک‌آهنگ
 *     جدیدی در فهرست نباشد. بار اولی که فهرست ویدیو/آلبوم خوانده می‌شود فقط $bot_auto_media_first آیتم اول آن (پیش‌فرض ۳) ثبت
 *     می‌شود و بقیه‌ی آیتم‌های آن لحظه «قدیمی» (skipped) حساب می‌شوند — از آن به بعد فقط آیتم‌های تازه‌ی فهرست ثبت می‌شوند.
 *   - آهنگ‌های ژانر religious: از genre_slug صفحه تشخیص داده می‌شوند و با نوع Madahi پست‌ساز ثبت می‌شوند؛ اگر پست‌ساز نصب نباشد،
 *     script.php همچنان پست تک‌آهنگ را در دسته‌ی موجود با نامک madahi می‌گذارد.
 *   آزمایش: bot/source-test.php?feed=1 (هر سه فهرست را نشان می‌دهد)
 *
 * دسترسی (دو حالت):
 *   الف) برای اتصال خودکار به هاست دانلود، BM_AUTH_PASS را فقط در wp-config.php/متغیر محیطی سرور تعریف کنید.
 *        اجرای HTTP بدون Basic Auth فقط با توکن جداگانه‌ی تصادفی (حداقل ۳۲ نویسه) مجاز است؛
 *        BM_AUTO_TOKEN را در همان wp-config.php/محیط سرور تعریف کنید و در کران، هدر X-BM-Auto-Token بفرستید:
 *            define('BM_AUTO_TOKEN', 'توکن-تصادفی-حداقل-۳۲-نویسه');
 *            curl -fsS -H "X-BM-Auto-Token: $BM_AUTO_TOKEN" https://ahangban.ir/bot/auto.php
 *            یا   php /home/USER/public_html/bot/auto.php  (اجرای CLI نیازی به توکن ندارد)
 *        درخواست‌های توکن‌دار فقط خلاصه می‌گیرند؛ گزارش کامل و آزادکردن قفل همچنان Basic Auth می‌خواهند.
 *   ب) بدون BM_AUTO_TOKEN معتبر، برای درخواست HTTP مثل بقیه‌ی فایل‌های ربات یوزر/رمز لازم است؛
 *        BM_AUTH_PASS به‌تنهایی مجوز اجرای عمومی این endpoint نیست.
 *   هر ۵ دقیقه یک بار کافی است (0,5,10,15,... * * * *). اجراهای هم‌زمان قفل می‌شوند («اجرای قبلی هنوز تمام نشده است»
 *   یعنی همان لحظه اجرای کران در جریان است — طبیعی است؛ اگر اجرایی قطع شده باشد قفل بعد از ۱۰ دقیقه ($lock_minutes) خودش
 *   آزاد می‌شود یا با auto.php?unlock=1 (با یوزر/رمز ربات) همان لحظه).
 *
 * آیتم‌های بررسی‌شده در جدول wp_subcheck نگه داشته می‌شوند (اگر نباشد ساخته می‌شود).
 * اگر ثبت آیتمی با خطا تمام شود (مثلاً API در دسترس نباشد) وضعیتش failed می‌شود و فقط وقتی
 * آیتم جدیدی در فهرست نباشد، حداکثر $max_attempts بار دوباره امتحان می‌شود؛ یعنی یک آیتم خراب
 * جلوی آهنگ‌های جدید را نمی‌گیرد و یک قطعی موقت هم باعث از دست رفتن آهنگ نمی‌شود.
 * آیتم فید/نقشه‌ی سایت که آلبوم یا موزیک ویدیو است (از عنوان «دانلود آلبوم …»/«دانلود موزیک ویدیو …»، نامک لینک، یا بعد از
 * خواندن صفحه: JSON-LD و متن صفحه) با همان مسیر ویدیو/آلبوم ثبت می‌شود؛ اگر ارسال خودکار آن نوع خاموش باشد — و پلی‌لیست
 * همیشه — با وضعیت skipped کنار گذاشته می‌شود (با پست‌ساز بفرستید).
 * تک‌آهنگی که در صفحه‌اش لینک فایل پیدا نشد failed می‌شود و مثل خطاهای دیگر تا $max_attempts بار دوباره امتحان می‌شود.
 */
include("config.php");
require_once __DIR__ . '/auth.php';
include(dirname(__DIR__) . '/wp-load.php'); // قبل از بررسی دسترسی، تا BM_AUTH_PASS داخل wp-config.php دیده شود
set_time_limit(0);

require_once __DIR__ . '/source.php'; // خواندن فهرست آیتم‌های جدید (فید / نقشه‌ی سایت / فهرست ویدیوها و آلبوم‌ها) و صفحه‌ی آهنگ
require_once __DIR__ . '/media.php';  // ثبت موزیک ویدیو و آلبوم با موتور پست‌ساز (توابع bm_media_*؛ موتور بعداً و فقط در صورت نیاز بارگذاری می‌شود)

// فهرست منابع آیتم‌های جدید: config.php ($bot_feed_urls)؛ اگر تعریف نشده بود، پیش‌فرض‌ها
$feed_urls = (isset($bot_feed_urls) && is_array($bot_feed_urls) && !empty($bot_feed_urls))
    ? $bot_feed_urls
    : ['https://www.mybia2music.com/new-sitemap.xml', 'https://www.mybia2music.com/feed'];
if (!empty($rssFeedUrl)) {
    array_unshift($feed_urls, $rssFeedUrl); // سازگاری با تنظیم قدیمی
}
$subcheck_table = 'wp_subcheck'; // جدول آیتم‌های بررسی‌شده‌ی فهرست
$max_feed_items = 30;            // چند آیتم اول فهرست (جدیدترین‌ها) بررسی شود
$max_attempts   = 3;             // آیتم خطادار حداکثر چند بار (در اجراهای بعدی) دوباره امتحان شود
$lock_minutes   = 10;            // اگر اجرای قبلی هنوز تمام نشده، تا این مدت اجرای جدید شروع نمی‌شود (هر اجرا معمولاً ۱ تا ۵ دقیقه؛
                                 // اگر اجرایی وسط کار قطع شود قفل خودش بعد از این مدت آزاد می‌شود — auto.php?unlock=1 همین حالا)
$lock_minutes_media = 30;        // همان قفل برای ثبت موزیک ویدیو/آلبوم (چند فایل بزرگ به هاست دانلود منتقل می‌شود؛ بیشتر طول می‌کشد)

// موزیک ویدیو و آلبوم (config.php: $bot_auto_video، $bot_auto_album، $bot_auto_video_url، $bot_auto_album_url، $bot_auto_media_items،
// $bot_auto_media_first) — ثبت با موتور پست‌ساز؛ بدون پوشه‌ی postsaz خاموش است
$auto_media = [
    'video' => [
        'on'    => !isset($bot_auto_video) || !empty($bot_auto_video),
        'url'   => !empty($bot_auto_video_url) ? (string) $bot_auto_video_url : 'https://www.mybia2music.com/videos',
        'label' => 'موزیک ویدیو',
        'list'  => 'فهرست ویدیوها',
    ],
    'album' => [
        'on'    => !isset($bot_auto_album) || !empty($bot_auto_album),
        'url'   => !empty($bot_auto_album_url) ? (string) $bot_auto_album_url : 'https://www.mybia2music.com/albums',
        'label' => 'آلبوم',
        'list'  => 'فهرست آلبوم‌ها',
    ],
];
$max_media_items   = isset($bot_auto_media_items) ? max(1, (int) $bot_auto_media_items) : 10; // چند آیتم اول هر فهرست (جدیدترین‌ها) بررسی شود
$media_first_items = isset($bot_auto_media_first) ? max(0, (int) $bot_auto_media_first) : 3;  // بار اول خواندن هر فهرست: فقط این تعداد آیتم اول ثبت شود
$media_first_items = min($media_first_items, $max_media_items);
$postsaz_dir       = bm_media_postsaz_dir(); // '' = پست‌ساز نصب نیست → ویدیو/آلبوم رد می‌شوند (مثل قبل)

/**
 * جدول wp_subcheck: اگر نبود ساخته می‌شود؛ اگر از نسخه‌ی قدیمی (فقط ستون url) بود، ستون‌های وضعیت اضافه می‌شوند
 */
function bm_auto_prepare_table($wpdb, $table) {
    $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));

    if ($exists !== $table) {
        $wpdb->query("CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            url VARCHAR(500) NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'done',
            attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NULL,
            PRIMARY KEY (id),
            KEY url (url(191))
        ) {$wpdb->get_charset_collate()}");
        return;
    }

    $columns = $wpdb->get_col("SHOW COLUMNS FROM {$table}", 0);
    $needed  = [
        'status'     => "VARCHAR(20) NOT NULL DEFAULT 'done'", // ردیف‌های قدیمی = قبلاً ثبت شده
        'attempts'   => 'TINYINT UNSIGNED NOT NULL DEFAULT 0',
        'post_id'    => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
        'created_at' => 'DATETIME NULL',
    ];

    foreach ($needed as $column => $definition) {
        if (!in_array($column, (array) $columns, true)) {
            $wpdb->query("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
        }
    }
}

/**
 * وقتی BM_AUTH_PASS دیده نمی‌شود، روی صفحه‌ی 401 توضیح می‌دهد چرا (بدون نمایش مسیر یا رمز)
 */
function bm_auto_config_note() {
    $prefix = 'auto.php نسخه ۵: BM_AUTH_PASS تعریف نشده، به همین دلیل یوزر/رمز لازم است — ';

    if (!defined('ABSPATH')) {
        return $prefix . 'وردپرس بارگذاری نشد (wp-load.php کنار پوشه‌ی bot پیدا نشد).';
    }

    $config = file_exists(ABSPATH . 'wp-config.php') ? ABSPATH . 'wp-config.php' : dirname(ABSPATH) . '/wp-config.php';
    $text   = is_readable($config) ? (string) @file_get_contents($config) : '';

    if ($text === '') {
        return $prefix . 'wp-config.php قابل خواندن نبود.';
    }
    if (strpos($text, 'BM_AUTH_PASS') === false) {
        return $prefix . 'در wp-config.php که وردپرس استفاده می‌کند، خطی با BM_AUTH_PASS وجود ندارد (احتمالاً فایل دیگری ویرایش شده).';
    }
    return $prefix . 'خط BM_AUTH_PASS در wp-config.php هست ولی اجرا نمی‌شود (داخل کامنت است یا define اشتباه نوشته شده؛ آن را درست زیر define های DB_ بگذارید).';
}

/**
 * پایان اجرا با یک پیام (در حالت خلاصه فقط همین پیام نشان داده می‌شود)
 */
function bm_auto_stop($message) {
    $GLOBALS['bm_auto_summary'] = $message;
    exit($message);
}

/** «۴۵ ثانیه پیش» / «۳ دقیقه پیش» */
function bm_auto_age_text($seconds) {
    $seconds = max(0, (int) $seconds);
    if ($seconds < 90) {
        return $seconds . ' ثانیه پیش';
    }
    if ($seconds < 5400) {
        return (int) round($seconds / 60) . ' دقیقه پیش';
    }
    return (int) round($seconds / 3600) . ' ساعت پیش';
}

/**
 * قفل اجرای جاری (transient bm_auto_lock): ['time' => شروع، 'url' => آیتم در حال ثبت، 'title'] یا null
 * نسخه‌های قبلی فقط زمان را ذخیره می‌کردند؛ آن هم خوانده می‌شود
 */
function bm_auto_lock_info() {
    $lock = get_transient('bm_auto_lock');
    if ($lock === false || $lock === '' || $lock === null) {
        return null;
    }
    if (is_array($lock)) {
        return [
            'time'  => isset($lock['time']) ? (int) $lock['time'] : 0,
            'url'   => isset($lock['url']) ? (string) $lock['url'] : '',
            'title' => isset($lock['title']) ? (string) $lock['title'] : '',
        ];
    }
    return ['time' => (int) $lock, 'url' => '', 'title' => ''];
}

/**
 * گرفتن / به‌روز کردن قفل (زمان شروع همان اولین بار می‌ماند؛ آیتم در حال ثبت بعد از انتخاب اضافه می‌شود)
 * $minutes: مدت قفل؛ 0 = $lock_minutes (ثبت ویدیو/آلبوم $lock_minutes_media می‌دهد)
 */
function bm_auto_lock_set($url = '', $title = '', $minutes = 0) {
    global $lock_minutes;
    if (empty($GLOBALS['bm_auto_started'])) {
        $GLOBALS['bm_auto_started'] = time();
    }
    $title   = wp_strip_all_tags((string) $title);
    $minutes = (int) $minutes > 0 ? (int) $minutes : (int) $lock_minutes;
    set_transient('bm_auto_lock', ['time' => (int) $GLOBALS['bm_auto_started'], 'url' => (string) $url, 'title' => $title], max(1, $minutes) * 60);
    $GLOBALS['bm_auto_locked'] = true;
    if ($url !== '') {
        // بر خلاف قفل، منقضی نمی‌شود: در اجرای بعدی معلوم می‌کند آیتم pending مال چند دقیقه پیش است (bm_auto_finish پاکش می‌کند)
        update_option('bm_auto_running', ['time' => time(), 'url' => (string) $url, 'title' => $title], false);
    }
}

/** متن «آخرین اجرای تمام‌شده» (option bm_auto_last) برای پیام قفل */
function bm_auto_last_text() {
    $last = get_option('bm_auto_last');
    if (!is_array($last) || empty($last['time'])) {
        return '';
    }
    return 'آخرین اجرای تمام‌شده: ' . bm_auto_age_text(time() - (int) $last['time']) . (!empty($last['text']) ? ' — ' . $last['text'] : '');
}

/**
 * نوع آیتم فید/نقشه‌ی سایت که تک‌آهنگ نیست: album | video | playlist — از عنوان فید («دانلود آلبوم …»، «دانلود موزیک ویدیو …»)
 * و نامک لینک (…-album، …-video، /playlist/) تشخیص داده می‌شود (آیتم‌های نقشه‌ی سایت عنوان ندارند).
 * خروجی: '' (تک‌آهنگ / نامعلوم → script.php صفحه را می‌خواند) یا کلید نوع
 */
function bm_auto_item_kind($title, $url) {
    $title = trim(html_entity_decode((string) $title, ENT_QUOTES, 'UTF-8'));
    $path  = strtolower((string) parse_url((string) $url, PHP_URL_PATH));

    if (preg_match('#^(?:دانلود\s+)?(آلبوم|موزیک\s*وید[یئ]و|وید[یئ]و\s*کلیپ|پلی\s*‌?لیست)#u', $title, $m)) {
        $word = preg_replace('/\s+/u', ' ', $m[1]);
        return $word === 'آلبوم' ? 'album' : (strpos($word, 'لیست') !== false ? 'playlist' : 'video');
    }
    if (preg_match('#-album(?:-\d+)?/?$#', $path)) {
        return 'album';
    }
    if (preg_match('#(?:^|[-/])(?:music-)?video(?:-\d+)?/?$#', $path)) {
        return 'video';
    }
    if (strpos($path, '/playlist') !== false) {
        return 'playlist';
    }
    if (preg_match('#^/(?:albums?)(?:/|$)#', $path)) {
        return 'album';
    }
    if (preg_match('#^/(?:videos?|teasers?|karaoke)(?:/|$)#', $path)) {
        return 'video';
    }
    return '';
}

/** نام فارسی نوع آیتم برای گزارش */
function bm_auto_kind_label($kind) {
    $labels = ['music' => 'تک‌آهنگ', 'video' => 'موزیک ویدیو', 'album' => 'آلبوم', 'madahi' => 'مداحی / نوحه', 'playlist' => 'پلی‌لیست'];
    return isset($labels[$kind]) ? $labels[$kind] : (string) $kind;
}

/**
 * بعد از پایان اجرا (حتی اگر script.php با exit یا خطا تمام شده باشد):
 * آزاد کردن قفل، ثبت وضعیت آیتم و چاپ خلاصه
 */
function bm_auto_finish() {
    global $wpdb;

    if (!empty($GLOBALS['bm_auto_locked'])) {
        delete_transient('bm_auto_lock');
        delete_option('bm_auto_running');
    }

    $job  = isset($GLOBALS['bm_auto_job']) ? $GLOBALS['bm_auto_job'] : null;
    $line = isset($GLOBALS['bm_auto_summary']) ? (string) $GLOBALS['bm_auto_summary'] : '';

    if (!empty($job['url'])) {
        // نوع آیتم در خلاصه: «ثبت شد (موزیک ویدیو): …» — تک‌آهنگ مثل قبل بدون پسوند
        $kind_text = (!empty($job['kind']) && $job['kind'] !== 'music') ? ' (' . bm_auto_kind_label($job['kind']) . ')' : '';
        if (!empty($job['done'])) {
            $wpdb->update($job['table'], ['status' => 'done', 'post_id' => (int) $job['post_id']], ['url' => $job['url']]);
            $line = 'ثبت شد' . $kind_text . ': ' . $job['title'] . ' (پست ' . (int) $job['post_id'] . ')'
                . (!empty($job['note']) ? ' — ' . $job['note'] : ''); // ویدیو/آلبوم: «فایل‌ها منتقل نشد؛ پیش‌نویس ماند»
        } elseif (!empty($job['exists'])) {
            // script.php / media.php: همین لینک/عنوان قبلاً در سایت هست → همان پست؛ دیگر تکرار نمی‌شود
            $wpdb->update($job['table'], ['status' => 'done', 'post_id' => (int) $job['exists']], ['url' => $job['url']]);
            $line = 'قبلاً ثبت شده بود' . $kind_text . ': ' . $job['title'] . ' (پست ' . (int) $job['exists'] . ')';
        } elseif (!empty($job['skipped'])) {
            // script.php قبل از ساختن پست فهمیده صفحه تک‌آهنگ نیست (پلی‌لیست، یا ویدیو/آلبوم وقتی ارسال خودکارش خاموش است) → دیگر تکرار نمی‌شود
            $wpdb->update($job['table'], ['status' => 'skipped'], ['url' => $job['url']]);
            $line = 'رد شد: ' . $job['title'] . ' — ' . $job['skipped'];
        } else {
            $wpdb->update($job['table'], ['status' => 'failed'], ['url' => $job['url']]);
            $attempts = (int) $job['attempts'];
            $line = 'ثبت نشد' . $kind_text . ': ' . $job['title'] . ' — '
                . (!empty($job['error']) ? $job['error'] . ' — ' : '')
                . ($attempts < $job['max_attempts']
                    ? 'وقتی آیتم جدیدی در فهرست نباشد دوباره امتحان می‌شود (تلاش ' . $attempts . ' از ' . $job['max_attempts'] . ').'
                    : 'بعد از ' . $job['max_attempts'] . ' تلاش کنار گذاشته شد.');
        }
    }

    if (!empty($GLOBALS['bm_auto_locked'])) {
        // فقط اجراهایی که واقعاً شروع شده‌اند (قفل را گرفته‌اند) «آخرین اجرا» حساب می‌شوند — نه اجراهای ردشده با قفل
        update_option('bm_auto_last', ['time' => time(), 'text' => mb_substr(wp_strip_all_tags($line), 0, 300)], false);
    }

    if (!empty($GLOBALS['bm_auto_quiet'])) {
        // درخواست بدون یوزر/رمز (کران): گزارش کامل نشان داده نمی‌شود، فقط یک خط خلاصه
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        echo ($line !== '' ? $line : 'خطا در اجرا — برای دیدن جزئیات auto.php?report=1 را با یوزر/رمز ربات باز کنید.');
    } elseif (!empty($job['url'])) {
        echo '<p>' . $line . '</p>';
    }
}

/* -------------------------------------------------------
 |  1) دسترسی
 |  - CLI: اجرا مجاز است (برای cron محلی)
 |  - HTTP: Basic Auth، مگر این‌که BM_AUTH_PASS و توکن مستقل BM_AUTO_TOKEN معتبر باشند
 |  - توکن header فقط اجرای خلاصه را مجاز می‌کند؛ report/unlock همیشه Basic Auth می‌خواهند
 * ------------------------------------------------------ */
if (PHP_SAPI !== 'cli' && function_exists('bm_auth_require_https')) {
    bm_auth_require_https(); // bearer-token execution is also HTTPS-only; it does not enter bm_require_auth() below
}
$bm_server_pass = (defined('BM_AUTH_PASS') && (string) BM_AUTH_PASS !== '') || (string) getenv('BM_AUTH_PASS') !== '';
$bm_auto_token = defined('BM_AUTO_TOKEN') ? (string) BM_AUTO_TOKEN : (string) getenv('BM_AUTO_TOKEN');
$bm_request_token = isset($_SERVER['HTTP_X_BM_AUTO_TOKEN']) ? trim((string) $_SERVER['HTTP_X_BM_AUTO_TOKEN']) : '';
$bm_token_valid = strlen($bm_auto_token) >= 32 && $bm_request_token !== '' && hash_equals($bm_auto_token, $bm_request_token);
list($bm_req_user) = bm_auth_request_credentials();
$bm_quiet = false;
$bm_unattended_http = $bm_server_pass && $bm_token_valid;

if (PHP_SAPI !== 'cli' && $bm_req_user === null && !isset($_GET['report']) && !isset($_GET['unlock']) && $bm_unattended_http) {
    $bm_quiet = true;
} else {
    if ($bm_req_user === null && !$bm_server_pass && PHP_SAPI !== 'cli') {
        // زیر صفحه‌ی 401 دلیل لازم بودن یوزر/رمز را هم نشان بده (برای عیب‌یابی)
        register_shutdown_function(function () {
            echo '<p dir="rtl" style="font-family:tahoma,sans-serif;text-align:center;color:#555">' . bm_auto_config_note() . '</p>';
        });
    }
    bm_require_auth();
}

if (PHP_SAPI !== 'cli') {
    header('Content-Type: text/html; charset=utf-8');
}

$GLOBALS['bm_auto_quiet']   = $bm_quiet;
$GLOBALS['bm_auto_summary'] = '';
$GLOBALS['bm_auto_job']     = null;
$GLOBALS['bm_auto_locked']  = false;
$GLOBALS['bm_auto_started'] = 0;
register_shutdown_function('bm_auto_finish');

if ($bm_quiet) {
    ob_start();
}

/* -------------------------------------------------------
 |  2) پیش‌شرط‌ها — قبل از خواندن فهرست، تا آیتمی بی‌دلیل مصرف نشود
 * ------------------------------------------------------ */
if (bm_auth_userpwd() === '') {
    bm_auto_stop('خطا: یوزر/رمز اتصال به هاست دانلود در دسترس نیست؛ هیچ آیتمی پردازش نشد. '
        . 'یا BM_AUTH_PASS را در wp-config.php تعریف کنید یا کران را با یوزر/رمز ربات صدا بزنید.');
}

global $wpdb;
bm_auto_prepare_table($wpdb, $subcheck_table);

/* قفل اجراهای هم‌زمان: هر اجرا یک آیتم ثبت می‌کند و ۱ تا ۵ دقیقه طول می‌کشد (خواندن صفحه‌ی مبدأ، کاور، انتقال فایل‌ها به
   هاست دانلود؛ موزیک ویدیو/آلبوم با چند فایل بزرگ بیشتر — قفلش $lock_minutes_media دقیقه است). اگر اجرایی وسط کار قطع شود
   (مثلاً سرور پروسه را بکشد) قفل خودش بعد از مدتش آزاد می‌شود و آیتمی که pending مانده در اجرای بعدی failed می‌شود تا دوباره
   امتحان شود. auto.php?unlock=1 (با یوزر/رمز) قفل را همین حالا آزاد می‌کند. */
$bm_lock = bm_auto_lock_info();
if (isset($_GET['unlock']) && !$bm_quiet) { // ?unlock=1 همیشه یوزر/رمز می‌خواهد (بخش ۱)؛ !$bm_quiet فقط محض اطمینان
    if ($bm_lock === null) {
        bm_auto_stop('قفلی وجود نداشت؛ اجرای بعدی (کران یا باز کردن auto.php) طبق معمول انجام می‌شود.');
    }
    delete_transient('bm_auto_lock');
    delete_option('bm_auto_running');
    if ($bm_lock['url'] !== '') {
        // آیتم آن اجرا اگر هنوز pending است، failed می‌شود تا (وقتی آیتم جدیدی نباشد) دوباره امتحان شود
        $wpdb->update($subcheck_table, ['status' => 'failed'], ['url' => $bm_lock['url'], 'status' => 'pending']);
    }
    bm_auto_stop('قفل اجرای قبلی آزاد شد (شروع ' . bm_auto_age_text(time() - $bm_lock['time'])
        . ($bm_lock['title'] !== '' ? ' — در حال ثبت «' . $bm_lock['title'] . '»' : '') . ').'
        . ($bm_lock['url'] !== '' ? ' اگر آن آهنگ ثبت نشده باشد، وقتی آیتم جدیدی در فهرست نباشد دوباره امتحان می‌شود.' : '')
        . ' اجرای بعدی (کران یا باز کردن auto.php) طبق معمول انجام می‌شود.');
}
if ($bm_lock !== null) {
    $bm_lock_age = $bm_lock['time'] > 0 ? time() - $bm_lock['time'] : 0;
    bm_auto_stop('اجرای قبلی هنوز تمام نشده است (شروع ' . bm_auto_age_text($bm_lock_age)
        . ($bm_lock['title'] !== '' ? ' — در حال ثبت «' . $bm_lock['title'] . '»' : '') . ')؛ این اجرا رد شد.'
        . ' هر اجرا یک آیتم ثبت می‌کند و معمولاً ۱ تا ۵ دقیقه (موزیک ویدیو/آلبوم بیشتر) طول می‌کشد؛ کران هر ۵ دقیقه دوباره امتحان می‌کند.'
        . ' اگر اجرای قبلی قطع شده باشد، قفل خودش حداکثر ' . max(0, max($lock_minutes, $lock_minutes_media) - (int) floor($bm_lock_age / 60)) . ' دقیقه‌ی دیگر آزاد می‌شود'
        . (!$bm_quiet ? ' — یا اگر مطمئنی قطع شده، همین حالا: auto.php?unlock=1' : '') . '.'
        . (bm_auto_last_text() !== '' ? ' ' . bm_auto_last_text() . '.' : ''));
}
bm_auto_lock_set();

/* آیتمی که از اجرای قطع‌شده‌ی قبلی pending مانده → failed، تا دوباره امتحان شود. فقط وقتی مطمئنیم آن اجرا زنده نیست:
   bm_auto_running با شروع ثبت هر آیتم نوشته و در پایان پاک می‌شود؛ قفل منقضی شده ولی یک اجرای خیلی کند (set_time_limit(0))
   می‌تواند هنوز زنده باشد و نباید همان آیتم دو بار ثبت شود. بدون این نشانه (نسخه‌ی قدیمی) یا بعد از ۳۰ دقیقه (ویدیو/آلبوم:
   $lock_minutes_media + ۱۰) → قطعاً مرده. (اگر هم زنده بود، تلاش دوباره همان پست را پیدا می‌کند: لینک مبدأ / عنوان تکراری.) */
$bm_running     = get_option('bm_auto_running');
$bm_running_age = (is_array($bm_running) && !empty($bm_running['time'])) ? time() - (int) $bm_running['time'] : PHP_INT_MAX;
if ($bm_running_age >= max(30, 3 * $lock_minutes, $lock_minutes_media + 10) * 60) {
    $bm_orphans = (int) $wpdb->query("UPDATE {$subcheck_table} SET status = 'failed' WHERE status = 'pending'");
    if (is_array($bm_running)) {
        delete_option('bm_auto_running');
    }
    if ($bm_orphans > 0) {
        echo '<p>' . $bm_orphans . ' آیتم از اجرای قطع‌شده‌ی قبلی (pending مانده بود) به failed برگشت؛ وقتی آیتم جدیدی در فهرست نباشد دوباره امتحان می‌شود.</p>';
    }
}

/* -------------------------------------------------------
 |  3) فهرست آیتم‌های جدید
 |  - تک‌آهنگ: فید RSS/Atom یا نقشه‌ی سایت (اولین منبعی که آیتم داشت)
 |  - موزیک ویدیو / آلبوم: فهرست‌های عمومی سایت مبدأ (/videos، /albums) — فقط وقتی ارسال خودکار آن نوع روشن و پست‌ساز نصب باشد
 * ------------------------------------------------------ */
$feed = bm_source_feed_items($feed_urls, $max_feed_items);

if (empty($feed['items'])) {
    bm_auto_stop('خطا در بارگذاری فهرست آهنگ‌های جدید سایت مبدأ — ' . implode(' | ', $feed['errors'])
        . ' — منابع در config.php ($bot_feed_urls) تعریف می‌شوند؛ آزمایش: bot/source-test.php?feed=1');
}

$items = [];
foreach ($feed['items'] as $url => $title) {
    $url = esc_url_raw((string) $url);
    if ($url !== '') {
        $items[$url] = esc_html((string) $title);
    }
}

if (empty($items)) {
    bm_auto_stop('فهرست آهنگ‌های جدید خالی بود (' . $feed['source'] . ').');
}
echo '<p>منبع فهرست: ' . esc_html($feed['source']) . ' (' . count($items) . ' آیتم)</p>';

// فهرست‌های ویدیو و آلبوم: [kind => [url => ['artist', 'song', 'title']]] به ترتیب صفحه (جدیدترین اول)؛ فقط $max_media_items آیتم اول
// بررسی می‌شود، ولی بار اول همه‌ی آیتم‌های صفحه «قدیمی» ثبت می‌شوند (پایین). خطای یک فهرست اجرای تک‌آهنگ‌ها را متوقف نمی‌کند.
$media_items = [];
$media_all   = [];
$media_off   = []; // نوع‌هایی که این اجرا ویدیو/آلبوم ثبت نمی‌کنند (خاموش / بدون پست‌ساز / فهرست خوانده نشد) → مثل قبل رد می‌شوند
foreach ($auto_media as $kind => $media) {
    if (!$media['on']) {
        $media_off[$kind] = 'ارسال خودکار ' . $media['label'] . ' در config.php خاموش است';
        continue;
    }
    if ($postsaz_dir === '') {
        $media_off[$kind] = 'پوشه‌ی postsaz (پست‌ساز) کنار پوشه‌ی bot پیدا نشد';
        continue;
    }
    $listing = bm_source_listing_items($media['url'], 300);
    if (empty($listing['items'])) {
        $media_off[$kind] = $media['list'] . ' خوانده نشد (' . $listing['error'] . ')';
        echo '<p>' . esc_html($media['list'] . ' خوانده نشد: ' . $listing['error']) . ' — ' . esc_html($media['url']) . ' (config.php: $bot_auto_' . $kind . '_url؛ آزمایش: bot/source-test.php?feed=1)</p>';
        continue;
    }
    $all = [];
    foreach ($listing['items'] as $url => $row) {
        $url = esc_url_raw((string) $url);
        if ($url === '' || isset($items[$url])) {
            continue; // همین لینک در فید تک‌آهنگ‌ها هم هست → همان‌جا (با خواندن صفحه) تصمیم گرفته می‌شود
        }
        $all[$url] = [
            'artist' => esc_html((string) $row['artist']),
            'song'   => esc_html((string) $row['song']),
            'title'  => esc_html((string) $row['title']),
        ];
    }
    $media_all[$kind]   = $all;
    $media_items[$kind] = array_slice($all, 0, $max_media_items, true);
    echo '<p>' . esc_html($media['list']) . ': ' . esc_html($media['url']) . ' (' . count($all) . ' آیتم؛ ' . count($media_items[$kind]) . ' آیتم اول بررسی می‌شود)</p>';
    foreach ((array) ($listing['warnings'] ?? []) as $warning) {
        echo '<p>هشدار فهرست ' . esc_html($media['list']) . ': ' . esc_html($warning) . '</p>';
    }
}
if (!empty($media_off)) {
    $off_lines = [];
    foreach ($media_off as $kind => $why) {
        $off_lines[] = bm_auto_kind_label($kind) . ': ' . $why;
    }
    echo '<p>ثبت خودکار ویدیو/آلبوم در این اجرا فعال نیست — ' . esc_html(implode('؛ ', $off_lines)) . '</p>';
}

/* -------------------------------------------------------
 |  4) انتخاب آیتم: اول تک‌آهنگ کاملاً جدید؛ بعد موزیک ویدیو و آلبوم جدید؛ اگر نبود، آیتم خطادار با تلاش باقی‌مانده
 * ------------------------------------------------------ */
$all_urls = array_keys($items);
foreach ($media_all as $kind => $rows) {
    $all_urls = array_merge($all_urls, array_keys($rows));
}
$all_urls     = array_values(array_unique($all_urls));
$placeholders = implode(',', array_fill(0, count($all_urls), '%s'));
$rows = $wpdb->get_results($wpdb->prepare(
    "SELECT url, status, attempts FROM {$subcheck_table} WHERE url IN ({$placeholders})",
    $all_urls
));

$seen = [];
foreach ((array) $rows as $row) {
    $seen[$row->url] = $row;
}

/** ثبت یک آیتم با وضعیت skipped (بدون خواندن صفحه) */
$bm_auto_mark_skipped = function ($url) use ($wpdb, $subcheck_table, &$seen) {
    $wpdb->insert($subcheck_table, [
        'url'        => $url,
        'status'     => 'skipped',
        'attempts'   => 0,
        'created_at' => current_time('mysql'),
    ]);
    $seen[$url] = (object) ['url' => $url, 'status' => 'skipped', 'attempts' => 0];
};

// آیتم فید که از عنوان یا نامک معلوم است آلبوم / موزیک ویدیو / پلی‌لیست است:
//   ویدیو/آلبوم با ارسال خودکار روشن → به فهرست همان نوع می‌رود (بدون خواندن صفحه، اول صف همان نوع)؛
//   پلی‌لیست، یا نوعی که خاموش است → بدون خواندن صفحه کنار گذاشته می‌شود (status = skipped) تا آیتم بعدی نوبت بگیرد
// (آیتم‌های نقشه‌ی سایت عنوان ندارند؛ ویدیو/آلبومی که از نامک معلوم نیست بعد از خواندن صفحه در بخش ۵ تشخیص داده می‌شود)
$skipped_now = [];
foreach ($items as $url => $title) {
    $kind = bm_auto_item_kind($title, $url);
    if ($kind === '') {
        continue;
    }
    unset($items[$url]);
    if (isset($media_items[$kind]) && !isset($media_off[$kind])) {
        $media_items[$kind] = [$url => ['artist' => '', 'song' => '', 'title' => $title]] + $media_items[$kind];
        continue;
    }
    if (isset($seen[$url])) {
        continue;
    }
    $bm_auto_mark_skipped($url);
    $skipped_now[] = $title . ' (' . bm_auto_kind_label($kind) . ')';
}
if (!empty($skipped_now)) {
    echo '<p>رد شد (پلی‌لیست، یا نوعی که ارسال خودکارش فعال نیست؛ با پست‌ساز بفرستید): ' . implode('، ', $skipped_now) . '</p>';
}

// بار اولی که فهرست ویدیو/آلبوم خوانده می‌شود (option bm_auto_media_seen): فقط $media_first_items آیتم اول آن قابل ثبت است و
// بقیه‌ی آیتم‌های همان لحظه‌ی صفحه «قدیمی» (skipped) ثبت می‌شوند؛ وگرنه ده‌ها ویدیو/آلبوم چندساله یکی‌یکی پست می‌شد.
$media_seen = get_option('bm_auto_media_seen');
$media_seen = is_array($media_seen) ? $media_seen : [];
foreach ($media_all as $kind => $rows) {
    if (!empty($media_seen[$kind])) {
        continue;
    }
    $baseline = 0;
    $position = 0;
    foreach ($rows as $url => $row) {
        $position++;
        if ($position <= $media_first_items || isset($seen[$url])) {
            continue;
        }
        $bm_auto_mark_skipped($url);
        $baseline++;
    }
    $media_seen[$kind] = time();
    update_option('bm_auto_media_seen', $media_seen, false);
    echo '<p>' . esc_html($auto_media[$kind]['list']) . ' برای اولین بار خوانده شد: ' . $baseline . ' آیتم قدیمی‌تر کنار گذاشته شد'
        . ($media_first_items > 0 ? ' و ' . min($media_first_items, count($rows)) . ' آیتم اول قابل ثبت است' : '')
        . ' (config.php: $bot_auto_media_first)؛ از این به بعد آیتم‌های تازه‌ی فهرست ثبت می‌شوند.</p>';
}

$candidate = null;
$cand_kind = 'music';
$cand_row  = null;
$retry     = false;

foreach ($items as $url => $title) {
    if (!isset($seen[$url])) {
        $candidate = $url;
        break;
    }
}
if ($candidate === null) {
    foreach ($media_items as $kind => $rows) {
        foreach ($rows as $url => $row) {
            if (!isset($seen[$url])) {
                $candidate = $url;
                $cand_kind = $kind;
                $cand_row  = $row;
                break 2;
            }
        }
    }
}

if ($candidate === null) {
    foreach ($items as $url => $title) {
        if ($seen[$url]->status === 'failed' && (int) $seen[$url]->attempts < $max_attempts) {
            $candidate = $url;
            $retry     = true;
            break;
        }
    }
}
if ($candidate === null) {
    foreach ($media_items as $kind => $rows) {
        foreach ($rows as $url => $row) {
            if (isset($seen[$url]) && $seen[$url]->status === 'failed' && (int) $seen[$url]->attempts < $max_attempts) {
                $candidate = $url;
                $cand_kind = $kind;
                $cand_row  = $row;
                $retry     = true;
                break 2;
            }
        }
    }
}

if ($candidate === null) {
    $checked = count($items);
    foreach ($media_items as $rows) {
        $checked += count($rows);
    }
    bm_auto_stop('آیتم جدیدی در فهرست نبود (' . $checked . ' آیتم بررسی شد' . (!empty($skipped_now) ? '؛ ' . count($skipped_now) . ' آیتم رد شد' : '') . ').');
}

if ($retry) {
    $attempts = (int) $seen[$candidate]->attempts + 1;
    $wpdb->update($subcheck_table, ['status' => 'pending', 'attempts' => $attempts], ['url' => $candidate]);
} else {
    $attempts = 1;
    $wpdb->insert($subcheck_table, [
        'url'        => $candidate,
        'status'     => 'pending',
        'attempts'   => 1,
        'created_at' => current_time('mysql'),
    ]);
}

$cand_title = $cand_kind === 'music' ? $items[$candidate] : ($cand_row['title'] !== '' ? $cand_row['title'] : bm_source_title_from_url($candidate));

$GLOBALS['bm_auto_job'] = [
    'table'        => $subcheck_table,
    'url'          => $candidate,
    'title'        => $cand_title,
    'kind'         => $cand_kind,
    'attempts'     => $attempts,
    'max_attempts' => $max_attempts,
    'done'         => false,
    'post_id'      => 0,
];

bm_auto_lock_set($candidate, $cand_title, $cand_kind === 'music' ? 0 : $lock_minutes_media); // پیام قفل برای اجراهای هم‌زمان: «در حال ثبت …»

echo '<p>در حال ثبت' . ($cand_kind !== 'music' ? ' (' . bm_auto_kind_label($cand_kind) . ')' : '') . ': <a href="' . esc_url($candidate) . '">' . $cand_title . '</a>' . ($retry ? ' (تلاش دوباره)' : '') . '</p>';

/* -------------------------------------------------------
 |  5) ثبت پست — یک آیتم در هر اجرا
 |  آیتم فید که از نامک معلوم نبود: صفحه خوانده می‌شود؛ اگر موزیک ویدیو/آلبوم یا آهنگ ژانر religious بود، در صورت نصب پست‌ساز
 |  به مسیر نوع‌محور می‌رود؛ وگرنه script.php (که همان صفحه را از حافظه می‌گیرد — bm_source_http_get) ثبتش می‌کند.
 * ------------------------------------------------------ */
$media_hints = ['artist' => '', 'song' => '', 'artist_en' => ''];
if ($cand_kind === 'music') {
    $probe = bm_source_http_get($candidate, 40);
    if ($probe['body'] !== '' && $probe['code'] < 400) {
        $probe_base   = $probe['url'] !== '' ? $probe['url'] : $candidate;
        $probe_parsed = bm_source_parse($probe['body'], $probe_base);
        $probe_result = is_array($probe_parsed['result']) ? $probe_parsed['result'] : [];
        $probe_file   = trim((string) ($probe_result['music320'] ?? '')) !== '' || trim((string) ($probe_result['music128'] ?? '')) !== '';
        if ($probe_parsed['kind'] === 'video' && isset($media_items['video'])) {
            $cand_kind = 'video';
        } elseif ($probe_parsed['kind'] === 'album' && isset($media_items['album']) && !$probe_file
            && !empty(bm_source_album_tracks($probe['body'], $probe_base, $candidate))) {
            // صفحه‌ی خودِ آلبوم: بخش «ترک‌های آلبوم» دارد و لینک 320/128 خودش را ندارد؛ صفحه‌ی یک قطعه‌ی آلبوم (لینک 320/128 دارد و
            // نوعش هم album است) مثل قبل به script.php می‌رود که آن را «رد شد» می‌کند
            $cand_kind = 'album';
        } elseif ($probe_parsed['kind'] === 'music' && $postsaz_dir !== '' && function_exists('bm_source_subkind') && bm_source_subkind($probe_result) === 'madahi') {
            // مذهبی/religious پایه‌اش «music» است؛ با قالب/دسته‌ی Madahi پست‌ساز ثبتش می‌کنیم.
            $cand_kind = 'madahi';
        }
        if ($cand_kind !== 'music') {
            $GLOBALS['bm_auto_job']['kind'] = $cand_kind;
            bm_auto_lock_set($candidate, $cand_title, $lock_minutes_media);
            echo '<p>صفحه‌ی مبدأ ' . bm_auto_kind_label($cand_kind) . ' است؛ با موتور پست‌ساز ثبت می‌شود.</p>';
        }
    }
    unset($probe, $probe_base, $probe_parsed, $probe_result, $probe_file);
} elseif ($cand_kind !== 'music' && is_array($cand_row)) {
    // نام‌های فهرست (اگر با اطمینان خوانده شده باشند) مثل آرشیو بر نام‌های صفحه مقدم‌اند
    if ($cand_row['artist'] !== '' && $cand_row['song'] !== '') {
        $media_hints['artist'] = html_entity_decode($cand_row['artist'], ENT_QUOTES, 'UTF-8');
        $media_hints['song']   = html_entity_decode($cand_row['song'], ENT_QUOTES, 'UTF-8');
    }
}

if ($cand_kind === 'music') {
    $postUrl    = $candidate;
    $bot_source = 'auto'; // ارسال خودکار → فقط دسته‌ی دانلود آهنگ
    include("script.php");

    // رسیدن به این‌جا یعنی script.php بدون exit تمام شد و پست ساخته شده است
    $GLOBALS['bm_auto_job']['done']    = true;
    $GLOBALS['bm_auto_job']['post_id'] = isset($post_id) ? (int) $post_id : 0;
    exit;
}

// موزیک ویدیو / آلبوم: موتور پست‌ساز (postsaz/config.php + engine.php؛ engine.php خودش bot/script.php را در حالت «فقط توابع» می‌آورد —
// پس در این مسیر script.php دیگر include نمی‌شود)
require_once $postsaz_dir . '/config.php';
require_once $postsaz_dir . '/engine.php';

try {
    $media_result = bm_media_import($cand_kind, $candidate, $media_hints, false);
} catch (Throwable $e) {
    $media_result = bm_media_result('error', 'fatal', 'خطای اجرا: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
}

if ($media_result['title'] !== '') {
    $GLOBALS['bm_auto_job']['title'] = $media_result['title']; // عنوان واقعی پست به‌جای نام فهرست/نامک
}
if ($media_result['status'] === 'ok') {
    $GLOBALS['bm_auto_job']['done']    = true;
    $GLOBALS['bm_auto_job']['post_id'] = (int) $media_result['post_id'];
    $GLOBALS['bm_auto_job']['note']    = $media_result['warning'] !== '' ? $media_result['warning'] : $media_result['note'];
} elseif ($media_result['status'] === 'exists') {
    $GLOBALS['bm_auto_job']['exists'] = (int) $media_result['post_id'];
} else {
    $GLOBALS['bm_auto_job']['error'] = $media_result['message']; // failed؛ مثل تک‌آهنگ تا $max_attempts بار دوباره امتحان می‌شود
}

echo '<p>' . esc_html($media_result['message']) . '</p>';
if ($media_result['html'] !== '') {
    echo $media_result['html']; // گزارش کامل پست‌ساز (سطرها + لینک‌ها)
}
