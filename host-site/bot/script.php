<?php
if (!defined('ABSPATH')) {
    exit;
}

global $wpdb;

// توابع احراز هویت (برای ارسال یوزر/رمز به هاست دانلود)؛ خودِ بررسی ورود در manual.php / auto.php انجام می‌شود
require_once __DIR__ . '/auth.php';
// لوگوی سایت روی کاور (تنظیمات $bot_watermark_* در config.php)
require_once __DIR__ . '/watermark.php';
// WebP برای سایزهای نمایشی کاور (فایل اصلی دست‌نخورده می‌ماند؛ تنظیمات $bot_webp_* در config.php)
require_once __DIR__ . '/webp.php';
// خواندن مستقیم صفحه‌ی آهنگ سایت مبدأ (به‌جای API قدیمی که صفحه‌های جدید بیاتوموزیک را نمی‌خواند؛ $bot_source_parser در config.php)
require_once __DIR__ . '/source.php';
// هویت canonical آهنگ (ISRC و نام نرمال‌شده) برای جلوگیری از ثبت چندباره از چند منبع
require_once __DIR__ . '/song-identity.php';
// ترم‌های ژانر/حال‌وهوا/عوامل (tara_genre, tara_mood, tara_songwriter, …) + فیلد «تاریخ انتشار واقعی» قالب ($bot_release_date_* در config.php)
require_once __DIR__ . '/terms.php';

// هاست دانلود خودکار: $urldlhost خالی در config.php → AHANGBAN_DL_HOST (wp-config) یا https://dl.<دامنه‌ی سایت>؛
// $functions_dl_music خالی → {$urldlhost}/music.php — این‌جا (بعد از wp-load) چون به home_url نیاز دارد
bm_resolve_dl_config();

$dir_wp = date('Y/m');

$arrContextOptions = array(
    "ssl" => array(
        "verify_peer"      => true,
        "verify_peer_name" => true,
    ),
);

if (!function_exists('Download')) {
    function Download($url, $saveto, $arrContextOptions) {
        if (!function_exists('bm_source_http_get')) {
            return false;
        }
        $response = bm_source_http_get((string) $url, 60, ['memo' => false, 'allow_external' => true, 'max_bytes' => 16777216]);
        if (!empty($response['error']) || (int) $response['code'] < 200 || (int) $response['code'] >= 300 || $response['body'] === '') {
            return false;
        }
        return @file_put_contents($saveto, $response['body']) !== false;
    }
}

/* -------------------------------------------------------
 |  حالت «فقط توابع»
 |  پست‌ساز (postsaz/engine.php) این فایل را با $bm_functions_only = true بارگذاری می‌کند تا از
 |  توابع bm_* (نام فایل‌ها، ترم هنرمند، کاور، ACF، اتصال به هاست دانلود و ...) استفاده کند؛
 |  در این حالت جریان ربات (دریافت از API و ساخت پست) اجرا نمی‌شود.
 |  توابع این فایل در زمان بارگذاری تعریف می‌شوند، پس return زودهنگام مشکلی برایشان ندارد.
 * ------------------------------------------------------ */
if (!empty($bm_functions_only)) {
    return;
}

$apiUrl = 'https://api.wintheme.ir/b2m.php';

if (empty($postUrl)) {
    exit('خطا: آدرس پست ورودی ($postUrl) مشخص نشده است.');
}

if (empty($urlsite)) {
    $urlsite = home_url();
}

/**
 * نوع محتوا = پوشه‌ی سطح اول روی هاست دانلود (music | album | video | ...)
 * این اسکریپت فعلاً فقط تک‌آهنگ ثبت می‌کند؛ اسکریپت‌های دیگر می‌توانند
 * قبل از include کردن این فایل، مقدار $content_type را تغییر دهند.
 */
if (empty($content_type)) {
    $content_type = 'music';
}

function bm_clean_text($value) {
    return is_string($value) ? trim(wp_strip_all_tags($value)) : '';
}


function bm_safe_file_name($text) {
    $text = remove_accents($text);
    $text = preg_replace('/[^\p{L}\p{N}\s\-_]+/u', '', $text);
    $text = preg_replace('/\s+/u', ' ', trim($text));
    $text = str_replace(' ', '-', $text);
    return sanitize_file_name($text);
}

/**
 * نام فایل روی هاست دانلود (بدون پسوند)
 * کاراکترهایی که در نام فایل یا URL مشکل‌ساز هستند حذف می‌شوند
 * مثال: «Mohsen Yeganeh - Nadaramet»
 */
function bm_dl_file_name($text) {
    $text = bm_clean_text($text);
    $text = preg_replace('/\s+/u', ' ', $text);
    $text = preg_replace('/[\\\\\/\?#%\*:"<>\|\x00-\x1F]+/u', '', $text);
    return trim($text, " .-");
}

/**
 * پسوند کیفیت در نام فایل/پوشه‌ی هاست دانلود: کیفیت اصلی (320) بدون پسوند، 128 با « [128]»
 *   Artist - Song.mp3   و   Artist - Song [128].mp3      (آلبوم: «Artist - Album/» و «Artist - Album [128]/» و zip‌ها)
 * فایل‌های قدیمی با «[320]» سر جایشان می‌مانند (لینک پست‌های قبلی عوض نمی‌شود؛ bot/dl-repair.php نام موجود را نگه می‌دارد).
 * پیش‌فرض گیرنده‌های هاست دانلود (hostdl/music.php و hostdl/album.php) همین قاعده است.
 */
function bm_dl_quality_suffix($quality) {
    return (string) $quality === '128' ? ' [128]' : '';
}

/** نام فایل MP3 یک کیفیت از روی نام پایه («Artist - Song»): bm_music_file_name('A - B', '320') = «A - B.mp3» */
function bm_music_file_name($mp3_name, $quality) {
    return $mp3_name . bm_dl_quality_suffix($quality) . '.mp3';
}

/**
 * متن ترانه به‌صورت متن ساده برای تگ ID3 داخل فایل MP3 (USLT؛ پلیرها آن را به‌عنوان Lyrics نشان می‌دهند):
 * تگ‌های HTML برداشته می‌شود (br / p / div → خط جدید)، موجودیت‌ها (&amp; …) باز، فاصله‌های اضافه‌ی هر خط گرفته
 * و بیشتر از یک خط خالی پشت سر هم نمی‌ماند. خالی → '' (تگ نوشته نمی‌شود)
 */
function bm_lyrics_plain($text) {
    $text = is_string($text) ? $text : '';
    if (trim($text) === '') {
        return '';
    }
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $text = preg_replace('#<br\s*/?>#iu', "\n", $text);
    $text = preg_replace('#</(p|div|blockquote)>#iu', "\n\n", $text); // پاراگراف → یک خط خالی (بند ترانه)
    $text = preg_replace('#</(li|h[1-6]|tr)>#iu', "\n", $text);
    $text = wp_strip_all_tags($text, false);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = str_replace("\xC2\xA0", ' ', $text);
    $lines = [];
    foreach (explode("\n", $text) as $line) {
        $lines[] = trim(preg_replace('/[ \t]+/u', ' ', $line));
    }
    $text = trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
    if (function_exists('mb_substr') && mb_strlen($text, 'UTF-8') > 20000) {
        $text = mb_substr($text, 0, 20000, 'UTF-8');
    }
    return $text;
}

/**
 * نامک انگلیسی خواننده برای پوشه‌ی هاست دانلود
 * مثال: «Mohsen Yeganeh» => «mohsen-yeganeh»
 * اگر نام انگلیسی در دسترس نبود (مثلاً فارسی بود)، از نام امن‌شده‌ی همان متن استفاده می‌شود
 * اگر هیچ چیز قابل استفاده‌ای نبود، رشته‌ی خالی برمی‌گردد
 */
function bm_artist_dir_slug($artist_en) {
    $artist_en = bm_clean_text($artist_en);

    $slug = sanitize_title(remove_accents($artist_en));

    // sanitize_title برای متن غیرلاتین خروجی درصدی (%d9%85...) می‌دهد؛ در این حالت نام امن فایل را به کار می‌بریم
    if ($slug === '' || preg_match('/[^a-z0-9\-]/', $slug)) {
        $slug = bm_safe_file_name($artist_en);
        if (function_exists('mb_strtolower')) {
            $slug = mb_strtolower($slug, 'UTF-8');
        }
    }

    return trim($slug, '-');
}

/**
 * پوشه‌ی حرف اول نام خواننده
 * حروف a-z و ارقام 0-9 همان کاراکتر اول؛ در غیر این صورت «other»
 * مثال: «mohsen-yeganeh» => «m» | «25band» => «2»
 */
function bm_first_letter_dir($slug) {
    $first = substr((string) $slug, 0, 1);
    return preg_match('/^[a-z0-9]$/', $first) ? $first : 'other';
}

/**
 * مسیر نسبی پوشه‌ی فایل‌ها روی هاست دانلود
 * ساختار: {نوع محتوا}/{حرف اول}/{نامک خواننده}
 * مثال: music/m/mohsen-yeganeh
 */
function bm_download_dir($content_type, $artist_en) {
    $content_type = sanitize_key($content_type);
    if ($content_type === '') {
        $content_type = 'music';
    }

    $slug = bm_artist_dir_slug($artist_en);
    if ($slug === '') {
        return $content_type . '/other/unknown';
    }

    return $content_type . '/' . bm_first_letter_dir($slug) . '/' . $slug;
}

/**
 * آیدی دسته‌های پست بر اساس مسیر ارسال
 *   $source = 'auto'   → [$cat_music]
 *   $source = 'manual' → [$cat_music] + دسته‌ی منتخب فقط اگر $cat_featured > 0 باشد
 * خروجی آرایه‌ای از آیدی‌های عددی (دسته‌ی اول = دسته‌ی اصلی)؛ مقادیر 0 یا تکراری حذف می‌شوند
 */
function bm_post_categories($source, $cat_music, $cat_featured) {
    $categories = [(int) $cat_music];

    if ($source === 'manual') {
        $categories[] = (int) $cat_featured;
    }

    $categories = array_filter($categories, function ($id) {
        return $id > 0;
    });

    return array_values(array_unique($categories));
}

/**
 * تشخیص مسیر ارسال وقتی فایل ورودی $bot_source را ست نکرده باشد
 * (از روی نام اسکریپت ورودی: auto.php → 'auto'، manual.php → 'manual'، غیر از این‌ها → '')
 * manual.php هم فرم robo.php و هم ارسال‌های /archive را دریافت می‌کند.
 */
function bm_detect_source() {
    $entry = '';

    foreach (['SCRIPT_FILENAME', 'SCRIPT_NAME', 'PHP_SELF'] as $key) {
        if (!empty($_SERVER[$key])) {
            $entry = strtolower(basename((string) $_SERVER[$key]));
            break;
        }
    }

    if ($entry === 'auto.php') {
        return 'auto';
    }
    if ($entry === 'manual.php') {
        return 'manual';
    }

    return '';
}

/**
 * نویسنده‌ی معتبر برای پست
 *   1) $bot_post_author در config.php (آیدی عددی، نام کاربری یا ایمیل)
 *   2) کاربر وردپرسی هم‌نام با یوزر ورود ربات ($bot_auth_user)
 *   3) اولین مدیر سایت (کوچک‌ترین آیدی)
 * قبلاً آیدی 1 ثابت بود؛ روی سایتی که کاربر شماره‌ی 1 حذف یا عوض شده باشد پست «بدون نویسنده» ساخته می‌شد.
 */
function bm_resolve_post_author($configured = '', $auth_user = '') {
    foreach ([$configured, $auth_user] as $candidate) {
        $candidate = trim((string) $candidate);
        if ($candidate === '') {
            continue;
        }

        if (ctype_digit($candidate)) {
            $user = get_user_by('id', (int) $candidate);
        } else {
            $user = get_user_by('login', $candidate);
            if (!$user && strpos($candidate, '@') !== false) {
                $user = get_user_by('email', $candidate);
            }
            if (!$user) {
                $user = get_user_by('slug', $candidate);
            }
        }

        if ($user && !empty($user->ID)) {
            return (int) $user->ID;
        }
    }

    $admins = get_users([
        'role'    => 'administrator',
        'orderby' => 'ID',
        'order'   => 'ASC',
        'number'  => 1,
        'fields'  => 'ID',
    ]);

    if (!empty($admins)) {
        return (int) $admins[0];
    }

    return 1;
}

/**
 * همگام‌سازی فیلدهای ACF (اگر افزونه فعال باشد) — همان کاری که زدن «به‌روزرسانی» در پیشخوان می‌کند:
 *   - برای فیلدهایی که ربات مقدارشان را ذخیره کرده، کلید مرجع ACF (_name = field_key) ثبت می‌شود تا
 *     get_field() / get_fields() قالب، پست ربات را دقیقاً مثل پست ذخیره‌شده از پیشخوان ببیند
 *   - فیلدهای ساده‌ای که ربات ست نکرده با همان مقداری ذخیره می‌شوند که فرم ویرایش ذخیره می‌کرد
 *     (مقدار پیش‌فرض؛ برای فیلدهای انتخابی بدون پیش‌فرض → گزینه‌ی اول، مثل «نوع اثر» = آهنگ)
 *   - $overrides (= $bot_acf_values در config.php): نام فیلد → مقدار؛ همیشه با همین مقدار ذخیره می‌شود
 * فیلدهای ترکیبی (repeater/group/flexible/clone) و taxonomy دست نمی‌خورند.
 * خروجی: ['referenced' => [...], 'filled' => [name => value]] یا null اگر ACF فعال نباشد.
 */
function bm_acf_editor_default($field) {
    // مقدار پیش‌فرض تعریف‌شده در ACF
    if (isset($field['default_value']) && $field['default_value'] !== '' && $field['default_value'] !== []) {
        return $field['default_value'];
    }

    // فیلد انتخابی بدون پیش‌فرض و بدون گزینه‌ی خالی: فرم ویرایش روی گزینه‌ی اول می‌ایستد و همان را ذخیره می‌کند
    $choice_types = ['select', 'radio', 'button_group'];
    if (in_array($field['type'], $choice_types, true)
        && empty($field['allow_null'])
        && empty($field['multiple'])
        && !empty($field['choices'])
        && is_array($field['choices'])
    ) {
        reset($field['choices']);
        return (string) key($field['choices']);
    }

    return '';
}

function bm_acf_sync_post_fields($post_id, $overrides = []) {
    if (!function_exists('acf_get_field_groups') || !function_exists('acf_get_fields') || !function_exists('update_field')) {
        return null;
    }

    $skip_types = ['repeater', 'group', 'flexible_content', 'clone', 'tab', 'accordion', 'message', 'taxonomy'];
    $summary    = ['referenced' => [], 'filled' => []];

    $groups = acf_get_field_groups(['post_id' => $post_id, 'post_type' => 'post']);
    if (empty($groups) || !is_array($groups)) {
        return $summary;
    }

    foreach ($groups as $group) {
        $fields = acf_get_fields($group);
        if (empty($fields) || !is_array($fields)) {
            continue;
        }

        foreach ($fields as $field) {
            if (empty($field['name']) || empty($field['key']) || in_array($field['type'], $skip_types, true)) {
                continue;
            }

            $name = $field['name'];

            // مقدار تعیین‌شده در config.php همیشه اولویت دارد
            if (is_array($overrides) && array_key_exists($name, $overrides)) {
                update_field($field['key'], $overrides[$name], $post_id);
                $summary['filled'][$name] = $overrides[$name];
                continue;
            }

            if (metadata_exists('post', $post_id, $name)) {
                if (get_post_meta($post_id, '_' . $name, true) !== $field['key']) {
                    update_post_meta($post_id, '_' . $name, $field['key']);
                    $summary['referenced'][] = $name;
                }
                continue;
            }

            $value = bm_acf_editor_default($field);
            update_field($field['key'], $value, $post_id);
            $summary['filled'][$name] = $value;
        }
    }

    return $summary;
}

