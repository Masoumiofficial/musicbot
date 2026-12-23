<?php
/**
 * توابع مشترک گیرنده‌های هاست دانلود (music.php ، video.php ، album.php ، leech.php)
 *
 * هر گیرنده اول config.php و auth.php را بارگذاری و bm_require_auth() را اجرا می‌کند، بعد این فایل را.
 * پاسخ همه‌ی گیرنده‌ها JSON است: {"ok": true|false, ...}
 *
 * ارسال بسته‌بندی‌شده: اگر فرم با یک فیلد bm_payload (base64url از JSON) رسیده باشد — سایت وقتی WAF این هاست فرم معمولی
 * را به‌خاطر لینک‌های خارجی رد می‌کند از این قالب استفاده می‌کند — همین‌جا باز و در $_POST گذاشته می‌شود؛
 * بقیه‌ی گیرنده فرقی نمی‌بیند.
 */

if (!function_exists('bm_require_auth')) {
    http_response_code(403);
    exit('Forbidden');
}

if (!defined('PZ_BRAND')) {
    define('PZ_BRAND', isset($dl_brand) && $dl_brand !== '' ? (string) $dl_brand : '[ AhangBan.ir ]');
}

// لوگوی سایت روی کاور داخل فایل‌ها (تنظیمات $dl_watermark_* در config.php)
require_once __DIR__ . '/watermark.php';

/** آیا فیلدهای این درخواست بسته‌بندی‌شده (bm_payload) رسیده‌اند؟ */
function pz_payload_was_wrapped() {
    return !empty($GLOBALS['pz_payload_wrapped']);
}

/** باز کردن bm_payload در $_POST (یک بار، هنگام بارگذاری این فایل) */
function pz_unwrap_payload() {
    $GLOBALS['pz_payload_wrapped'] = false;
    if (!isset($_POST['bm_payload']) || !is_string($_POST['bm_payload']) || $_POST['bm_payload'] === '') {
        return;
    }
    $raw = strtr($_POST['bm_payload'], '-_', '+/');
    $raw .= str_repeat('=', (4 - strlen($raw) % 4) % 4);
    $json = base64_decode($raw, true);
    $data = $json !== false ? json_decode($json, true) : null;
    if (!is_array($data)) {
        return;
    }
    // همان تبدیلی که PHP برای فرم معمولی انجام می‌دهد (کلیدهای a[b] به آرایه‌ی تو در تو)
    parse_str(http_build_query($data, '', '&'), $parsed);
    foreach ($parsed as $key => $value) {
        $_POST[$key] = $value;
    }
    unset($_POST['bm_payload'], $_POST['bm_payload_v']);
    $_REQUEST = array_merge($_GET, $_POST);
    $GLOBALS['pz_payload_wrapped'] = true;
}
pz_unwrap_payload();

/** آماده‌سازی اجرا برای انتقال‌های طولانی */
function pz_prepare_runtime() {
    @set_time_limit(0);
    @ignore_user_abort(true);
    @ini_set('memory_limit', '512M');
    // هر خروجی ناخواسته (اخطارهای PHP یا getID3) بافر می‌شود تا JSON پاسخ خراب نشود
    ob_start();
}

function pz_json(array $data, $code = 200) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function pz_fail($message, $code = 400) {
    pz_json(['ok' => false, 'error' => (string) $message], $code);
}

function pz_post($key, $default = '') {
    if (!isset($_POST[$key]) || is_array($_POST[$key])) {
        return $default;
    }
    return trim((string) $_POST[$key]);
}

/**
 * مسیر نسبی پوشه: فقط بخش‌های سالم (بدون "." و ".." و کاراکتر کنترلی)
 * مثال: "album/m/mohsen-yeganeh"
 */
function pz_sanitize_dir($dir) {
    $segments = [];
    foreach (preg_split('#[\\\\/]+#', (string) $dir) as $segment) {
        $segment = trim(preg_replace('/[\x00-\x1F\x7F]+/', '', $segment));
        if ($segment === '' || $segment === '.' || $segment === '..') {
            continue;
        }
        $segments[] = $segment;
    }
    return implode('/', $segments);
}

/**
 * نام فایل یا پوشه بدون جداکننده‌ی مسیر و کاراکتر کنترلی (جلوگیری از خروج از پوشه)
 */
