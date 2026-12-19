<?php
/**
 * فول آرشیو — واسط JSON (همه‌ی کارها از صفحه‌ی index.php با جاوااسکریپت صدا زده می‌شوند)
 *
 * نام عملیات در پارامتر «bmfa» می‌آید (?bmfa=stats) — نه «action»: روی بعضی هاست‌ها پارامتری به نام action خالی به PHP می‌رسد
 * (فایروال/قانون بازنویسی هاست). پارامترها از چند جا خوانده می‌شوند: بدنه‌ی JSON درخواست (روش صفحه: POST با Content-Type: application/json)،
 * بعد $_POST / $_GET، بعد بدنه‌ی فرم و خودِ رشته‌ی پرس‌وجو (QUERY_STRING / REQUEST_URI). نام عملیات به همه‌ی این راه‌ها به علاوه‌ی هدر X-BMFA-Action،
 * کلیدِ بی‌مقدار (?bmfa_stats یا ?stats) و PATH_INFO (index.php/stats) پذیرفته می‌شود؛ اولین راهی که نام شناخته‌شده‌ای داشته باشد برنده است
 * (مقدار خراب/بی‌معنی در یک راه، راه‌های بعدی را از کار نمی‌اندازد). «action» هنوز به عنوان نام قدیمی قبول است.
 * index.php هم هر درخواستی که bmfa داشته باشد را به همین فایل می‌سپارد (full-archive/index.php?bmfa=stats) — صفحه از همین مسیر استفاده می‌کند.
 * اگر نام عملیات شناخته نشود، پاسخ خطا «lines» دارد: گزارش این‌که درخواست چگونه به PHP رسیده و نسخه‌ی فایل‌های فول آرشیو روی هاست.
 *
 * عملیات (GET یا POST):
 *   stats                      آمار فهرست محلی + وضعیت نقشه‌ها
 *   plan     [force=1]         (POST) فهرست فایل‌های نقشه‌ی سایت مبدأ که باید خوانده شوند (فقط تازه/تغییرکرده؛ force = همه)
 *   step     url,lastmod,group (POST) خواندن یک فایل نقشه و ثبت ردیف‌هایش
 *   finish                     (POST) بعد از آخرین step: تطبیق دوباره‌ی هنرمندان و شمارش
 *   list     kind,status,artist,q,page,per,sort,id    فهرست صفحه‌بندی‌شده
 *   ids      همان فیلترها (+limit)                    شناسه‌های قابل ارسال فیلتر جاری (برای ارسال دسته‌ای)
 *   artists  q                 جست‌وجوی هنرمند
 *   enrich   slug              (POST) خواندن فهرست‌های هنرمند در سایت مبدأ → نام فارسی و نوع قطعی ردیف‌های او
 *   madahi_step page            (POST) خواندن یک صفحه از /genre/religious و ثبت ردیف‌ها با نوع Madahi (بدون ارسال پست)
 *   probe    id                (POST) خواندن صفحه‌ی یک آیتم → نوع واقعی، نام فارسی، کاور (بدون ارسال)
 *   send     id,same_title     (POST) ارسال یک آیتم (تک‌آهنگ → ربات، بقیه → پست‌ساز)؛ نتیجه روی ردیف می‌نشیند
 *   job_start ids[]             (POST) ساخت صف پایدار (تا ۲۰۰۰ آیتم) و شروع worker مستقل از مرورگر
 *   jobs / job_status           (POST) فهرست صف‌ها / پیشرفت یک صف؛ status worker قطع‌شده را بازیابی می‌کند
 *   job_queue                  (POST) فهرست صفحه‌بندی‌شده‌ی آهنگ‌های منتظر/در حال پردازش یک صف
 *   job_pause / job_resume      (POST) توقف امن بعد از آیتم جاری / ادامه یا تلاش دوباره‌ی خطاها
 *   job_item_skip              (POST) کنار گذاشتن امن یک آهنگِ منتظر (بدون حذف پست یا ردیف آرشیو)
 *   job_worker job_id,token     (POST داخلی) پردازش یک checkpoint از صف؛ احراز Basic Auth + token صف
 *   reset    confirm=1         (POST) پاک کردن فهرست محلی
 *   diag                       عیب‌یابی اتصال سرور به سایت مبدأ (نسخه‌ها، جدول‌ها، نتیجه‌ی خواندن نقشه با همه‌ی راه‌ها، یک صفحه‌ی HTML برای مقایسه)
 *   env                        گزارش محیط درخواست (بدون وردپرس): چه چیزی به PHP رسیده، نسخه‌ی فایل‌ها — index.php?bmfa=env یا index.php?env
 *
 * خروجی همیشه JSON با کد 200 (وضعیت در خود پاسخ: ok / error …)؛ همان ورود پنل ربات (HTTP Basic)
 */

// شماره‌ی نسخه‌ی این فایل (index.php آن را از متن فایل می‌خواند؛ باید با bmfa_version() در fullarchive.php یکی باشد)
define('BMFA_API_VERSION', 9);
// وصله‌ی ۱: کنترل مبدأ برای درخواست‌های نوشتنی؛ job_worker با Basic Auth و token صف محافظت می‌شود
define('BMFA_API_PATCH', 1);

/**
 * مسیرها — یک بار محاسبه و در static نگه داشته می‌شوند. چرا نه متغیر سراسری؟ بعد از require وردپرس، هر افزونه/قالب می‌تواند متغیرهای سراسری
 * این فایل را بازنویسی کند (روی هاست کاربر یکی از آن‌ها $action را هنگام بارگذاری خالی می‌کرد و همه‌ی درخواست‌ها «عملیات ناشناخته» می‌شدند).
 */
function bmfa_boot() {
    static $boot = null;
    if ($boot === null) {
        $root    = dirname(__DIR__, 2);
        $docroot = rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), '/\\');
        $bot     = is_file($root . '/bot/auth.php') ? $root . '/bot' : $docroot . '/bot';
        $postsaz_candidates = [$root . '/postsaz'];
        if ($docroot !== '') {
            $postsaz_candidates[] = $docroot . '/postsaz';
        }
        $postsaz_candidates = array_values(array_unique($postsaz_candidates));
        $postsaz = $postsaz_candidates[0];
        $has_postsaz = false;
        foreach ($postsaz_candidates as $candidate) {
            if (is_file($candidate . '/engine.php') && is_file($candidate . '/config.php') && is_file($bot . '/media.php')) {
                $postsaz = $candidate;
                $has_postsaz = true;
                break;
            }
        }
        $boot    = [
            'root'        => $root,
            'bot'         => $bot,
            'wp_load'     => is_file($root . '/wp-load.php') ? $root . '/wp-load.php' : $docroot . '/wp-load.php',
            'postsaz'     => $postsaz,
            'has_postsaz' => $has_postsaz,
        ];
    }
    return $boot;
}