/**
 * درخواست POST JSON با cURL
 */
function bm_curl_post_json($url, array $payload, $timeout = 30) {
    $endpoint = @parse_url((string) $url);
    if (!is_array($endpoint) || strtolower((string) ($endpoint['scheme'] ?? '')) !== 'https'
        || empty($endpoint['host']) || !empty($endpoint['user']) || !empty($endpoint['pass'])) {
        return ['success' => false, 'response' => '', 'error' => 'HTTPS endpoint required.', 'errno' => 0, 'code' => 0];
    }
    if (!function_exists('curl_init') || !function_exists('bm_source_url_details')) {
        return ['success' => false, 'response' => '', 'error' => 'Secure cURL transport is unavailable.', 'errno' => 0, 'code' => 0];
    }
    $details = bm_source_url_details((string) $url, true);
    $pin_options = empty($details) ? false : bm_source_curl_pin_options($details);
    if ($pin_options === false) {
        return ['success' => false, 'response' => '', 'error' => 'Endpoint is not a public HTTPS destination with pinnable DNS.', 'errno' => 0, 'code' => 0];
    }
    $ch = curl_init($url);

    $json = wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $json,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Accept: application/json',
            'Content-Length: ' . strlen($json),
        ],
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0 Safari/537.36',
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ];
    foreach ($pin_options as $option => $value) {
        $options[$option] = $value;
    }
    if (!curl_setopt_array($ch, $options)) {
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch);
        }
        return ['success' => false, 'response' => '', 'error' => 'Secure cURL options could not be applied.', 'errno' => 0, 'code' => 0];
    }

    $response = curl_exec($ch);
    $error    = curl_error($ch);
    $errno    = curl_errno($ch);
    $code     = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if (PHP_VERSION_ID < 80000) {
        curl_close($ch); // از PHP 8 بی‌اثر و در 8.5 منسوخ است
    }

    return [
        'success'  => ($errno === 0 && $code >= 200 && $code < 300 && !empty($response)),
        'response' => $response,
        'error'    => $error,
        'errno'    => $errno,
        'code'     => $code,
    ];
}

/**
 * داده‌ی صفحه‌ی مبدأ (نام آهنگ/خواننده، کاور، لینک‌های 320/128، عوامل، متن ترانه) — همان شکل پاسخ API قدیمی
 * $bot_source_parser (config.php):
 *   'auto' (پیش‌فرض) = اول خودِ صفحه خوانده می‌شود (bot/source.php)؛ اگر خوانده نشد یا لینک فایل نداشت، API قدیمی امتحان می‌شود
 *                     و اگر API لینک داشت پاسخ API مبنا می‌شود (نام‌های صفحه اگر در API خالی بود پر می‌شوند)
 *   'page'           = فقط صفحه    |    'api' = فقط API قدیمی (رفتار قبلی)
 * خروجی: ['ok' => bool, 'result' => array|null, 'from' => 'page'|'api'|'', 'kind' => music|album|video|playlist|'', 'error' => '', 'notes' => []]
 */
function bm_fetch_source($url, $api_url = '') {
    if (!function_exists('bm_source_url_is_allowed') || !bm_source_url_is_allowed($url)) {
        return ['ok' => false, 'result' => null, 'from' => '', 'kind' => '', 'error' => 'آدرس مبدأ باید HTTPS و از دامنه‌های تعریف‌شده در config.php باشد.', 'notes' => []];
    }
    $mode = isset($GLOBALS['bot_source_parser']) ? strtolower(trim((string) $GLOBALS['bot_source_parser'])) : 'auto';
    if (!in_array($mode, ['auto', 'page', 'api'], true)) {
        $mode = 'auto';
    }
    if ($api_url === '') {
        $api_url = !empty($GLOBALS['apiUrl']) ? (string) $GLOBALS['apiUrl'] : 'https://api.wintheme.ir/b2m.php';
    }
    $out  = ['ok' => false, 'result' => null, 'from' => '', 'kind' => '', 'error' => '', 'notes' => []];
    $page = null;
    $page_error = '';

    if ($mode !== 'api' && function_exists('bm_source_read')) {
        $page = bm_source_read($url);
        if (is_array($page['result'])) {
            $out['ok']     = true;
            $out['result'] = $page['result'];
            $out['from']   = 'page';
            $out['kind']   = (string) $page['kind'];
            $out['notes']  = (array) $page['notes'];
            $has_file = $page['result']['music320'] !== '' || $page['result']['music128'] !== '';
            if ($mode === 'page' || $has_file || $out['kind'] !== 'music') {
                return $out; // صفحه کامل خوانده شد (یا آلبوم/ویدیو است که به هر حال رد می‌شود)
            }
            $page_error = 'صفحه خوانده شد ولی لینک فایل آهنگ در آن پیدا نشد';
        } else {
            $page_error = (string) $page['error'];
            if ($mode === 'page') {
                $out['error'] = 'خواندن صفحه‌ی مبدأ: ' . $page_error;
                return $out;
            }
        }
    }

    // API قدیمی (حالت api یا وقتی صفحه کامل خوانده نشد)
    $api = bm_curl_post_json($api_url, ['url' => $url]);
    $api_error = '';
    $data      = null;
    if (empty($api['success'])) {
        $api_error = 'خطا در ارتباط با API. HTTP: ' . intval($api['code']) . ' | cURL: ' . $api['error']
            . ' | Response: ' . mb_substr((string) $api['response'], 0, 500);
    } else {
        $data = json_decode((string) $api['response'], true);
        if (!is_array($data)) {
            $api_error = 'پاسخ API معتبر نیست';
        } elseif (!empty($data['error'])) {
            $api_error = 'API: ' . $data['error'];
        }
    }

    if ($api_error === '' && is_array($data)) {
        $api_has_file = trim((string) ($data['music320'] ?? '')) !== '' || trim((string) ($data['music128'] ?? '')) !== '';
        if ($out['ok'] && !$api_has_file) {
            // صفحه خوانده شده بود و API هم لینکی ندارد → همان داده‌ی صفحه (script.php «بدون فایل» را گزارش می‌کند)
            $out['notes'][] = $page_error . '؛ API قدیمی هم لینک فایل نداشت';
            return $out;
        }
        if ($out['ok'] && is_array($out['result'])) {
            // نام‌ها و متن ترانه‌ای که در API خالی است از صفحه پر می‌شود
            foreach (['song', 'artist', 'song_en', 'artist_en', 'image', 'matnmusic', 'mood', 'style', 'genre_slug', 'songwriter', 'composer', 'regulator', 'mix'] as $key) {
                if (trim((string) ($data[$key] ?? '')) === '' && !empty($out['result'][$key])) {
                    $data[$key] = $out['result'][$key];
                }
            }
            $out['notes'][] = $page_error . '؛ لینک‌ها از API قدیمی گرفته شد';
        } elseif ($page_error !== '') {
            $out['notes'][] = $page_error . '؛ از API قدیمی استفاده شد';
        }
        $out['ok']     = true;
        $out['result'] = $data;
        $out['from']   = 'api';
        return $out;
    }

    if ($out['ok']) {
        // صفحه خوانده شده (بدون لینک) و API هم جواب نداد → داده‌ی صفحه برمی‌گردد تا پیام «بدون فایل» دقیق باشد
        $out['notes'][] = $page_error . '؛ API قدیمی هم در دسترس نبود (' . $api_error . ')';
        return $out;
    }
    $out['error'] = ($page_error !== '' ? 'خواندن صفحه‌ی مبدأ: ' . $page_error . ' | ' : '') . $api_error;
    return $out;
}

/** User-Agent مرورگر برای تماس با هاست دانلود؛ nginx/WAF خیلی از هاست‌ها درخواست بدون User-Agent را 403 می‌کند */
function bm_http_user_agent() {
    return 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36 AhangBan-Bot';
}

/** هدرهای عمومی هر درخواست به هاست دانلود (Expect خالی = بدون 100-continue که بعضی پراکسی‌ها خراب می‌کنند) */
function bm_http_headers(array $extra = []) {
    return array_merge([
        'Accept: application/json, text/html;q=0.9, */*;q=0.8',
        'Accept-Language: fa,en;q=0.8',
        'Expect:',
    ], $extra);
}

/**
 * بسته‌بندی فیلدهای فرم در یک فیلد (bm_payload = base64url(JSON))
 * وقتی WAF هاست دانلود (ModSecurity / Imunify360 و ...) فیلدهایی را که لینک خارجی دارند به‌عنوان «RFI» با 403 رد می‌کند،
 * همان داده‌ها در این قالب رد می‌شود؛ common.php روی هاست دانلود آن را باز می‌کند و در $_POST می‌گذارد.
 */
function bm_wrap_payload(array $payload) {
    $json = wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    return ['bm_payload' => rtrim(strtr(base64_encode($json), '+/', '-_'), '='), 'bm_payload_v' => '1'];
}

/**
 * آیا پاسخ، صفحه‌ی خطای خود وب‌سرور/WAF است (نه خروجی اسکریپت گیرنده)؟
 * مثل «403 Forbidden nginx» — در این حالت ارسال با قالب دیگر امتحان می‌شود
 */
function bm_response_blocked_by_server($code, $body) {
    $code = (int) $code;
    $body = (string) $body;
    if ($code === 0) {
        return false; // خطای اتصال؛ قالب ارسال ربطی ندارد
    }
    $trimmed = ltrim($body);
    $is_json = $trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[');
    if ($is_json) {
        return false;
    }
    if (in_array($code, [403, 406, 409, 412, 418, 429, 501], true)) {
        return true;
    }
    return $code >= 400 && (stripos($body, 'Forbidden') !== false || stripos($body, 'Not Acceptable') !== false || stripos($body, 'Mod_Security') !== false || stripos($body, 'ModSecurity') !== false);
}

/**
 * درخواست POST فرم با cURL به گیرنده‌های هاست دانلود
 * $userpwd = «user:pass» برای HTTP Basic Auth (خالی = بدون احراز هویت)
 * $transport (قالب بدنه‌ی درخواست):
 *   'form'      = application/x-www-form-urlencoded — فرم ساده؛ همان $_POST در گیرنده (با music.php قدیمی هم کار می‌کند)
 *   'wrapped'   = همان فیلدها در یک فیلد bm_payload (base64url از JSON) — برای وقتی WAF لینک‌های داخل فرم را رد می‌کند
 *   'multipart' = multipart/form-data — قالب قدیمی ربات؛ شبیه «آپلود فایل» است و بعد از آسیب‌پذیری PHP2Shell
 *                 (CVE-2026-109618/109619، مهر ۱۴۰۵) خیلی از هاست‌ها آن را در وب‌سرور با 403 رد می‌کنند
 *   'auto' (پیش‌فرض) = form ← اگر وب‌سرور/WAF رد کرد wrapped ← اگر باز هم رد کرد multipart
 * خروجی: success, error, code, body, transport (قالبی که جواب از آن آمده), attempts (گزارش کوتاه تلاش‌ها)
 */
function bm_curl_post_form($url, array $payload, $timeout = 120, $userpwd = '', $transport = '') {
    $endpoint = @parse_url((string) $url);
    if (empty($url) || !is_array($endpoint) || strtolower((string) ($endpoint['scheme'] ?? '')) !== 'https'
        || empty($endpoint['host']) || !empty($endpoint['user']) || !empty($endpoint['pass'])) {
        return ['success' => false, 'error' => 'Download endpoint must be a valid HTTPS URL.', 'code' => 0, 'body' => '', 'transport' => '', 'attempts' => ''];
    }
    if (!function_exists('curl_init') || !function_exists('bm_source_url_details')) {
        return ['success' => false, 'error' => 'Secure cURL transport is unavailable.', 'code' => 0, 'body' => '', 'transport' => '', 'attempts' => ''];
    }
    $details = bm_source_url_details((string) $url, true);
    $pin_options = empty($details) ? false : bm_source_curl_pin_options($details);
    if ($pin_options === false) {
        return ['success' => false, 'error' => 'Download endpoint is not a public HTTPS destination with pinnable DNS.', 'code' => 0, 'body' => '', 'transport' => '', 'attempts' => ''];
    }

    if (empty($url)) {
        return [
            'success'   => false,
            'error'     => 'Download endpoint is empty.',
            'code'      => 0,
            'body'      => '',
            'transport' => '',
            'attempts'  => '',
        ];
    }

    if ($transport === '') {
        $transport = isset($GLOBALS['bot_dl_transport']) ? (string) $GLOBALS['bot_dl_transport'] : 'auto';
    }
    if (!in_array($transport, ['auto', 'form', 'wrapped', 'multipart'], true)) {
        $transport = 'auto';
    }

    // اگر در همین اجرا قالبی رد شده و قالب دیگری جواب داده، از همان ادامه می‌دهیم
    if ($transport === 'auto' && !empty($GLOBALS['bm_dl_transport_pref'])) {
        $transport = (string) $GLOBALS['bm_dl_transport_pref'];
    }

    // فایل پیوست (CURLFile) فقط با multipart می‌رود
    foreach ($payload as $value) {
        if (is_object($value)) {
            $transport = 'multipart';
            break;
        }
    }

    $order    = $transport === 'auto' ? ['form', 'wrapped', 'multipart'] : [$transport];
    $attempts = [];
    $last     = null;
    $names    = ['form' => 'فرم ساده', 'wrapped' => 'بسته‌بندی‌شده', 'multipart' => 'multipart'];

    foreach ($order as $mode) {
        $ch      = curl_init($url);
        $headers = bm_http_headers();
        if ($mode === 'wrapped') {
            $fields    = http_build_query(bm_wrap_payload($payload), '', '&');
            $headers[] = 'Content-Type: application/x-www-form-urlencoded; charset=UTF-8';
        } elseif ($mode === 'form') {
            $fields    = http_build_query($payload, '', '&');
            $headers[] = 'Content-Type: application/x-www-form-urlencoded; charset=UTF-8';
        } else {
            $fields = $payload; // multipart/form-data
        }

        $options = [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $fields,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT      => bm_http_user_agent(),
            CURLOPT_HTTPHEADER     => $headers,
        ];

        if ($userpwd !== '') {
            $options[CURLOPT_HTTPAUTH] = CURLAUTH_BASIC;
            $options[CURLOPT_USERPWD]  = $userpwd;
        }
        foreach ($pin_options as $option => $value) {
            $options[$option] = $value;
        }

        if (!curl_setopt_array($ch, $options)) {
            if (PHP_VERSION_ID < 80000) {
                curl_close($ch);
            }
            return ['success' => false, 'error' => 'Secure cURL options could not be applied; credentials were not sent.', 'code' => 0, 'body' => '', 'transport' => $mode, 'attempts' => implode(' ← ', $attempts)];
        }

        $body  = curl_exec($ch);
        $error = curl_error($ch);
        $errno = curl_errno($ch);
        $code  = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if (PHP_VERSION_ID < 80000) {
            curl_close($ch); // از PHP 8 بی‌اثر و در 8.5 منسوخ است
        }

        $last = [
            'success'   => ($errno === 0 && $code >= 200 && $code < 300),
            'error'     => $error,
            'code'      => $code,
            'body'      => (string) $body,
            'transport' => $mode,
            'attempts'  => '',
        ];
        $attempts[] = $names[$mode] . ': ' . ($errno !== 0 ? 'cURL ' . $error : 'HTTP ' . (int) $code);

        if ($last['success'] || !bm_response_blocked_by_server($code, $body) || count($order) === 1) {
            break;
        }
        // وب‌سرور/WAF رد کرد؛ قالب بعدی
    }

    $last['attempts'] = implode(' ← ', $attempts);
    if ($transport === 'auto' && count($attempts) > 1 && $last['success']) {
        $GLOBALS['bm_dl_transport_pref'] = $last['transport'];
    }

    return $last;
}

/**
 * تفسیر پاسخ هاست دانلود (music.php)
 * نسخه‌ی ۲ music.php پاسخ JSON می‌دهد: {"ok": bool, "files": [{quality, name, ok, size, http, error, tags}], "error": "..."}
 * نسخه‌ی قدیمی متن HTML برمی‌گرداند و حتی وقتی فایل دانلود نشده کد 200 می‌دهد؛ این‌جا هر دو را می‌فهمیم.
 * خروجی: ['ok' => bool, 'summary' => متن گزارش, 'files' => [], 'json' => array|null]
 */
function bm_dl_response_info($response) {
    $info = ['ok' => false, 'summary' => '', 'files' => [], 'json' => null];
    if (!is_array($response)) {
        return $info;
    }
    $body = isset($response['body']) ? (string) $response['body'] : '';
    $code = isset($response['code']) ? (int) $response['code'] : 0;
    $json = json_decode(trim($body), true);

    if (is_array($json) && array_key_exists('ok', $json)) {
        $info['json']  = $json;
        $info['ok']    = !empty($json['ok']) && !empty($response['success']);
        $info['files'] = isset($json['files']) && is_array($json['files']) ? $json['files'] : [];
        $parts = [];
        foreach ($info['files'] as $file) {
            $quality = isset($file['quality']) ? (string) $file['quality'] : '?';
            if (!empty($file['ok'])) {
                $parts[] = "[{$quality}] منتقل شد (" . size_format((int) $file['size']) . ')' . (!empty($file['tags']) ? ' — ' . $file['tags'] : '');
            } else {
                $parts[] = "[{$quality}] ناموفق: " . (isset($file['error']) ? (string) $file['error'] : 'نامشخص');
            }
        }
        if (empty($parts)) {
            $parts[] = !empty($json['error']) ? (string) $json['error'] : ('HTTP ' . $code);
        }
        // کاور داخل فایل‌ها (music.php نسخه‌ی ۳ نتیجه‌ی لوگو را در cover.watermark می‌فرستد)
        if (!empty($json['cover']['watermark']) && is_array($json['cover']['watermark'])) {
            $wm      = $json['cover']['watermark'];
            $parts[] = 'کاور داخل فایل: ' . (isset($wm['note']) && $wm['note'] !== '' ? (string) $wm['note'] : (!empty($wm['ok']) ? 'لوگو نشست' : 'لوگو ننشست'));
        }
        if ($code === 401) {
            $parts[] = 'هاست دانلود یوزر/رمز را نپذیرفت (config.php هر دو هاست باید یکی باشد)';
        }
        if (!empty($response['transport']) && $response['transport'] === 'wrapped') {
            $parts[] = 'ارسال بسته‌بندی‌شده (WAF هاست دانلود فرم ساده را رد کرد)';
        } elseif (!empty($response['transport']) && $response['transport'] === 'multipart' && !empty($response['attempts']) && strpos((string) $response['attempts'], '←') !== false) {
            $parts[] = 'ارسال multipart (قالب‌های دیگر رد شد)';
        }
        $info['summary'] = implode(' | ', $parts);
        return $info;
    }

    // پاسخ غیر JSON (music.php قدیمی یا صفحه‌ی خطا)
    $info['ok'] = !empty($response['success']);
    $text       = mb_substr(trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags($body))), 0, 250);
    $summary    = 'HTTP ' . $code;
    if (!empty($response['error'])) {
        $summary .= ' | ' . $response['error'];
    }
    if ($code === 0) {
        $summary .= ' | اتصال به هاست دانلود برقرار نشد';
    } elseif ($code === 401) {
        $summary .= ' | هاست دانلود یوزر/رمز را نپذیرفت (config.php هر دو هاست باید یکی باشد)';
    } elseif (bm_response_blocked_by_server($code, $body)) {
        $summary .= ' | وب‌سرور/فایروال هاست دانلود درخواست را رد کرد (به PHP نرسید) — bot/dl-repair.php?probe=1 را باز کنید';
    }
    if (!empty($response['attempts']) && strpos((string) $response['attempts'], '←') !== false) {
        $summary .= ' | تلاش‌ها: ' . $response['attempts'];
    }
    if ($info['ok'] && stripos($body, 'Failed to write tags') !== false) {
        // music.php قدیمی: دانلود از مبدأ ناموفق بوده و getID3 روی فایل ناموجود خطا داده، ولی کد 200 برگشته
        $info['ok'] = false;
        $summary   .= ' | music.php قدیمی: فایل از مبدأ دانلود نشد (music.php نسخه‌ی ۲ را روی هاست دانلود بگذارید تا علت دقیق گزارش شود)';
    }
    if ($text !== '') {
        $summary .= ' | ' . $text;
    }
    $info['summary'] = $summary;
    return $info;
}