function pz_sanitize_name($name) {
    $name = preg_replace('/[\x00-\x1F\x7F]+/', '', (string) $name);
    $name = str_replace(['/', '\\'], '', $name);
    $name = trim($name);
    if ($name === '' || $name === '.' || $name === '..') {
        return '';
    }
    if (function_exists('mb_substr') && mb_strlen($name, 'UTF-8') > 200) {
        $name = mb_substr($name, 0, 200, 'UTF-8');
    }
    return $name;
}

/** آیا نشانی IP عمومی است؟ آدرس‌های خصوصی، رزروشده و loopback برای جلوگیری از SSRF رد می‌شوند. */
function pz_public_ip($ip) {
    $ip = trim((string) $ip, '[]');
    if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
        return false;
    }
    $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        return filter_var($ip, FILTER_VALIDATE_IP, $flags | FILTER_FLAG_IPV4) !== false;
    }
    if (!function_exists('inet_pton') || !function_exists('inet_ntop')) {
        return false; // fail closed for IPv6 if embedded-address ranges cannot be inspected
    }
    $packed = @inet_pton($ip);
    if (!is_string($packed) || strlen($packed) !== 16) {
        return false;
    }
    $prefix = substr($packed, 0, 12);
    $mapped = str_repeat("\0", 10) . "\xff\xff";
    $nat64 = @inet_pton('64:ff9b::');
    if ($prefix === $mapped || (is_string($nat64) && $prefix === substr($nat64, 0, 12))) {
        $embedded = @inet_ntop(substr($packed, 12, 4));
        return is_string($embedded) && filter_var($embedded, FILTER_VALIDATE_IP, $flags | FILTER_FLAG_IPV4) !== false;
    }
    if ($prefix === str_repeat("\0", 12)
        || $prefix === (str_repeat("\0", 8) . "\xff\xff\0\0")
        || substr($packed, 0, 2) === "\x20\x02" // 6to4
        || substr($packed, 0, 4) === "\x20\x01\x00\x00" // Teredo
        || (ord($packed[0]) & 0xe0) !== 0x20) { // only global unicast 2000::/3
        return false;
    }
    return filter_var($ip, FILTER_VALIDATE_IP, $flags | FILTER_FLAG_IPV6) !== false;
}

/** IPهای عمومی میزبان؛ نتیجه فقط در طول همین درخواست cache می‌شود. */
function pz_resolve_public_ips($host) {
    static $cache = [];
    $host = strtolower(rtrim(trim((string) $host, '[]'), '.'));
    if ($host === '') {
        return [];
    }
    if (array_key_exists($host, $cache)) {
        return $cache[$host];
    }
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        return $cache[$host] = pz_public_ip($host) ? [$host] : [];
    }
    if ($host === 'localhost' || preg_match('/\.(?:localhost|local|internal|test|invalid)$/i', $host)
        || !preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))*$/i', $host)) {
        return $cache[$host] = [];
    }

    $addresses = [];
    if (function_exists('dns_get_record')) {
        $types = defined('DNS_A') ? DNS_A : 1;
        if (defined('DNS_AAAA')) {
            $types |= DNS_AAAA;
        }
        $records = @dns_get_record($host, $types);
        foreach ((array) $records as $record) {
            foreach (['ip', 'ipv6'] as $field) {
                if (!empty($record[$field])) {
                    $addresses[] = (string) $record[$field];
                }
            }
        }
    }
    if (empty($addresses) && function_exists('gethostbynamel')) {
        $addresses = (array) @gethostbynamel($host);
    }
    $public = [];
    foreach ($addresses as $address) {
        if (pz_public_ip($address)) {
            $public[] = trim((string) $address, '[]');
        }
    }
    return $cache[$host] = array_values(array_unique($public));
}