$bm_bot_dir = bmfa_boot()['bot'];
if (!is_file($bm_bot_dir . '/auth.php')) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    exit(json_encode(['status' => 'error', 'reason' => 'setup', 'message' => 'auth.php not found: the full-archive folder must be deployed next to the bot folder.']));
}
require_once $bm_bot_dir . '/config.php';
require_once $bm_bot_dir . '/auth.php';
bm_require_auth();

set_time_limit(0);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function bmfa_json(array $data) {
    $stray = '';
    while (ob_get_level() > 0) {
        $stray .= (string) ob_get_clean();
    }
    $stray = trim($stray);
    if ($stray !== '' && (!isset($data['status']) || $data['status'] === 'error')) {
        $data['stray'] = mb_substr(preg_replace('/\s+/u', ' ', strip_tags($stray)), 0, 300); // خطای PHP چاپ‌شده، برای عیب‌یابی
    }
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function bmfa_fail($reason, $message, array $extra = []) {
    bmfa_json(array_merge(['status' => 'error', 'reason' => $reason, 'message' => $message], $extra));
}

/** بدنه‌ی خام درخواست (فقط یک بار خوانده می‌شود) */
function bmfa_raw_input() {
    static $input = null;
    if ($input === null) {
        $input = (string) @file_get_contents('php://input');
    }
    return $input;
}

function bmfa_content_type() {
    return (string) ($_SERVER['CONTENT_TYPE'] ?? ($_SERVER['HTTP_CONTENT_TYPE'] ?? ''));
}

/** بدنه‌ی JSON درخواست (روش صفحه) — [] اگر JSON نبود؛ اگر بدنه با { شروع شود حتی بدون Content-Type درست هم JSON خوانده می‌شود */
function bmfa_body() {
    static $body = null;
    if ($body === null) {
        $body = [];
        $raw  = bmfa_raw_input();
        if ($raw !== '' && (stripos(bmfa_content_type(), 'application/json') !== false || substr(ltrim($raw), 0, 1) === '{')) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $body = $decoded;
            }
        }
    }
    return $body;
}

/** بدنه‌ی فرم (application/x-www-form-urlencoded) که خودمان می‌خوانیم — برای وقتی $_POST خالی/خراب رسیده باشد */
function bmfa_form() {
    static $form = null;
    if ($form === null) {
        $form = [];
        $raw  = bmfa_raw_input();
        $type = bmfa_content_type();
        if ($raw !== '' && !bmfa_body() && substr(ltrim($raw), 0, 1) !== '{' && ($type === '' || stripos($type, 'application/x-www-form-urlencoded') !== false)) {
            parse_str($raw, $form);
        }
    }
    return $form;
}

/** رشته‌های پرس‌وجو از هر جایی که وب‌سرور گذاشته باشد (QUERY_STRING، REDIRECT_QUERY_STRING، خودِ REQUEST_URI) — [منبع => پارامترهای پارس‌شده] */
function bmfa_query_params() {
    static $all = null;
    if ($all === null) {
        $all     = [];
        $strings = [];
        foreach (['QUERY_STRING', 'REDIRECT_QUERY_STRING'] as $key) {
            if (isset($_SERVER[$key]) && (string) $_SERVER[$key] !== '') {
                $strings[$key] = (string) $_SERVER[$key];
            }
        }
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $pos = strpos($uri, '?');
        if ($pos !== false && $pos < strlen($uri) - 1) {
            $strings['REQUEST_URI'] = substr($uri, $pos + 1);
        }
        foreach ($strings as $source => $qs) {
            $parsed = [];
            parse_str($qs, $parsed);
            $all[$source] = $parsed;
        }
    }
    return $all;
}

/** یک مقدار اسکالر → رشته (bool هم '1'/'' می‌شود) */
function bmfa_scalar($value, $default) {
    if (is_array($value) || is_object($value) || $value === null) {
        return $default;
    }
    return is_bool($value) ? ($value ? '1' : '') : (string) $value;
}

/** یک پارامتر: بدنه‌ی JSON → $_POST → $_GET → بدنه‌ی فرم → رشته‌ی پرس‌وجو (خام) → پیش‌فرض */
function bmfa_in($key, $default = '') {
    $body = bmfa_body();
    if (array_key_exists($key, $body)) {
        return bmfa_scalar($body[$key], $default);
    }
    if (isset($_POST[$key])) {
        return bmfa_scalar($_POST[$key], $default);
    }
    if (isset($_GET[$key])) {
        return bmfa_scalar($_GET[$key], $default);
    }
    // پشتیبان: اگر هاست/افزونه‌ای $_GET یا $_POST را خالی کرده باشد، بدنه‌ی فرم و خودِ رشته‌ی پرس‌وجو خوانده می‌شود
    $form = bmfa_form();
    if (isset($form[$key]) && !is_array($form[$key])) {
        return (string) $form[$key];
    }
    foreach (bmfa_query_params() as $parsed) {
        if (isset($parsed[$key]) && !is_array($parsed[$key])) {
            return (string) $parsed[$key];
        }
    }
    return $default;
}

/** مقدار آرایه‌ای، فقط از بدنه‌ی JSON/فرم معتبر — برای شناسه‌های صف */
function bmfa_array_in($key) {
    $body = bmfa_body();
    if (array_key_exists($key, $body)) {
        return is_array($body[$key]) ? $body[$key] : [];
    }
    if (isset($_POST[$key]) && is_array($_POST[$key])) {
        return $_POST[$key];
    }
    $form = bmfa_form();
    return isset($form[$key]) && is_array($form[$key]) ? $form[$key] : [];
}

/** همه‌ی عملیات‌های شناخته‌شده */
function bmfa_actions() {
    return ['stats', 'plan', 'step', 'finish', 'list', 'ids', 'artists', 'enrich', 'madahi_step', 'probe', 'send', 'jobs', 'job_start', 'job_status', 'job_queue', 'job_pause', 'job_resume', 'job_item_skip', 'job_worker', 'reset', 'diag', 'env'];
}

/** نام عملیات را فقط با حروف کوچک لاتین و _ نگه می‌دارد (عمداً بدون PCRE، تا اگر preg روی هاست خراب بود این‌جا نشکند) */
function bmfa_clean_name($value) {
    $value = strtolower(trim((string) $value));
    $out   = '';
    for ($i = 0, $n = strlen($value); $i < $n; $i++) {
        $c = $value[$i];
        if (($c >= 'a' && $c <= 'z') || $c === '_') {
            $out .= $c;
        }
    }
    return $out;
}