/**
 * از پاسخ JSON هاست دانلود (music.php نسخه‌ی ۲): کدام کیفیت‌ها واقعاً روی هاست نشستند؟
 * ورودی: خروجی bm_dl_response_info() یا هر آرایه‌ای که کلید files (آرایه‌ی فایل‌های پاسخ) داشته باشد
 * خروجی: ['320' => true|false|null, '128' => true|false|null]؛ null یعنی این کیفیت اصلاً خواسته نشده بود (مبدأ نداشت)
 *         و برای پاسخ غیر JSON (music.php قدیمی) null، چون تفکیک کیفیت‌ها معلوم نیست.
 */
function bm_dl_landed(array $info) {
    if (!isset($info['files']) || !is_array($info['files']) || (array_key_exists('json', $info) && !is_array($info['json']))) {
        return null;
    }
    $landed = ['320' => null, '128' => null];
    foreach ($info['files'] as $file) {
        $quality = isset($file['quality']) ? (string) $file['quality'] : '';
        if (array_key_exists($quality, $landed)) {
            $landed[$quality] = !empty($file['ok']);
        }
    }
    return $landed;
}

/**
 * متن خطای یک کیفیت در پاسخ هاست دانلود (برای گزارش)، مثل «HTTP 404 از سرور مبدأ (فایل در مبدأ نیست)»؛ اگر آن کیفیت خطا نداشت ''
 */
function bm_dl_file_error(array $info, $quality) {
    $files = isset($info['files']) && is_array($info['files']) ? $info['files'] : [];
    foreach ($files as $file) {
        if (isset($file['quality']) && (string) $file['quality'] === (string) $quality && empty($file['ok'])) {
            return isset($file['error']) && (string) $file['error'] !== '' ? (string) $file['error'] : 'نامشخص';
        }
    }
    return '';
}

/**
 * آیا این خطای انتقال از آن نوعی است که تکرارش فایده ندارد؟
 * (فایل در مبدأ نیست: HTTP 404/410؛ یا آدرس مبدأ به‌جای فایل صوتی چیز دیگری مثل عکس برمی‌گرداند؛ یا فایل خالی است)
 */
function bm_dl_error_is_permanent($error) {
    $error = (string) $error;
    if ($error === '') {
        return false;
    }
    foreach (['HTTP 404', 'HTTP 410', 'is not audio', 'empty file'] as $needle) {
        if (strpos($error, $needle) !== false) {
            return true;
        }
    }
    return false;
}

/** «هر دو کیفیت» / «فقط 128» / «فقط 320» / «هیچ‌کدام» از روی ['320' => bool, '128' => bool] */
function bm_quality_label(array $have) {
    $h320 = !empty($have['320']);
    $h128 = !empty($have['128']);
    if ($h320 && $h128) {
        return 'هر دو کیفیت';
    }
    if ($h128) {
        return 'فقط 128';
    }
    if ($h320) {
        return 'فقط 320';
    }
    return 'هیچ‌کدام';
}

/**
 * هماهنگ کردن متاهای music320 / music128 / online با فایل‌هایی که واقعاً روی هاست دانلود هستند
 *   $have  = ['320' => bool, '128' => bool]   کدام کیفیت‌ها روی هاست هست
 *   $links = ['320' => لینک, '128' => لینک]   لینک هر کیفیت روی هاست دانلود
 * قاعده (همان قاعده‌ی پست‌ساز و اسکریپت اصلی قالب): music320 فقط وقتی فایل 320 هست؛ music128 و online به فایل 128 و در
 * نبودِ 128 به فایل 320 اشاره می‌کنند. کیفیتی که روی هاست نیست از پست برداشته می‌شود تا دکمه‌ی دانلود خراب (404) نماند.
 * اگر هیچ فایلی نباشد به متاها دست نمی‌زند (پست پیش‌نویس می‌ماند و bot/dl-repair.php از روی همین متاها ترمیمش می‌کند).
 * خروجی: ['usable' => bool (دست‌کم یک کیفیت هست), 'label' => bm_quality_label, 'changes' => [متن تغییرها]]
 */
function bm_sync_music_metas($post_id, array $have, array $links) {
    $changes = [];
    $link320 = !empty($have['320']) && !empty($links['320']) ? esc_url_raw((string) $links['320']) : '';
    $link128 = !empty($have['128']) && !empty($links['128']) ? esc_url_raw((string) $links['128']) : '';
    $online  = $link128 !== '' ? $link128 : $link320;

    if ($online === '') {
        return ['usable' => false, 'label' => bm_quality_label($have), 'changes' => []];
    }

    $cur320 = (string) get_post_meta($post_id, 'music320', true);
    if ($link320 === '') {
        if ($cur320 !== '') {
            delete_post_meta($post_id, 'music320');
            $changes[] = 'لینک 320 از پست برداشته شد (فایل 320 روی هاست دانلود نیست)';
        }
    } elseif ($cur320 !== $link320) {
        update_post_meta($post_id, 'music320', $link320);
        $changes[] = 'لینک 320 روی پست گذاشته شد';
    }

    $cur128    = (string) get_post_meta($post_id, 'music128', true);
    $curOnline = (string) get_post_meta($post_id, 'online', true);
    if ($cur128 !== $online || $curOnline !== $online) {
        update_post_meta($post_id, 'music128', $online);
        update_post_meta($post_id, 'online', $online);
        $changes[] = $link128 !== ''
            ? 'لینک 128 و پخش آنلاین روی پست گذاشته شد'
            : 'لینک 128 و پخش آنلاین به فایل 320 وصل شد (فایل 128 روی هاست دانلود نیست)';
    }

    return ['usable' => true, 'label' => bm_quality_label($have), 'changes' => $changes];
}

/**
 * ثبت وضعیت انتقال روی پست (bot/dl-repair.php از همین‌ها استفاده می‌کند):
 *   ok      → هر دو متای _bm_download_failed و _bm_download_partial پاک می‌شود
 *   partial → فقط بعضی کیفیت‌ها رسیده و پست با همان‌ها منتشر شده؛ _bm_download_partial = توضیح (مثلاً «فقط 128 — [320] ناموفق: …»)
 *   failed  → هیچ فایلی نرسیده (پست پیش‌نویس می‌ماند)؛ _bm_download_failed = زمان
 */
function bm_set_download_state($post_id, $state, $note = '') {
    if ($state === 'ok') {
        delete_post_meta($post_id, '_bm_download_failed');
        delete_post_meta($post_id, '_bm_download_partial');
    } elseif ($state === 'partial') {
        delete_post_meta($post_id, '_bm_download_failed');
        update_post_meta($post_id, '_bm_download_partial', $note !== '' ? $note : current_time('mysql'));
    } else {
        update_post_meta($post_id, '_bm_download_failed', current_time('mysql'));
        delete_post_meta($post_id, '_bm_download_partial');
    }
}

/**
 * حدس نوع صفحه‌ی مبدأ وقتی لینک فایل آهنگ ندارد: 'آلبوم' | 'موزیک ویدیو' | 'پلی‌لیست' | ''
 * از نامک لینک (…-album، …-video) و وجود لینک ویدیو در پاسخ API
 */
function bm_guess_source_kind($url, $has_video = false) {
    $path = strtolower((string) parse_url((string) $url, PHP_URL_PATH));
    if (preg_match('#-album(?:-\d+)?/?$#', $path)) {
        return 'آلبوم';
    }
    if ($has_video || preg_match('#(?:^|[-/])(?:music-)?video(?:-\d+)?/?$#', $path)) {
        return 'موزیک ویدیو';
    }
    if (strpos($path, '/playlist') !== false) {
        return 'پلی‌لیست';
    }
    return '';
}

/* -------------------------------------------------------
 |  لینک‌های داخلی بدون دامنه (مستقل از دامنه‌ی سایت)
 |  لینک‌هایی که در متن پست ذخیره می‌شوند («دانلود آهنگ جدید» → /music/ و صفحه‌ی خواننده → /artist/…) با
 |  $bot_relative_links = true بدون دامنه نوشته می‌شوند تا اگر روزی دامنه عوض شد (ahangban.ir → ahangban.com)
 |  هیچ‌چیز در دیتابیس نیاز به تغییر نداشته باشد. mu-plugins/ahangban-seo.php در خروجی (صفحه، فید، REST) همین
 |  لینک‌ها را با دامنه‌ی فعلی کامل می‌کند. پست‌های قدیمی: bot/domain-tool.php
 |  همین توابع در domain-tool.php برای ویرایش دسته‌ای محتوا استفاده می‌شوند.
 * ------------------------------------------------------ */

/** آیا لینک‌های داخلی متن پست بدون دامنه ذخیره شوند؟ (config: $bot_relative_links، پیش‌فرض true) */
function bm_relative_links_enabled() {
    return !isset($GLOBALS['bot_relative_links']) || !empty($GLOBALS['bot_relative_links']);
}

/** scheme + host سایت از home_url (بدون مسیر)؛ مثل https://ahangban.ir */
function bm_site_origin() {
    $home = function_exists('home_url') ? (string) home_url('/') : '';
    if ($home === '' && !empty($GLOBALS['urlsite'])) {
        $home = (string) $GLOBALS['urlsite'];
    }
    return preg_match('#^(https?://[^/]+)#i', $home, $m) ? $m[1] : rtrim($home, '/');
}

/**
 * نام‌های میزبان که «داخلی» حساب می‌شوند: میزبان home_url با و بدون www (+ میزبان‌های اضافی مثل دامنه‌های قدیمی)
 */
function bm_internal_hosts(array $extra = []) {
    $hosts = [];
    $home  = strtolower((string) parse_url(bm_site_origin(), PHP_URL_HOST));
    foreach (array_merge([$home], $extra) as $host) {
        $host = strtolower(trim((string) $host));
        $host = preg_replace('#^[a-z]+://#', '', $host);
        $host = trim((string) preg_replace('#[/?\#].*$#', '', $host), " \t\r\n/");
        if ($host === '') {
            continue;
        }
        $bare = preg_replace('#^www\.#', '', $host);
        $hosts[$bare]          = true;
        $hosts['www.' . $bare] = true;
    }
    return array_keys($hosts);
}

/* -------------------------------------------------------
 |  هاست دانلود همراه دامنه‌ی سایت
 |  $urldlhost خالی (پیش‌فرض) = خودکار: «dl.» + دامنه‌ی سایت بدون www (ahangban.ir → https://dl.ahangban.ir،
 |  ahangban.com → https://dl.ahangban.com). اگر هاست دانلود جدید این قاعده را ندارد، در wp-config.php:
 |  define('AHANGBAN_DL_HOST', 'https://files.example.com'); — همین ثابت را افزونه‌ی ahangban-seo هم می‌خواند،
 |  پس ربات و خروجی سایت همیشه یک هاست دانلود می‌بینند. مقدار غیرخالی $urldlhost در config.php بر همه مقدم است.
 * ------------------------------------------------------ */