/** قطعات URL معتبر و مقصدهای DNS عمومی؛ پورت فقط 80/443 مجاز است. */
function pz_url_details($url) {
    if (!is_string($url) || $url === '' || strlen($url) > 4096
        || !preg_match('#^https?://#i', $url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
        return [];
    }
    $parts = @parse_url($url);
    if (!is_array($parts) || empty($parts['host']) || !empty($parts['user']) || !empty($parts['pass'])) {
        return [];
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    if (!in_array($scheme, ['http', 'https'], true)) {
        return [];
    }
    $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
    if (($scheme === 'https' && $port !== 443) || ($scheme === 'http' && $port !== 80)) {
        return [];
    }
    $curl_host = strtolower(trim((string) $parts['host'], '[]'));
    $host = strtolower(rtrim($curl_host, '.'));
    if ($curl_host !== $host) {
        return []; // avoid host spellings that may not match CURLOPT_RESOLVE exactly
    }
    $addresses = pz_resolve_public_ips($host);
    if (empty($addresses)) {
        return [];
    }
    return ['parts' => $parts, 'scheme' => $scheme, 'host' => $host, 'curl_host' => $curl_host, 'port' => $port, 'addresses' => $addresses];
}

/** Build cURL options that disable proxies and pin a hostname to one resolved public IP. */
function pz_curl_pin_options(array $details) {
    if (empty($details['host']) || empty($details['addresses']) || !defined('CURLOPT_PROXY')) {
        return false;
    }
    $options = [CURLOPT_PROXY => ''];
    if (filter_var($details['host'], FILTER_VALIDATE_IP)) {
        return $options;
    }
    if (!defined('CURLOPT_RESOLVE')) {
        return false;
    }
    $ip = (string) reset($details['addresses']);
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        $ip = '[' . $ip . ']';
    }
    $curl_host = isset($details['curl_host']) ? (string) $details['curl_host'] : (string) $details['host'];
    $options[CURLOPT_RESOLVE] = [$curl_host . ':' . (int) $details['port'] . ':' . $ip];
    return $options;
}

function pz_valid_url($url) {
    return !empty(pz_url_details($url));
}

/** مسیر مطلق پوشه زیر ریشه‌ی هاست دانلود (ساخته می‌شود اگر نباشد)؛ '' در صورت خطا */
function pz_abs_dir($relative) {
    $root = rtrim((string) $_SERVER['DOCUMENT_ROOT'], '/\\');
    $path = $root . '/' . $relative;
    if (!is_dir($path) && !@mkdir($path, 0755, true) && !is_dir($path)) {
        return '';
    }
    return $path;
}

/** User-Agent مرورگر برای دانلود از سایت‌های مبدأ (بعضی CDNها درخواست بدون UA یا با UA ناشناس را 403 می‌کنند) */
function pz_browser_user_agent() {
    return 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36';
}

/** تبدیل Location نسبی به URL مطلق؛ مقصد بعدی جداگانه از نظر scheme و IP عمومی اعتبارسنجی می‌شود. */
function pz_absolute_redirect_url($location, $base) {
    $location = trim((string) $location);
    if ($location === '') {
        return '';
    }
    if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $location)) {
        return $location;
    }
    $base_parts = @parse_url((string) $base);
    if (!is_array($base_parts) || empty($base_parts['scheme']) || empty($base_parts['host'])) {
        return '';
    }
    $scheme = strtolower((string) $base_parts['scheme']);
    if (strpos($location, '//') === 0) {
        return $scheme . ':' . $location;
    }
    $host = (string) $base_parts['host'];
    if (strpos($host, ':') !== false && substr($host, 0, 1) !== '[') {
        $host = '[' . $host . ']';
    }
    $origin = $scheme . '://' . $host . (isset($base_parts['port']) ? ':' . (int) $base_parts['port'] : '');
    $base_path = isset($base_parts['path']) && $base_parts['path'] !== '' ? (string) $base_parts['path'] : '/';
    $loc_parts = @parse_url($location);
    if (!is_array($loc_parts)) {
        return '';
    }
    $location_path = isset($loc_parts['path']) ? (string) $loc_parts['path'] : '';
    if ($location_path === '') {
        $path = $base_path;
    } elseif (substr($location_path, 0, 1) === '/') {
        $path = $location_path;
    } else {
        $directory = preg_replace('#/[^/]*$#', '/', $base_path);
        $path = (is_string($directory) ? $directory : '/') . $location_path;
    }
    $segments = [];
    foreach (explode('/', $path) as $segment) {
        if ($segment === '' || $segment === '.') {
            continue;
        }
        if ($segment === '..') {
            array_pop($segments);
        } else {
            $segments[] = $segment;
        }
    }
    $normalized = '/' . implode('/', $segments);
    if ($path !== '' && substr($path, -1) === '/' && substr($normalized, -1) !== '/') {
        $normalized .= '/';
    }
    $query = array_key_exists('query', $loc_parts) ? '?' . (string) $loc_parts['query'] : ($location_path === '' && isset($base_parts['query']) ? '?' . (string) $base_parts['query'] : '');
    $fragment = array_key_exists('fragment', $loc_parts) ? '#' . (string) $loc_parts['fragment'] : '';
    return $origin . $normalized . $query . $fragment;
}