/**
 * همه‌ی جاهایی که نام عملیات ممکن است آمده باشد، به ترتیب اولویت: [منبع => مقدار خام]
 * بدنه‌ی JSON (bmfa/action) → هدر X-BMFA-Action → $_POST → $_GET → رشته‌ی پرس‌وجو (QUERY_STRING / REDIRECT_QUERY_STRING / REQUEST_URI)
 * → بدنه‌ی فرم → کلیدِ بی‌مقدار (?bmfa_stats یا ?stats؛ برای هاستی که «مقدار» پارامتر را خراب می‌کند) → PATH_INFO (index.php/stats)
 */
function bmfa_action_candidates() {
    $found = [];
    $body  = bmfa_body();
    foreach (['bmfa', 'action'] as $key) {
        if (array_key_exists($key, $body)) {
            $found['json.' . $key] = bmfa_scalar($body[$key], '');
        }
    }
    foreach (['HTTP_X_BMFA_ACTION' => 'header', 'REDIRECT_HTTP_X_BMFA_ACTION' => 'header.redirect'] as $key => $label) {
        if (isset($_SERVER[$key])) {
            $found[$label] = (string) $_SERVER[$key];
        }
    }
    foreach (['bmfa', 'action'] as $key) {
        if (isset($_POST[$key])) {
            $found['post.' . $key] = bmfa_scalar($_POST[$key], '');
        }
    }
    foreach (['bmfa', 'action'] as $key) {
        if (isset($_GET[$key])) {
            $found['get.' . $key] = bmfa_scalar($_GET[$key], '');
        }
    }
    $sets = ['get' => $_GET] + bmfa_query_params(); // هم $_GET و هم رشته‌های خام، برای کلیدهای بی‌مقدار
    foreach (bmfa_query_params() as $source => $parsed) {
        foreach (['bmfa', 'action'] as $key) {
            if (isset($parsed[$key]) && !is_array($parsed[$key])) {
                $found[$source . '.' . $key] = (string) $parsed[$key];
            }
        }
    }
    $form = bmfa_form();
    foreach (['bmfa', 'action'] as $key) {
        if (isset($form[$key]) && !is_array($form[$key])) {
            $found['form.' . $key] = (string) $form[$key];
        }
    }
    foreach ($sets as $source => $params) {
        if (!is_array($params)) {
            continue;
        }
        foreach ($params as $key => $value) {
            $key = (string) $key;
            if (strpos($key, 'bmfa_') === 0 && strlen($key) > 5) {
                $found[$source . '.key'] = substr($key, 5);
                break;
            }
            if ($value === '' && in_array($key, bmfa_actions(), true)) {
                $found[$source . '.key'] = $key;
                break;
            }
        }
    }
    foreach (['PATH_INFO', 'ORIG_PATH_INFO'] as $key) {
        $info = trim((string) ($_SERVER[$key] ?? ''), '/');
        if ($info !== '') {
            $found['path'] = $info;
            break;
        }
    }
    return $found;
}

/**
 * نام عملیات + این‌که از کدام راه رسید: اولین راهی که نام شناخته‌شده‌ای در آن باشد برنده است؛ مقدارهای خراب (بی‌معنی) کنار گذاشته
 * و در «odd» گزارش می‌شوند. اگر هیچ راهی نام شناخته‌شده نداشت: مقدار خراب (پاک‌شده) برمی‌گردد تا خطای «ناشناخته» با گزارش داده شود؛
 * اگر اصلاً نامی نیامده بود، پیش‌فرض stats.
 */
function bmfa_resolve_action() {
    static $res = null;
    if ($res !== null) {
        return $res;
    }
    $res = ['action' => '', 'source' => '', 'candidates' => bmfa_action_candidates(), 'odd' => []];
    foreach ($res['candidates'] as $source => $raw) {
        $clean = bmfa_clean_name($raw);
        if ($clean !== '' && in_array($clean, bmfa_actions(), true)) {
            if ($res['action'] === '') {
                $res['action'] = $clean;
                $res['source'] = $source;
            }
        } elseif (trim((string) $raw) !== '') {
            $res['odd'][$source] = (string) $raw;
        }
    }
    if ($res['action'] === '') {
        if ($res['odd']) {
            $res['action'] = bmfa_clean_name(reset($res['odd']));
            $res['source'] = (string) key($res['odd']);
        } else {
            $res['action'] = 'stats';
            $res['source'] = 'default';
        }
    }
    return $res;
}

/** نمایش امن یک مقدار برای گزارش: بایت‌های غیرچاپی/غیرلاتین به صورت \xHH (تا نویسه‌های نامرئی هم دیده شوند) */
function bmfa_show($value, $max = 60) {
    $value = (string) $value;
    $cut   = strlen($value) > $max;
    $value = substr($value, 0, $max);
    $out   = '';
    for ($i = 0, $n = strlen($value); $i < $n; $i++) {
        $o = ord($value[$i]);
        $out .= ($o >= 0x20 && $o < 0x7f && $value[$i] !== '\\') ? $value[$i] : sprintf('\\x%02x', $o);
    }
    return '"' . $out . ($cut ? '…' : '') . '"';
}

function bmfa_show_map($params, $max = 10) {
    if (!is_array($params) || !$params) {
        return 'خالی';
    }
    $parts = [];
    foreach ($params as $key => $value) {
        if (count($parts) >= $max) {
            $parts[] = '… (' . count($params) . ' کلید)';
            break;
        }
        $parts[] = $key . ' = ' . (is_array($value) ? '[آرایه]' : bmfa_show($value));
    }
    return implode(' · ', $parts);
}

function bmfa_ini($key) {
    $value = ini_get($key);
    if ($value === false) {
        return '-';
    }
    return (string) $value === '' ? '(خالی)' : (string) $value;
}

/** شماره‌ی نسخه از متن یک فایل: اولین عدد بعد از نشانه (بدون PCRE)؛ 0 = نشانه پیدا نشد */
function bmfa_marker_version($src, $needle) {
    $pos = strpos($src, $needle);
    if ($pos === false) {
        return 0;
    }
    $tail = substr($src, $pos + strlen($needle), 80);
    $num  = '';
    for ($i = 0, $n = strlen($tail); $i < $n; $i++) {
        $c = $tail[$i];
        if ($c >= '0' && $c <= '9') {
            $num .= $c;
        } elseif ($num !== '') {
            break;
        }
    }
    return (int) $num;
}