/** هاست دانلود پیش‌فرض (scheme + host، بدون / آخر): AHANGBAN_DL_HOST یا https://{$bot_dl_subdomain}.<دامنه‌ی سایت بدون www> */
function bm_default_dl_origin() {
    if (defined('AHANGBAN_DL_HOST') && trim((string) AHANGBAN_DL_HOST) !== '') {
        $origin = trim((string) AHANGBAN_DL_HOST);
        if (!preg_match('#^https?://#i', $origin)) {
            $origin = 'https://' . ltrim($origin, '/');
        }
        return rtrim($origin, '/');
    }
    $site = bm_site_origin();
    $host = strtolower((string) parse_url($site, PHP_URL_HOST));
    if ($host === '') {
        return '';
    }
    $scheme = strtolower((string) parse_url($site, PHP_URL_SCHEME)) === 'http' ? 'http' : 'https';
    $sub    = isset($GLOBALS['bot_dl_subdomain']) ? trim((string) $GLOBALS['bot_dl_subdomain'], " .\t") : 'dl';
    $bare   = preg_replace('#^www\.#', '', $host);
    return $scheme . '://' . ($sub !== '' ? $sub . '.' : '') . $bare;
}

/**
 * $urldlhost / $functions_dl_music خالی → مقدار خودکار (در همان متغیرهای سراسری config.php)
 * $GLOBALS['bm_dl_source'] می‌گوید مقدار از کجا آمده: config | constant | auto | none
 */
function bm_resolve_dl_config() {
    if (!empty($GLOBALS['urldlhost'])) {
        $GLOBALS['bm_dl_source'] = 'config';
    } else {
        $origin = bm_default_dl_origin();
        $GLOBALS['urldlhost']    = $origin;
        $GLOBALS['bm_dl_source'] = $origin === '' ? 'none' : ((defined('AHANGBAN_DL_HOST') && trim((string) AHANGBAN_DL_HOST) !== '') ? 'constant' : 'auto');
    }
    if (empty($GLOBALS['functions_dl_music']) && !empty($GLOBALS['urldlhost'])) {
        $GLOBALS['functions_dl_music'] = rtrim((string) $GLOBALS['urldlhost'], '/') . '/music.php';
    }
    return (string) $GLOBALS['urldlhost'];
}

/** هاست دانلود فعلی ربات (scheme + host، بدون / آخر)؛ '' = تنظیم نشده */
function bm_dl_origin() {
    if (!isset($GLOBALS['bm_dl_source'])) {
        bm_resolve_dl_config();
    }
    return rtrim((string) $GLOBALS['urldlhost'], '/');
}

/**
 * اجرای یک تابع روی مقدار صفت‌های لینک (href، src، poster، data-src) در یک تکه HTML؛ بقیه‌ی متن دست نمی‌خورد
 * (متن ساده‌ای که آدرس در آن نوشته شده تغییر نمی‌کند — فقط لینک‌های واقعی)
 */
function bm_links_rewrite_attrs($html, callable $fn) {
    if (!is_string($html) || $html === '') {
        return $html;
    }
    return preg_replace_callback(
        '#(\b(?:href|src|poster|data-src)\s*=\s*)(["\'])(.*?)\2#is',
        function ($m) use ($fn) {
            $new = $fn($m[3]);
            return $m[1] . $m[2] . (is_string($new) ? $new : $m[3]) . $m[2];
        },
        $html
    );
}

/** الگوی «آدرس مطلق روی یکی از این میزبان‌ها» (http/https/بدون پروتکل، با یا بی‌پورت) تا قبل از مسیر */
function bm_hosts_pattern(array $hosts) {
    $quoted = [];
    foreach ($hosts as $host) {
        $host = strtolower(trim((string) $host));
        if ($host !== '') {
            $quoted[] = preg_quote($host, '#');
        }
    }
    if (empty($quoted)) {
        return '';
    }
    return '#^\s*(?:https?:)?//(?:' . implode('|', $quoted) . ')(?::\d+)?(?=[/?\#]|\s*$)#i';
}

/** یک آدرس مطلق داخلی → بدون دامنه (/music/)؛ آدرس‌های دیگر (خارجی، mailto، #، نسبی) همان‌طور برمی‌گردد */
function bm_url_make_relative($url, array $hosts) {
    $pattern = bm_hosts_pattern($hosts);
    if ($pattern === '' || !preg_match($pattern, (string) $url)) {
        return $url;
    }
    $rest = trim((string) preg_replace($pattern, '', (string) $url));
    if ($rest === '' || $rest[0] !== '/') {
        $rest = '/' . $rest; // «https://site» → «/»، «https://site?x» → «/?x»
    }
    return $rest;
}

/** لینک داخلی ساخته‌شده توسط خود ربات (get_term_link، لینک دسته و …) → بدون دامنه، اگر $bot_relative_links روشن باشد */
function bm_relative_url($url) {
    $url = (string) $url;
    if ($url === '' || !bm_relative_links_enabled()) {
        return $url;
    }
    return bm_url_make_relative($url, bm_internal_hosts());
}

/**
 * عکس عمل بالا برای یک آدرس: بدون دامنه (/music/) → مطلق با $origin (مثل https://ahangban.ir)
 * «//cdn…» (بدون پروتکل)، «/\…» و آدرس‌های دیگر دست نمی‌خورند.
 */
function bm_url_make_absolute($url, $origin) {
    $origin = rtrim((string) $origin, '/');
    if ($origin === '' || !preg_match('#^/(?![/\\\\])#', (string) $url)) {
        return $url;
    }
    return $origin . $url;
}

/** تعویض میزبان یک آدرس مطلق: اگر روی یکی از $old_hosts بود → همان مسیر روی $new_origin (مثل https://dl.ahangban.com) */
function bm_url_swap_host($url, array $old_hosts, $new_origin) {
    $pattern    = bm_hosts_pattern($old_hosts);
    $new_origin = rtrim((string) $new_origin, '/');
    if ($pattern === '' || $new_origin === '' || !preg_match($pattern, (string) $url)) {
        return $url;
    }
    $rest = trim((string) preg_replace($pattern, '', (string) $url));
    if ($rest !== '' && $rest[0] !== '/') {
        $rest = '/' . $rest;
    }
    return $new_origin . $rest;
}

/**
 * اجرای یکی از سه عمل بالا روی همه‌ی لینک‌های یک HTML
 *   $op = 'relative' (hosts → بدون دامنه) | 'absolute' (origin) | 'swap' (hosts + origin)
 * خروجی: ['html' => متن جدید, 'changed' => تعداد لینک‌های عوض‌شده, 'pairs' => [[قبل, بعد], …] (حداکثر $max_pairs نمونه)]
 */
function bm_links_transform($html, $op, array $hosts = [], $origin = '', $max_pairs = 0) {
    $changed = 0;
    $pairs   = [];
    $out     = bm_links_rewrite_attrs($html, function ($url) use ($op, $hosts, $origin, $max_pairs, &$changed, &$pairs) {
        if ($op === 'relative') {
            $new = bm_url_make_relative($url, $hosts);
        } elseif ($op === 'absolute') {
            $new = bm_url_make_absolute($url, $origin);
        } elseif ($op === 'swap') {
            $new = bm_url_swap_host($url, $hosts, $origin);
        } else {
            $new = $url;
        }
        if ($new !== $url) {
            $changed++;
            if (count($pairs) < $max_pairs) {
                $pairs[] = [$url, $new];
            }
        }
        return $new;
    });
    return ['html' => $out, 'changed' => $changed, 'pairs' => $pairs];
}

/** همه‌ی لینک‌های داخلی مطلق یک HTML → بدون دامنه. خروجی: ['html', 'changed', 'pairs'] */
function bm_links_make_relative($html, array $hosts) {
    return bm_links_transform($html, 'relative', $hosts);
}

/** لینک‌های بدون دامنه‌ی یک HTML → مطلق با $origin */
function bm_links_make_absolute($html, $origin) {
    return bm_links_transform($html, 'absolute', [], $origin);
}

/** تعویض میزبان همه‌ی لینک‌های مطلق یک HTML که روی $old_hosts هستند → $new_origin */
function bm_links_swap_host($html, array $old_hosts, $new_origin) {
    return bm_links_transform($html, 'swap', $old_hosts, $new_origin);
}

/**
 * اگر term وجود نداشت بساز و سپس روی پست ست کن
 */
function bm_set_term_if_not_empty($post_id, $value, $taxonomy, $append = false) {
    $value = bm_clean_text($value);
    if ($value === '') {
        return;
    }

    // اگر taxonomy وجود نداشت، سعی می‌کنیم فقط ست نکنیم تا خطا ندهد
    if (!taxonomy_exists($taxonomy)) {
        return;
    }

    wp_set_object_terms($post_id, $value, $taxonomy, $append);
}

/**
 * لوگوی سایت روی فایل کاور، قبل از ثبت به‌عنوان تصویر شاخص (bot/watermark.php؛ تنظیمات $bot_watermark_* در config.php)
 * فایل خروجی کنار فایل ورودی با پسوند .wm.{ext} ساخته و فایل ورودی پاک می‌شود؛ اگر لوگو ننشست (غیرفعال، فایل لوگو نبود،
 * کاور کوچک بود …) همان فایل ورودی می‌ماند و فقط در note گزارش می‌شود.
 * خروجی: ['applied' => bool, 'path' => مسیر فایل نهایی, 'note' => متن فارسی برای گزارش, 'result' => خروجی bm_wm_apply یا null, 'stamp' => شناسه‌ی واترمارک]
 */
function bm_watermark_cover_file($path, $ext = 'jpg') {
    $out  = ['applied' => false, 'path' => $path, 'note' => '', 'result' => null, 'stamp' => ''];
    $opts = bm_wm_options_from_globals('bot');
    if (empty($opts['enabled'])) {
        return $out;
    }
    $ext = strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $ext));
    if ($ext === '') {
        $ext = 'jpg';
    }
    if (function_exists('wp_raise_memory_limit')) {
        wp_raise_memory_limit('image');
    }
    $target        = $path . '.wm.' . $ext;
    $result        = bm_wm_apply($path, $target, $opts);
    $out['result'] = $result;
    $out['note']   = bm_wm_describe($result);
    if (!empty($result['ok']) && empty($result['skipped']) && file_exists($target) && filesize($target) > 0) {
        @unlink($path);
        $out['path']    = $target;
        $out['applied'] = true;
        $out['stamp']   = isset($result['stamp']) ? (string) $result['stamp'] : bm_wm_stamp($opts);
    } else {
        @unlink($target);
    }
    return $out;
}

/**
 * آپلود تصویر از URL و ثبت به عنوان تصویر شاخص
 * از media_sideload_image استفاده می‌کنیم چون پایدارتر از file_get_contents است
 * $max_size: کاور به مربعی با ضلع حداکثر این عدد برش می‌خورد (برش مرکزی)؛ تصویر کوچک‌تر بزرگ نمی‌شود. 0 = بدون تغییر اندازه
 */