/**
 * دانلود یک URL در مسیر مقصد به‌صورت stream؛ TLS و میزبان گواهی بررسی می‌شوند، DNS به IP عمومی pin می‌شود و
 * هر redirect جداگانه اعتبارسنجی می‌شود (حداکثر ۵، بدون downgrade از HTTPS).
 * $opts: user_agent، referer، timeout
 * خروجی: ['ok' => bool, 'size' => int, 'error' => string, 'http' => int]
 */
function pz_download($url, $destination, array $opts = []) {
    $url = trim((string) $url);
    if (!pz_valid_url($url)) {
        return ['ok' => false, 'size' => 0, 'error' => 'invalid or non-public url', 'http' => 0];
    }
    $user_agent = isset($opts['user_agent']) && $opts['user_agent'] !== '' ? (string) $opts['user_agent'] : pz_browser_user_agent();
    $referer = isset($opts['referer']) ? (string) $opts['referer'] : '';
    if ($referer === '') {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $referer = $host !== '' ? ((string) parse_url($url, PHP_URL_SCHEME) ?: 'https') . '://' . $host . '/' : '';
    }
    $timeout = isset($opts['timeout']) ? max(10, (int) $opts['timeout']) : 1800;
    $handle = @fopen($destination, 'wb');
    if (!$handle) {
        return ['ok' => false, 'size' => 0, 'error' => 'cannot write ' . basename($destination), 'http' => 0];
    }
    $http = 0;
    $error = '';
    $success = false;
    if (function_exists('curl_init')) {
        $current = $url;
        $seen = [];
        $deadline = microtime(true) + $timeout;
        $redirect_codes = [301, 302, 303, 307, 308];
        for ($redirects = 0; $redirects <= 5; $redirects++) {
            $details = pz_url_details($current);
            if (empty($details)) {
                $error = 'redirect target is not a public HTTP(S) URL';
                break;
            }
            if (isset($seen[$current])) {
                $error = 'redirect loop detected';
                break;
            }
            $seen[$current] = true;
            if ($redirects > 0) {
                ftruncate($handle, 0);
                rewind($handle);
            }
            $location = '';
            $remaining = max(1, (int) ceil($deadline - microtime(true)));
            $options = [
                CURLOPT_FILE             => $handle,
                CURLOPT_RETURNTRANSFER   => false,
                CURLOPT_FOLLOWLOCATION   => false,
                CURLOPT_PROTOCOLS        => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS  => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT   => min(30, $remaining),
                CURLOPT_TIMEOUT          => $remaining,
                CURLOPT_FAILONERROR      => true,
                CURLOPT_SSL_VERIFYPEER   => true,
                CURLOPT_SSL_VERIFYHOST   => 2,
                CURLOPT_USERAGENT        => $user_agent,
                CURLOPT_REFERER          => $referer,
                CURLOPT_HTTPHEADER       => ['Accept: */*', 'Accept-Language: fa,en;q=0.8'],
                CURLOPT_HEADERFUNCTION   => function ($ch, $header) use (&$location) {
                    if (stripos($header, 'Location:') === 0) {
                        $location = trim(substr($header, 9));
                    }
                    return strlen($header);
                },
            ];
            $pin_options = pz_curl_pin_options($details);
            if ($pin_options === false) {
                $error = 'secure DNS pinning is unavailable';
                break;
            }
            foreach ($pin_options as $option => $value) {
                $options[$option] = $value;
            }
            $ch = curl_init($current);
            if (!curl_setopt_array($ch, $options)) {
                $error = 'secure cURL options could not be applied';
                if (PHP_VERSION_ID < 80000) {
                    curl_close($ch);
                }
                break;
            }
            $done = curl_exec($ch);
            $error = curl_error($ch);
            $errno = curl_errno($ch);
            $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if (PHP_VERSION_ID < 80000) {
                curl_close($ch);
            }
            if ($done === false || $errno !== 0) {
                if ($errno === 22 || ($http >= 400 && $error === '')) {
                    $error = 'HTTP ' . $http . ' از سرور مبدأ' . ($http === 403 ? ' (دسترسی این سرور به فایل مسدود شده)' : ($http === 404 ? ' (فایل در مبدأ نیست)' : ''));
                } elseif ($errno === 28) {
                    $error = 'زمان انتظار تمام شد (' . $error . ')';
                } elseif ($errno === 6 || $errno === 7) {
                    $error = 'اتصال به سرور مبدأ برقرار نشد (' . $error . ')';
                }
                break;
            }
            if (in_array($http, $redirect_codes, true)) {
                if ($location === '') {
                    $error = 'ریدایرکت مقصد مشخصی ندارد';
                    break;
                }
                if ($redirects >= 5) {
                    $error = 'حداکثر ۵ ریدایرکت مجاز است';
                    break;
                }
                $next = pz_absolute_redirect_url($location, $current);
                $from = pz_url_details($current);
                $to = pz_url_details($next);
                if (empty($to) || (!empty($from) && $from['scheme'] === 'https' && $to['scheme'] !== 'https')) {
                    $error = 'مقصد ریدایرکت خصوصی، نامعتبر یا بدون HTTPS است';
                    break;
                }
                $current = $next;
                continue;
            }
            if ($http < 200 || $http >= 300) {
                $error = 'HTTP ' . $http;
                break;
            }
            $success = true;
            break;
        }
    } else {
        // Stream fallback is safe only for a literal public IP; hostnames require cURL DNS pinning.
        $details = pz_url_details($url);
        if (empty($details) || !filter_var($details['host'], FILTER_VALIDATE_IP)) {
            $error = 'secure cURL DNS pinning is required for hostname downloads';
        } else {
            $context = stream_context_create([
                'http' => ['timeout' => $timeout, 'follow_location' => 0, 'max_redirects' => 0, 'user_agent' => $user_agent, 'header' => ($referer !== '' ? "Referer: {$referer}\r\n" : '')],
                'ssl'  => ['verify_peer' => true, 'verify_peer_name' => true],
            ]);
            unset($http_response_header);
            $source = @fopen($url, 'rb', false, $context);
            if (!$source) {
                $error = 'cannot open url';
            } else {
                $response_headers = isset($http_response_header) ? (array) $http_response_header : [];
                foreach ($response_headers as $header) {
                    if (preg_match('#^HTTP/[^ ]+\s+(\d{3})#i', (string) $header, $match)) {
                        $http = (int) $match[1];
                    }
                }
                if ($http >= 200 && $http < 300 && stream_copy_to_stream($source, $handle) !== false) {
                    $success = true;
                } else {
                    $error = 'HTTP ' . $http;
                }
                fclose($source);
            }
        }
    }

    fclose($handle);
    if (!$success) {
        @unlink($destination);
        return ['ok' => false, 'size' => 0, 'error' => $error !== '' ? $error : 'download failed', 'http' => $http];
    }
    clearstatcache(true, $destination);
    $size = (int) @filesize($destination);
    if ($size <= 0) {
        @unlink($destination);
        return ['ok' => false, 'size' => 0, 'error' => 'empty file', 'http' => $http];
    }
    return ['ok' => true, 'size' => $size, 'error' => '', 'http' => $http];
}

