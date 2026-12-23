<?php
/**
 * واسط آرشیو هنرمندان ← ربات (manual.php) / پست‌ساز (موزیک ویدیو، آلبوم، پادکست، ریمیکس)
 * ورودی (POST): p = لینک صفحه در سایت مبدأ، artist، song، same_title (1 = اگر عنوان تکراری بود با شماره ثبت شود)،
 *               type = music (پیش‌فرض؛ ارسال به bot/manual.php) | video | album | podcast | remix (ساخت پست با موتور پست‌ساز در همین درخواست — bot/media.php)،
 *               artist_en = نام انگلیسی خواننده (از نامک جستجو؛ پشتیبان نام فایل مبدأ برای ویدیو/آلبوم/پادکست/ریمیکس)
 * خروجی: JSON
 *   status  : ok (پست ساخته شد) | exists (قبلاً ثبت شده — همان لینک یا همان عنوان) | error (ثبت نشد)
 *   reason  : created | source | title | api | insert | auth | http | curl | input | unknown | kind | nofile | names | tracks | engine | config | setup | fatal
 *   message : توضیح کوتاه فارسی برای نمایش در ردیف
 *   post_id, link, title, note, html (گزارش کامل ربات/پست‌ساز برای پنل نتیجه)، warning (پست ساخته شد ولی فایل‌ها نرسید)
 * کد HTTP همیشه 200 است تا جاوااسکریپت وضعیت را از status بخواند (نه از کد HTTP).
 */

// ورود با یوزر/رمز پنل ربات (config.php و auth.php در پوشه bot کنار پوشه archive)
$bm_bot_dir = is_file(dirname(__DIR__, 2) . '/bot/auth.php')
    ? dirname(__DIR__, 2) . '/bot'
    : rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), '/\\') . '/bot';
if (!is_file($bm_bot_dir . '/auth.php')) {
    http_response_code(500);
    exit('auth.php not found: the archive folder must be deployed next to the bot folder.');
}
require_once $bm_bot_dir . '/config.php';
require_once $bm_bot_dir . '/auth.php';
require_once __DIR__ . '/archive.php';
bm_require_auth();