function bm_upload_featured_image_from_url($image_url, $post_id, $img_name = '', $title = '', $alt = '', $desc = '', $arrContextOptions = [], $max_size = 1080) {
    if (empty($image_url) || !filter_var($image_url, FILTER_VALIDATE_URL)) {
        return [
            'success' => false,
            'message' => 'آدرس تصویر نامعتبر است.',
            'id'      => 0,
        ];
    }

    if (empty($post_id) || is_wp_error($post_id)) {
        return [
            'success' => false,
            'message' => 'شناسه پست نامعتبر است.',
            'id'      => 0,
        ];
    }

    require_once ABSPATH . 'wp-admin/includes/media.php';
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/image.php';

    // اگر قبلاً تصویر شاخص دارد، اول پاک نکن؛ فقط برگردان
    $existing_thumb = get_post_thumbnail_id($post_id);
    if ($existing_thumb) {
        return [
            'success' => true,
            'message' => 'پست از قبل تصویر شاخص دارد.',
            'id'      => $existing_thumb,
        ];
    }

    // دانلود فایل تصویر به صورت موقت با تابع Download
    if (empty($arrContextOptions)) {
        $arrContextOptions = [
            'ssl' => [
                'verify_peer'      => true,
                'verify_peer_name' => true,
            ],
        ];
    }

    $tmp = wp_tempnam($image_url);

    if (!$tmp) {
        return [
            'success' => false,
            'message' => 'خطا در ساخت فایل موقت برای تصویر.',
            'id'      => 0,
        ];
    }

    if (!Download($image_url, $tmp, $arrContextOptions) || !file_exists($tmp) || filesize($tmp) === 0) {
        @unlink($tmp);
        return [
            'success' => false,
            'message' => 'خطا در دانلود تصویر: فایل دریافت نشد.',
            'id'      => 0,
        ];
    }

    // تعیین پسوند فایل از روی URL (در صورت نبود، jpg)
    $path_only = parse_url($image_url, PHP_URL_PATH);
    $file_ext  = $path_only ? pathinfo($path_only, PATHINFO_EXTENSION) : '';
    if (empty($file_ext)) {
        $file_ext = 'jpg';
    }

    // کاور: مربع با ضلع حداکثر $max_size (برش مرکزی). تصویر کوچک‌تر بزرگ نمی‌شود و
    // تصویری که از قبل مربع و در حد مجاز است دست نمی‌خورد (بدون فشرده‌سازی دوباره)
    $max_size = (int) $max_size;
    if ($max_size > 0) {
        $editor = wp_get_image_editor($tmp);
        if (!is_wp_error($editor)) {
            $size   = $editor->get_size();
            $width  = isset($size['width']) ? (int) $size['width'] : 0;
            $height = isset($size['height']) ? (int) $size['height'] : 0;
            $side   = min($width, $height, $max_size);
            if ($side > 0 && ($width !== $side || $height !== $side)) {
                $resized = $editor->resize($side, $side, true);
                if (!is_wp_error($resized)) {
                    $saved = $editor->save($tmp . '.' . $file_ext);
                    if (!is_wp_error($saved) && !empty($saved['path']) && file_exists($saved['path'])) {
                        @unlink($tmp);
                        $tmp = $saved['path'];
                    }
                }
            }
        }
    }

    // لوگوی سایت روی کاور (قبل از آپلود، تا همه‌ی سایزهای وردپرس از کاور لوگودار ساخته شوند)
    $watermark = bm_watermark_cover_file($tmp, $file_ext);
    $tmp       = $watermark['path'];

    // نام دقیق فایل نهایی؛ اگر $img_name داده نشده بود از نام اصلی فایل استفاده می‌شود
    $desired_name = !empty($img_name) ? $img_name . '.' . $file_ext : basename($tmp);

    $file_array = [
        'name'     => $desired_name,
        'tmp_name' => $tmp,
    ];

    // مجبور کردن وردپرس به استفاده از نام دقیق $imgname بدون هیچ تغییری (بدون افزودن -1، -2 و ...)
    $force_exact_name = function ($filename, $ext, $dir, $unique_filename_callback) use ($desired_name) {
        return $desired_name;
    };
    add_filter('wp_unique_filename', $force_exact_name, 10, 4);

    // سایزهای نمایشی (thumb1 … thumb4، thumb2x، medium، …) با WebP ساخته می‌شوند؛ خود فایل اصلی همان‌طور که هست
    // آپلود می‌شود و «full» می‌ماند تا با کیفیت کامل قابل باز کردن باشد (bot/webp.php)
    $webp = bm_webp_begin($desired_name);

    $attachment_id = media_handle_sideload($file_array, $post_id, $desc);

    bm_webp_end($webp);
    remove_filter('wp_unique_filename', $force_exact_name, 10);

    if (is_wp_error($attachment_id)) {
        @unlink($tmp);
        return [
            'success' => false,
            'message' => 'خطا در دانلود/ثبت تصویر: ' . $attachment_id->get_error_message(),
            'id'      => 0,
        ];
    }

    // عنوان و alt
    if (!empty($title)) {
        wp_update_post([
            'ID'         => $attachment_id,
            'post_title' => sanitize_text_field($title),
        ]);
    }

    if (!empty($alt)) {
        update_post_meta($attachment_id, '_wp_attachment_image_alt', sanitize_text_field($alt));
    }

    // نشان «این کاور لوگو دارد» روی اتچمنت (bot/watermark-batch.php همین را می‌بیند و دوباره لوگو نمی‌گذارد)
    if ($watermark['applied']) {
        update_post_meta($attachment_id, '_bm_watermark', wp_json_encode([
            'stamp'      => $watermark['stamp'],
            'time'       => time(),
            'logo_width' => isset($watermark['result']['logo_width']) ? (int) $watermark['result']['logo_width'] : 0,
            'variant'    => isset($watermark['result']['variant']) ? (string) $watermark['result']['variant'] : '',
            'position'   => isset($watermark['result']['position']) ? (string) $watermark['result']['position'] : '',
            'plate'      => isset($watermark['result']['plate']) ? (string) $watermark['result']['plate'] : '',
            'plate_style' => isset($watermark['result']['plate_style']) ? (string) $watermark['result']['plate_style'] : '',
            'plate_color' => isset($watermark['result']['plate_color']) ? (string) $watermark['result']['plate_color'] : '',
            'by'         => 'bot',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    // ست کردن تصویر شاخص
    $set = set_post_thumbnail($post_id, $attachment_id);

    if (!$set) {
        return [
            'success'   => false,
            'message'   => 'اتچمنت ساخته شد ولی تصویر شاخص ثبت نشد.',
            'id'        => $attachment_id,
            'watermark' => $watermark['note'],
        ];
    }

    // اندازه‌ی نهایی و وضعیت WebP سایزها برای گزارش
    $meta      = wp_get_attachment_metadata($attachment_id);
    $dims      = (!empty($meta['width']) && !empty($meta['height']))
        ? ' (' . (int) $meta['width'] . '×' . (int) $meta['height'] . ')'
        : '';
    $webp_note = bm_webp_describe($meta, $webp);

    return [
        'success'   => true,
        'message'   => 'تصویر شاخص با موفقیت ثبت شد' . $dims . '.'
            . ($watermark['note'] !== '' ? ' ' . $watermark['note'] . '.' : '')
            . ($webp_note !== '' ? ' ' . $webp_note . '.' : ''),
        'id'        => $attachment_id,
        'watermark' => $watermark['note'],
        'webp'      => $webp_note,
    ];
}

/**
 * نام داخلی taxonomy خواننده/هنرمند (آرشیو هنرمند در قالب)
 * اول مقدار config.php ($bot_artist_taxonomy) اگر در سایت ثبت شده باشد؛
 * وگرنه اولین مورد موجود از «artist» (نام فعلی در قالب) و «singer» (نام قدیمی).
 * خروجی: نام taxonomy یا '' اگر هیچ‌کدام در سایت نبود
 */
function bm_artist_taxonomy($configured = '') {
    $candidates = array_unique(array_filter([
        sanitize_key((string) $configured),
        'artist',
        'singer',
    ]));

    foreach ($candidates as $taxonomy) {
        if (taxonomy_exists($taxonomy)) {
            return $taxonomy;
        }
    }

    return '';
}

/**
 * نامک انگلیسی ترم هنرمند از روی نام انگلیسی
 * مثال: «Kasra Zahedi» => «kasra-zahedi»
 * فقط اگر نامک واقعاً انگلیسی (ASCII) باشد برمی‌گردد؛ وگرنه رشته‌ی خالی
 */
function bm_artist_term_slug($artist_en) {
    $slug = sanitize_title(remove_accents(bm_clean_text($artist_en)));
    if ($slug === '' || preg_match('/[^a-z0-9\-]/', $slug)) {
        return '';
    }
    return $slug;
}

/**
 * شکل نرمال‌شده‌ی یک نام برای مقایسه: حروف کوچک، بدون فاصله/نیم‌فاصله/خط تیره/نقطه/اعراب،
 * ي→ی ، ك→ک ، ة→ه.  «محمد رضا شجریان» و «محمدرضا شجریان» و «mohammad-reza-shajarian» یکی می‌شوند
 */
function bm_normalize_name($text) {
    $text = mb_strtolower(bm_clean_text($text), 'UTF-8');
    $text = str_replace(["\xD9\x8A", "\xD9\x83", "\xD8\xA9"], ["\xDB\x8C", "\xDA\xA9", "\xD9\x87"], $text);
    $text = preg_replace('/[\x{064B}-\x{0652}\x{0670}\x{0640}]/u', '', $text);
    $text = preg_replace('/[\s\x{200B}-\x{200F}\-_\.\x{060C},]+/u', '', $text);
    return (string) $text;
}

/**
 * ترم هنرمندی که «عملاً» همین نام است ولی با املای دیگری ثبت شده
 * (فاصله/نیم‌فاصله یا ي/ك عربی) یا نامک انگلیسی‌اش همین است.
 * خروجی: شناسه‌ی ترم یا 0
 */
function bm_find_similar_artist_term($artist, $slug, $taxonomy) {
    static $cache = [];

    if ($taxonomy === '' || !function_exists('get_terms')) {
        return 0;
    }
    if (!isset($cache[$taxonomy])) {
        $cache[$taxonomy] = ['names' => [], 'slugs' => []];
        $terms = get_terms(['taxonomy' => $taxonomy, 'hide_empty' => false]);
        if (is_array($terms)) {
            foreach ($terms as $term) {
                if (!is_object($term) || empty($term->term_id)) {
                    continue;
                }
                $name_key = bm_normalize_name($term->name);
                $slug_key = bm_normalize_name($term->slug);
                if ($name_key !== '' && !isset($cache[$taxonomy]['names'][$name_key])) {
                    $cache[$taxonomy]['names'][$name_key] = (int) $term->term_id;
                }
                if ($slug_key !== '' && !isset($cache[$taxonomy]['slugs'][$slug_key])) {
                    $cache[$taxonomy]['slugs'][$slug_key] = (int) $term->term_id;
                }
            }
        }
    }

    $name_key = bm_normalize_name($artist);
    if ($name_key !== '' && isset($cache[$taxonomy]['names'][$name_key])) {
        return $cache[$taxonomy]['names'][$name_key];
    }
    $slug_key = bm_normalize_name($slug);
    if ($slug_key !== '' && isset($cache[$taxonomy]['slugs'][$slug_key])) {
        return $cache[$taxonomy]['slugs'][$slug_key];
    }
    return 0;
}

/** شناسه‌ی پستی با این عنوان (منتشرشده، پیش‌نویس، در انتظار یا زمان‌بندی‌شده) یا 0 */
function bm_post_id_by_title($title) {
    global $wpdb;
    return (int) $wpdb->get_var($wpdb->prepare(
        "SELECT ID FROM {$wpdb->posts}
         WHERE post_title = %s
         AND post_type = 'post'
         AND post_status IN ('publish', 'draft', 'pending', 'future')
         ORDER BY ID ASC LIMIT 1",
        $title
    ));
}

/**
 * الگوی عنوان پست ($bot_title_template در config.php؛ جایگزین‌ها {song} و {artist})
 * پیش‌فرض «دانلود آهنگ {song} از {artist}» — همان ترتیبی که جستجو می‌شود و قالب در تیترهای پست می‌نویسد
 */
function bm_title_template() {
    global $bot_title_template;
    $template = isset($bot_title_template) ? trim((string) $bot_title_template) : '';
    return ($template !== '' && strpos($template, '{song}') !== false) ? $template : 'دانلود آهنگ {song} از {artist}';
}

/** پر کردن الگوی عنوان با نام خواننده و آهنگ؛ فاصله‌های تکراری یکی می‌شود */
function bm_fill_title($template, $artist, $song) {
    $title = strtr((string) $template, ['{artist}' => (string) $artist, '{song}' => (string) $song]);
    return trim((string) preg_replace('/\s+/u', ' ', $title));
}

/** عنوان پستی که ربات برای این آهنگ می‌سازد (عنوان پست، عنوان متا و کلمه‌ی کانونی اصلی) */
function bm_post_title($artist, $song) {
    return bm_fill_title(bm_title_template(), $artist, $song);
}

/**
 * همه‌ی عنوان‌های ممکن این آهنگ: الگوی فعلی + الگوهای قدیمی ($bot_title_legacy در config.php)
 * پست‌های قدیمی سایت با «دانلود آهنگ {artist} {song}» ساخته شده‌اند؛ تشخیص پست تکراری باید آن‌ها را هم ببیند
 */
function bm_title_variants($artist, $song) {
    global $bot_title_legacy;
    $templates = array_merge(
        [bm_title_template()],
        isset($bot_title_legacy) ? array_values((array) $bot_title_legacy) : ['دانلود آهنگ {artist} {song}']
    );
    $titles = [];
    foreach ($templates as $template) {
        $title = bm_fill_title($template, $artist, $song);
        if ($title !== '' && !in_array($title, $titles, true)) {
            $titles[] = $title;
        }
    }
    return $titles;
}

/** شناسه‌ی پستی که عنوانش با الگوی فعلی یا یکی از الگوهای قدیمی این آهنگ یکی است، یا 0 */
function bm_post_id_by_song_title($artist, $song) {
    foreach (bm_title_variants($artist, $song) as $title) {
        $post_id = bm_post_id_by_title($title);
        if ($post_id) {
            return $post_id;
        }
    }
    return 0;
}

/** شناسه‌ی پستی که از همین لینک مبدأ ساخته شده (متای _bm_source_url) یا 0 */
function bm_post_id_by_source_url($url) {
    $url = trim((string) $url);
    if ($url === '' || !function_exists('bm_source_post_ids_by_urls')) {
        return 0;
    }
    $identity = bm_source_identity($url);
    $found = bm_source_post_ids_by_urls([$url]);
    return $identity !== '' && isset($found[$identity]) ? (int) $found[$identity] : 0;
}

/**
 * نشانگر ماشین‌خوان نتیجه برای اسکریپت‌های دیگر (آرشیو هنرمندان): در خروجی HTML به شکل کامنت می‌آید
 * status: ok | exists | error
 */
function bm_result_marker($status, array $data = []) {
    $data = array_merge(['status' => $status], $data);
    return "\n<!--BM_RESULT " . str_replace('-->', '--\u003e', wp_json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . " -->\n";
}

/**
 * جدا کردن نام چند هنرمند از یک رشته
 * «همایون شجریان و تهمورس پورناظری» => ['همایون شجریان', 'تهمورس پورناظری']
 * «Homayoun Shajarian & Tahmoures Pournazeri» / «A Ft B» / «A, B» => ['Homayoun Shajarian', 'Tahmoures Pournazeri']
 * جداکننده‌ها: « و »، « فیت »، «،» «,» «&» «/» «|» «+» و در انگلیسی feat / ft / featuring / and
 * خروجی: آرایه‌ی نام‌ها (بدون تکرار)؛ برای ورودی خالی آرایه‌ی خالی
 */
function bm_split_artists($value) {
    $value = bm_clean_text($value);
    if ($value === '') {
        return [];
    }

    $parts = preg_split('/\s*(?:[،,&\/|+]|\s+و\s+|\s+فیت\s+|\s+(?:feat\.?|ft\.?|featuring|and)\s+)\s*/iu', $value);
    if (!is_array($parts)) {
        $parts = [$value];
    }

    $names = [];
    foreach ($parts as $part) {
        $part = preg_replace('/\s+/u', ' ', (string) $part);
        $part = preg_replace('/^[\s\-–—.]+|[\s\-–—.]+$/u', '', $part);
        if ($part === '' || $part === null) {
            continue;
        }
        $key = function_exists('mb_strtolower') ? mb_strtolower($part, 'UTF-8') : strtolower($part);
        if (!isset($names[$key])) {
            $names[$key] = $part;
        }
    }

    return array_values($names);
}

/**
 * ترم(های) هنرمند پست
 * اگر نام خواننده چند نفر باشد ($split = true)، برای هر نفر یک ترم جدا پیدا/ساخته می‌شود؛
 * نامک انگلیسی هر نفر از بخش هم‌ردیفِ نام انگلیسی برداشته می‌شود (ترم‌هایی که از قبل وجود دارند،
 * نامک خودشان را نگه می‌دارند و همان نامک از فهرست نامک‌های آزاد کنار گذاشته می‌شود تا اگر ترتیب
 * نام‌های فارسی و انگلیسی فرق داشت، نامک اشتباهی به هنرمند جدید نرسد). اگر برای کسی نام انگلیسی
 * نبود، ترم بدون نامک دستی ساخته می‌شود و در اولین پست بعدی که نام انگلیسی‌اش معلوم شود اصلاح می‌شود.
 * $taxonomy: نام داخلی taxonomy هنرمند (خالی = تشخیص خودکار)
 * خروجی: ['taxonomy' => نام taxonomy, 'artists' => [['name' => نام, 'id' => شناسه ترم یا 0, 'link' => لینک یا ''], ...]]
 */
function bm_get_artist_terms($artist, $artist_en, $taxonomy = '', $split = true) {
    if ($taxonomy === '') {
        $taxonomy = bm_artist_taxonomy();
    }

    $artist    = bm_clean_text($artist);
    $artist_en = bm_clean_text($artist_en);

    $names = $split ? bm_split_artists($artist) : ($artist !== '' ? [$artist] : []);
    $result = ['taxonomy' => $taxonomy, 'artists' => []];
    if (empty($names)) {
        return $result;
    }

    $count = count($names);
    $en_for = array_fill(0, $count, '');

    if ($count === 1) {
        // یک هنرمند: مثل قبل، نامک از کل نام انگلیسی
        $en_for[0] = $artist_en;
    } else {
        $en_names = bm_split_artists($artist_en);
        $pool     = [];
        foreach ($en_names as $en_name) {
            $en_slug = bm_artist_term_slug($en_name);
            if ($en_slug !== '' && !in_array($en_slug, $pool, true)) {
                $pool[] = $en_slug;
            }
        }

        // ترم‌های موجود، نامک خودشان را از فهرست آزاد برمی‌دارند
        if ($taxonomy !== '' && taxonomy_exists($taxonomy)) {
            foreach ($names as $i => $name) {
                $found = term_exists($name, $taxonomy);
                if (!$found) {
                    continue;
                }
                $term_obj = get_term(is_array($found) ? (int) $found['term_id'] : (int) $found, $taxonomy);
                if (!$term_obj || is_wp_error($term_obj)) {
                    continue;
                }
                $k = array_search($term_obj->slug, $pool, true);
                if ($k !== false) {
                    $en_for[$i] = $term_obj->slug;
                    unset($pool[$k]);
                    $pool = array_values($pool);
                }
            }
        }

        // بقیه: اگر تعداد نام‌های فارسی و انگلیسی برابر بود نامک هم‌ردیف، وگرنه به ترتیب از فهرست آزاد
        foreach ($names as $i => $name) {
            if ($en_for[$i] !== '' || empty($pool)) {
                continue;
            }
            $k = 0;
            if ($count === count($en_names)) {
                $k_same = array_search(bm_artist_term_slug($en_names[$i]), $pool, true);
                if ($k_same !== false) {
                    $k = $k_same;
                }
            }
            $en_for[$i] = $pool[$k];
            unset($pool[$k]);
            $pool = array_values($pool);
        }
    }

    foreach ($names as $i => $name) {
        $term = bm_get_singer_term($name, $en_for[$i], $taxonomy);
        $result['artists'][] = [
            'name' => $name,
            'id'   => (int) $term['id'],
            'link' => $term['link'],
        ];
    }

    return $result;
}

/**
 * ساخت (یا پیدا کردن) ترم یک خواننده
 * نام ترم = $artist (فارسی) | نامک ترم = $artist_en (انگلیسی)
 * مثال: نام «کسری زاهدی» و نامک «kasra-zahedi»
 * اگر ترم از قبل با نامک فارسی ساخته شده باشد، نامکش به انگلیسی اصلاح می‌شود
 * (نامک انگلیسیِ ترم‌های موجود دست نمی‌خورد تا آدرس آرشیو هنرمند عوض نشود)
 * $taxonomy: نام داخلی taxonomy هنرمند (خالی = تشخیص خودکار با bm_artist_taxonomy)
 * خروجی: ['id' => شناسه ترم, 'link' => لینک آرشیو خواننده, 'taxonomy' => نام taxonomy]
 */
function bm_get_singer_term($artist, $artist_en, $taxonomy = '') {
    if ($taxonomy === '') {
        $taxonomy = bm_artist_taxonomy();
    }

    $result = ['id' => 0, 'link' => '', 'taxonomy' => $taxonomy];

    $artist = bm_clean_text($artist);
    if ($artist === '' || $taxonomy === '' || !taxonomy_exists($taxonomy)) {
        return $result;
    }

    // نامک انگلیسی از روی نام انگلیسی خواننده (فقط اگر واقعاً انگلیسی باشد)
    $slug = bm_artist_term_slug($artist_en);

    // پیدا کردن ترم با نام فارسی
    $term_id = 0;
    $found   = term_exists($artist, $taxonomy);
    if ($found) {
        $term_id = is_array($found) ? (int) $found['term_id'] : (int) $found;
    }

    // اگر نبود: همین هنرمند با املای دیگر («محمد رضا» / «محمدرضا»، ي/ك عربی) یا با همین نامک انگلیسی
    // ثبت شده؟ از همان ترم استفاده می‌شود تا برای یک خواننده دو آرشیو ساخته نشود
    if (!$term_id) {
        $term_id = bm_find_similar_artist_term($artist, $slug, $taxonomy);
    }

    // اگر نبود، با نام فارسی و نامک انگلیسی بساز
    if (!$term_id) {
        $args = ($slug !== '') ? ['slug' => $slug] : [];
        $new  = wp_insert_term($artist, $taxonomy, $args);

        if (is_wp_error($new)) {
            $existing_id = $new->get_error_data('term_exists');
            if ($existing_id) {
                $term_id = (int) $existing_id;
            } else {
                // مثلاً نامک تکرارِ ترم دیگری بود؛ بدون نامک دستی می‌سازیم
                $new = wp_insert_term($artist, $taxonomy);
                if (is_wp_error($new)) {
                    return $result;
                }
                $term_id = (int) $new['term_id'];
            }
        } else {
            $term_id = (int) $new['term_id'];
        }
    } elseif ($slug !== '') {
        // ترم قبلاً وجود داشته؛ فقط اگر نامکش انگلیسی نیست (مثلاً فارسیِ درصدی) اصلاح کن
        $term_obj = get_term($term_id, $taxonomy);
        if ($term_obj && !is_wp_error($term_obj) && $term_obj->slug !== $slug
            && ($term_obj->slug === '' || preg_match('/[^a-z0-9\-]/', $term_obj->slug))) {
            wp_update_term($term_id, $taxonomy, ['slug' => $slug]);
        }
    }

    $link = get_term_link($term_id, $taxonomy);
    if (!is_wp_error($link)) {
        $result['id']   = $term_id;
        $result['link'] = $link;
    }

    return $result;
}

/**
 * ساخت محتوای اولیه پست
 */
function bm_build_post_content($args = []) {
    $artist      = $args['artist'] ?? '';
    $song        = $args['song'] ?? '';
    $artist_en   = $args['artist_en'] ?? '';
    $song_en     = $args['song_en'] ?? '';
    $music_url      = $args['music_url'] ?? '';
    $music_label    = isset($args['music_label']) && (string) $args['music_label'] !== '' ? (string) $args['music_label'] : 'دانلود آهنگ جدید';
    $music_label_en = isset($args['music_label_en']) && (string) $args['music_label_en'] !== '' ? (string) $args['music_label_en'] : 'Download New Music';
    $singer_link    = $args['singer_link'] ?? '';
    // چند هنرمند: [['name' => نام, 'link' => لینک آرشیو], ...] (خروجی bm_get_artist_terms)
    $artists     = (isset($args['artists']) && is_array($args['artists'])) ? $args['artists'] : [];

    // لینک دسته‌ی نوع اثر (برای آهنگ عادی /music/، برای مداحی آرشیو دسته‌ی موجود /madahi/)
    $music_html = '<strong>' . esc_html($music_label) . '</strong>';
    if ($music_url !== '') {
        $music_html = '<a href="' . esc_url(bm_relative_url($music_url)) . '">' . $music_html . '</a>';
    }

    // لینک خواننده (هر هنرمند به صفحه‌ی خودش؛ با « و » کنار هم)
    if (empty($artists)) {
        $artists = [['name' => $artist, 'link' => $singer_link]];
    }
    $singer_parts = [];
    foreach ($artists as $one) {
        $name = isset($one['name']) ? bm_clean_text($one['name']) : '';
        if ($name === '') {
            continue;
        }
        $one_html = '<strong>' . esc_html($name) . '</strong>';
        if (!empty($one['link'])) {
            $one_html = '<a class="ty-singer-link" href="' . esc_url(bm_relative_url($one['link'])) . '">' . $one_html . '</a>';
        }
        $singer_parts[] = $one_html;
    }
    $singer_html = !empty($singer_parts) ? implode(' و ', $singer_parts) : '<strong>' . esc_html($artist) . '</strong>';

    $html  = '<p dir="rtl" lang="fa" style="text-align: center;">' . $music_html . ' ' . $singer_html . ' به نام <strong>' . esc_html($song) . '</strong></p>';
    $html .= "\n\n\n";
    $html .= '<p dir="ltr" lang="en" style="text-align: center;">' . esc_html($music_label_en) . ' <strong>' . esc_html($artist_en) . '</strong> – <strong>' . esc_html($song_en) . '</strong></p>';
    $html .= "\n" . '<!--more-->';

    return $html;
}

/* -------------------------------------------------------
 |  1) دریافت داده‌ی صفحه‌ی مبدأ — خواندن مستقیم صفحه (bot/source.php)؛ API قدیمی فقط پشتیبان ($bot_source_parser در config.php)
 * ------------------------------------------------------ */
$bm_fetch = bm_fetch_source($postUrl, $apiUrl);

if (empty($bm_fetch['ok']) || !is_array($bm_fetch['result'])) {
    $api_fail = 'خطا در خواندن صفحه‌ی مبدأ: ' . (string) $bm_fetch['error']
        . ' — آزمایش همین لینک: bot/source-test.php?url=' . rawurlencode((string) $postUrl);
    exit(esc_html($api_fail) . bm_result_marker('error', ['reason' => 'api', 'message' => $api_fail]));
}

$result        = $bm_fetch['result'];
$bm_page_kind  = isset($result['kind']) ? (string) $result['kind'] : (string) $bm_fetch['kind']; // music | album | video | playlist | ''
$bm_source_subkind = function_exists('bm_source_subkind') ? bm_source_subkind($result) : '';
$bm_madahi_category_id = 0;
if ($bm_source_subkind === 'madahi') {
    $bm_madahi_category_id = function_exists('bm_category_id_by_slug')
        ? bm_category_id_by_slug('madahi')
        : 0;
    if ($bm_madahi_category_id <= 0) {
        $bm_category_error = 'ژانر مذهبی/religious شناسایی شد، اما دسته‌ی موجود با نامک madahi پیدا نشد. دسته‌ای ساخته نشد؛ نامک دسته را بررسی کنید.';
        if (isset($GLOBALS['bm_auto_job']) && is_array($GLOBALS['bm_auto_job'])) {
            $GLOBALS['bm_auto_job']['error'] = $bm_category_error;
        }
        exit('خطا: ' . $bm_category_error . bm_result_marker('error', ['reason' => 'category', 'message' => $bm_category_error]));
    }
}
echo '<p>منبع داده: ' . ($bm_fetch['from'] === 'page' ? 'خودِ صفحه‌ی مبدأ' : 'API قدیمی') . '</p>';
if ($bm_source_subkind === 'madahi') {
    echo '<p>زیرنوع مبدأ: مداحی / نوحه (ژانر religious)</p>';
}
foreach ((array) $bm_fetch['notes'] as $bm_fetch_note) {
    echo '<p>' . esc_html($bm_fetch_note) . '</p>';
}

/* -------------------------------------------------------
 |  2) دریافت فیلدها
 * ------------------------------------------------------ */
$song       = bm_clean_text($result['song'] ?? '');
$artist     = bm_clean_text($result['artist'] ?? '');
$song_en    = bm_clean_text($result['song_en'] ?? '');
$artist_en  = bm_clean_text($result['artist_en'] ?? '');
$bm_isrc    = bm_song_identity_isrc($result['isrc'] ?? ($result['isrc_code'] ?? ''));
$imageUrl   = trim($result['image'] ?? '');

$music320   = trim($result['music320'] ?? '');
$music128   = trim($result['music128'] ?? '');
$video_low  = trim($result['video_low'] ?? '');
$video_med  = trim($result['video_medium'] ?? '');

$mood       = bm_clean_text($result['mood'] ?? '');

// اگر حالت آهنگ «ریتمیک» بود، به «شاد» تغییر کند
if ($mood === 'ریتمیک') {
    $mood = 'شاد';
}
$style      = bm_clean_text($result['style'] ?? '');
$publisher  = bm_clean_text($result['publisher'] ?? '');
$guitar     = bm_clean_text($result['guitar'] ?? '');
$mix        = bm_clean_text($result['mix'] ?? '');
$songwriter = bm_clean_text($result['songwriter'] ?? '');
$regulator  = bm_clean_text($result['regulator'] ?? '');
$composer   = bm_clean_text($result['composer'] ?? '');
$matnmusic  = trim($result['matnmusic'] ?? '');

// چند نفر در یک نقش (لینک‌های صفحه‌ی مبدأ): متای متنی «الف و ب» می‌شود؛ ترم‌ها جداگانه ساخته می‌شوند (bm_apply_role_terms)
if (!empty($result['crew_links']) && is_array($result['crew_links'])) {
    foreach (['songwriter' => 'songwriter', 'composer' => 'composer', 'regulator' => 'regulator', 'mix' => 'mix'] as $crew_key => $crew_var) {
        $crew_names = [];
        foreach ((array) ($result['crew_links'][$crew_key] ?? []) as $crew_person) {
            if (is_array($crew_person) && bm_clean_text($crew_person['name'] ?? '') !== '') {
                $crew_names[] = bm_clean_text($crew_person['name']);
            }
        }
        if (count($crew_names) > 1) {
            $$crew_var = implode(' و ', array_unique($crew_names));
        }
    }
    unset($crew_key, $crew_var, $crew_names, $crew_person);
}

/* -------------------------------------------------------
 |  3) اعتبارسنجی داده‌های حیاتی
 * ------------------------------------------------------ */
if ($artist === '' || $song === '') {
    exit('خطا: نام خواننده یا نام آهنگ از صفحه‌ی مبدأ دریافت نشد.' . bm_result_marker('error', ['reason' => 'api', 'message' => 'نام خواننده یا نام آهنگ از صفحه‌ی مبدأ دریافت نشد']));
}

// ربات فقط تک‌آهنگ ثبت می‌کند. صفحه‌ی آلبوم (و قطعه‌های داخل آلبوم)، موزیک ویدیو یا پلی‌لیست قبل از ساختن پست کنار گذاشته
// می‌شود (در ارسال خودکار «رد شد» و دیگر تکرار نمی‌شود) — این‌ها را با پست‌ساز بفرستید. نوع صفحه را خواننده‌ی صفحه (bot/source.php)
// از JSON-LD و متن صفحه تشخیص می‌دهد؛ اگر معلوم نبود از نامک لینک حدس زده می‌شود.
// صفحه‌ی تک‌آهنگی که لینک فایل (320/128) ندارد هم پست نمی‌شود (پیش‌نویس بی‌فایده با خطای «no music url was sent» روی هاست دانلود
// می‌ساخت)؛ در ارسال خودکار «ثبت نشد» می‌شود و تا $max_attempts بار دیگر امتحان می‌شود (شاید لینک بعداً اضافه شود).
$bm_not_single = ($bm_page_kind !== '' && $bm_page_kind !== 'music')
    ? (function_exists('bm_source_kind_label') ? bm_source_kind_label($bm_page_kind) : $bm_page_kind)
    : bm_guess_source_kind($postUrl, $video_low !== '' || $video_med !== '');
if ($bm_not_single !== '') {
    $bm_nofile_msg = 'این صفحه ' . $bm_not_single . ' است'
        . (($music320 === '' && $music128 === '') ? ' و لینک تک‌آهنگ ندارد' : '')
        . '؛ ربات فقط تک‌آهنگ ثبت می‌کند (آلبوم/ویدیو را با پست‌ساز بفرستید)';
    if (isset($GLOBALS['bm_auto_job']) && is_array($GLOBALS['bm_auto_job'])) {
        $GLOBALS['bm_auto_job']['skipped'] = $bm_nofile_msg; // auto.php: این آیتم «رد شد» ثبت می‌شود و دیگر تکرار نمی‌شود
    }
    exit('خطا: ' . $bm_nofile_msg . bm_result_marker('error', ['reason' => 'nofile', 'message' => $bm_nofile_msg]));
}
if ($music320 === '' && $music128 === '') {
    $bm_nofile_msg = 'در صفحه‌ی مبدأ لینک فایل آهنگ (320/128) پیدا نشد؛ پست ساخته نشد'
        . ' (اگر صفحه واقعاً دکمه‌ی دانلود دارد، ساختار سایت مبدأ عوض شده — bot/source-test.php?url=… را روی همین لینک باز کنید)';
    if ($bm_fetch['from'] === 'api' && isset($GLOBALS['bm_auto_job']) && is_array($GLOBALS['bm_auto_job'])) {
        $GLOBALS['bm_auto_job']['skipped'] = $bm_nofile_msg; // حالت API قدیمی: مثل قبل، بدون فایل = آلبوم/ویدیو → رد شد
    }
    exit('خطا: ' . $bm_nofile_msg . bm_result_marker('error', ['reason' => 'nofile', 'message' => $bm_nofile_msg]));
}

if ($artist_en === '') {
    $artist_en = $artist;
}

if ($song_en === '') {
    $song_en = $song;
}

if (isset($GLOBALS['bm_auto_job']) && is_array($GLOBALS['bm_auto_job'])) {
    $GLOBALS['bm_auto_job']['title'] = $artist . ' – ' . $song; // خلاصه‌ی auto.php: نام واقعی به‌جای نامک لینک (آیتم‌های نقشه‌ی سایت عنوان ندارند)
}

/* -------------------------------------------------------
 |  3-1) جلوگیری از پست تکراری
 |  الف) همین لینک مبدأ قبلاً ثبت شده (متای _bm_source_url) → همیشه رد می‌شود
 |  ب) عنوان یکسان ولی لینک مبدأ دیگر (قطعه‌ی دیگری با نام عمومی مثل «ساز و آواز» یا «ربنا»):
 |     اگر $bm_same_title = 'number' باشد (ارسال دستی/آرشیو با گزینه‌ی «ثبت با شماره») با شماره‌ی تمایز
 |     ثبت می‌شود: «ساز و آواز (2)» و نام فایل «… - Saz o Avaz 2.mp3»؛ وگرنه (پیش‌فرض و ارسال
 |     خودکار) رد می‌شود. پست‌های قدیمی که لینک مبدأ ندارند فقط با عنوان مقایسه می‌شوند.
 * ------------------------------------------------------ */
$bm_same_title_note = '';
$bm_artist_note     = '';
$same_title_mode    = isset($bm_same_title) ? (string) $bm_same_title : (isset($bot_same_title) ? (string) $bot_same_title : 'skip');

// املای نام هنرمند: اگر همین هنرمند با املای دیگری در سایت ثبت شده («محمد رضا شجریان» ← «محمدرضا شجریان»)،
// نام ثبت‌شده مبنا می‌شود تا عنوان، متا و ترم همه یکدست بمانند (فقط برای نام تک‌نفره)
$bm_artist_tax_early = bm_artist_taxonomy(isset($bot_artist_taxonomy) ? $bot_artist_taxonomy : '');
if ($bm_artist_tax_early !== '' && count(bm_split_artists($artist)) === 1 && !term_exists($artist, $bm_artist_tax_early)) {
    $similar_id = bm_find_similar_artist_term($artist, bm_artist_term_slug($artist_en), $bm_artist_tax_early);
    if ($similar_id) {
        $similar_term = get_term($similar_id, $bm_artist_tax_early);
        if ($similar_term && !is_wp_error($similar_term) && $similar_term->name !== $artist) {
            $bm_artist_note = 'نام هنرمند «' . $artist . '» با ترم موجود «' . $similar_term->name . '» (ترم ' . $similar_id . ') یکی گرفته شد';
            $artist = bm_clean_text($similar_term->name);
        }
    }
}

// کلید track قبل از افزودن شماره‌ی تمایز نگه داشته می‌شود؛ یک آهنگ در منبع دوم با پسوند (2) ساخته نمی‌شود.
$bm_identity_type = isset($content_type) ? $content_type : '';
$bm_identity_song = bm_song_identity_track_title($song, $bm_identity_type);
$bm_identity_song_en = bm_song_identity_track_title($song_en, $bm_identity_type);
$bm_song_identity_keys = bm_song_identity_keys($artist, $bm_identity_song, $bm_isrc, $artist_en, $bm_identity_song_en);

// قفل canonical پیش از بررسی تکراری و تا پایان درخواست نگه داشته می‌شود؛ cron و ارسال دستی/آرشیو دیگر نمی‌توانند
// هم‌زمان هر دو از نبودن پست نتیجه بگیرند و یک آهنگ را دوباره بسازند.
if (!bm_source_lock_hold($postUrl, 15)) {
    $bm_lock_msg = 'ارسال همین لینک در مسیر دیگری هم‌زمان در حال انجام است یا قفل دیتابیس در دسترس نیست؛ برای جلوگیری از پست تکراری چیزی ساخته نشد. چند لحظه بعد دوباره تلاش کنید.';
    exit('خطا: ' . $bm_lock_msg . bm_result_marker('error', ['reason' => 'busy', 'message' => $bm_lock_msg]));
}

$source_exists = bm_post_id_by_source_url($postUrl);
if ($source_exists) {
    if (isset($GLOBALS['bm_auto_job']) && is_array($GLOBALS['bm_auto_job'])) {
        $GLOBALS['bm_auto_job']['exists'] = (int) $source_exists; // auto.php: آیتم done با همان پست؛ دوباره امتحان نمی‌شود
    }
    exit('همین آهنگ (همین لینک مبدأ) قبلاً ثبت شده است. ID: ' . intval($source_exists)
        . bm_result_marker('exists', ['reason' => 'source', 'post_id' => $source_exists, 'link' => get_permalink($source_exists), 'message' => 'همین لینک قبلاً ثبت شده (ID ' . $source_exists . ')']));
}

// قفل هویت آهنگ، بعد از قفل URL: تا ذخیره‌ی پست و متای هویت نگه داشته می‌شود، سپس برای انتقال طولانی رسانه آزاد می‌شود.
if (!bm_song_identity_lock_hold($bm_song_identity_keys, 5)) {
    $bm_identity_lock_msg = 'قفل هویت آهنگ در دسترس نیست یا منبع دیگری همین قطعه را ثبت می‌کند؛ برای جلوگیری از نسخه‌ی تکراری چیزی ساخته نشد. چند لحظه بعد دوباره تلاش کنید.';
    exit('خطا: ' . $bm_identity_lock_msg . bm_result_marker('error', ['reason' => 'identity_busy', 'message' => $bm_identity_lock_msg]));
}
$identity_exists = bm_song_identity_find_post($bm_song_identity_keys, $bm_isrc);
if ($identity_exists) {
    if (isset($GLOBALS['bm_auto_job']) && is_array($GLOBALS['bm_auto_job'])) {
        $GLOBALS['bm_auto_job']['exists'] = (int) $identity_exists;
    }
    $identity_msg = 'همین آهنگ قبلاً از منبع دیگری ثبت شده است. ID: ' . intval($identity_exists) . ' («' . get_the_title($identity_exists) . '»)';
    exit($identity_msg . bm_result_marker('exists', [
        'reason' => 'song_identity',
        'post_id' => $identity_exists,
        'link' => get_permalink($identity_exists),
        'message' => $identity_msg,
        'isrc' => $bm_isrc !== '',
    ]));
}

// عنوان تکراری: با الگوی فعلی («دانلود آهنگ {song} از {artist}») و الگوهای قدیمی («دانلود آهنگ {artist} {song}»)
// مقایسه می‌شود تا آهنگی که قبلاً با عنوان قدیمی ثبت شده دوباره ساخته نشود
$title_exists = bm_post_id_by_song_title($artist, $song);
if ($title_exists) {
    if ($same_title_mode !== 'number') {
        if (isset($GLOBALS['bm_auto_job']) && is_array($GLOBALS['bm_auto_job'])) {
            $GLOBALS['bm_auto_job']['exists'] = (int) $title_exists; // auto.php: آیتم done با همان پست
        }
        exit('پست با این عنوان قبلاً ثبت شده است. ID: ' . intval($title_exists) . ' («' . get_the_title($title_exists) . '»)'
            . ' — اگر قطعه‌ی دیگری با همین نام است، با گزینه‌ی «ثبت با شماره» دوباره بفرستید.'
            . bm_result_marker('exists', ['reason' => 'title', 'post_id' => $title_exists, 'link' => get_permalink($title_exists), 'message' => 'پستی با همین عنوان هست (ID ' . $title_exists . ': ' . get_the_title($title_exists) . ')']));
    }
    $same_n = 2;
    while ($same_n < 100 && bm_post_id_by_song_title($artist, "{$song} ({$same_n})")) {
        $same_n++;
    }
    $song    .= " ({$same_n})";
    $song_en .= " {$same_n}";
    $bm_same_title_note = "عنوان تکراری بود (پست ID {$title_exists})؛ با شماره‌ی {$same_n} ثبت شد";
}

/* -------------------------------------------------------
 |  4) ساخت نام‌ها و متن‌ها
 * ------------------------------------------------------ */
$mytitle     = bm_post_title($artist, $song); // «دانلود آهنگ {song} از {artist}» — $bot_title_template در config.php
$post_name   = trim("{$artist_en} {$song_en}");
$description = $mytitle;
$alt         = trim("آهنگ {$artist} {$song}");

$mp3_name = bm_dl_file_name("{$artist_en} - {$song_en}");
$imgname  = bm_safe_file_name("{$artist_en} {$song_en}");

/* -------------------------------------------------------
 |  4-1) مسیر و نام فایل‌ها روی هاست دانلود
 |  پوشه:  {نوع محتوا}/{حرف اول}/{نامک خواننده}   مثال: music/m/mohsen-yeganeh
 |  فایل:  Artist - Song.mp3  (کیفیت 320، بدون پسوند)  و  Artist - Song [128].mp3   — bm_music_file_name
 * ------------------------------------------------------ */
$dl_dir       = bm_download_dir($content_type, $artist_en);
$mp3_file_320 = bm_music_file_name($mp3_name, '320');
$mp3_file_128 = bm_music_file_name($mp3_name, '128');

/* -------------------------------------------------------
 |  5) جلوگیری از پست تکراری → به بخش 3-1 منتقل شد (قبل از ساخت نام‌ها)
 * ------------------------------------------------------ */

/* -------------------------------------------------------
 |  5-1) یوزر/رمز اتصال به هاست دانلود (قبل از ساخت پست بررسی می‌شود تا پست بدون فایل ساخته نشود)
 * ------------------------------------------------------ */
$dl_userpwd = bm_auth_userpwd();

if (!empty($functions_dl_music) && $dl_userpwd === '') {
    exit('خطا: یوزر/رمز اتصال به هاست دانلود در دسترس نیست. در اجرای خط فرمان (کران‌جاب) باید BM_AUTH_PASS در wp-config.php تعریف شود.');
}

/* -------------------------------------------------------
 |  6) ساخت محتوای پست
 * ------------------------------------------------------ */
// taxonomy هنرمند: از config.php ($bot_artist_taxonomy)، وگرنه تشخیص خودکار artist/singer
$artist_taxonomy = bm_artist_taxonomy(isset($bot_artist_taxonomy) ? $bot_artist_taxonomy : '');

// ترم هنرمند(ان): اگر خواننده چند نفر باشد («همایون شجریان و تهمورس پورناظری») برای هر نفر یک ترم
// ($bot_split_artists در config.php؛ پیش‌فرض فعال). عنوان، متاها و نام فایل‌ها همان نام کامل می‌مانند.
$artist_terms = bm_get_artist_terms(
    $artist,
    $artist_en,
    $artist_taxonomy,
    !isset($bot_split_artists) || !empty($bot_split_artists)
);

$bm_music_category_url = $bm_source_subkind === 'madahi'
    ? get_category_link($bm_madahi_category_id)
    : trailingslashit($urlsite) . 'music/';
$my_post_content = bm_build_post_content([
    'artist'         => $artist,
    'song'           => $song,
    'artist_en'      => $artist_en,
    'song_en'        => $song_en,
    'music_url'      => $bm_music_category_url,
    'music_label'    => $bm_source_subkind === 'madahi' ? 'دانلود نوحه (مداحی) جدید' : 'دانلود آهنگ جدید',
    'music_label_en' => $bm_source_subkind === 'madahi' ? 'Download New Noheh (Madahi)' : 'Download New Music',
    'artists'        => $artist_terms['artists'],
]);

/* -------------------------------------------------------
 |  7) ساخت پست
 |  پست اول به صورت پیش‌نویس ساخته می‌شود و بعد از آماده شدن متاها، دسته‌ها، تصویر شاخص و
 |  فایل‌ها (بخش 14) منتشر می‌شود؛ مثل وقتی که پست در پیشخوان ذخیره می‌شود.
 * ------------------------------------------------------ */
$post_author_id = bm_resolve_post_author(
    isset($bot_post_author) ? $bot_post_author : '',
    isset($bot_auth_user) ? $bot_auth_user : ''
);

// بقیه‌ی مراحل با همین کاربر اجرا می‌شود (مثل ذخیره از پیشخوان): هوک‌هایی که current_user_can را
// بررسی می‌کنند اجرا می‌شوند و محتوا مثل کاربر مدیر بدون فیلتر kses ذخیره می‌شود
if ($post_author_id > 0 && get_current_user_id() !== $post_author_id) {
    wp_set_current_user($post_author_id);
}

$post_data = [
    'post_author'   => $post_author_id,
    'post_status'   => 'draft',
    'post_type'     => 'post',
    'post_title'    => $mytitle,
    'post_name'     => sanitize_title($post_name),
    'post_content'  => $my_post_content,
    'comment_status'=> 'open',
    'ping_status'   => 'closed',
];
$post_source_url = isset($postUrl) ? esc_url_raw((string) $postUrl) : '';
if ($post_source_url !== '') {
    $post_data['meta_input'] = ['_bm_source_url' => $post_source_url];
    $post_source_key = bm_source_identity($post_source_url);
    if ($post_source_key !== '') {
        $post_data['meta_input']['_bm_source_key'] = $post_source_key;
    }
}

$post_id = wp_insert_post($post_data, true);

if (is_wp_error($post_id) || !$post_id) {
    $msg = is_wp_error($post_id) ? $post_id->get_error_message() : 'Unknown error';
    exit('خطا در ایجاد پست: ' . esc_html($msg) . bm_result_marker('error', ['reason' => 'insert', 'message' => 'خطا در ایجاد پست: ' . $msg]));
}

// لینک خام برای گزارش/سازگاری می‌ماند؛ کلید canonical تکرارهای www، اسلاگ متفاوت و query را هم می‌گیرد.
update_post_meta($post_id, '_bm_source_url', esc_url_raw($postUrl));
update_post_meta($post_id, '_bm_source_key', bm_source_identity($postUrl));
bm_song_identity_store($post_id, $bm_song_identity_keys, $bm_isrc);
bm_song_identity_release_all(); // پست و کلیدهایش ذخیره‌اند؛ مراحل طولانی رسانه زیر قفل هویت نمی‌مانند.

/* -------------------------------------------------------
 |  8) سئو (Rank Math / Yoast) — عنوان متا = عنوان پست («دانلود آهنگ {song} از {artist}»)
 * ------------------------------------------------------ */
$wpseo_title     = $mytitle;
$wpseo_metadesc  = "دانلود آهنگ جدید {$artist} به نام {$song} با کیفیت 320 و 128، پخش آنلاین" . ($matnmusic !== '' ? ' و متن ترانه' : '');

// کلمه کانونی اصلی = همان عبارتی که کاربر جستجو می‌کند؛ کلمات بعدی (با کاما) کلمات کانونی فرعی Rank Math هستند
$focus_keywords = array_values(array_unique(array_filter([
    $mytitle,
    "{$artist} {$song}",
    ($artist_en !== $artist || $song_en !== $song) ? "{$artist_en} {$song_en}" : '',
])));


$meta_updates = [
    'rank_math_title'           => wp_strip_all_tags($wpseo_title),
    'rank_math_description'     => wp_strip_all_tags($wpseo_metadesc),
    'rank_math_focus_keyword'   => wp_strip_all_tags(implode(',', $focus_keywords)),
    'rank_math_seo_score'       => '99',
];

foreach ($meta_updates as $key => $value) {
    update_post_meta($post_id, $key, $value);
}


/* -------------------------------------------------------
 |  9) taxonomyها
 |  به پست‌ها تگ (post_tag) داده نمی‌شود: آرشیو خواننده را taxonomy هنرمند («artist»؛ قبلاً «singer»،
 |  قابل تنظیم با $bot_artist_taxonomy؛ برای هر خواننده‌ی آهنگ یک ترم)، «دانلود آهنگ» را دسته‌بندی و
 |  ژانر/حال‌وهوا/ترانه‌سرا/آهنگساز/تنظیم‌کننده را تاکسونومی‌های قالب (tara_genre, tara_mood, tara_songwriter,
 |  tara_composer, tara_arranger — bot/terms.php) پوشش می‌دهند.
 |  تگ فقط صفحه‌های آرشیو تکراری یا تک‌پستی می‌سازد که برای سئو ضرر دارد.
 * ------------------------------------------------------ */

// دسته‌بندی: ژانر religious → فقط دسته‌ی موجود با نامک madahi (اگر پیدا نشود پست ساخته نمی‌شود);
// در غیر این صورت، auto.php → $cat_music؛ ارسال دستی → $cat_music و دسته‌ی منتخب فقط اگر $cat_featured فعال باشد.
if (!isset($bot_source)) {
    // فایل ورودی قدیمی است و $bot_source را ست نکرده → از نام اسکریپت ورودی تشخیص بده
    $bot_source = bm_detect_source();
}

// آیدی دسته‌ها از config.php خوانده می‌شود؛ اگر آن‌جا تعریف نشده بود: 3 = دانلود آهنگ، 0 = دسته‌ی منتخب غیرفعال
if ($bm_source_subkind === 'madahi') {
    $post_categories = [$bm_madahi_category_id];
} else {
    $post_categories = bm_post_categories(
        $bot_source,
        isset($cat_music) ? $cat_music : 3,
        isset($cat_featured) ? $cat_featured : 0
    );
}

if (taxonomy_exists('category') && !empty($post_categories)) {
    wp_set_object_terms($post_id, $post_categories, 'category', false);

    // دسته‌ی اصلی Rank Math = دانلود آهنگ (برای لینک/بردکرامب وقتی پست دو دسته دارد)
    update_post_meta($post_id, 'rank_math_primary_category', (int) $post_categories[0]);
}

// تاکسونومی‌های اختصاصی (هنرمند: همه‌ی ترم‌ها؛ اگر ترمی ساخته نشده بود با نام ست می‌شود تا وردپرس خودش بسازد)
if ($artist_taxonomy !== '') {
    $artist_term_ids = [];
    foreach ($artist_terms['artists'] as $one_artist) {
        $artist_term_ids[] = !empty($one_artist['id']) ? (int) $one_artist['id'] : (string) $one_artist['name'];
    }
    if (!empty($artist_term_ids)) {
        wp_set_object_terms($post_id, $artist_term_ids, $artist_taxonomy, false);
    }
}
// ژانر، حال‌وهوا و عوامل → ترم‌های قالب (نام‌ها طبق $bot_mood_term_names / پیشوند $bot_*_term_prefix؛ نامک انگلیسی از لینک‌های مبدأ)
$bm_role_terms = bm_apply_role_terms($post_id, array_merge(is_array($result) ? $result : [], [
    'mood'       => $mood,
    'style'      => $style,
    'songwriter' => $songwriter,
    'composer'   => $composer,
    'regulator'  => $regulator,
]));

/* -------------------------------------------------------
 |  10) ساخت لینک فایل‌های دانلود روی هاست خودت
 * ------------------------------------------------------ */
$path_320 = '';
$path_128 = '';

if (!empty($urldlhost)) {
    $path_320 = trailingslashit($urldlhost) . "{$dl_dir}/{$mp3_file_320}";
    $path_128 = trailingslashit($urldlhost) . "{$dl_dir}/{$mp3_file_128}";
}

/* -------------------------------------------------------
 |  11) ذخیره متاهای موزیک
 * ------------------------------------------------------ */

// لینک نهایی هاست دانلود خودت ذخیره می‌شود (اگر $urldlhost خالی باشد، لینک مبدأ).
// فقط کیفیتی که مبدأ دارد متا می‌گیرد (همان قاعده‌ی پست‌ساز و اسکریپت اصلی قالب): اگر مبدأ فقط 128 دارد، music320 نوشته
// نمی‌شود تا دکمه‌ی 320 به فایلی که هیچ‌وقت ساخته نمی‌شود (404) اشاره نکند؛ در نبودِ 128، music128/online به فایل 320 وصل می‌شود.
// بعد از انتقال (بخش ۱۳) اگر یکی از دو فایل نرسیده باشد، bm_sync_music_metas() متاها را با فایل‌های واقعی هماهنگ می‌کند.
$final_music320 = $music320 !== '' ? (!empty($path_320) ? $path_320 : $music320) : '';
$final_music128 = $music128 !== '' ? (!empty($path_128) ? $path_128 : $music128) : '';

// کیفیت‌ها
if (!empty($final_music320)) {
    update_post_meta($post_id, 'music320', esc_url_raw($final_music320));
}

if (!empty($final_music128)) {
    update_post_meta($post_id, 'music128', esc_url_raw($final_music128));
    update_post_meta($post_id, 'online', esc_url_raw($final_music128));
} elseif (!empty($final_music320)) {
    update_post_meta($post_id, 'music128', esc_url_raw($final_music320));
    update_post_meta($post_id, 'online', esc_url_raw($final_music320));
}

// ویدیوها
if (!empty($video_low)) {
    update_post_meta($post_id, 'video_low', esc_url_raw($video_low));
}
if (!empty($video_med)) {
    update_post_meta($post_id, 'video_medium', esc_url_raw($video_med));
}

// اطلاعات اصلی
if (!empty($artist))     update_post_meta($post_id, 'artist', $artist);
if (!empty($song))       update_post_meta($post_id, 'song', $song);
if (!empty($artist_en))  update_post_meta($post_id, 'artist_en', $artist_en);
if (!empty($song_en))    update_post_meta($post_id, 'song_en', $song_en);
if (!empty($matnmusic))  update_post_meta($post_id, 'music_text', wp_kses_post($matnmusic));

// عوامل
if (!empty($composer))   update_post_meta($post_id, 'composer', $composer);
if (!empty($regulator))  update_post_meta($post_id, 'arranger', $regulator);
if (!empty($songwriter)) update_post_meta($post_id, 'lyricist', $songwriter);
if (!empty($mix))        update_post_meta($post_id, 'mixmaster', $mix);
if (!empty($guitar))     update_post_meta($post_id, 'guitar', $guitar);
if (!empty($publisher))  update_post_meta($post_id, 'publisher', $publisher);

// سبک و مود
if (!empty($style))      update_post_meta($post_id, 'genre', $style);
if (!empty($mood))       update_post_meta($post_id, 'mood', $mood);

// تاریخ انتشار واقعی آهنگ (JSON-LD مبدأ + «تاریخ انتشار: 1405/08/30» صفحه) → فیلد قالب + متاهای _bm_release_date / _bm_release_date_jalali
$bm_release = bm_store_release_date($post_id, (string) ($result['date'] ?? ''), (string) ($result['date_jalali'] ?? ''));

/* -------------------------------------------------------
 |  11-1) همگام‌سازی با ACF (فقط اگر افزونه فعال باشد)
 |  بعد از متاها و دسته‌ها اجرا می‌شود تا گروه‌های فیلدی که بر اساس دسته نمایش داده می‌شوند هم پیدا شوند.
 * ------------------------------------------------------ */
$acf_sync = bm_acf_sync_post_fields($post_id, isset($bot_acf_values) && is_array($bot_acf_values) ? $bot_acf_values : []);

/* -------------------------------------------------------
 |  12) ثبت تصویر شاخص
 * ------------------------------------------------------ */
$image_result = [
    'success' => false,
    'message' => 'تصویری برای ثبت وجود نداشت.',
    'id'      => 0,
];

if (!empty($imageUrl)) {
    $image_result = bm_upload_featured_image_from_url(
        $imageUrl,
        $post_id,
        $imgname,
        $mytitle,
        $alt,
        $description,
        $arrContextOptions,
        isset($bot_cover_size) ? (int) $bot_cover_size : 1080
    );
}

// ذخیره نتیجه برای بررسی‌های بعدی
update_post_meta($post_id, '_bm_featured_image_result', maybe_serialize($image_result));

/* -------------------------------------------------------
 |  13) دانلود موزیک‌ها روی هاست دانلود
 * ------------------------------------------------------ */
$download_response = null;
$download_info     = null;
$download_usable   = null;  // null = انتقالی انجام نشد؛ true = دست‌کم یک کیفیت روی هاست دانلود نشست (پست قابل انتشار است)
$download_partial  = false; // فقط یکی از دو کیفیت رسید (مثلاً لینک 320 مبدأ خراب بود) — پست با همان یکی منتشر می‌شود
$download_label    = '';    // «هر دو کیفیت» / «فقط 128» / «فقط 320»
$download_changes  = [];    // تغییر متاها بعد از انتقال ناقص (برای گزارش)

// لینک‌های مبدأ روی پست می‌ماند تا اگر انتقال ناموفق شد، bot/dl-repair.php بدون نیاز دوباره به API آن را تکرار کند
update_post_meta($post_id, '_bm_media_urls', wp_json_encode([
    'music320' => $music320,
    'music128' => $music128,
    'image'    => $imageUrl,
    'source'   => $postUrl,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

if (!empty($functions_dl_music)) {
    $download_response = bm_curl_post_form($functions_dl_music, [
        'music320'  => $music320,
        'music128'  => $music128,
        'artist_en' => $artist_en,
        'song_en'   => $song_en,
        'image'     => $imageUrl,
        'mp3_name'  => $mp3_name,
        'file_320'  => $mp3_file_320,
        'file_128'  => $mp3_file_128,
        'dir_file'  => $dl_dir, // مثال: music/m/mohsen-yeganeh
        'lyrics'    => bm_lyrics_plain($matnmusic), // متن ترانه داخل تگ ID3 فایل‌ها (hostdl/music.php)
    ], 300, $dl_userpwd);
    $download_info = bm_dl_response_info($download_response);

    // برای بررسی لاگ
    update_post_meta($post_id, '_bm_download_response', maybe_serialize($download_response));

    // نتیجه به تفکیک کیفیت (music.php نسخه‌ی ۲): اگر فقط یکی از دو فایل رسید، همان کافی است — لینک کیفیت نرسیده از پست
    // برداشته می‌شود و پست با کیفیت موجود منتشر می‌شود (به‌جای این‌که به‌خاطر یک لینک خراب در مبدأ پیش‌نویس بماند).
    $download_usable = (bool) $download_info['ok'];
    $download_landed = bm_dl_landed($download_info);
    if (is_array($download_landed) && !empty($urldlhost) && !$download_info['ok']) {
        $download_have = ['320' => $download_landed['320'] === true, '128' => $download_landed['128'] === true];
        if ($download_have['320'] || $download_have['128']) {
            $download_sync    = bm_sync_music_metas($post_id, $download_have, ['320' => $path_320, '128' => $path_128]);
            $download_usable  = $download_sync['usable'];
            $download_partial = $download_sync['usable'];
            $download_label   = $download_sync['label'];
            $download_changes = $download_sync['changes'];
        }
    }

    if ($download_info['ok']) {
        bm_set_download_state($post_id, 'ok');
    } elseif ($download_partial) {
        bm_set_download_state($post_id, 'partial', $download_label . ' — ' . $download_info['summary']);
    } else {
        bm_set_download_state($post_id, 'failed');
    }
}

/* -------------------------------------------------------
 |  14) انتشار پست
 |  تا این‌جا پست پیش‌نویس بود؛ حالا که همه چیز آماده است منتشر می‌شود. این همان اتفاقی است که با
 |  زدن «به‌روزرسانی» در پیشخوان می‌افتد: هوک‌های save_post / publish_post قالب و افزونه‌ها
 |  (کش، پلیر صفحه‌ی اصلی، ارسال تلگرام، نقشه‌ی سایت و ...) پست را کامل می‌بینند.
 |  اگر هیچ فایلی به هاست دانلود نرسیده باشد و $bot_publish_without_files خاموش باشد، پست پیش‌نویس می‌ماند
 |  (لینک دانلود خراب منتشر نمی‌شود)؛ با bot/dl-repair.php انتقال تکرار و پست منتشر می‌شود.
 |  اگر دست‌کم یکی از دو کیفیت رسیده باشد، پست با همان منتشر می‌شود (متاها در بخش ۱۳ هماهنگ شده‌اند).
 * ------------------------------------------------------ */
$post_published = false;
$publish_error  = '';

if (is_array($download_info) && !$download_usable && empty($bot_publish_without_files)) {
    $publish_error = 'هیچ فایلی به هاست دانلود منتقل نشد؛ پست پیش‌نویس ماند (بعد از رفع مشکل از bot/dl-repair.php دوباره بفرستید)';
} else {
    $publish_result = wp_update_post([
        'ID'          => $post_id,
        'post_status' => 'publish',
    ], true);

    $post_published = !is_wp_error($publish_result) && (int) $publish_result > 0;
    $publish_error  = is_wp_error($publish_result) ? $publish_result->get_error_message() : '';
}

/* -------------------------------------------------------
 |  15) خروجی نهایی
 * ------------------------------------------------------ */
echo '<div style="direction:rtl;text-align:right;background:#fff;border:1px solid #ddd;padding:15px;margin:15px 0;font-family:tahoma;font-size:13px;line-height:2">';
echo '<strong>پست با موفقیت ساخته شد.</strong><br>';
echo 'ID پست: ' . intval($post_id) . '<br>';
echo 'عنوان: ' . esc_html($mytitle) . '<br>';
if ($bm_same_title_note !== '') {
    echo 'عنوان تکراری: ' . esc_html($bm_same_title_note) . '<br>';
}
if ($bm_artist_note !== '') {
    echo 'املای هنرمند: ' . esc_html($bm_artist_note) . '<br>';
}
echo 'تصویر شاخص: ' . esc_html($image_result['message']) . '<br>';
$author_user = get_userdata($post_author_id);
echo 'نویسنده: ' . esc_html($author_user ? $author_user->display_name . ' (' . $author_user->user_login . ' — ID ' . $post_author_id . ')' : 'ID ' . $post_author_id) . '<br>';
echo 'وضعیت انتشار: ' . ($post_published ? 'منتشر شد' : 'پیش‌نویس ماند — ' . esc_html($publish_error)) . '<br>';
if (is_array($acf_sync)) {
    $acf_filled = [];
    foreach ($acf_sync['filled'] as $acf_name => $acf_value) {
        $acf_filled[] = $acf_name . '=' . (is_scalar($acf_value) ? (string) $acf_value : wp_json_encode($acf_value, JSON_UNESCAPED_UNICODE));
    }
    echo 'ACF: ' . count($acf_sync['referenced']) . ' فیلد مرجع‌گذاری شد، ' . count($acf_sync['filled']) . ' فیلد مثل فرم ویرایش ذخیره شد'
        . (!empty($acf_filled) ? ' (' . esc_html(implode(', ', $acf_filled)) . ')' : '') . '<br>';
}
echo 'دسته‌بندی‌ها: ' . esc_html(implode(', ', $post_categories)) . ' (' . ($bot_source === 'manual' ? 'ارسال دستی' : 'ارسال خودکار') . ')<br>';
if ($artist_taxonomy === '') {
    echo 'هنرمند: ثبت نشد — taxonomy هنرمند (artist/singer) در سایت پیدا نشد<br>';
} else {
    $artist_report = [];
    foreach ($artist_terms['artists'] as $one_artist) {
        $artist_report[] = $one_artist['name'] . (!empty($one_artist['id']) ? ' (ترم ' . intval($one_artist['id']) . ')' : ' (ترم ساخته نشد)');
    }
    echo 'هنرمند: ' . esc_html(implode('، ', $artist_report)) . ' — taxonomy ' . esc_html($artist_taxonomy)
        . (count($artist_report) > 1 ? '، ' . count($artist_report) . ' هنرمند جدا' : '') . '<br>';
}

echo 'تاریخ انتشار: ' . esc_html(bm_release_date_summary($bm_release)) . '<br>';
echo 'ژانر/حال‌وهوا/عوامل: ' . (!empty($bm_role_terms) ? esc_html(bm_role_terms_summary($bm_role_terms)) : 'در مبدأ نبود') . '<br>';

if (is_array($download_info)) {
    echo 'پوشه هاست دانلود: ' . esc_html($dl_dir) . '<br>';
    if ($download_info['ok']) {
        echo 'دانلود موزیک: انجام شد' . ($download_info['summary'] !== '' ? ' — ' . esc_html($download_info['summary']) : '') . '<br>';
    } elseif ($download_partial) {
        echo 'دانلود موزیک: ناقص — ' . esc_html($download_label) . ' روی هاست دانلود نشست و پست با همان منتشر شد — ' . esc_html($download_info['summary']) . '<br>';
        foreach ($download_changes as $download_change) {
            echo '&nbsp;&nbsp;— ' . esc_html($download_change) . '<br>';
        }
    } else {
        echo 'دانلود موزیک: ناموفق<br>';
        echo 'خطای دانلود موزیک: ' . esc_html($download_info['summary']) . '<br>';
    }
}

echo '</div>';
echo bm_result_marker('ok', [
    'post_id'   => (int) $post_id,
    'link'      => get_permalink($post_id),
    'title'     => $mytitle,
    'published' => $post_published,
    'download'  => is_array($download_info) ? (bool) $download_usable : null,
    'download_error' => is_array($download_info) && !$download_usable ? $download_info['summary'] : '',
    'download_note'  => $download_partial ? 'انتقال ناقص: ' . $download_label . ' روی هاست دانلود نشست و پست با همان منتشر شد — ' . $download_info['summary'] : '',
    'note'      => trim($bm_same_title_note . ($bm_artist_note !== '' ? ($bm_same_title_note !== '' ? '؛ ' : '') . $bm_artist_note : '')),
    'release_date' => $bm_release['gregorian'],
    'terms'     => !empty($bm_role_terms) ? bm_role_terms_summary($bm_role_terms) : '',
]);