/** نوع واقعی فایل از روی بایت‌های اول */
function pz_sniff($path) {
    $head = @file_get_contents($path, false, null, 0, 16);
    if ($head === false || strlen($head) < 4) {
        return '';
    }
    if (substr($head, 0, 3) === 'ID3') {
        return 'mp3';
    }
    if (ord($head[0]) === 0xFF && (ord($head[1]) & 0xE0) === 0xE0) {
        return 'mp3';
    }
    if (substr($head, 4, 4) === 'ftyp') {
        return 'mp4';
    }
    if (substr($head, 0, 3) === "\xFF\xD8\xFF") {
        return 'jpg';
    }
    if (substr($head, 0, 8) === "\x89PNG\r\n\x1a\n") {
        return 'png';
    }
    if (substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WEBP') {
        return 'webp';
    }
    if (preg_match('/^\s*<(!doctype|html|\?xml|head|body)/i', $head)) {
        return 'html';
    }
    return '';
}

/**
 * دانلود + بررسی نوع فایل؛ اگر محتوا با نوع موردانتظار نخواند (مثلاً صفحه‌ی HTML خطا) فایل پاک می‌شود
 * $kinds: audio | video | image
 */
function pz_download_checked($url, $destination, array $kinds, array $opts = []) {
    $result = pz_download($url, $destination, $opts);
    if (!$result['ok']) {
        return $result;
    }

    $map = [
        'audio' => ['mp3'],
        'video' => ['mp4'],
        'image' => ['jpg', 'png', 'webp'],
    ];
    $sniff = pz_sniff($destination);
    $okay  = false;
    foreach ($kinds as $kind) {
        if (isset($map[$kind]) && in_array($sniff, $map[$kind], true)) {
            $okay = true;
            break;
        }
    }
    if (!$okay) {
        @unlink($destination);
        return ['ok' => false, 'size' => 0, 'error' => 'downloaded content is not ' . implode('/', $kinds) . ($sniff !== '' ? " ({$sniff})" : ''), 'http' => $result['http']];
    }

    return $result;
}