set_time_limit(0);
ignore_user_abort(true); // بستن تب وسط کار، پست نیمه‌کاره نگذارد
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function bm_archive_json($status, $reason, $message, array $extra = []) {
    $data = array_merge([
        'status'  => $status,
        'reason'  => $reason,
        'message' => $message,
        'post_id' => 0,
        'link'    => '',
        'title'   => '',
        'note'    => '',
        'html'    => '',
    ], $extra);
    $data['status']  = $status;
    $data['reason']  = $reason;
    $data['message'] = $message;
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$p          = trim((string) ($_POST['p'] ?? ''));
$artist     = trim((string) ($_POST['artist'] ?? ''));
$song       = trim((string) ($_POST['song'] ?? ''));
$artist_en  = trim((string) ($_POST['artist_en'] ?? ''));
$same_title = (!empty($_POST['same_title']) && $_POST['same_title'] !== '0') ? '1' : '0';
$type       = bm_archive_type(isset($_POST['type']) ? (string) $_POST['type'] : 'music');

if ($p === '' || !filter_var($p, FILTER_VALIDATE_URL)) {
    bm_archive_json('error', 'input', 'لینک مبدأ معتبر نیست.');
}

/* -------------------------------------------------------
 |  موزیک ویدیو / آلبوم / پادکست / ریمیکس: ربات فقط تک‌آهنگ «دانلود آهنگ …» می‌سازد؛ این‌ها با موتور پست‌ساز (postsaz/engine.php)
 |  در همین درخواست و با الگوی عنوان نوع خودشان ساخته می‌شوند (وردپرس + postsaz/config.php + engine.php بارگذاری می‌شود —
 |  همان کاری که postsaz/submit.php می‌کند، بدون فرم)
 * ------------------------------------------------------ */
if ($type !== 'music') {
    $bm_root    = dirname(__DIR__, 2);
    $bm_wp_load = is_file($bm_root . '/wp-load.php')
        ? $bm_root . '/wp-load.php'
        : rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), '/\\') . '/wp-load.php';
    $bm_postsaz = is_dir($bm_root . '/postsaz') ? $bm_root . '/postsaz' : rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), '/\\') . '/postsaz';
    if (!is_file($bm_wp_load)) {
        bm_archive_json('error', 'setup', 'wp-load.php پیدا نشد؛ پوشه‌ی archive باید کنار wp-load.php سایت باشد.');
    }
    if (!is_file($bm_postsaz . '/engine.php') || !is_file($bm_postsaz . '/config.php')) {
        bm_archive_json('error', 'setup', 'پوشه‌ی postsaz (پست‌ساز) کنار پوشه‌ی archive پیدا نشد؛ موزیک ویدیو، آلبوم، پادکست و ریمیکس با موتور پست‌ساز ثبت می‌شوند.');
    }
    if (!is_file($bm_bot_dir . '/media.php')) {
        bm_archive_json('error', 'setup', 'bot/media.php پیدا نشد؛ پوشه‌ی bot را کامل آپلود کنید (ثبت موزیک ویدیو، آلبوم، پادکست و ریمیکس در همان فایل است).');
    }

    // ورودی‌ها پیش از بارگذاری وردپرس در یک آرایه با نام یکتا نگه داشته می‌شوند: بعد از require وردپرس، افزونه/قالب می‌تواند متغیرهای سراسری
    // با نام‌های رایج ($type، $p، $artist، $action …) را بازنویسی کند (روی هاست کاربر در فول آرشیو همین اتفاق افتاد)
    $bm_archive_req = ['type' => $type, 'p' => $p, 'artist' => $artist, 'song' => $song, 'artist_en' => $artist_en, 'same' => $same_title === '1', 'bot' => $bm_bot_dir, 'postsaz' => $bm_postsaz];

    ob_start(); // هر خروجی ناخواسته‌ی وردپرس/افزونه‌ها نباید JSON را خراب کند
    require_once $bm_archive_req['postsaz'] . '/config.php';
    require_once $bm_wp_load;
    require_once $bm_archive_req['postsaz'] . '/engine.php'; // + bot/script.php در حالت «فقط توابع» (source.php، terms.php، …)
    require_once $bm_archive_req['bot'] . '/media.php';  // ثبت ویدیو/آلبوم/پادکست/ریمیکس با موتور پست‌ساز (مشترک با ارسال خودکار bot/auto.php و فول آرشیو)

    try {
        $result = bm_media_import($bm_archive_req['type'], $bm_archive_req['p'], ['artist' => $bm_archive_req['artist'], 'song' => $bm_archive_req['song'], 'artist_en' => $bm_archive_req['artist_en']], $bm_archive_req['same']);
    } catch (Throwable $e) {
        $result = bm_media_result('error', 'fatal', 'خطای اجرا: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    }
    $stray = trim((string) ob_get_clean());
    if ($stray !== '' && $result['status'] === 'error' && $result['html'] === '') {
        // خطای PHP چاپ‌شده (notice/warning) کنار پیام، برای عیب‌یابی
        $result['note'] = trim($result['note'] . ' ' . mb_substr(preg_replace('/\s+/u', ' ', strip_tags($stray)), 0, 300));
    }
    if ($result['title'] === '' && ($bm_archive_req['artist'] !== '' || $bm_archive_req['song'] !== '')) {
        $result['title'] = bm_archive_title($bm_archive_req['artist'], $bm_archive_req['song'], $bm_archive_req['type']);
    }
    bm_archive_json($result['status'], $result['reason'], $result['message'], $result);
}

// آدرس manual.php فقط از config معتبر یا home_url وردپرس می‌آید؛ هرگز از HTTP_HOST/Forwarded headers استفاده نکن.
$manual_url = '';
if (isset($urlsite) && is_string($urlsite) && trim($urlsite) !== '') {
    $manual_url = rtrim(trim($urlsite), '/') . '/bot/manual.php';
} else {
    if (!function_exists('home_url')) {
        $bm_wp_root = dirname(__DIR__, 2);
        $bm_wp_load = is_file($bm_wp_root . '/wp-load.php')
            ? $bm_wp_root . '/wp-load.php'
            : rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), '/\\') . '/wp-load.php';
        if (is_file($bm_wp_load)) {
            ob_start();
            require_once $bm_wp_load;
            ob_end_clean();
        }
    }
    if (function_exists('home_url')) {
        $manual_url = (string) home_url('/bot/manual.php');
    }
}
if (!defined('ABSPATH')) {
    $bm_wp_root = dirname(__DIR__, 2);
    $bm_wp_load = is_file($bm_wp_root . '/wp-load.php')
        ? $bm_wp_root . '/wp-load.php'
        : rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), '/\\') . '/wp-load.php';
    if (is_file($bm_wp_load)) {
        ob_start();
        require_once $bm_wp_load;
        ob_end_clean();
    }
}
if (!function_exists('bm_source_pin_curl') && defined('ABSPATH') && is_file($bm_bot_dir . '/source.php')) {
    require_once $bm_bot_dir . '/source.php';
}
$manual_parts = @parse_url($manual_url);
if (!is_array($manual_parts) || strtolower((string) ($manual_parts['scheme'] ?? '')) !== 'https'
    || empty($manual_parts['host']) || !empty($manual_parts['user']) || !empty($manual_parts['pass'])
    || !empty($manual_parts['query']) || !empty($manual_parts['fragment'])) {
    bm_archive_json('error', 'setup', 'برای ارسال امن، آدرس HTTPS سایت باید در config.php یا تنظیمات وردپرس معتبر باشد.');
}