/** وضعیت فایل‌های فول آرشیو روی هاست (اندازه، زمان تغییر، نسخه‌ی داخل متن) — تا «کدام فایل جایگزین نشده» معلوم شود */
function bmfa_file_lines() {
    $base  = dirname(__DIR__);
    $files = [
        'index.php'            => [$base . '/index.php', '$bmfa_expect'],
        'core/api.php'         => [__FILE__, "define('BMFA_API_VERSION'"],
        'core/fullarchive.php' => [__DIR__ . '/fullarchive.php', 'function bmfa_version()'],
        'core/jobs.php'        => [__DIR__ . '/jobs.php', 'function bmfa_jobs_version()'],
        'assets/app.js'        => [$base . '/assets/app.js', 'BMFA_APP_VERSION'],
    ];
    $lines = [];
    foreach ($files as $label => $info) {
        list($path, $needle) = $info;
        if (!is_file($path)) {
            $lines[] = ['label' => $label, 'text' => 'پیدا نشد!', 'state' => 'error'];
            continue;
        }
        $src   = (string) @file_get_contents($path);
        $ver   = $src === '' ? -1 : bmfa_marker_version($src, $needle);
        $patch = $src === '' ? 0 : bmfa_marker_version($src, "define('BMFA_API_PATCH'"); // فقط core/api.php دارد
        $text  = number_format(filesize($path)) . ' بایت · تغییر: ' . date('Y-m-d H:i', (int) filemtime($path)) . ' · ';
        if ($ver < 0) {
            $text .= 'خواندنی نبود';
            $state = 'warn';
        } elseif ($ver === 0) {
            $text .= 'نسخه‌ی قدیمی (بدون شماره)';
            $state = 'error';
        } else {
            $text .= 'نسخه ' . $ver . ($patch > 0 ? '.' . $patch : '') . ($ver < BMFA_API_VERSION ? ' — قدیمی، لازم: ' . BMFA_API_VERSION : ' ✓');
            $state = $ver < BMFA_API_VERSION ? 'error' : 'ok';
        }
        $lines[] = ['label' => $label, 'text' => $text, 'state' => $state];
    }
    return $lines;
}

/** قالب و افزونه‌های فعال وردپرس (فقط بعد از بارگذاری وردپرس؛ برای پیدا کردن افزونه‌ای که متغیرهای سراسری را عوض می‌کند) */
function bmfa_wp_line() {
    if (!function_exists('get_option')) {
        return ['label' => 'وردپرس', 'text' => 'بارگذاری نشده', 'state' => 'warn'];
    }
    $theme = function_exists('wp_get_theme') ? wp_get_theme() : null;
    $names = [];
    foreach ((array) get_option('active_plugins', []) as $plugin) {
        $plugin  = (string) $plugin;
        $names[] = strpos($plugin, '/') !== false ? dirname($plugin) : basename($plugin, '.php');
    }
    $mu = [];
    if (defined('WPMU_PLUGIN_DIR') && is_dir(WPMU_PLUGIN_DIR)) {
        foreach ((array) @glob(WPMU_PLUGIN_DIR . '/*.php') as $file) {
            $mu[] = basename((string) $file, '.php');
        }
    }
    return ['label' => 'وردپرس', 'text' => (function_exists('get_bloginfo') ? get_bloginfo('version') : '?') . ' · قالب: ' . ($theme ? $theme->get('Name') . ' ' . $theme->get('Version') : '?') . ' · افزونه‌های فعال (' . count($names) . '): ' . ($names ? implode('، ', array_slice($names, 0, 25)) . (count($names) > 25 ? ' …' : '') : 'هیچ') . ($mu ? ' · mu-plugins: ' . implode('، ', $mu) : ''), 'state' => 'info'];
}

/** گزارش این‌که درخواست چگونه به PHP رسیده (برای وقتی نام عملیات نمی‌رسد) — خطوط به سبک عیب‌یابی */
function bmfa_env_lines() {
    $res   = bmfa_resolve_action();
    $lines = [];
    $self  = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
    $lines[] = ['label' => 'درخواست', 'text' => strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '?')) . ' ' . bmfa_show($_SERVER['REQUEST_URI'] ?? '', 160) . ' → ' . ($self !== '' ? $self : '?') . (defined('BMFA_VIA_INDEX') ? ' (از index.php به core/api.php سپرده شد)' : ''), 'state' => 'info'];
    $qs = [];
    foreach (['QUERY_STRING', 'REDIRECT_QUERY_STRING'] as $key) {
        if (isset($_SERVER[$key])) {
            $qs[] = $key . ' = ' . bmfa_show($_SERVER[$key], 160);
        }
    }
    $lines[] = ['label' => 'رشته‌ی پرس‌وجو', 'text' => $qs ? implode(' · ', $qs) : 'QUERY_STRING در $_SERVER نیست', 'state' => 'info'];
    $lines[] = ['label' => '$_GET', 'text' => bmfa_show_map($_GET), 'state' => 'info'];
    $lines[] = ['label' => '$_POST', 'text' => bmfa_show_map($_POST), 'state' => 'info'];
    $raw = bmfa_raw_input();
    $lines[] = ['label' => 'بدنه', 'text' => 'Content-Type: ' . (bmfa_content_type() !== '' ? bmfa_show(bmfa_content_type(), 80) : 'ندارد') . ' · ' . strlen($raw) . ' بایت' . ($raw !== '' ? ' · ' . bmfa_show($raw, 160) : '') . ' · JSON: ' . (bmfa_body() ? implode(',', array_keys(bmfa_body())) : 'نه'), 'state' => 'info'];
    $header = $_SERVER['HTTP_X_BMFA_ACTION'] ?? ($_SERVER['REDIRECT_HTTP_X_BMFA_ACTION'] ?? null);
    $lines[] = ['label' => 'هدر X-BMFA-Action', 'text' => $header === null ? 'نرسید' : bmfa_show($header), 'state' => 'info'];
    $cand = [];
    foreach ($res['candidates'] as $source => $value) {
        $cand[] = $source . ' = ' . bmfa_show($value);
    }
    $known = in_array($res['action'], bmfa_actions(), true);
    $lines[] = ['label' => 'نام عملیات', 'text' => ($cand ? implode(' · ', $cand) : 'در هیچ‌کدام از راه‌ها نیامده') . ' ⇒ «' . $res['action'] . '» از ' . $res['source'] . ($res['odd'] ? ' — مقدارهای بی‌معنی: ' . implode('، ', array_keys($res['odd'])) : ''), 'state' => $known ? ($res['odd'] ? 'warn' : 'ok') : 'error'];
    $lines[] = ['label' => 'PHP', 'text' => PHP_VERSION . ' (' . PHP_SAPI . ') · ' . bmfa_show($_SERVER['SERVER_SOFTWARE'] ?? '?', 60) . ' · filter.default=' . bmfa_ini('filter.default') . ' · auto_prepend_file=' . bmfa_ini('auto_prepend_file') . ' · variables_order=' . bmfa_ini('variables_order') . ' · request_order=' . bmfa_ini('request_order') . ' · opcache.enable=' . bmfa_ini('opcache.enable') . ' · opcache.validate_timestamps=' . bmfa_ini('opcache.validate_timestamps') . ' · opcache.revalidate_freq=' . bmfa_ini('opcache.revalidate_freq'), 'state' => 'info'];
    $pcre = function_exists('preg_replace') && @preg_replace('/[^a-z_]/', '', 'st-ats!') === 'stats';
    $lines[] = ['label' => 'PCRE', 'text' => $pcre ? 'سالم' : 'preg_replace درست کار نمی‌کند' . (function_exists('preg_last_error') ? ' (کد ' . preg_last_error() . ')' : ''), 'state' => $pcre ? 'ok' : 'error'];
    foreach (bmfa_file_lines() as $line) {
        $lines[] = $line;
    }
    return $lines;
}