/**
 * آماده‌سازی کاور برای تگ‌نویسی: اگر در config.php فعال باشد، لوگوی سایت یک بار روی همان فایل کاور می‌نشیند
 * (هر مسیر فقط یک بار در هر اجرا؛ آلبوم با ۳۰ قطعه هم یک بار پردازش می‌شود)
 * خروجی: ['path' => مسیر کاور, 'watermark' => null | ['ok' => bool, 'note' => متن فارسی, 'logo_width' => int, 'variant' => string]]
 */
function pz_cover_prepare($cover) {
    static $done = [];
    $cover = (string) $cover;
    $out   = ['path' => $cover, 'watermark' => null];
    if ($cover === '' || !is_readable($cover)) {
        return $out;
    }
    if (isset($done[$cover])) {
        return $done[$cover];
    }
    $opts = bm_wm_options_from_globals('dl');
    if (!empty($opts['enabled'])) {
        $result           = bm_wm_apply($cover, $cover, $opts);
        $out['watermark'] = [
            'ok'         => !empty($result['ok']) && empty($result['skipped']),
            'note'       => bm_wm_describe($result),
            'logo_width' => isset($result['logo_width']) ? (int) $result['logo_width'] : 0,
            'variant'    => isset($result['variant']) ? (string) $result['variant'] : '',
        ];
    }
    $done[$cover] = $out;
    return $out;
}

/**
 * پسوند کیفیت در نام فایل/پوشه (همان قاعده‌ی ربات، bm_dl_quality_suffix در bot/script.php):
 * کیفیت اصلی 320 بدون پسوند «Artist - Song.mp3»، کیفیت 128 با « [128]» → «Artist - Song [128].mp3»
 * فقط برای وقتی که فرستنده نام فایل را نفرستاده باشد (file_320 / file_128 / folder_* / zip_*)
 */
function pz_quality_suffix($quality) {
    return (string) $quality === '128' ? ' [128]' : '';
}

/**
 * نوشتن تگ ID3v2.3 با getID3 (همان قالب music.php): عنوان، خواننده، آلبوم، سال، کاور (با لوگوی سایت) و متن ترانه
 * $tags: title, artist, [album], [track], [year], [cover = مسیر فایل تصویر؛ اگر واترمارک فعال باشد اول لوگو روی آن می‌نشیند],
 *        [lyrics = متن ساده‌ی ترانه → فریم USLT که پلیرها به‌عنوان Lyrics نشان می‌دهند؛ خالی = بدون تگ متن]
 * خروجی: ['ok' => bool, 'warnings' => [], 'errors' => [], 'watermark' => خروجی pz_cover_prepare یا null, 'lyrics' => bool]
 */