// ارسال به manual.php با همان یوزر/رمزی که کاربر با آن وارد شده است
if (!function_exists('curl_init') || !function_exists('curl_setopt_array')) {
    bm_archive_json('error', 'setup', 'افزونه‌ی cURL فعال نیست؛ درخواست احراز‌شده ارسال نشد.');
}
$ch = curl_init($manual_url);
$options = [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => ['link' => $p, 'same_title' => $same_title],
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
    CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
    CURLOPT_USERPWD => bm_auth_userpwd(),
    CURLOPT_CONNECTTIMEOUT => 30,
    CURLOPT_TIMEOUT => 900,
];
if (!curl_setopt_array($ch, $options)) {
    if (PHP_VERSION_ID < 80000) {
        curl_close($ch);
    }
    bm_archive_json('error', 'setup', 'تنظیمات امن cURL اعمال نشد؛ اطلاعات ورود ارسال نشد.');
}
if (!function_exists('bm_source_pin_curl') || !bm_source_pin_curl($ch, $manual_url, true)) {
    if (PHP_VERSION_ID < 80000) {
        curl_close($ch);
    }
    bm_archive_json('error', 'setup', 'مقصد HTTPS عمومی یا DNS قابل pin نیست؛ اطلاعات ورود ارسال نشد.');
}
$body  = curl_exec($ch);
$errno = curl_errno($ch);
$error = curl_error($ch);
$code  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
if (PHP_VERSION_ID < 80000) {
    curl_close($ch);
}

if ($errno !== 0) {
    bm_archive_json('error', 'curl', 'ارتباط با manual.php برقرار نشد: ' . $error);
}
if ($code === 401) {
    bm_archive_json('error', 'auth', 'یوزر یا رمز پنل ربات پذیرفته نشد (401).');
}

$parsed = bm_archive_parse_bot_response($body);

if ($code < 200 || $code >= 300) {
    // خطای PHP/سرور در manual.php (500 و ...)؛ اگر نشانگر نتیجه در پاسخ بود همان معتبر است
    if ($parsed['status'] === 'ok' || $parsed['status'] === 'exists') {
        bm_archive_json($parsed['status'], $parsed['reason'], $parsed['message'] . ' (HTTP ' . $code . ')', $parsed);
    }
    bm_archive_json('error', 'http', 'manual.php با خطای HTTP ' . $code . ' پاسخ داد' . ($parsed['message'] !== '' ? ': ' . $parsed['message'] : ''), ['html' => '']);
}

if ($parsed['title'] === '' && ($artist !== '' || $song !== '')) {
    $parsed['title'] = bm_archive_title($artist, $song);
}

bm_archive_json($parsed['status'], $parsed['reason'], $parsed['message'], $parsed);