$bmfa_res = bmfa_resolve_action();
$action   = $bmfa_res['action'];
$is_post  = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
$writes   = ['plan', 'step', 'finish', 'enrich', 'madahi_step', 'probe', 'send', 'jobs', 'job_start', 'job_status', 'job_pause', 'job_resume', 'job_item_skip', 'job_worker', 'reset'];

/** Browser write requests are checked against the complete origin tuple (scheme, host, port). */
function bmfa_origin_key_from_url($url, $allow_path = false) {
    $parts = @parse_url(trim((string) $url));
    if (!is_array($parts) || empty($parts['host']) || empty($parts['scheme'])
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
        return '';
    }
    $scheme = strtolower((string) $parts['scheme']);
    if (!in_array($scheme, ['http', 'https'], true)) {
        return '';
    }
    $path = isset($parts['path']) ? (string) $parts['path'] : '';
    if (!$allow_path && (($path !== '' && $path !== '/') || isset($parts['query']))) {
        return '';
    }
    $host = strtolower((string) $parts['host']);
    if ($host === '' || preg_match('/[\\x00-\\x20]/', $host)) {
        return '';
    }
    $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
    if ($port < 1 || $port > 65535) {
        return '';
    }
    return $scheme . '|' . $host . '|' . $port;
}

function bmfa_request_origin_key() {
    $host_header = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if ($host_header === '' || strpos($host_header, ',') !== false) {
        return '';
    }
    $scheme = '';
    if (!empty($_SERVER['HTTPS']) && !in_array(strtolower((string) $_SERVER['HTTPS']), ['off', '0'], true)) {
        $scheme = 'https';
    } else {
        // Reverse proxies should overwrite X-Forwarded-Proto with one trusted scheme value.
        $forwarded = strtolower(trim((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')));
        if (in_array($forwarded, ['http', 'https'], true)) {
            $scheme = $forwarded;
        }
    }
    if ($scheme === '') {
        $request_scheme = strtolower(trim((string) ($_SERVER['REQUEST_SCHEME'] ?? '')));
        if (in_array($request_scheme, ['http', 'https'], true)) {
            $scheme = $request_scheme;
        }
    }
    if ($scheme === '') {
        $scheme = (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443 ? 'https' : 'http';
    }
    return bmfa_origin_key_from_url($scheme . '://' . $host_header, false);
}

function bmfa_write_request_is_same_origin($action) {
    $request_origin = bmfa_request_origin_key();
    if ($request_origin === '') {
        return false;
    }
    if (!empty($_SERVER['HTTP_ORIGIN'])) {
        $origin = bmfa_origin_key_from_url((string) $_SERVER['HTTP_ORIGIN'], false);
        return $origin !== '' && hash_equals($request_origin, $origin);
    }
    if (!empty($_SERVER['HTTP_REFERER'])) {
        $referer = bmfa_origin_key_from_url((string) $_SERVER['HTTP_REFERER'], true);
        return $referer !== '' && hash_equals($request_origin, $referer);
    }
    // Legacy/browser fallback: JSON plus a non-simple action header cannot be submitted by a plain cross-site form.
    $header_action = strtolower(trim((string) ($_SERVER['HTTP_X_BMFA_ACTION'] ?? '')));
    if ($header_action !== strtolower((string) $action)) {
        return false;
    }
    $content_type = trim((string) ($_SERVER['CONTENT_TYPE'] ?? ($_SERVER['HTTP_CONTENT_TYPE'] ?? '')));
    return preg_match('/^application\\/json(?:\\s*;|$)/i', $content_type) === 1;
}

if ($action === 'env') { // گزارش محیط درخواست — پیش از وردپرس، تا همیشه جواب بدهد
    bmfa_json(['status' => 'ok', 'action' => $action, 'via' => $bmfa_res['source'], 'version' => BMFA_API_VERSION, 'patch' => BMFA_API_PATCH, 'lines' => bmfa_env_lines()]);
}
if (!in_array($action, bmfa_actions(), true)) {
    $odd = $bmfa_res['odd'];
    bmfa_fail('input', 'عملیات ناشناخته: «' . $action . '» (' . ($odd ? 'مقدار رسیده: ' . bmfa_show(reset($odd)) . ' از ' . key($odd) : 'نامی نرسید') . ') — در فهرست زیر آمده که درخواست چگونه به سرور رسیده و کدام فایل‌ها هم‌نسخه‌اند؛ همین فهرست را گزارش کنید.', ['unknown_action' => true, 'version' => BMFA_API_VERSION, 'patch' => BMFA_API_PATCH, 'lines' => bmfa_env_lines()]);
}
if (in_array($action, $writes, true) && !$is_post) {
    bmfa_fail('method', 'این عملیات فقط با POST انجام می‌شود.');
}
// job_worker is server-to-server, not a browser write: bm_require_auth() ran above and bmfa_job_process_one() validates its job token.
if (in_array($action, $writes, true) && $action !== 'job_worker' && !bmfa_write_request_is_same_origin($action)) {
    bmfa_fail('origin', 'درخواست تغییردهنده باید از همین سایت باشد؛ صفحه را از فول آرشیو باز کنید و دوباره تلاش کنید.');
}

/* ---- وردپرس + کتابخانه‌ها (همان ترتیب archive/core/script.php) ---- */
if (!is_file(bmfa_boot()['wp_load'])) {
    bmfa_fail('setup', 'wp-load.php پیدا نشد؛ پوشه‌ی full-archive باید کنار wp-load.php سایت باشد.');
}

ob_start(); // خروجی ناخواسته‌ی وردپرس/افزونه‌ها نباید JSON را خراب کند
if (bmfa_boot()['has_postsaz']) {
    require_once bmfa_boot()['postsaz'] . '/config.php';
}
require_once bmfa_boot()['wp_load'];
if (bmfa_boot()['has_postsaz']) {
    require_once bmfa_boot()['postsaz'] . '/engine.php'; // + bot/script.php در حالت «فقط توابع» (source.php، terms.php، …)
    require_once bmfa_boot()['bot'] . '/media.php';
} else {
    require_once bmfa_boot()['bot'] . '/source.php';
}
require_once bmfa_boot()['bot'] . '/send.php';
require_once __DIR__ . '/fullarchive.php';
$bmfa_jobs_actions = ['jobs', 'job_start', 'job_status', 'job_queue', 'job_pause', 'job_resume', 'job_item_skip', 'job_worker'];
$bmfa_jobs_request_action = bmfa_resolve_action()['action'];
if (in_array($bmfa_jobs_request_action, $bmfa_jobs_actions, true) && !is_file(__DIR__ . '/jobs.php')) {
    bmfa_fail('setup', 'core/jobs.php پیدا نشد؛ فایل صف پس‌زمینه را کنار core/fullarchive.php بارگذاری کنید.');
}
if (is_file(__DIR__ . '/jobs.php')) {
    require_once __DIR__ . '/jobs.php';
}

/*
 * از این‌جا به بعد به متغیرهای سراسریِ پیش از وردپرس تکیه نمی‌کنیم: نام عملیات دوباره از حافظه‌ی خودِ تابع (static) خوانده می‌شود.
 * $action عمداً به عنوان «طعمه» می‌ماند: اگر افزونه/قالبی آن را عوض کرده باشد، در عیب‌یابی گزارش می‌شود (علت «عملیات ناشناخته» در نسخه‌های قبلی).
 */
$bmfa_action    = bmfa_resolve_action()['action'];
$bmfa_clobbered = null;
if (!array_key_exists('action', $GLOBALS)) {
    $bmfa_clobbered = '(حذف شده)';
} elseif (!is_string($GLOBALS['action']) || $GLOBALS['action'] !== $bmfa_action) {
    $bmfa_clobbered = is_scalar($GLOBALS['action']) || $GLOBALS['action'] === null ? bmfa_show($GLOBALS['action']) : '(' . gettype($GLOBALS['action']) . ')';
}

if (!bmfa_install() && $bmfa_action !== 'diag') {
    bmfa_fail('db', 'جدول‌های فول آرشیو ساخته نشد (دسترسی CREATE TABLE کاربر دیتابیس را بررسی کنید).' . (!empty($wpdb->last_error) ? ' خطای دیتابیس: ' . $wpdb->last_error : ''));
}
if (in_array($bmfa_action, $bmfa_jobs_actions, true) && (!function_exists('bmfa_jobs_install') || !bmfa_jobs_install())) {
    bmfa_fail('db', 'جدول‌های صف پس‌زمینه ساخته نشد (دسترسی CREATE TABLE کاربر دیتابیس را بررسی کنید).' . (!empty($wpdb->last_error) ? ' خطای دیتابیس: ' . $wpdb->last_error : ''));
}

/** فیلترهای فهرست از ورودی */
function bmfa_filters() {
    return [
        'kind'   => preg_replace('/[^a-z_]/', '', strtolower(bmfa_in('kind', 'all'))),
        'status' => preg_replace('/[^a-z_]/', '', strtolower(bmfa_in('status', 'all'))),
        'artist' => strtolower(trim(bmfa_in('artist', ''))),
        'q'      => trim(bmfa_in('q', '')),
        'page'   => (int) bmfa_in('page', '1'),
        'per'    => (int) bmfa_in('per', '50'),
        'sort'   => preg_replace('/[^a-z]/', '', strtolower(bmfa_in('sort', 'newest'))),
        'id'     => (int) bmfa_in('id', '0'),
    ];
}

switch ($bmfa_action) {
    case 'stats':
        bmfa_json(['status' => 'ok', 'stats' => bmfa_stats(), 'kinds' => bmfa_kinds(), 'index_url' => bmfa_index_url(), 'postsaz' => bmfa_boot()['has_postsaz'], 'version' => BMFA_API_VERSION, 'patch' => BMFA_API_PATCH, 'lib' => function_exists('bmfa_version') ? bmfa_version() : 1, 'via' => bmfa_resolve_action()['source'], 'action_var' => $bmfa_clobbered]);
        // no break — bmfa_json exits

    case 'plan':
        $plan = bmfa_plan(bmfa_in('force', '0') === '1');
        if (!$plan['ok']) {
            bmfa_fail('source', $plan['error'], ['detail' => isset($plan['detail']) ? $plan['detail'] : []]);
        }
        $queue = [];
        foreach ($plan['queue'] as $sm) {
            // فقط «نام» فایل به مرورگر می‌رود و در step برمی‌گردد (آدرس کامل از فهرست ذخیره‌شده‌ی plan برداشته می‌شود)
            $queue[] = ['name' => basename((string) parse_url($sm['url'], PHP_URL_PATH)), 'lastmod' => $sm['lastmod'], 'group' => $sm['group']];
        }
        bmfa_json(['status' => 'ok', 'queue' => $queue, 'total' => $plan['total'], 'done' => $plan['done'], 'index_url' => $plan['index_url']]);
        // no break

    case 'step':
        $name  = trim(bmfa_in('name', ''));
        $url   = trim(bmfa_in('url', ''));
        $group = bmfa_in('group', '');
        $known = $name !== '' ? bmfa_resolve_sitemap($name) : null;
        if ($known) {
            $url   = $known['url'];
            $group = $known['group']; // گروه از فهرست خودِ سرور (نه ورودی مرورگر)
        } elseif ($name !== '') {
            bmfa_fail('input', 'فایل «' . $name . '» در فهرست نقشه‌ی خوانده‌شده نیست؛ «به‌روزرسانی فهرست» را دوباره بزنید.');
        }
        $index  = bmfa_index_url();
        $state  = bmfa_state();
        $host   = strtolower((string) parse_url($url, PHP_URL_HOST));
        $ihosts = array_filter([strtolower((string) parse_url($index, PHP_URL_HOST)), strtolower((string) parse_url((string) $state['index_effective'], PHP_URL_HOST))]);
        if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL) || $host === '' || !in_array($host, $ihosts, true)) {
            bmfa_fail('input', 'آدرس فایل نقشه معتبر نیست (باید روی همان دامنه‌ی نقشه‌ی سایت مبدأ باشد).');
        }
        $step = bmfa_step($url, trim(bmfa_in('lastmod', '')), in_array($group, ['post', 'artist'], true) ? $group : '');
        if (!$step['ok']) {
            bmfa_fail('source', basename((string) parse_url($url, PHP_URL_PATH)) . ': ' . $step['error'], ['count' => 0, 'new' => 0]);
        }
        bmfa_json(['status' => 'ok', 'count' => $step['count'], 'new' => $step['new'], 'group' => $step['group']]);
        // no break

    case 'finish':
        $rounds  = 0;
        $matched = 0;
        do {
            $re = bmfa_rematch(4000, $rounds === 0 && bmfa_in('all', '0') === '1');
            $matched += $re['matched'];
            $rounds++;
        } while ($re['remaining'] > 0 && $re['scanned'] > 0 && $rounds < 60);
        $artists = bmfa_recount_artists();
        bmfa_json(['status' => 'ok', 'matched' => $matched, 'artists_with_items' => $artists, 'stats' => bmfa_stats()]);
        // no break

    case 'list':
        $f    = bmfa_filters();
        $data = bmfa_list($f);
        $data['status'] = 'ok';
        $data['artist_info'] = $f['artist'] !== '' ? bmfa_artist($f['artist']) : null;
        bmfa_json($data);
        // no break

    case 'ids':
        $f = bmfa_filters();
        bmfa_json(['status' => 'ok', 'ids' => bmfa_ids($f, (int) bmfa_in('limit', '300'))]);
        // no break

    case 'artists':
        bmfa_json(['status' => 'ok', 'artists' => bmfa_artists(bmfa_in('q', ''), 30)]);
        // no break

    case 'madahi_step':
        $page = (int) bmfa_in('page', '1');
        if ($page < 1 || $page > 250) {
            bmfa_fail('input', 'شماره‌ی صفحه باید بین ۱ و ۲۵۰ باشد.');
        }
        $step = bmfa_madahi_page_step($page);
        if (!$step['ok']) {
            bmfa_fail('source', $step['error'], ['page' => $page]);
        }
        bmfa_json([
            'status'    => 'ok',
            'page'      => $page,
            'done'      => (bool) $step['done'],
            'count'     => (int) $step['count'],
            'new'       => (int) $step['new'],
            'updated'   => (int) $step['updated'],
            'signature' => (string) $step['signature'],
            'message'   => $step['done'] ? 'پایان آرشیو' : ('صفحه‌ی ' . $page . ' خوانده شد'),
        ]);
        // no break

    case 'enrich':
        $slug = strtolower(trim(bmfa_in('slug', '')));
        $en   = bmfa_enrich_artist($slug);
        bmfa_json([
            'status'  => $en['ok'] ? 'ok' : 'error',
            'reason'  => $en['ok'] ? 'done' : 'source',
            'message' => $en['ok']
                ? ('فهرست‌های ' . ($en['artist'] !== '' ? $en['artist'] : $slug) . ' خوانده شد: ' . $en['updated'] . ' ردیف به‌روز، ' . $en['added'] . ' ردیف تازه' . (!empty($en['errors']) ? ' — ' . implode(' / ', $en['errors']) : ''))
                : implode(' / ', $en['errors']),
            'artist'  => bmfa_artist($slug),
            'types'   => $en['types'],
        ]);
        // no break

    case 'probe':
        $row = bmfa_row((int) bmfa_in('id', '0'));
        if (!$row) {
            bmfa_fail('input', 'آیتم در فهرست پیدا نشد.');
        }
        $probe = bm_send_probe((string) $row->url);
        if (!$probe['ok']) {
            bmfa_fail('source', $probe['error']);
        }
        global $wpdb;
        $data   = ['kind' => $probe['kind'], 'sure' => 1];
        $format = ['%s', '%d'];
        if ($probe['artist'] !== '' || $probe['song'] !== '') {
            $data['artist'] = mb_substr($probe['artist'], 0, 190);
            $data['song']   = mb_substr($probe['song'], 0, 300);
            array_push($format, '%s', '%s');
        }
        if ($probe['image'] !== '') {
            $data['image'] = substr($probe['image'], 0, 500);
            $format[]      = '%s';
        }
        $wpdb->update(bmfa_table(), $data, ['source_id' => (int) $row->source_id], $format, ['%d']);
        $fresh = bmfa_row((int) $row->source_id);
        bmfa_json([
            'status'    => 'ok',
            'kind'      => $probe['kind'],
            'label'     => bm_send_kind_label($probe['kind']),
            'sendable'  => $probe['type'] !== '',
            'has_file'  => (bool) $probe['has_file'],
            'date'      => $probe['date'],
            'album_url' => $probe['album_url'],
            'artist_en' => $probe['artist_en'],
            'song_en'   => $probe['song_en'],
            'row'       => $fresh ? bmfa_row_json($fresh) : null,
        ]);
        // no break

    case 'send':
        ignore_user_abort(true); // بستن تب وسط کار، پست نیمه‌کاره نگذارد
        $id = (int) bmfa_in('id', '0');
        if ($id <= 0) {
            bmfa_fail('input', 'شناسه‌ی آیتم معتبر نیست.');
        }
        try {
            $result = bmfa_send($id, bmfa_in('same_title', '0') === '1');
        } catch (Throwable $e) {
            $result = bm_send_result('error', 'fatal', 'خطای اجرا: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
            bmfa_mark($id, $result);
            $fresh = bmfa_row($id);
            $result['row'] = $fresh ? bmfa_row_json($fresh) : null;
        }
        bmfa_json($result);
        // no break

    case 'jobs':
        bmfa_json(['status' => 'ok', 'jobs' => bmfa_jobs_recent(20, true)]);
        // no break

    case 'job_queue':
        $job_id = (int) bmfa_in('job_id', '0');
        $queue = bmfa_job_queue_items($job_id, (int) bmfa_in('page', '1'), (int) bmfa_in('per', '50'));
        if (empty($queue['ok'])) {
            bmfa_fail('queue', (string) ($queue['message'] ?? 'خواندن آهنگ‌های صف ناموفق بود.'));
        }
        unset($queue['ok']);
        bmfa_json(array_merge(['status' => 'ok'], $queue));
        // no break

    case 'job_start':
        ignore_user_abort(true); // فقط ثبت صف/راه‌اندازی؛ هر آهنگ در workerهای مستقل checkpoint می‌شود
        $requested_ids = bmfa_array_in('ids');
        $created = bmfa_job_create($requested_ids, bmfa_in('same_title', '0') === '1');
        if (empty($created['ok'])) {
            bmfa_fail('queue', (string) ($created['message'] ?? 'ساخت صف ناموفق بود.'));
        }
        $dispatch = bmfa_job_dispatch((int) $created['job_id'], (string) $created['token']);
        if (empty($dispatch['ok'])) {
            bmfa_job_set_error((int) $created['job_id'], (string) $dispatch['message']);
        }
        bmfa_jobs_schedule_tick(5);
        bmfa_json([
            'status'       => 'ok',
            'job'          => bmfa_job_json((int) $created['job_id'], !empty($dispatch['ok'])),
            'ignored'      => (int) $created['ignored'],
            'dispatch_ok'  => !empty($dispatch['ok']),
            'message'      => !empty($dispatch['ok'])
                ? 'صف در دیتابیس ذخیره شد و پردازش سمت سرور آغاز شد.'
                : 'صف در دیتابیس ذخیره شد؛ راه‌اندازی loopback ناموفق بود و صفحه‌ی وضعیت/ WP-Cron می‌تواند آن را بازیابی کند: ' . (string) $dispatch['message'],
        ]);
        // no break

    case 'job_status':
        $job_id = (int) bmfa_in('job_id', '0');
        $job = $job_id > 0 ? bmfa_job_status($job_id, true) : null;
        if (!$job) {
            bmfa_fail('input', 'شناسه‌ی صف معتبر نیست یا صف پیدا نشد.');
        }
        $issues = bmfa_job_issues($job_id, 100);
        bmfa_json(['status' => 'ok', 'job' => $job, 'issues' => $issues['items'], 'issues_total' => $issues['total'], 'issues_truncated' => $issues['truncated']]);
        // no break

    case 'job_pause':
        $paused = bmfa_job_pause((int) bmfa_in('job_id', '0'));
        if (empty($paused['ok'])) {
            bmfa_fail('queue', (string) $paused['message']);
        }
        bmfa_json(['status' => 'ok', 'job' => $paused['job'], 'message' => 'توقف پس از پایان آیتم جاری ثبت شد.']);
        // no break

    case 'job_resume':
        $resumed = bmfa_job_resume((int) bmfa_in('job_id', '0'), bmfa_in('retry_failed', '0') === '1');
        if (empty($resumed['ok'])) {
            bmfa_fail('queue', (string) $resumed['message']);
        }
        bmfa_json([
            'status'      => 'ok',
            'job'         => $resumed['job'],
            'dispatch_ok' => !empty($resumed['dispatched']),
            'message'     => !empty($resumed['dispatch_message']) ? (string) $resumed['dispatch_message'] : 'صف برای ادامه به worker داده شد.',
        ]);
        // no break

    case 'job_item_skip':
        $skipped = bmfa_job_skip_item((int) bmfa_in('job_id', '0'), (int) bmfa_in('item_id', '0'));
        if (empty($skipped['ok'])) {
            bmfa_fail('queue', (string) ($skipped['message'] ?? 'کنار گذاشتن آهنگ از صف ناموفق بود.'));
        }
        bmfa_json(['status' => 'ok', 'message' => (string) $skipped['message']]);
        // no break

    case 'job_worker':
        ignore_user_abort(true);
        $job_id = (int) bmfa_in('job_id', '0');
        $token  = trim(bmfa_in('token', ''));
        $work = bmfa_job_process_one($job_id, $token, false);
        if (empty($work['ok'])) {
            bmfa_fail('worker', (string) ($work['message'] ?? 'اجرای worker ناموفق بود.'));
        }
        $dispatch_ok = false;
        $dispatch_message = '';
        if (!empty($work['more'])) {
            $job_row = bmfa_job_row($job_id);
            if ($job_row && in_array((string) $job_row->status, ['queued', 'running'], true)) {
                $dispatch = bmfa_job_dispatch($job_id, $token);
                $dispatch_ok = !empty($dispatch['ok']);
                $dispatch_message = (string) ($dispatch['message'] ?? '');
                if (!$dispatch_ok) {
                    bmfa_job_set_error($job_id, $dispatch_message);
                }
                bmfa_jobs_schedule_tick(10);
            }
        }
        bmfa_jobs_sync_active_flag(false);
        $worker_active = $dispatch_ok ? true : null;
        bmfa_json([
            'status'          => 'ok',
            'processed'       => !empty($work['processed']),
            'busy'            => !empty($work['busy']),
            'dispatch_ok'     => $dispatch_ok,
            'dispatch_message'=> $dispatch_message,
            'job'             => bmfa_job_json($job_id, $worker_active),
        ]);
        // no break

    case 'reset':
        if (bmfa_in('confirm', '0') !== '1') {
            bmfa_fail('input', 'برای پاک کردن فهرست، confirm=1 لازم است.');
        }
        $reset_error = '';
        if (function_exists('bmfa_jobs_install')) {
            if (!bmfa_jobs_install()) {
                bmfa_fail('db', 'پیش از پاک کردن فهرست، وضعیت صف پایدار قابل بررسی نیست؛ جدول‌های صف ساخته نشدند.');
            }
            $reset_lock = bmfa_jobs_create_lock_acquire();
            if ($reset_lock === '') {
                bmfa_fail('queue', 'قفل ایمن صف برای پاک‌کردن فهرست گرفته نشد؛ دوباره تلاش کنید.');
            }
            try {
                $open_job = (int) $wpdb->get_var("SELECT id FROM " . bmfa_jobs_table() . " WHERE status IN ('queued', 'running', 'paused') ORDER BY id DESC LIMIT 1");
                if ($open_job > 0) {
                    $reset_error = 'فهرست در زمان فعال یا متوقف بودن صف ' . $open_job . ' پاک نمی‌شود؛ ابتدا صف را کامل کنید یا متوقف نگه دارید.';
                } else {
                    bmfa_reset();
                }
            } finally {
                bmfa_job_lock_release($reset_lock);
            }
        } else {
            bmfa_reset();
        }
        if ($reset_error !== '') {
            bmfa_fail('queue', $reset_error);
        }
        bmfa_install();
        bmfa_json(['status' => 'ok', 'stats' => bmfa_stats()]);
        // no break

    case 'diag':
        $diag = bmfa_diag();
        // اول: نام عملیات از کدام راه رسید + هم‌نسخه بودن فایل‌های فول آرشیو روی هاست (تا مشکل انتقال/آپلود همین‌جا دیده شود)
        $in   = bmfa_resolve_action();
        $head = [['label' => 'ورودی', 'text' => 'نام عملیات از «' . $in['source'] . '» خوانده شد' . ($in['odd'] ? ' — در این راه‌ها مقدار بی‌معنی رسیده بود: ' . implode('، ', array_keys($in['odd'])) . ' (اگر همیشه این‌طور است، هاست مقدار پارامترها را خراب می‌کند؛ صفحه با راه‌های دیگر کار می‌کند)' : ' (' . count($in['candidates']) . ' راه رسید)'), 'state' => $in['odd'] ? 'warn' : 'ok']];
        if ($bmfa_clobbered !== null) {
            $head[] = ['label' => 'متغیر $action', 'text' => 'یک افزونه یا قالب وردپرس هنگام بارگذاری، متغیر سراسری $action را به ' . $bmfa_clobbered . ' تغییر می‌دهد — همین علت «عملیات ناشناخته: «»» در نسخه‌های قبلی بود؛ از نسخه‌ی 4.1 دیگر اثری ندارد.', 'state' => 'info'];
        }
        $head[] = bmfa_wp_line();
        $files = bmfa_file_lines();
        foreach ($files as $line) {
            if ($line['state'] === 'error') {
                $diag['ok'] = false;
            }
        }
        bmfa_json(['status' => 'ok', 'ok' => $diag['ok'], 'lines' => array_merge($head, $files, $diag['lines'])]);
        // no break

    default: // به این‌جا نمی‌رسد (نام‌های ناشناخته بالاتر، پیش از بارگذاری وردپرس، جواب گرفته‌اند)
        bmfa_fail('input', 'عملیات ناشناخته: «' . $bmfa_action . '»', ['unknown_action' => true, 'version' => BMFA_API_VERSION, 'patch' => BMFA_API_PATCH, 'lines' => bmfa_env_lines()]);
}