function pz_write_mp3_tags($path, array $tags) {
    require_once __DIR__ . '/getid3/getid3.php';
    require_once __DIR__ . '/getid3/write.php';

    $encoding = 'UTF-8';
    $getID3   = new getID3();
    $getID3->setOption(['encoding' => $encoding]);

    $writer                    = new getID3_writetags();
    $writer->filename          = $path;
    $writer->tagformats        = ['id3v2.3'];
    $writer->overwrite_tags    = true;
    $writer->remove_other_tags = true;
    $writer->tag_encoding      = $encoding;

    $title  = isset($tags['title']) ? (string) $tags['title'] : '';
    $artist = isset($tags['artist']) ? (string) $tags['artist'] : '';
    $album  = isset($tags['album']) && $tags['album'] !== '' ? (string) $tags['album'] : ($title . ' Single');
    $track  = isset($tags['track']) ? (int) $tags['track'] : 0;
    $year   = isset($tags['year']) && $tags['year'] !== '' ? (string) $tags['year'] : date('Y');

    $data = [
        'title'                  => [trim($title . ' ' . PZ_BRAND)],
        'artist'                 => [$artist],
        'album'                  => [trim($album . ' ' . PZ_BRAND)],
        'year'                   => [$year],
        'genre'                  => [PZ_BRAND],
        'encoded_by'             => [PZ_BRAND],
        'comment'                => [PZ_BRAND],
        'publisher'              => [PZ_BRAND],
        'subtitle'               => [PZ_BRAND],
        'track_number'           => [(string) $track],
        'popularimeter'          => ['email' => PZ_BRAND, 'rating' => 255, 'data' => 0],
        'unique_file_identifier' => ['ownerid' => PZ_BRAND, 'data' => md5($path . microtime(true))],
    ];

    // متن ترانه (USLT): getID3 متن غیرلاتین را خودش به UTF-16 (encodingid 1) تبدیل می‌کند؛ خط‌ها با \n
    $lyrics = isset($tags['lyrics']) ? trim(str_replace(["\r\n", "\r"], "\n", (string) $tags['lyrics'])) : '';
    if ($lyrics !== '') {
        $data['unsynchronised_lyric'] = [$lyrics];
    }

    $cover     = isset($tags['cover']) ? (string) $tags['cover'] : '';
    $prepared  = pz_cover_prepare($cover);
    $cover     = $prepared['path'];
    if ($cover !== '' && is_readable($cover)) {
        $image = @file_get_contents($cover);
        $mime  = pz_sniff($cover);
        $mime  = $mime === 'png' ? 'image/png' : ($mime === 'webp' ? 'image/webp' : 'image/jpeg');
        if ($image !== false && $image !== '') {
            $data['attached_picture'] = [[
                'data'          => $image,
                'picturetypeid' => 3,
                'description'   => 'cover',
                'mime'          => $mime,
            ]];
        }
    }

    $writer->tag_data = $data;
    $written          = $writer->WriteTags();

    return [
        'ok'        => (bool) $written,
        'warnings'  => array_map('strval', (array) $writer->warnings),
        'errors'    => array_map('strval', (array) $writer->errors),
        'watermark' => $prepared['watermark'],
        'lyrics'    => $lyrics !== '',
    ];
}

/**
 * زیپ کردن فایل‌های یک پوشه (بدون زیرپوشه) در $zip_path
 * خروجی: ['ok' => bool, 'size' => int, 'count' => int, 'error' => string]
 */
function pz_zip_dir($dir, $zip_path) {
    if (!class_exists('ZipArchive')) {
        return ['ok' => false, 'size' => 0, 'count' => 0, 'error' => 'ZipArchive is not available on this host'];
    }
    $files = [];
    foreach (scandir($dir) as $entry) {
        if ($entry === '.' || $entry === '..' || !is_file($dir . '/' . $entry)) {
            continue;
        }
        $files[] = $entry;
    }
    sort($files, SORT_NATURAL | SORT_FLAG_CASE);
    if (empty($files)) {
        return ['ok' => false, 'size' => 0, 'count' => 0, 'error' => 'folder is empty'];
    }

    @unlink($zip_path);
    $zip = new ZipArchive();
    if ($zip->open($zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        return ['ok' => false, 'size' => 0, 'count' => 0, 'error' => 'cannot create zip'];
    }
    foreach ($files as $entry) {
        $zip->addFile($dir . '/' . $entry, $entry);
        // فایل‌های MP3 فشرده نمی‌شوند؛ بدون فشرده‌سازی سریع‌تر ساخته می‌شود
        if (method_exists($zip, 'setCompressionName') && defined('ZipArchive::CM_STORE')) {
            $zip->setCompressionName($entry, ZipArchive::CM_STORE);
        }
    }
    $zip->close();
    clearstatcache(true, $zip_path);

    $size = (int) @filesize($zip_path);
    return ['ok' => $size > 0, 'size' => $size, 'count' => count($files), 'error' => $size > 0 ? '' : 'zip is empty'];
}

/** توضیح کوتاه نتیجه‌ی تگ برای گزارش */
function pz_tag_note(array $tag_result) {
    if ($tag_result['ok']) {
        return '';
    }
    return 'tags: ' . implode(' ; ', array_slice($tag_result['errors'], 0, 2));
}
