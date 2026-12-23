<?php
/**
 * سایت مبدأ (بیاتوموزیک) — خواندن مستقیم صفحه‌ی آهنگ و فهرست آیتم‌های جدید، بدون API
 *
 * بیاتوموزیک آذر ۱۴۰۵ از وردپرس به Next.js منتقل شد:
 *   - فید /feed دیگر وجود ندارد → آیتم‌های جدید از نقشه‌ی سایت «آهنگ‌های تازه» (new-sitemap.xml) خوانده می‌شوند
 *     (bm_source_feed_items: RSS، Atom و sitemap را می‌فهمد؛ فهرست آدرس‌ها در config.php: $bot_feed_urls)
 *   - آدرس پست‌ها /{id}/{slug} شد و API قدیمی (api.wintheme.ir/b2m.php) صفحه‌های جدید را نمی‌خواند
 *     (نام خواننده خالی، لینک‌های 320/128 خالی) → bm_source_read خودِ صفحه را می‌خواند:
 *       JSON-LD صفحه (schema.org MusicRecording: نام آهنگ/خواننده، نام انگلیسی، کاور، ژانر، تاریخ)
 *       + لینک‌های «کیفیت ۳۲۰ / ۱۲۸» + ترانه‌سرا/آهنگساز/تنظیم/میکس + «حس و حال» + متن ترانه
 *     خروجی همان شکل پاسخ API است تا script.php بدون تغییر ادامه دهد.
 *
 * script.php: $bot_source_parser در config.php — 'auto' (صفحه، اگر نشد API) | 'page' | 'api'
 * آزمایش: bot/source-test.php?url=…  (و ?feed=1 برای فهرست آیتم‌های جدید)
 */

if (!defined('ABSPATH')) {
    exit;
}

/** User-Agent مرورگر (بدون کلمه‌ی bot؛ CDN سایت مبدأ درخواست‌های غیرمرورگر را گاهی رد می‌کند) */
function bm_source_user_agent() {
    return 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36';
}

/**
 * کلید میزبان مجاز برای دریافت صفحه‌ی مبدأ؛ فقط HTTP(S) روی پورت استاندارد و بدون userinfo.
 * www و دامنه‌ی ریشه یک مبدأ حساب می‌شوند تا ریدایرکت canonical عادی کار کند.
 */
function bm_source_host_key($url) {
    $parts = @parse_url(trim((string) $url));
    if (!is_array($parts) || empty($parts['host']) || !empty($parts['user']) || !empty($parts['pass'])) {
        return '';
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    if (!in_array($scheme, ['http', 'https'], true)) {
        return '';
    }
    if (isset($parts['port']) && !(($scheme === 'http' && (int) $parts['port'] === 80) || ($scheme === 'https' && (int) $parts['port'] === 443))) {
        return '';
    }
    $host = strtolower(rtrim(trim((string) $parts['host'], '[]'), '.'));
    if ($host === '' || $host === 'localhost' || preg_match('/\.(?:localhost|local|internal|test|invalid)$/i', $host)) {
        return '';
    }
    if (filter_var($host, FILTER_VALIDATE_IP)
        && !filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        return '';
    }
    if (!filter_var($host, FILTER_VALIDATE_IP)
        && !preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))*$/i', $host)) {
        return '';
    }
    return preg_replace('/^www\./i', '', $host);
}

/** میزبان‌های مبدأ از تنظیمات فعلی؛ تغییر منبع فقط با تغییر تنظیمات مورداعتماد ممکن است. */
function bm_source_allowed_host_keys() {
    global $bot_feed_urls, $rssFeedUrl, $bot_source_artist_url, $bot_source_artist_video_url,
        $bot_source_artist_album_url, $bot_source_artist_podcast_url, $bot_source_artist_remix_url,
        $bot_source_madahi_url, $bot_fullarchive_sitemap, $bot_auto_video_url, $bot_auto_album_url;

    $urls = [];
    foreach ([$bot_feed_urls, $rssFeedUrl, $bot_source_artist_url, $bot_source_artist_video_url,
        $bot_source_artist_album_url, $bot_source_artist_podcast_url, $bot_source_artist_remix_url,
        $bot_source_madahi_url, $bot_fullarchive_sitemap, $bot_auto_video_url, $bot_auto_album_url] as $value) {
        foreach (is_array($value) ? $value : [$value] as $url) {
            if (is_string($url) && trim($url) !== '') {
                $urls[] = trim($url);
            }
        }
    }
    // سازگاری برای configهای قدیمی که هنوز آدرس‌های صریح مبدأ را تعریف نکرده‌اند.
    $urls[] = 'https://www.mybia2music.com/';

    $hosts = [];
    foreach ($urls as $url) {
        $key = bm_source_host_key($url);
        if ($key !== '') {
            $hosts[$key] = true;
        }
    }
    return array_keys($hosts);
}

/** تنها URLهای مبدأ تعریف‌شده در config (به‌علاوه‌ی www/apex همان دامنه) قابل درخواست هستند. */
function bm_source_url_is_allowed($url) {
    $scheme = strtolower((string) parse_url(trim((string) $url), PHP_URL_SCHEME));
    $key = bm_source_host_key($url);
    return $scheme === 'https' && $key !== '' && in_array($key, bm_source_allowed_host_keys(), true);
}


/** Classify literal IPv4/IPv6 addresses, including IPv4-mapped and NAT64 forms. */
function bm_source_public_ip($ip) {
    $ip = trim((string) $ip, '[]');
    if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
        return false;
    }
    $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        return filter_var($ip, FILTER_VALIDATE_IP, $flags | FILTER_FLAG_IPV4) !== false;
    }
    if (!function_exists('inet_pton') || !function_exists('inet_ntop')) {
        return false;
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
        || substr($packed, 0, 2) === "\x20\x02"
        || substr($packed, 0, 4) === "\x20\x01\x00\x00"
        || (ord($packed[0]) & 0xe0) !== 0x20) {
        return false;
    }
    return filter_var($ip, FILTER_VALIDATE_IP, $flags | FILTER_FLAG_IPV6) !== false;
}

/** Public-only DNS resolution used to pin every outbound cURL request. */
function bm_source_resolve_public_ips($host) {
    static $cache = [];
    $host = strtolower(rtrim(trim((string) $host, '[]'), '.'));
    if ($host === '') {
        return [];
    }
    if (array_key_exists($host, $cache)) {
        return $cache[$host];
    }
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        return $cache[$host] = (bm_source_public_ip($host) ? [$host] : []);
    }
    if ($host === 'localhost' || preg_match('/\.(?:localhost|local|internal|test|invalid|home|lan|onion)$/i', $host)
        || !preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))*$/i', $host)) {
        return $cache[$host] = [];
    }

    $addresses = [];
    $unsafe = false;
    if (function_exists('dns_get_record')) {
        $types = defined('DNS_A') ? DNS_A : 1;
        if (defined('DNS_AAAA')) {
            $types |= DNS_AAAA;
        }
        $records = @dns_get_record($host, $types);
        foreach ((array) $records as $record) {
            foreach (['ip', 'ipv6'] as $field) {
                if (!empty($record[$field])) {
                    $ip = trim((string) $record[$field], '[]');
                    if (!bm_source_public_ip($ip)) {
                        $unsafe = true;
                    } else {
                        $addresses[] = $ip;
                    }
                }
            }
        }
    }
    if ($unsafe) {
        return $cache[$host] = [];
    }
    if (empty($addresses) && function_exists('gethostbynamel')) {
        foreach ((array) @gethostbynamel($host) as $ip) {
            if (!bm_source_public_ip($ip)) {
                $unsafe = true;
            } else {
                $addresses[] = (string) $ip;
            }
        }
    }
    if ($unsafe || empty($addresses)) {
        return $cache[$host] = [];
    }
    return $cache[$host] = array_values(array_unique($addresses));
}

/** HTTPS URL details plus public DNS answers; allow_external is only for public, untrusted media URLs. */
function bm_source_url_details($url, $allow_external = false) {
    if (!is_string($url) || $url === '' || strlen($url) > 4096
        || !preg_match('#^https://#i', $url) || filter_var($url, FILTER_VALIDATE_URL) === false) {
        return [];
    }
    $parts = @parse_url($url);
    if (!is_array($parts) || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
        return [];
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $port = isset($parts['port']) ? (int) $parts['port'] : 443;
    if ($scheme !== 'https' || $port !== 443 || (!$allow_external && !bm_source_url_is_allowed($url))) {
        return [];
    }
    $curl_host = strtolower(trim((string) $parts['host'], '[]'));
    $normalized_host = strtolower(rtrim($curl_host, '.'));
    if ($curl_host !== $normalized_host) {
        return []; // keep the CURLOPT_RESOLVE name identical to the URL authority
    }
    $addresses = bm_source_resolve_public_ips($normalized_host);
    if (empty($addresses)) {
        return [];
    }
    return [
        'parts' => $parts,
        'scheme' => $scheme,
        'host' => $curl_host,
        'normalized_host' => $normalized_host,
        'port' => $port,
        'addresses' => $addresses,
    ];
}

/** cURL options that prevent proxy bypass and bind the validated hostname to one public IP. */
function bm_source_curl_pin_options(array $details) {
    if (empty($details['host']) || empty($details['addresses']) || !defined('CURLOPT_PROXY')) {
        return false;
    }
    $options = [CURLOPT_PROXY => '']; // do not allow environment-configured proxies to bypass DNS pinning
    if (filter_var($details['normalized_host'], FILTER_VALIDATE_IP)) {
        return $options;
    }
    if (!defined('CURLOPT_RESOLVE')) {
        return false; // fail closed when this libcurl cannot pin hostname resolution
    }
    $ip = (string) reset($details['addresses']);
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        $ip = '[' . $ip . ']';
    }
    $options[CURLOPT_RESOLVE] = [$details['host'] . ':' . (int) $details['port'] . ':' . $ip];
    return $options;
}

function bm_source_pin_curl($ch, $url, $allow_external = false) {
    if (!function_exists('curl_setopt') || !function_exists('bm_source_url_details')) {
        return false;
    }
    $details = bm_source_url_details((string) $url, (bool) $allow_external);
    $options = empty($details) ? false : bm_source_curl_pin_options($details);
    if ($options === false) {
        return false;
    }
    foreach ($options as $option => $value) {
        if (!@curl_setopt($ch, $option, $value)) {
            return false;
        }
    }
    return true;
}

/**
 * شناسه‌ی پایدار یک لینک مبدأ برای جلوگیری از تکرار بین auto، ارسال دستی، آرشیو و پست‌ساز.
 * آدرس‌های /{id}/{slug} با شناسه‌ی عددی یکسان، حتی با www، http/https، اسلاگ متفاوت یا query، یک اثر حساب می‌شوند.
 * برای سایر URLها فقط میزبان/مسیر و پارامترهای غیررهگیری نرمال می‌شوند؛ عنوان‌های یکسانِ منابع متفاوت همچنان طبق
 * گزینه‌ی same_title فعلی مدیریت می‌شوند و این تابع آن رفتار را تغییر نمی‌دهد.
 */
if (!function_exists('bm_source_identity')) {
    function bm_source_identity($url) {
        $url = trim(html_entity_decode((string) $url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if (strpos($url, '//') === 0) {
            $url = 'https:' . $url;
        }
        if (!preg_match('#^https?://#i', $url)) {
            return '';
        }
        $parts = @parse_url($url);
        if (!is_array($parts) || empty($parts['host'])) {
            return '';
        }

        $host = strtolower(rtrim((string) $parts['host'], '.'));
        $host = preg_replace('/^www\./i', '', $host);
        $port = isset($parts['port']) ? (int) $parts['port'] : 0;
        $scheme = strtolower((string) (isset($parts['scheme']) ? $parts['scheme'] : 'https'));
        if (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)) {
            $port = 0;
        }
        $authority = $host . ($port > 0 ? ':' . $port : '');
        $path = isset($parts['path']) ? rawurldecode((string) $parts['path']) : '/';
        $path = preg_replace('#/+#', '/', $path);
        if (!is_string($path) || $path === '') {
            $path = '/';
        }

        // سایت مبدأ از شناسه‌ی عددی در مسیر پست استفاده می‌کند؛ اسلاگ/دامنه‌ی www/پارامترها شناسه را عوض نمی‌کنند.
        if (preg_match('#^/(\d{4,})(?:/[^/]+)?/?$#u', $path, $match)) {
            return $authority . '|post:' . $match[1];
        }

        $path = $path === '/' ? '/' : rtrim($path, '/');
        $query = [];
        if (!empty($parts['query'])) {
            parse_str((string) $parts['query'], $query);
            foreach (array_keys($query) as $key) {
                if (preg_match('/^(?:utm_.+|fbclid|gclid|yclid|ref|referrer)$/i', (string) $key)) {
                    unset($query[$key]);
                }
            }
            ksort($query);
        }
        $query_string = $query ? http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '';
        return $authority . $path . ($query_string !== '' ? '?' . $query_string : '');
    }
}

/**
 * گرفتن قفل سراسری دیتابیس روی یک منبع؛ GET_LOCK بین درخواست‌های مستقل WordPress مشترک است و با مرگ پروسه آزاد می‌شود.
 * در صورت نبودن قفل یا اشغال‌بودن آن، caller باید ارسال را متوقف کند (هرگز بدون قفل ادامه ندهد).
 */
if (!function_exists('bm_source_lock_name')) {
    function bm_source_lock_name($identity) {
        global $wpdb;
        $scope = (string) (isset($wpdb->dbname) ? $wpdb->dbname : '') . '|'
            . (string) (isset($wpdb->prefix) ? $wpdb->prefix : '') . '|' . (string) $identity;
        return 'bm_src_' . substr(hash('sha256', $scope), 0, 56); // سقف نام قفل در MySQL/MariaDB: 64 بایت
    }

    function bm_source_lock_hold($url, $timeout = 10) {
        global $wpdb;
        $identity = bm_source_identity($url);
        if ($identity === '') {
            return false;
        }
        $lock = bm_source_lock_name($identity);
        if (!empty($GLOBALS['bm_source_locks'][$lock])) {
            return true;
        }
        $timeout = max(0, min(30, (int) $timeout));
        $got = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock, $timeout));
        if ((string) $got !== '1') {
            return false;
        }
        if (!isset($GLOBALS['bm_source_locks']) || !is_array($GLOBALS['bm_source_locks'])) {
            $GLOBALS['bm_source_locks'] = [];
        }
        $GLOBALS['bm_source_locks'][$lock] = true;
        if (empty($GLOBALS['bm_source_locks_shutdown_registered'])) {
            $GLOBALS['bm_source_locks_shutdown_registered'] = true;
            register_shutdown_function('bm_source_lock_release_all');
        }
        return true;
    }

    function bm_source_lock_release_all() {
        global $wpdb;
        foreach ((array) ($GLOBALS['bm_source_locks'] ?? []) as $lock => $held) {
            if ($held) {
                $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', (string) $lock));
            }
        }
        $GLOBALS['bm_source_locks'] = [];
    }
}

/**
 * پیدا کردن پست‌های ساخته‌شده از چند URL مبدأ با کلید canonical، و نیز تطبیق پست‌های قدیمی که فقط _bm_source_url دارند.
 * خروجی: [شناسه‌ی منبع نرمال‌شده => ID پست]؛ برای فهرست آرشیو یک پرس‌وجو است تا بررسی صفحه‌ای کند نشود.
 */
if (!function_exists('bm_source_post_ids_by_urls')) {
    function bm_source_post_ids_by_urls(array $urls) {
        global $wpdb;
        $targets = [];
        $keys = [];
        $raw_urls = [];
        $post_ids = [];

        foreach ($urls as $url) {
            $url = trim((string) $url);
            $identity = bm_source_identity($url);
            if ($identity === '') {
                continue;
            }
            $targets[$identity] = true;
            $keys[$identity] = true;
            $raw_urls[$url] = true;
            if (function_exists('esc_url_raw')) {
                $raw_urls[esc_url_raw($url)] = true;
            }

            $parts = @parse_url($url);
            if (is_array($parts) && !empty($parts['host'])) {
                $host = strtolower(rtrim((string) $parts['host'], '.'));
                $host = preg_replace('/^www\./i', '', $host);
                $port = isset($parts['port']) ? (int) $parts['port'] : 0;
                $scheme = strtolower((string) (isset($parts['scheme']) ? $parts['scheme'] : 'https'));
                if (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)) {
                    $port = 0;
                }
                $authority = $host . ($port > 0 ? ':' . $port : '');
                $path = isset($parts['path']) ? (string) $parts['path'] : '/';
                $path = $path === '' ? '/' : $path;
                $path_variants = [$path, rtrim($path, '/')];
                if ($path !== '/') {
                    $path_variants[] = rtrim($path, '/') . '/';
                }
                foreach (array_unique($path_variants) as $path_variant) {
                    $raw_urls['http://' . $authority . $path_variant] = true;
                    $raw_urls['https://' . $authority . $path_variant] = true;
                    $raw_urls['http://www.' . $authority . $path_variant] = true;
                    $raw_urls['https://www.' . $authority . $path_variant] = true;
                }
            }
            if (preg_match('/\|post:(\d+)$/', $identity, $id_match)) {
                $post_ids[$id_match[1]] = true;
            }
        }

        if (!$targets) {
            return [];
        }

        $groups = [];
        $args = [];
        $key_values = array_keys($keys);
        if ($key_values) {
            $groups[] = "(m.meta_key = '_bm_source_key' AND m.meta_value IN (" . implode(', ', array_fill(0, count($key_values), '%s')) . '))';
            $args = array_merge($args, $key_values);
        }
        $raw_values = array_values(array_filter(array_keys($raw_urls), 'strlen'));
        if ($raw_values) {
            $groups[] = "(m.meta_key = '_bm_source_url' AND m.meta_value IN (" . implode(', ', array_fill(0, count($raw_values), '%s')) . '))';
            $args = array_merge($args, $raw_values);
        }
        if ($post_ids) {
            $id_ors = [];
            foreach (array_keys($post_ids) as $id) {
                $id_ors[] = 'm.meta_value LIKE %s';
                $args[] = '%/' . $id . '/%';
                $id_ors[] = 'm.meta_value LIKE %s';
                $args[] = '%/' . $id . '?%';
                $id_ors[] = 'm.meta_value LIKE %s';
                $args[] = '%/' . $id;
            }
            $groups[] = "(m.meta_key = '_bm_source_url' AND (" . implode(' OR ', $id_ors) . '))';
        }
        if (!$groups) {
            return [];
        }

        $sql = "SELECT p.ID, m.meta_key, m.meta_value FROM {$wpdb->posts} p
                INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
                WHERE p.post_type = 'post' AND p.post_status IN ('publish', 'draft', 'pending', 'future')
                  AND (" . implode(' OR ', $groups) . ') ORDER BY p.ID ASC';
        $found = $wpdb->get_results($wpdb->prepare($sql, $args));
        $out = [];
        foreach ((array) $found as $hit) {
            $identity = (string) $hit->meta_key === '_bm_source_key'
                ? (string) $hit->meta_value
                : bm_source_identity((string) $hit->meta_value);
            if ($identity !== '' && isset($targets[$identity]) && !isset($out[$identity])) {
                $out[$identity] = (int) $hit->ID;
            }
        }
        return $out;
    }
}

/**
 * GET با cURL؛ خروجی: ['body', 'code', 'error', 'url' (آدرس نهایی بعد از ریدایرکت)]
 * هر آدرس در یک اجرا فقط یک بار از شبکه خوانده می‌شود (پاسخ‌های موفق چند آدرس آخر در حافظه می‌مانند): auto.php نوع صفحه را
 * قبل از ثبت می‌پرسد و بعد script.php / bot/media.php همان صفحه را دوباره می‌خوانند — بدون این حافظه دو بار دانلود می‌شد.
 *
 * $opts (اختیاری): 'accept' => هدر Accept دلخواه (مثلاً برای XML)، 'headers' => فقط Authorization/X-API-Key/X-API-Token،
 *                  'http1' => true (اجبار HTTP/1.1 — بعضی سرورها با HTTP/2 و cURL قدیمی خطای PROTOCOL_ERROR می‌دهند)،
 *                  'memo' => false (بدون حافظه‌ی پاسخ؛ برای تلاش دوباره)، 'max_bytes' => سقف پاسخ.
 */
function bm_source_http_get($url, $timeout = 40, array $opts = []) {
    static $memo = [];
    $url      = trim((string) $url);
    $use_memo = !array_key_exists('memo', $opts) || !empty($opts['memo']);
    $allow_external = !empty($opts['allow_external']);
    $max_bytes = isset($opts['max_bytes']) ? max(1024, min(33554432, (int) $opts['max_bytes'])) : 16777216;
    $accept = !empty($opts['accept']) && is_string($opts['accept']) ? trim($opts['accept']) : 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8';
    if ($accept === '' || strlen($accept) > 512 || preg_match('/[\r\n\x00]/', $accept)) {
        $accept = 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8';
    }
    $custom_headers = [];
    if (isset($opts['headers']) && is_array($opts['headers'])) {
        foreach ($opts['headers'] as $name => $value) {
            $name = is_string($name) ? trim($name) : '';
            $value = is_scalar($value) ? trim((string) $value) : '';
            if (!preg_match('/^(?:Authorization|X-API-Key|X-API-Token)$/i', $name)
                || $value === '' || strlen($value) > 2048 || preg_match('/[\r\n\x00]/', $value)) {
                continue;
            }
            $custom_headers[] = $name . ': ' . $value;
        }
    }
    $memo_key = $url . '|request:' . hash('sha256', $accept . "\n" . implode("\n", $custom_headers));
    $out      = ['body' => '', 'code' => 0, 'error' => '', 'url' => $url];
    if (!$allow_external && !bm_source_url_is_allowed($url)) {
        $out['error'] = 'آدرس خارج از دامنه‌های سایت مبدأ تعریف‌شده در تنظیمات است';
        return $out;
    }
    if (empty(bm_source_url_details($url, $allow_external))) {
        $out['error'] = 'مقصد HTTPS عمومی نیست یا DNS آن قابل pin کردن نیست';
        return $out;
    }
    if ($use_memo && isset($memo[$memo_key])) {
        return $memo[$memo_key];
    }
    if (!function_exists('curl_init')) {
        $out['error'] = 'cURL روی سرور فعال نیست';
        return $out;
    }

    $deadline = microtime(true) + max(1, (int) $timeout);
    $current  = $url;
    $seen     = [];
    $redirects = 0;
    $redirect_codes = [301, 302, 303, 307, 308];

    while (true) {
        if ((!$allow_external && !bm_source_url_is_allowed($current)) || empty($details = bm_source_url_details($current, $allow_external))) {
            $out['error'] = 'مقصد HTTPS عمومی یا مجاز نیست';
            return $out;
        }
        $pin_options = bm_source_curl_pin_options($details);
        if ($pin_options === false) {
            $out['error'] = 'امکان امن pin کردن DNS برای این مقصد وجود ندارد';
            return $out;
        }
        if (isset($seen[$current])) {
            $out['error'] = 'حلقه‌ی ریدایرکت شناسایی شد';
            return $out;
        }
        $seen[$current] = true;
        $location = '';
        $response_body = '';
        $too_large = false;
        $remaining = max(1, (int) ceil($deadline - microtime(true)));
        $request_headers = [
            'Accept: ' . $accept,
            'Accept-Language: fa-IR,fa;q=0.9,en;q=0.7',
        ];
        $origin_host = strtolower(rtrim((string) parse_url($url, PHP_URL_HOST), '.'));
        $current_host = strtolower(rtrim((string) parse_url($current, PHP_URL_HOST), '.'));
        if ($origin_host !== '' && hash_equals($origin_host, $current_host)) {
            $request_headers = array_merge($request_headers, $custom_headers);
        }
        $ch = curl_init($current);
        $options = [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => min(15, $remaining),
            CURLOPT_TIMEOUT        => $remaining,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_ENCODING       => '',
            CURLOPT_USERAGENT      => bm_source_user_agent(),
            CURLOPT_HTTPHEADER     => $request_headers,
            CURLOPT_HEADERFUNCTION => function ($handle, $header) use (&$location) {
                if (stripos($header, 'Location:') === 0) {
                    $location = trim(substr($header, 9));
                }
                return strlen($header);
            },
            CURLOPT_WRITEFUNCTION => function ($handle, $chunk) use (&$response_body, &$too_large, $max_bytes) {
                $length = strlen($chunk);
                if (strlen($response_body) + $length > $max_bytes) {
                    $too_large = true;
                    return 0;
                }
                $response_body .= $chunk;
                return $length;
            },
        ];
        foreach ($pin_options as $option => $value) {
            $options[$option] = $value;
        }
        if (!curl_setopt_array($ch, $options)) {
            if (PHP_VERSION_ID < 80000) {
                curl_close($ch);
            }
            $out['error'] = 'امکان اعمال تنظیمات امن cURL وجود ندارد';
            return $out;
        }
        if (!empty($opts['http1']) && defined('CURL_HTTP_VERSION_1_1')) {
            curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
        }
        $done  = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = $errno ? (string) curl_error($ch) : '';
        $code  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $final = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch); // از PHP 8 بی‌اثر و در 8.5 منسوخ است
        }
        $out['code'] = $code;
        $out['url']  = is_string($final) && $final !== '' ? $final : $current;
        if ($too_large) {
            $out['error'] = 'حجم پاسخ از سقف امن این درخواست بیشتر است';
            return $out;
        }
        if ($error !== '' || $done === false) {
            $out['error'] = $error !== '' ? $error : 'درخواست cURL ناموفق بود';
            return $out;
        }
        if (!in_array($code, $redirect_codes, true)) {
            $out['body'] = $response_body;
            break;
        }
        if ($location === '') {
            $out['error'] = 'پاسخ ریدایرکت مقصدی مشخص نکرد';
            return $out;
        }
        if ($redirects >= 8) {
            $out['error'] = 'حد مجاز ریدایرکت (۸) تمام شد';
            return $out;
        }
        $next = bm_source_abs_url($location, $out['url']);
        $from_scheme = strtolower((string) parse_url($out['url'], PHP_URL_SCHEME));
        $to_scheme   = strtolower((string) parse_url($next, PHP_URL_SCHEME));
        if ($to_scheme !== 'https' || (!$allow_external && !bm_source_url_is_allowed($next))) {
            $out['error'] = 'مقصد ریدایرکت خارج از مبدأ مجاز یا بدون HTTPS رد شد';
            return $out;
        }
        $current = $next;
        $redirects++;
    }

    if ($use_memo && $out['body'] !== '' && $out['error'] === '' && $out['code'] < 400) {
        if (count($memo) >= 6) {
            array_shift($memo); // صفحه‌های قطعه‌های یک آلبوم زیادند؛ فقط چند تای آخر نگه داشته می‌شود
        }
        $memo[$memo_key] = $out;
    }
    return $out;
}

/**
 * چند GET هم‌زمان (curl_multi) با همان تنظیمات bm_source_http_get — برای خواندن پنج فهرست یک هنرمند در آرشیو با یک رفت‌وبرگشت
 * خروجی: [url => ['body', 'code', 'error', 'url']] به همان ترتیب ورودی (حد ۱۶ MB برای هر پاسخ)؛ اگر curl_multi نبود، پشت‌سرهم خوانده می‌شود
 */
function bm_source_http_get_many(array $urls, $timeout = 40) {
    $out  = [];
    $urls = array_values(array_unique(array_filter(array_map('strval', $urls), 'strlen')));
    if (empty($urls)) {
        return $out;
    }
    if (!function_exists('curl_multi_init') || count($urls) === 1) {
        foreach ($urls as $url) {
            $out[$url] = bm_source_http_get($url, $timeout);
        }
        return $out;
    }
    $multi   = curl_multi_init();
    $handles = [];
    $responses = [];
    $max_response_bytes = 16777216; // Match bm_source_http_get's default cap; untrusted pages never buffer without a bound.
    foreach ($urls as $url) {
        $details = bm_source_url_details($url);
        $pin_options = empty($details) ? false : bm_source_curl_pin_options($details);
        if (!bm_source_url_is_allowed($url) || $pin_options === false) {
            $out[$url] = ['body' => '', 'code' => 0, 'error' => 'آدرس خارج از میزبان مجاز یا DNS عمومیِ قابل pin نیست', 'url' => $url];
            continue;
        }
        $responses[$url] = ['body' => '', 'too_large' => false];
        $ch = curl_init($url);
        $options = [
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_WRITEFUNCTION => function ($handle, $chunk) use (&$responses, $url, $max_response_bytes) {
                $length = strlen($chunk);
                if (!isset($responses[$url]) || strlen($responses[$url]['body']) + $length > $max_response_bytes) {
                    if (isset($responses[$url])) {
                        $responses[$url]['too_large'] = true;
                    }
                    return 0;
                }
                $responses[$url]['body'] .= $chunk;
                return $length;
            },
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => min(15, max(1, (int) $timeout)),
            CURLOPT_TIMEOUT        => max(1, (int) $timeout),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_ENCODING       => '',
            CURLOPT_USERAGENT      => bm_source_user_agent(),
            CURLOPT_HTTPHEADER     => [
                'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                'Accept-Language: fa-IR,fa;q=0.9,en;q=0.7',
            ],
        ];
        foreach ($pin_options as $option => $value) {
            $options[$option] = $value;
        }
        if (!curl_setopt_array($ch, $options)) {
            if (PHP_VERSION_ID < 80000) {
                curl_close($ch);
            }
            $out[$url] = ['body' => '', 'code' => 0, 'error' => 'امکان اعمال تنظیمات امن cURL وجود ندارد', 'url' => $url];
            continue;
        }
        curl_multi_add_handle($multi, $ch);
        $handles[$url] = $ch;
    }
    if (empty($handles)) {
        if (PHP_VERSION_ID < 80000) {
            curl_multi_close($multi);
        }
        return $out;
    }
    $active = null;
    $multi_call_again = defined('CURLM_CALL_MULTI_PERFORM') ? constant('CURLM_CALL_MULTI_PERFORM') : null;
    do {
        do {
            $status = curl_multi_exec($multi, $active);
        } while ($multi_call_again !== null && $status === $multi_call_again);
        if ($status !== CURLM_OK) {
            break;
        }
        if ($active && curl_multi_select($multi, 1.0) === -1) {
            usleep(100000); // avoid a busy loop when libcurl has no selectable file descriptor
        }
    } while ($active);
    $multi_error = $status !== CURLM_OK;
    foreach ($handles as $url => $ch) {
        $state = isset($responses[$url]) && is_array($responses[$url]) ? $responses[$url] : ['body' => '', 'too_large' => false];
        $errno = curl_errno($ch);
        $row   = [
            'body' => (!empty($state['too_large']) || $errno !== 0 || $multi_error) ? '' : (string) ($state['body'] ?? ''),
            'code' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'error' => !empty($state['too_large']) ? 'حجم پاسخ از سقف امن این درخواست بیشتر است' : ($multi_error ? 'curl_multi failed with status ' . (int) $status : ($errno ? (string) curl_error($ch) : '')),
            'url' => $url,
        ];
        if ($row['error'] === '' && $row['code'] === 0 && $row['body'] === '') {
            $row['error'] = 'پاسخی از سرور نرسید';
        }
        $final = curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        if (is_string($final) && $final !== '') {
            $row['url'] = $final;
        }
        curl_multi_remove_handle($multi, $ch);
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch);
        }
        if (in_array($row['code'], [301, 302, 303, 307, 308], true)) {
            // Redirects are repeated through the single-request path, which validates each destination before connecting.
            $row = bm_source_http_get($url, $timeout, ['memo' => false]);
        }
        $out[$url] = $row;
    }
    if (PHP_VERSION_ID < 80000) {
        curl_multi_close($multi);
    }
    return $out;
}

/* -------------------------------------------------------
 |  فهرست آیتم‌های جدید (فید RSS / Atom یا نقشه‌ی سایت)
 * ------------------------------------------------------ */

/**
 * اولین منبعی از فهرست که آیتم داشت
 * خروجی: ['items' => [url => title], 'source' => آدرس منبع, 'errors' => [متن خطای منبع‌های قبلی]]
 */
function bm_source_feed_items(array $urls, $max = 30) {
    $errors = [];
    foreach ($urls as $url) {
        $url = trim((string) $url);
        if ($url === '') {
            continue;
        }
        $response = bm_source_http_get($url, 30);
        if ($response['body'] === '' || $response['code'] >= 400) {
            $errors[] = $url . ' → ' . ($response['error'] !== '' ? 'cURL: ' . $response['error'] : 'HTTP ' . $response['code']);
            continue;
        }
        $items = bm_source_parse_feed_xml($response['body'], $max);
        if ($items === null) {
            $errors[] = $url . ' → XML معتبر نیست (نه RSS/Atom است نه نقشه‌ی سایت)';
            continue;
        }
        $feed_host = bm_source_host_key($response['url'] !== '' ? $response['url'] : $url);
        $same_host_items = [];
        foreach ($items as $item_url => $title) {
            if ($feed_host !== '' && bm_source_url_is_allowed($item_url) && bm_source_host_key($item_url) === $feed_host) {
                $same_host_items[$item_url] = $title;
            }
        }
        $items = $same_host_items;
        if (empty($items)) {
            $errors[] = $url . ' → آیتمی نداشت';
            continue;
        }
        return ['items' => $items, 'source' => $url, 'errors' => $errors];
    }
    return ['items' => [], 'source' => '', 'errors' => $errors];
}

/**
 * RSS (channel/item)، Atom (feed/entry) یا sitemap (urlset/url) → [url => title] به ترتیب خود سند (جدیدترین اول)
 * آیتم‌های نقشه‌ی سایت عنوان ندارند؛ عنوان از نامک لینک ساخته می‌شود (فقط برای گزارش)
 * خروجی null = XML نبود / ساختار ناشناخته
 */
function bm_source_parse_feed_xml($xml, $max = 30) {
    $xml = trim((string) $xml);
    if ($xml === '' || $xml[0] !== '<') {
        return null;
    }
    $previous = libxml_use_internal_errors(true);
    $doc      = simplexml_load_string($xml, 'SimpleXMLElement', LIBXML_NOCDATA | LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if ($doc === false) {
        return null;
    }

    $items = [];
    $add   = function ($url, $title) use (&$items, $max) {
        if (count($items) >= $max) {
            return;
        }
        $url = trim((string) $url);
        if ($url === '' || !preg_match('#^https?://#i', $url) || isset($items[$url])) {
            return;
        }
        $title = trim(html_entity_decode(strip_tags((string) $title), ENT_QUOTES, 'UTF-8'));
        $items[$url] = $title !== '' ? $title : bm_source_title_from_url($url);
    };

    $root = strtolower($doc->getName());
    if ($root === 'rss' && isset($doc->channel)) {
        foreach ($doc->channel->item as $item) {
            $add((string) $item->link, (string) $item->title);
        }
    } elseif ($root === 'feed') {
        foreach ($doc->entry as $entry) {
            $href = '';
            foreach ($entry->link as $link) {
                $attributes = $link->attributes();
                $rel        = isset($attributes['rel']) ? (string) $attributes['rel'] : 'alternate';
                if ($rel === 'alternate' || $href === '') {
                    $href = isset($attributes['href']) ? (string) $attributes['href'] : '';
                }
            }
            $add($href, (string) $entry->title);
        }
    } elseif ($root === 'urlset') {
        foreach ($doc->url as $entry) {
            $add((string) $entry->loc, '');
        }
    } else {
        return null;
    }
    return $items;
}

/** عنوان نمایشی از نامک لینک: /114816530/shahin-banan-aroosi → «shahin banan aroosi» */
function bm_source_title_from_url($url) {
    $path = trim((string) parse_url((string) $url, PHP_URL_PATH), '/');
    $slug = $path !== '' ? basename($path) : '';
    $slug = preg_replace('/\.[a-z0-9]{2,5}$/i', '', $slug);
    $text = trim(preg_replace('/[-_]+/', ' ', rawurldecode((string) $slug)));
    return $text !== '' ? $text : (string) $url;
}

/* -------------------------------------------------------
 |  خواندن صفحه‌ی آهنگ
 * ------------------------------------------------------ */

/**
 * خواندن و تجزیه‌ی صفحه‌ی آهنگ
 * خروجی: ['result' => آرایه‌ای مثل پاسخ API یا null, 'kind' => music|album|video|playlist|'', 'error' => '', 'notes' => []]
 */
function bm_source_read($url) {
    $response = bm_source_http_get($url, 40);
    if ($response['body'] === '' || $response['code'] >= 400) {
        return [
            'result' => null,
            'kind'   => '',
            'error'  => 'صفحه‌ی مبدأ خوانده نشد (' . ($response['error'] !== '' ? 'cURL: ' . $response['error'] : 'HTTP ' . $response['code']) . ')',
            'notes'  => [],
        ];
    }
    return bm_source_parse($response['body'], $response['url'] !== '' ? $response['url'] : (string) $url);
}

/** Read and validate an ISRC from common schema.org identifier shapes. */
function bm_source_isrc_from_node($node) {
    $values = [];
    $walk = function ($value, $depth = 0) use (&$walk, &$values) {
        if ($depth > 5 || count($values) >= 40) {
            return;
        }
        if (is_string($value) || is_numeric($value)) {
            $values[] = (string) $value;
            return;
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                $walk($item, $depth + 1);
            }
        }
    };
    if (is_array($node)) {
        foreach (['isrcCode', 'isrc', 'identifier'] as $key) {
            if (array_key_exists($key, $node)) {
                $walk($node[$key]);
            }
        }
    }
    foreach ($values as $value) {
        if (preg_match('/(?<![A-Z0-9])[A-Z]{2}[- ]?[A-Z0-9]{3}[- ]?[0-9]{2}[- ]?[0-9]{5}(?![A-Z0-9])/i', $value, $match)) {
            $candidate = strtoupper((string) preg_replace('/[^A-Z0-9]/i', '', $match[0]));
            if (preg_match('/^[A-Z]{2}[A-Z0-9]{3}[0-9]{7}$/D', $candidate)) {
                return $candidate;
            }
        }
    }
    return '';
}

/**
 * تجزیه‌ی HTML صفحه‌ی آهنگ (بدون شبکه) — برای آزمایش هم قابل استفاده است
 */
function bm_source_parse($html, $url = '') {
    $out  = ['result' => null, 'kind' => '', 'error' => '', 'notes' => []];
    $html = (string) $html;
    if (trim($html) === '') {
        $out['error'] = 'صفحه خالی بود';
        return $out;
    }
    if (!preg_match('//u', $html)) {
        // UTF-8 خراب: بایت‌های نامعتبر حذف می‌شوند تا regexهای /u کار کنند
        $html = (string) @iconv('UTF-8', 'UTF-8//IGNORE', $html);
    }

    $ld    = bm_source_jsonld($html);
    $body  = bm_source_body($html);
    $title = preg_match('#<title[^>]*>(.*?)</title>#isu', $html, $m) ? bm_source_text($m[1]) : '';
    $desc  = bm_source_meta($html, 'name', 'description');
    $og    = bm_source_meta($html, 'property', 'og:image');
    $main  = is_array($ld['main']) ? $ld['main'] : [];
    $isrc  = bm_source_isrc_from_node($main);
    if ($isrc === '') {
        $isrc = bm_source_isrc_from_node([
            bm_source_meta($html, 'name', 'isrc'),
            bm_source_meta($html, 'property', 'music:isrc'),
            bm_source_meta($html, 'property', 'music:isrc_code'),
        ]);
    }

    /* --- نوع صفحه --- */
    $links = bm_source_media_links($body, $url);
    $kind  = 'music';
    if ($ld['type'] === 'MusicAlbum' || !empty($main['inAlbum'])) {
        $kind = 'album';
    } elseif (in_array($ld['type'], ['VideoObject', 'MusicVideoObject', 'Movie'], true)) {
        $kind = 'video';
    } elseif (in_array($ld['type'], ['MusicPlaylist', 'ItemList'], true)) {
        $kind = 'playlist';
    } elseif (preg_match('/^\s*آلبوم(?:\s|$)/u', $title) || in_array('آلبوم', $ld['crumbs'], true) || preg_match('/ترک[\s\x{200C}]*های\s+آلبوم/u', $body)) {
        $kind = 'album';
    } elseif (preg_match('/^\s*(?:موزیک[\s\x{200C}]*)?وید[یئ]و/u', $title) || ($links['320'] === '' && $links['128'] === '' && !empty($links['video']))) {
        $kind = 'video';
    } elseif (preg_match('/پلی[\s\x{200C}]*لیست/u', $title)) {
        $kind = 'playlist';
    }
    $out['kind'] = $kind;

    /* --- نام فارسی آهنگ و خواننده --- */
    $song   = isset($main['name']) && is_string($main['name']) ? bm_source_text($main['name']) : '';
    $artist = bm_source_ld_artist($main);
    if ($song === '' || $artist === '') {
        // توضیحات متا: «دانلود آهنگ عروسی از شاهین بنان با دو کیفیت»
        if ($desc !== '' && preg_match('/^دانلود\s+(?:آهنگ|ریمیکس|مداحی|پادکست|موزیک[\s\x{200C}]*وید[یئ]و|آلبوم)\s+(.+?)\s+از\s+(.+?)(?:\s+با\s+|\s*[\-|–]|$)/u', $desc, $m)) {
            $song   = $song !== '' ? $song : bm_source_text($m[1]);
            $artist = $artist !== '' ? $artist : bm_source_text($m[2]);
        }
    }
    if (($song === '' || $artist === '') && count($ld['crumbs']) >= 3) {
        // مسیر صفحه: بیاتوموزیک › شاهین بنان › عروسی
        $crumbs = array_values($ld['crumbs']);
        $artist = $artist !== '' ? $artist : bm_source_text($crumbs[count($crumbs) - 2]);
        $song   = $song !== '' ? $song : bm_source_text($crumbs[count($crumbs) - 1]);
    }
    if (($song === '' || $artist === '') && preg_match('#<h1\b[^>]*>(.*?)</h1>#isu', $body, $m)) {
        $pieces = array_values(array_filter(array_map('bm_source_text', preg_split('#<[^>]+>#', $m[1]))));
        if (count($pieces) >= 2 && preg_match('/^دانلود(?:\s|$)/u', $pieces[0])) {
            array_shift($pieces); // «دانلود موزیک ویدیو» / «دانلود آلبوم» ابتدای h1 برچسب است، نه نام اثر
        }
        if (count($pieces) >= 2) {
            $song   = $song !== '' ? $song : $pieces[0];
            $artist = $artist !== '' ? $artist : $pieces[1];
        } elseif (count($pieces) === 1 && $song === '') {
            $song = $pieces[0]; // صفحه‌ی ویدیو: h1 فقط نام اثر را دارد؛ خواننده از عنوان صفحه (پایین)
        }
    }
    if ($artist === '' && $song !== '' && $title !== '') {
        // عنوان صفحه: «موزیک ویدیو فرزاد فرزین گل گل | کیفیت ۱۰۸۰» / «آلبوم رضا بهرام نیمی از من» → بدون پیشوند نوع و «| …»؛
        // اگر به نام اثر ختم شود، باقی‌مانده نام خواننده است
        $t = trim((string) preg_replace('/\s*\|.*$/su', '', $title));
        $t = trim((string) preg_replace('/^(?:دانلود\s+)?(?:موزیک[\s\x{200C}]*وید[یئ]و|وید[یئ]و|آهنگ|آلبوم|ریمیکس|مداحی|پادکست|تیزر)\s+/u', '', $t));
        $song_len = mb_strlen($song, 'UTF-8');
        if (mb_strlen($t, 'UTF-8') > $song_len && mb_substr($t, -$song_len, null, 'UTF-8') === $song) {
            $artist = bm_source_text(mb_substr($t, 0, mb_strlen($t, 'UTF-8') - $song_len, 'UTF-8'));
        }
    }

    /* --- نام انگلیسی: نام فایل «Artist - Song.mp3»؛ وگرنه JSON-LD / نامک خواننده / عنوان صفحه --- */
    $file = bm_source_names_from_file($links['320'] !== '' ? $links['320'] : $links['128']);
    if ($file['artist_en'] === '' && $file['song_en'] === '' && !empty($links['video'])) {
        // صفحه‌ی موزیک ویدیو (بدون mp3): نام فایل ویدیو «Artist - Song 1080.mp4»
        $file = array_merge($file, bm_source_names_from_video($links['video'][0]));
    }
    $song_en   = '';
    $artist_en = '';
    if ($file['artist_en'] !== '' && $file['song_en'] !== '') {
        $artist_en = $file['artist_en'];
        $song_en   = $file['song_en'];
    }
    if ($song_en === '' && isset($main['alternateName']) && is_string($main['alternateName']) && preg_match('/[A-Za-z]/', $main['alternateName'])) {
        $song_en = bm_source_text($main['alternateName']);
    }
    $artist_slug = '';
    if (isset($main['byArtist'])) {
        $by = $main['byArtist'];
        if (isset($by[0]) && is_array($by[0])) {
            $by = $by[0];
        }
        if (is_array($by) && !empty($by['url'])) {
            $artist_slug = bm_source_last_segment($by['url']);
        }
    }
    $en_title = '';
    if ($title !== '' && strpos($title, '|') !== false) {
        $tail = trim((string) substr($title, strrpos($title, '|') + 1));
        if ($tail !== '' && preg_match('/^[\x20-\x7E]+$/', $tail)) {
            $en_title = $tail; // «Shahin Banan Aroosi»
        }
    }
    if ($artist_en === '') {
        if ($artist_slug !== '') {
            $artist_en = bm_source_slug_words($artist_slug);
        } elseif ($en_title !== '' && $song_en !== '' && bm_source_ends_with_ci($en_title, $song_en)) {
            $artist_en = trim((string) preg_replace('/^[\s\-–|]+|[\s\-–|]+$/u', '', (string) substr($en_title, 0, strlen($en_title) - strlen($song_en))));
        }
    }
    if ($song_en === '') {
        if ($file['song_en'] !== '' && preg_match('/[A-Za-z]/', $file['song_en'])) {
            $song_en = $file['song_en'];
        } elseif ($en_title !== '' && $artist_en !== '' && stripos($en_title, $artist_en) === 0) {
            $song_en = trim((string) preg_replace('/^[\s\-–|]+|[\s\-–|]+$/u', '', (string) substr($en_title, strlen($artist_en))));
        } elseif ($url !== '') {
            $slug = bm_source_last_segment($url);
            if ($artist_slug !== '' && strpos($slug, $artist_slug . '-') === 0) {
                $slug = substr($slug, strlen($artist_slug) + 1);
            }
            $song_en = bm_source_slug_words($slug);
        }
    }
    if ($artist_en === '' && $en_title !== '') {
        $artist_en = $en_title;
    }

    /* --- کاور --- */
    $image = '';
    if (isset($main['image'])) {
        $img = $main['image'];
        if (is_array($img)) {
            $img = isset($img['url']) ? $img['url'] : (isset($img[0]) ? (is_array($img[0]) && isset($img[0]['url']) ? $img[0]['url'] : $img[0]) : '');
        }
        $image = is_string($img) ? $img : '';
    }
    if ($image === '' && $og !== '') {
        $image = $og;
    }
    if ($image === '' && preg_match('#<img\b[^>]*\balt=["\'][^"\']*کاور[^"\']*["\'][^>]*\bsrc=["\']([^"\']+)["\']#iu', $body, $m)) {
        $image = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
    } elseif ($image === '' && preg_match('#<img\b[^>]*\bsrc=["\']([^"\']+)["\'][^>]*\balt=["\'][^"\']*کاور[^"\']*["\']#iu', $body, $m)) {
        $image = html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
    }
    $image = bm_source_image_url($image, $url);

    /* --- ژانر، حس و حال، عوامل --- */
    $genre = isset($main['genre']) ? (is_array($main['genre']) ? bm_source_text((string) reset($main['genre'])) : bm_source_text((string) $main['genre'])) : '';
    if ($genre === '') {
        $genre = bm_source_after_label($body, ['ژانر', 'سبک']);
    }
    $mood = bm_source_after_label($body, ['حس و حال', 'حس‌و‌حال', 'حال و هوا']);
    $crew = [
        'songwriter' => bm_source_labelled($body, ['ترانه سرا', 'ترانه‌سرا', 'شاعر']),
        'composer'   => bm_source_labelled($body, ['آهنگساز']),
        'regulator'  => bm_source_labelled($body, ['تنظیم کننده', 'تنظیم‌کننده', 'تنظیم']),
        'mix'        => bm_source_labelled($body, ['میکس و مستر', 'میکس و مسترینگ', 'میکس']),
        'guitar'     => bm_source_labelled($body, ['نوازنده گیتار', 'گیتار']),
        'publisher'  => bm_source_labelled($body, ['ناشر', 'انتشارات']),
    ];
    // نامک‌های ژانر/حال‌وهوا (/genre/pop ، /mood/happy) و لینک صفحه‌ی هر یک از عوامل (/artists/{slug}) — برای ترم‌های سایت
    $genre_slug = bm_source_taxonomy_slug($body, 'genre');
    $mood_slug  = bm_source_taxonomy_slug($body, 'mood');
    $crew_links = [
        'songwriter' => bm_source_labelled_links($body, ['ترانه سرا', 'ترانه‌سرا', 'شاعر']),
        'composer'   => bm_source_labelled_links($body, ['آهنگساز']),
        'regulator'  => bm_source_labelled_links($body, ['تنظیم کننده', 'تنظیم‌کننده', 'تنظیم']),
        'mix'        => bm_source_labelled_links($body, ['میکس و مستر', 'میکس و مسترینگ', 'میکس']),
    ];

    /* --- متن ترانه --- */
    $lyrics = $kind === 'music' ? bm_source_lyrics($body, $song) : '';

    /* --- صفحه‌ی قطعه‌ی آلبوم: لینک صفحه‌ی خودِ آلبوم (JSON-LD inAlbum یا لینک «…-album» صفحه) — برای پیشنهاد «آلبوم را بفرستید» --- */
    $album_url = '';
    if (!empty($main['inAlbum'])) {
        $in_album = $main['inAlbum'];
        if (isset($in_album[0]) && is_array($in_album[0])) {
            $in_album = $in_album[0];
        }
        if (is_array($in_album)) {
            foreach (['url', '@id', 'mainEntityOfPage'] as $key) {
                if (!empty($in_album[$key]) && is_string($in_album[$key]) && preg_match('#^https?://#i', $in_album[$key])) {
                    $album_url = trim($in_album[$key]);
                    break;
                }
            }
        }
        if ($album_url === '' && preg_match('#\bhref=(["\'])([^"\']*?/\d{4,}/[^"\'/?\#]*-album(?:-\d+)?/?)\1#iu', $body, $m)) {
            $album_url = bm_source_abs_url(html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'), $url);
        }
    }

    /* --- تاریخ انتشار: JSON-LD (میلادی) + «تاریخ انتشار: 1405/08/30» صفحه (شمسی) --- */
    $date = isset($main['datePublished']) && is_string($main['datePublished']) ? trim($main['datePublished']) : '';
    if ($date === '') {
        $date = bm_source_meta($html, 'property', 'article:published_time');
    }
    $date_jalali = bm_source_jalali_date($body);

    if ($song === '' || $artist === '') {
        $out['error'] = 'نام آهنگ یا خواننده در صفحه پیدا نشد'
            . ($title !== '' ? ' (عنوان صفحه: «' . $title . '»)' : '')
            . ($ld['type'] === '' ? ' — صفحه JSON-LD ندارد' : '');
        return $out;
    }

    $out['result'] = [
        'song'         => $song,
        'artist'       => $artist,
        'song_en'      => $song_en,
        'artist_en'    => $artist_en,
        'image'        => $image,
        'music128'     => $links['128'],
        'music320'     => $links['320'],
        'video_low'    => '',
        'video_medium' => !empty($links['video']) ? $links['video'][0] : '',
        'mood'         => $mood,
        'style'        => $genre,
        'publisher'    => $crew['publisher'],
        'guitar'       => $crew['guitar'],
        'mix'          => $crew['mix'],
        'songwriter'   => $crew['songwriter'],
        'regulator'    => $crew['regulator'],
        'composer'     => $crew['composer'],
        'matnmusic'    => $lyrics,
        'kind'         => $kind,
        'date'         => $date,
        'date_jalali'  => $date_jalali,
        'genre_slug'   => $genre_slug,
        'mood_slug'    => $mood_slug,
        'crew_links'   => $crew_links,
        'album_url'    => $album_url,
        'isrc'         => $isrc,
        'source'       => 'page',
    ];
    if ($ld['type'] === '') {
        $out['notes'][] = 'JSON-LD پیدا نشد؛ نام‌ها از متا/مسیر صفحه خوانده شد';
    }
    if ($links['320'] === '' && $links['128'] === '' && $kind === 'music') {
        $out['notes'][] = 'لینک mp3 در صفحه پیدا نشد';
    }
    return $out;
}

/* -------------------------------------------------------
 |  ابزارهای تجزیه
 * ------------------------------------------------------ */

/** JSON-LD صفحه: ['main' => گره‌ی اصلی (MusicRecording/MusicAlbum/…), 'type' => نوع آن, 'crumbs' => نام‌های مسیر صفحه] */
function bm_source_jsonld($html) {
    $found = ['main' => null, 'type' => '', 'crumbs' => []];
    if (!preg_match_all('#<script\b[^>]*type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#isu', $html, $blocks)) {
        return $found;
    }
    $wanted = ['MusicRecording', 'MusicAlbum', 'VideoObject', 'MusicVideoObject', 'Movie', 'MusicPlaylist', 'PodcastEpisode', 'AudioObject', 'ItemList'];
    foreach ($blocks[1] as $json) {
        $data = json_decode(html_entity_decode(trim($json), ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
        if (!is_array($data)) {
            $data = json_decode(trim($json), true);
        }
        if (!is_array($data)) {
            continue;
        }
        $nodes = isset($data['@graph']) && is_array($data['@graph']) ? $data['@graph'] : (isset($data[0]) ? $data : [$data]);
        foreach ($nodes as $node) {
            if (!is_array($node) || empty($node['@type'])) {
                continue;
            }
            $type = is_array($node['@type']) ? (string) reset($node['@type']) : (string) $node['@type'];
            if ($type === 'BreadcrumbList' && !empty($node['itemListElement']) && is_array($node['itemListElement'])) {
                $crumbs = [];
                foreach ($node['itemListElement'] as $element) {
                    if (is_array($element) && isset($element['name'])) {
                        $position          = isset($element['position']) ? (int) $element['position'] : count($crumbs) + 1;
                        $crumbs[$position] = (string) $element['name'];
                    }
                }
                ksort($crumbs);
                $found['crumbs'] = $crumbs;
            } elseif ($found['main'] === null && in_array($type, $wanted, true)) {
                $found['main'] = $node;
                $found['type'] = $type;
            }
        }
    }
    return $found;
}

/** نام خواننده از JSON-LD (byArtist یک شیء یا آرایه‌ای از شیءها؛ چند نفر با « و ») */
function bm_source_ld_artist(array $main) {
    if (empty($main['byArtist'])) {
        return '';
    }
    $by = $main['byArtist'];
    if (is_string($by)) {
        return bm_source_text($by);
    }
    if (!is_array($by)) {
        return '';
    }
    $list  = isset($by['name']) || isset($by['@type']) ? [$by] : $by;
    $names = [];
    foreach ($list as $one) {
        $name = is_array($one) ? (isset($one['name']) ? bm_source_text((string) $one['name']) : '') : bm_source_text((string) $one);
        if ($name !== '' && !in_array($name, $names, true)) {
            $names[] = $name;
        }
    }
    return implode(' و ', $names);
}

/** HTML بدون script / style / noscript / کامنت (داده‌ی Next.js داخل script همه‌ی متن صفحه را تکرار می‌کند) */
function bm_source_body($html) {
    $body = preg_replace('#<script\b[^>]*>.*?</script>#isu', ' ', $html);
    $body = preg_replace('#<style\b[^>]*>.*?</style>#isu', ' ', (string) $body);
    $body = preg_replace('#<noscript\b[^>]*>.*?</noscript>#isu', ' ', (string) $body);
    $body = preg_replace('#<!--.*?-->#su', ' ', (string) $body);
    return (string) $body;
}

/** مقدار یک تگ meta (name یا property) */
function bm_source_meta($html, $attribute, $value) {
    $q = preg_quote($value, '#');
    if (preg_match('#<meta\b[^>]*\b' . $attribute . '=["\']' . $q . '["\'][^>]*\bcontent=["\']([^"\']*)["\']#iu', $html, $m)
        || preg_match('#<meta\b[^>]*\bcontent=["\']([^"\']*)["\'][^>]*\b' . $attribute . '=["\']' . $q . '["\']#iu', $html, $m)) {
        return bm_source_text(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
    return '';
}

/** متن ساده: بدون تگ، موجودیت‌ها باز، فاصله‌های تکراری یکی (نیم‌فاصله می‌ماند) */
function bm_source_text($fragment) {
    $text = html_entity_decode(strip_tags((string) $fragment), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = str_replace("\xC2\xA0", ' ', $text);
    return trim((string) preg_replace('/\s+/u', ' ', $text));
}

/** ارقام فارسی/عربی → انگلیسی */
function bm_source_latin_digits($text) {
    return str_replace(
        ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹', '٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'],
        ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '0', '1', '2', '3', '4', '5', '6', '7', '8', '9'],
        (string) $text
    );
}

/** آخرین بخش مسیر یک آدرس (نامک) */
function bm_source_last_segment($url) {
    $path = trim((string) parse_url((string) $url, PHP_URL_PATH), '/');
    return $path !== '' ? rawurldecode(basename($path)) : '';
}

/** shahin-banan → Shahin Banan */
function bm_source_slug_words($slug) {
    $words = trim(preg_replace('/\s+/', ' ', str_replace(['-', '_'], ' ', (string) $slug)));
    return $words !== '' ? ucwords($words) : '';
}

function bm_source_ends_with_ci($haystack, $needle) {
    $needle = (string) $needle;
    return $needle !== '' && strlen($haystack) >= strlen($needle) && strcasecmp(substr($haystack, -strlen($needle)), $needle) === 0;
}

/** آدرس نسبی → مطلق */
function bm_source_abs_url($href, $base) {
    $href = trim((string) $href);
    if ($href === '' || preg_match('#^https?://#i', $href)) {
        return $href;
    }
    if (strpos($href, '//') === 0) {
        return 'https:' . $href;
    }
    $parts = parse_url((string) $base);
    if (empty($parts['host'])) {
        return $href;
    }
    $origin = (isset($parts['scheme']) ? $parts['scheme'] : 'https') . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    if ($href[0] === '/') {
        return $origin . $href;
    }
    $dir = isset($parts['path']) ? preg_replace('#/[^/]*$#', '/', $parts['path']) : '/';
    return $origin . $dir . $href;
}

/**
 * آدرس کاور: اگر از بهینه‌ساز تصویر Next.js (/_next/image?url=…) باشد آدرس اصلی بیرون کشیده می‌شود؛
 * فاصله‌ها %20 می‌شوند (JSON-LD آدرس را با فاصله می‌نویسد)
 */
function bm_source_image_url($image, $base) {
    $image = trim((string) $image);
    if ($image === '') {
        return '';
    }
    if (preg_match('#/_next/image\?#', $image)) {
        $query = (string) parse_url($image, PHP_URL_QUERY);
        parse_str($query, $params);
        if (!empty($params['url'])) {
            $image = (string) $params['url'];
        }
    }
    $image = bm_source_abs_url($image, $base);
    return str_replace(' ', '%20', $image);
}

/**
 * لینک‌های فایل: ['320' => url, '128' => url, 'video' => [url…]]
 * اول لینک‌های <a> با متن «کیفیت ۳۲۰ / ۱۲۸» (یا 320/128 در نام فایل)؛ اگر نبود هر آدرس mp3 داخل صفحه (مثلاً src پخش‌کننده)
 */
function bm_source_media_links($body, $base = '') {
    $links = ['320' => '', '128' => '', 'video' => []];

    if (preg_match_all('#<a\b[^>]*\bhref=(["\'])(.*?)\1[^>]*>(.*?)</a>#isu', $body, $anchors, PREG_SET_ORDER)) {
        foreach ($anchors as $anchor) {
            $href = html_entity_decode($anchor[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (!preg_match('#\.mp3(?:$|[?\#])#i', $href)) {
                continue;
            }
            $href    = bm_source_abs_url($href, $base);
            $quality = bm_source_quality_of($href, bm_source_text($anchor[3]));
            if ($quality === '') {
                $quality = $links['320'] === '' ? '320' : '128';
            }
            if ($links[$quality] === '') {
                $links[$quality] = $href;
            }
        }
    }
    if ($links['320'] === '' && $links['128'] === '' && preg_match_all('#https?://[^\s"\'<>\\\\]+?\.mp3(?=$|["\'<>\s?\#])#iu', $body, $m)) {
        foreach (array_unique($m[0]) as $href) {
            $href    = html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $quality = bm_source_quality_of($href, '');
            if ($quality === '') {
                $quality = $links['320'] === '' ? '320' : '128';
            }
            if ($links[$quality] === '') {
                $links[$quality] = $href;
            }
        }
    }
    if ($links['128'] !== '' && $links['128'] === $links['320']) {
        $links['128'] = ''; // قطعه‌ی آلبوم: یک فایل برای هر دو دکمه
    }
    if (preg_match_all('#https?://[^\s"\'<>\\\\]+?\.(?:mp4|mkv|webm)(?=$|["\'<>\s?\#])#iu', $body, $m)) {
        foreach (array_unique($m[0]) as $href) {
            $links['video'][] = html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
    }
    return $links;
}

/** کیفیت یک لینک از متن دکمه («کیفیت ۳۲۰»، «128kbps») یا نام فایل («… [128].mp3»)؛ '' = نامشخص */
function bm_source_quality_of($href, $text) {
    $text = bm_source_latin_digits($text);
    if (preg_match('/(?<!\d)320(?!\d)/', $text)) {
        return '320';
    }
    if (preg_match('/(?<!\d)128(?!\d)/', $text)) {
        return '128';
    }
    $name = rawurldecode((string) basename((string) parse_url($href, PHP_URL_PATH)));
    if (preg_match('/(?<!\d)128(?!\d)/', $name)) {
        return '128';
    }
    if (preg_match('/(?<!\d)320(?!\d)/', $name)) {
        return '320';
    }
    return '';
}

/** نام انگلیسی خواننده و آهنگ از نام فایل «Artist - Song [128].mp3» */
function bm_source_names_from_file($href) {
    $out  = ['artist_en' => '', 'song_en' => '', 'file' => ''];
    $href = trim((string) $href);
    if ($href === '') {
        return $out;
    }
    $name = (string) basename((string) parse_url($href, PHP_URL_PATH));
    for ($i = 0; $i < 2 && preg_match('/%[0-9A-Fa-f]{2}/', $name); $i++) {
        $name = rawurldecode($name); // بعضی لینک‌های قدیمی دو بار کدگذاری شده‌اند (%2520)
    }
    $name = preg_replace('/\.(mp3|m4a|ogg|wav)$/i', '', $name);
    $name = preg_replace('/\s*[\[\(](?:128|320|64|192)(?:\s*kbps)?[\]\)]\s*$/i', '', $name);
    $name = preg_replace('/\s*[\[\(]?(?:www\.)?[a-z0-9-]+\.(?:com|ir|net|org)[\]\)]?\s*$/i', '', $name); // «(Bia2Music.com)»
    $name = trim(preg_replace('/\s+/', ' ', str_replace('_', ' ', (string) $name)));
    if ($name === '' || !preg_match('/[A-Za-z]/', $name)) {
        return $out;
    }
    $out['file'] = $name;
    if (strpos($name, ' - ') !== false) {
        list($artist, $song) = explode(' - ', $name, 2);
        $out['artist_en'] = trim($artist);
        $out['song_en']   = trim($song);
    } else {
        $out['song_en'] = $name;
    }
    return $out;
}

/** regex یک برچسب فارسی: فاصله و نیم‌فاصله‌ی داخلش اختیاری */
function bm_source_label_regex($label) {
    $parts = preg_split('/[\s\x{200C}]+/u', trim((string) $label));
    return implode('[\s\x{200C}]*', array_map(function ($part) {
        return preg_quote($part, '#');
    }, $parts));
}

/**
 * مقدار بعد از یک برچسب: <span>ترانه سرا</span><a>مهدی هریجی</a> یا <li>ترانه سرا: مهدی هریجی</li>
 * برچسب باید با فاصله، دونقطه یا تگ تمام شود («آهنگساز» داخل «آهنگسازی» گرفته نمی‌شود)؛ اولین مقدار معنی‌دار برمی‌گردد
 */
function bm_source_labelled($body, array $labels) {
    foreach ($labels as $label) {
        // بعد از برچسب: هر ترکیبی از تگ‌های باز/بسته، دونقطه و فاصله (<span>:</span> هم) تا رسیدن به متن مقدار
        $pattern = '#>\s*' . bm_source_label_regex($label) . '(?=[\s:<])(?:\s*(?:</?[a-z][^>]*>|[:،]))*\s*([^<>]{1,80}?)\s*<#iu';
        if (!preg_match_all($pattern, $body, $all)) {
            continue;
        }
        foreach ($all[1] as $raw) {
            $value = bm_source_text($raw);
            if ($value === '' || preg_match('/^[\s:،,\-–]+$/u', $value) || preg_match('/^(?:نامشخص|ندارد|-)$/u', $value)) {
                continue;
            }
            if (preg_match('/^(?:و|کننده|سرا)(?:\s|$)/u', $value)) {
                continue; // برچسب کوتاه وسط برچسب بلندتر افتاده («میکس» در «میکس و مستر»)
            }
            return $value;
        }
    }
    return '';
}

/** مقدار بعد از برچسب با دونقطه در همان متن: «حس و حال: <a>ریتمیک</a>»، «ژانر: پاپ» */
function bm_source_after_label($body, array $labels) {
    foreach ($labels as $label) {
        $pattern = '#' . bm_source_label_regex($label) . '\s*:\s*(?:<[^>]*>\s*)*([^<>]{1,60}?)\s*<#iu';
        if (!preg_match_all($pattern, $body, $all)) {
            continue;
        }
        foreach ($all[1] as $raw) {
            $value = bm_source_text($raw);
            if ($value !== '' && !preg_match('/^[\s:،,\-–]+$/u', $value)) {
                return $value;
            }
        }
    }
    return bm_source_labelled($body, $labels);
}

/**
 * همه‌ی لینک‌های عوامل بعد از یک برچسب: <a href="/artists/mehdi-hariji">ترانه سرا مهدی هریجی</a>
 * (در سایت مبدأ برچسب و نام داخل یک لینک‌اند؛ اگر چند نفر باشند هر کدام لینک خودش را دارد)
 * خروجی: [['name' => 'مهدی هریجی', 'slug' => 'mehdi-hariji'], …] بدون تکرار؛ اگر لینکی نبود آرایه‌ی خالی
 */
function bm_source_labelled_links($body, array $labels) {
    static $anchors = null, $anchors_for = null;
    if ($anchors_for !== $body) {
        $anchors_for = $body;
        $anchors     = [];
        if (preg_match_all('#<a\b[^>]*\bhref=(["\'])([^"\']*?/artists?/([^"\'/?\#]+))/?\1[^>]*>(.*?)</a>#isu', $body, $all, PREG_SET_ORDER)) {
            foreach ($all as $a) {
                // تگ‌ها → فاصله تا «<span>ترانه سرا</span><span>مهدی هریجی</span>» به «ترانه سرا مهدی هریجی» تبدیل شود
                $anchors[] = ['slug' => rawurldecode($a[3]), 'text' => bm_source_text(preg_replace('#<[^>]+>#', ' ', $a[4]))];
            }
        }
    }
    $out = [];
    foreach ($labels as $label) {
        $pattern = '#^' . bm_source_label_regex($label) . '(?![\p{L}])\s*[:،]?\s*(.{1,80})$#iu';
        foreach ($anchors as $anchor) {
            if ($anchor['text'] === '' || !preg_match($pattern, $anchor['text'], $m)) {
                continue;
            }
            $name = trim((string) preg_replace('/^[\s:،,\-–]+|[\s:،,\-–]+$/u', '', $m[1]));
            if ($name === '' || preg_match('/^(?:و|کننده|سرا)(?:\s|$)/u', $name)) {
                continue; // برچسب کوتاه وسط برچسب بلندتر («میکس» در «میکس و مستر»)
            }
            $key = $anchor['slug'] !== '' ? strtolower($anchor['slug']) : $name;
            if (!isset($out[$key])) {
                $out[$key] = ['name' => $name, 'slug' => strtolower($anchor['slug'])];
            }
        }
        if (!empty($out)) {
            break; // نام‌های همین برچسب کافی است («تنظیم کننده» پیدا شد → سراغ «تنظیم» نمی‌رویم)
        }
    }
    return array_values($out);
}

/** نامک ژانر/حال‌وهوا از لینک صفحه (/genre/pop ، /mood/happy) — برای نامک انگلیسی ترم‌های سایت */
function bm_source_taxonomy_slug($body, $kind) {
    $kind = preg_quote((string) $kind, '#');
    if (preg_match('#\bhref=(["\'])[^"\']*?/' . $kind . '/([a-z0-9][a-z0-9_\-]*)/?(?:[?\#][^"\']*)?\1#iu', $body, $m)) {
        return strtolower($m[2]);
    }
    return '';
}

/**
 * «تاریخ انتشار: 1405/08/30» صفحه → «1405/08/30» (ارقام فارسی هم پذیرفته می‌شود)؛ اگر نبود رشته‌ی خالی
 * فقط تاریخ شمسی برمی‌گردد؛ تاریخ میلادی JSON-LD جداگانه در «date» است.
 */
function bm_source_jalali_date($body) {
    if (!preg_match_all('/تاریخ[\s\x{200C}]*انتشار\s*(?:<[^>]*>\s*)*[:：]?\s*(?:<[^>]*>\s*)*([0-9۰-۹٠-٩]{4}\s*[\/\-.]\s*[0-9۰-۹٠-٩]{1,2}\s*[\/\-.]\s*[0-9۰-۹٠-٩]{1,2})/u', $body, $all)) {
        return '';
    }
    foreach ($all[1] as $raw) {
        $digits = bm_source_latin_digits($raw);
        if (preg_match('/^(\d{4})\s*[\/\-.]\s*(\d{1,2})\s*[\/\-.]\s*(\d{1,2})$/', $digits, $m)) {
            $y = (int) $m[1];
            $mo = (int) $m[2];
            $d = (int) $m[3];
            if ($y >= 1300 && $y <= 1499 && $mo >= 1 && $mo <= 12 && $d >= 1 && $d <= 31) {
                return sprintf('%04d/%02d/%02d', $y, $mo, $d);
            }
        }
    }
    return '';
}

/** خط‌های متنی صفحه (عنصرهای بلوکی و <br> = خط جدید؛ خط‌های خالی حذف) */
function bm_source_lines($fragment) {
    $text = preg_replace('#<head\b[^>]*>.*?</head>#isu', ' ', (string) $fragment);
    $text = preg_replace('#<br\s*/?>#iu', "\n", (string) $text);
    $text = preg_replace('#</?(?:p|div|li|ul|ol|h[1-6]|tr|td|th|table|section|article|header|footer|nav|aside|main|blockquote|figure|figcaption|button|pre|form|label|dt|dd)\b[^>]*>#iu', "\n", (string) $text);
    $text = html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = str_replace("\xC2\xA0", ' ', $text);
    $lines = [];
    foreach (preg_split("/\r\n|\r|\n/", $text) as $line) {
        $line = trim((string) preg_replace('/[ \t]+/u', ' ', $line));
        if ($line !== '') {
            $lines[] = $line;
        }
    }
    return $lines;
}

/** خطی که شروع بخش بعدی صفحه را نشان می‌دهد = پایان متن ترانه */
function bm_source_is_stop_line($line) {
    return (bool) preg_match(
        '/^(?:(?:جدیدترین|محبوب[\s\x{200C}]*ترین|پربازدیدترین|برترین|دیگر|سایر|بقیه[\s\x{200C}]*ی?)\s+(?:آهنگ|ریمیکس|آلبوم|موزیک)|آهنگ[\s\x{200C}]*های\s+(?:دیگر|مشابه|بیشتر|پیشنهادی|ویژه|جدید)|(?:ریمیکس|تیزر|ویدیو|آلبوم)[\s\x{200C}]*های\s|نظرات?(?:\s|$)|دیدگاه|بعدی\s+در\s+صف|صف\s+پخش|ثبت\s+نظر|ارسال\s+نظر|پلی[\s\x{200C}]*لیست|تبلیغات|درباره\s+ما|تماس\s+با\s+ما|قوانین|(?:کلیه|تمامی|همه)[\s\x{200C}]*ی?\s+حقوق|©|دانلود\s+(?:آهنگ|ریمیکس|آلبوم|موزیک)|پیشنهاد\s+(?:ما|ویژه)|مطالب\s+مرتبط|جست\s*‌?و\s*‌?جو|ورود(?:\s|$)|عضویت)/u',
        (string) $line
    );
}

/** خط دکمه‌ای میان متن (کپی، بیشتر، اشتراک‌گذاری) که باید نادیده گرفته شود */
function bm_source_is_button_line($line) {
    return (bool) preg_match('/^(?:کپی(?:\s+متن)?(?:\s+ترانه|\s+آهنگ)?|کپی\s+شد|بیشتر|کمتر|نمایش\s+(?:بیشتر|کمتر|کامل)|متن\s+کامل|ادامه(?:\s+مطلب)?|اشتراک[\s\x{200C}]*گذاری|گزارش(?:\s+خطا)?|بستن)$/u', (string) $line);
}

/**
 * متن ترانه: از خط عنوان «متن آهنگ {نام آهنگ} …» / «متن ترانه …» تا اولین خط بخش بعدی («آهنگ‌های مشابه»، «نظرات»، پانوشت …)
 * اگر عنوان چند بار آمده باشد (فهرست مطالب + خود بخش) آخرین آن مبنا است؛ تب/دکمه‌ی «متن ترانه» (بدون نام آهنگ) نادیده گرفته می‌شود
 * خروجی: خط‌ها با \n (مثل فیلد متن ترانه‌ی پست‌ساز)
 */
function bm_source_lyrics($body, $song = '') {
    $lines = bm_source_lines($body);
    $count = count($lines);
    $start = -1;
    foreach ($lines as $i => $line) {
        if (mb_strlen($line, 'UTF-8') > 120 || !preg_match('/^متن\s+(?:آهنگ|ترانه|موزیک|ریمیکس)(?:\s+(.*))?$/u', $line, $m)) {
            continue;
        }
        $rest = isset($m[1]) ? trim((string) preg_replace('/^[\s:،\-–]+|[\s:،\-–]+$/u', '', $m[1])) : '';
        if ($rest === '' || preg_match('/^(?:ها|های)(?:\s|$)/u', $rest)) {
            continue; // دکمه/تب «متن ترانه» یا منوی «متن آهنگ‌ها»
        }
        $start = $i;
    }
    if ($start < 0) {
        return '';
    }
    $out = [];
    for ($i = $start + 1; $i < $count; $i++) {
        $line = $lines[$i];
        if (bm_source_is_button_line($line)) {
            continue;
        }
        if (bm_source_is_stop_line($line) || mb_strlen($line, 'UTF-8') > 300) {
            break;
        }
        $out[] = $line;
        if (count($out) >= 400) {
            break;
        }
    }
    return implode("\n", $out);
}

/* -------------------------------------------------------
 |  فهرست آهنگ‌های یک هنرمند (آرشیو هنرمندان) و فهرست‌های عمومی سایت (/videos، /albums — ارسال خودکار)
 * ------------------------------------------------------ */

/**
 * فهرست آیتم‌های یک صفحه‌ی فهرست سایت مبدأ: آرشیو هنرمند، فهرست‌های عمومی و صفحه‌های دسته‌ی /genre/religious؛ لینک تصویر و عنوان ممکن است جدا باشند
 * هر آیتم: لینک /{id}/{slug} + «<strong>نام اثر</strong> نام خواننده» (داخل لینک، یا کنار لینکی که فقط تصویر دارد)
 * یا alt تصویر «نام خواننده نام اثر» (وقتی عنوان صفحه نام هنرمند را می‌گوید)
 * خروجی: [['url' => …, 'artist' => …, 'song' => …], …] به ترتیب صفحه (جدیدترین اول)، بدون تکرار
 */
function bm_source_artist_listing($html, $base = '') {
    $html = (string) $html;
    if (trim($html) === '') {
        return [];
    }
    if (!preg_match('//u', $html)) {
        $html = (string) @iconv('UTF-8', 'UTF-8//IGNORE', $html);
    }
    $body = bm_source_body($html);
    $base_host = bm_source_host_key($base);

    // نام هنرمند از عنوان بخش/صفحه: «جدیدترین آهنگ‌های شاهین بنان» / «موزیک ویدیوهای فرزاد فرزین» / «آلبوم‌های رضا بهرام» /
    // «پادکست‌های دی جی داریوش مالمیر» / «ریمیکس‌های محسن چاوشی»
    $artist = '';
    foreach ([bm_source_meta($html, 'property', 'og:title'), preg_match('#<title[^>]*>(.*?)</title>#isu', $html, $m) ? $m[1] : '', $body] as $hay) {
        if (preg_match('/(?:آهنگ|موزیک[\s\x{200C}]*وید[یئ]و|وید[یئ]و|آلبوم|تیزر|ریمیکس|پادکست|مداحی)[\s\x{200C}]*های\s+([^<>|«»]{2,80}?)\s*(?:[|<«»]|$)/u', (string) $hay, $m)) {
            $artist = bm_source_text($m[1]);
            if ($artist !== '') {
                break;
            }
        }
    }

    $items  = [];
    $images = []; // تصویر کارت و عنوان اثر گاهی دو لینک جدا با شناسه‌ی یکسان‌اند
    $alts   = []; // alt کارت ممکن است تنها جایی باشد که نام خواننده کنار نام اثر آمده
    if (!preg_match_all('#<a\b[^>]*\bhref=(["\'])([^"\']*?/\d{4,}/[^"\'/?\#]+/?)\1[^>]*>(.*?)</a>#isu', $body, $anchors, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        return [];
    }
    foreach ($anchors as $anchor) {
        $url   = bm_source_abs_url(html_entity_decode($anchor[2][0], ENT_QUOTES | ENT_HTML5, 'UTF-8'), $base);
        $url   = rtrim($url, '/');
        if ($base_host === '' || !bm_source_url_is_allowed($url) || bm_source_host_key($url) !== $base_host) {
            continue; // نپذیرش لینک هم‌شکل روی دامنه‌ی دیگری
        }
        $key   = preg_match('#/(\d{4,})/[^/]+$#', $url, $key_match) ? $key_match[1] : $url;
        $inner = $anchor[3][0];
        $image = '';
        // Lazy-loaded cards may keep a placeholder in src and the real cover in data-src/data-original.
        $has_image = preg_match('#<img\b[^>]*\b(?:data-src|data-original)=(["\'])(.*?)\1#isu', $inner, $im)
            || preg_match('#<img\b[^>]*\bsrc=(["\'])(.*?)\1#isu', $inner, $im);
        if ($has_image) {
            $image = bm_source_image_url(html_entity_decode($im[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'), $base);
            if ($image !== '') {
                $images[$key] = $image;
            }
            $alt_text = preg_match('#\balt=(["\'])(.*?)\1#isu', $inner, $alt_match)
                ? bm_source_text(html_entity_decode($alt_match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'))
                : '';
            if ($alt_text !== '') {
                $alts[$key] = $alt_text;
            }
        }
        $song  = '';
        $who   = '';
        $sure  = false;
        if (preg_match('#<(strong|b|h[1-6])\b[^>]*>(.*?)</\1>#isu', $inner, $m)) {
            $song = bm_source_text($m[2]);
            $who  = bm_source_text(preg_replace('#<(strong|b|h[1-6])\b[^>]*>.*?</\1>#isu', ' ', $inner, 1));
            $sure = $song !== '';
        }
        if ($song === '') {
            // لینک فقط تصویر دارد: alt = «نام خواننده نام اثر»
            $alt = preg_match('#\balt=(["\'])(.*?)\1#isu', $inner, $m) ? bm_source_text(html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
            $txt = $alt !== '' ? $alt : bm_source_text($inner);
            // کارت شبکه‌ای: «<strong>نام اثر</strong> نام خواننده» بلافاصله بعد از لینک تصویر (تا لینک بعدی) — فهرست‌های عمومی
            // /videos و /albums که عنوان صفحه نام هنرمند ندارد فقط همین را دارند
            $after = substr($body, $anchor[0][1] + strlen($anchor[0][0]), 600);
            if (preg_match('#<a\b#iu', $after, $m, PREG_OFFSET_CAPTURE)) {
                $after = substr($after, 0, $m[0][1]);
            }
            if (preg_match('#<(strong|b)\b[^>]*>(.*?)</\1>#isu', $after, $m) && bm_source_text($m[2]) !== '') {
                $cand = bm_source_text($m[2]);
                // نام خواننده: (الف) alt = «نام خواننده نام اثر» → هر چه قبل از نام اثر است؛ (ب) متن کنار نام اثر (ممکن است دکمه/مدت هم داشته باشد)
                $alt_who = '';
                if ($alt !== '' && bm_source_ends_with_ci($alt, $cand) && mb_strlen($alt, 'UTF-8') > mb_strlen($cand, 'UTF-8')) {
                    $alt_who = trim((string) preg_replace('/[\s\-–:]+$/u', '', mb_substr($alt, 0, mb_strlen($alt, 'UTF-8') - mb_strlen($cand, 'UTF-8'), 'UTF-8')));
                }
                $rest = bm_source_text(preg_replace('#<(strong|b)\b[^>]*>.*?</\1>#isu', ' ', $after, 1));
                if ($rest !== '' && mb_strlen($rest, 'UTF-8') > 80) {
                    $rest = '';
                }
                if ($alt_who !== '' && $rest !== '' && $rest !== $alt_who) {
                    // هر دو هست ولی فرق دارند: آن که داخل دیگری است درست است («پخش اشوان 3:45» ⊃ «اشوان»؛ «کاور آلبوم رضا بهرام» ⊃ «رضا بهرام»)
                    $who = (mb_strpos($rest, $alt_who, 0, 'UTF-8') !== false) ? $alt_who : ((mb_strpos($alt_who, $rest, 0, 'UTF-8') !== false) ? $rest : $alt_who);
                } else {
                    $who = $alt_who !== '' ? $alt_who : (($alt === '' || strpos($alt, $rest) === 0) ? $rest : '');
                }
                if ($who !== '') {
                    $song = $cand;
                    $sure = true;
                }
            }
            if ($song === '' && $txt !== '' && $artist !== '' && strpos($txt, $artist) === 0) {
                $song = trim((string) preg_replace('/^[\s\-–:]+|[\s\-–:]+$/u', '', (string) substr($txt, strlen($artist))));
                $who  = $artist;
            } elseif ($song === '' && $txt !== '' && $alt === '') {
                $song = $txt;
            }
        }
        if ($song === '') {
            continue;
        }
        if ($who === '' && isset($alts[$key]) && bm_source_ends_with_ci($alts[$key], $song)
            && mb_strlen($alts[$key], 'UTF-8') > mb_strlen($song, 'UTF-8')) {
            $who = trim((string) preg_replace('/[\s\-–:]+$/u', '', mb_substr($alts[$key], 0, mb_strlen($alts[$key], 'UTF-8') - mb_strlen($song, 'UTF-8'), 'UTF-8')));
        }
        if ($who === '') {
            $who = $artist;
        }
        if ($image === '' && isset($images[$key])) {
            $image = $images[$key];
        }
        // کلید یکتا: شناسه‌ی عددی پست (/114757513/…) تا لینک نسبی و مطلق یک آیتم دو بار نیاید
        $replace = !isset($items[$key])
            || ($sure && empty($items[$key]['sure']))
            || ($image !== '' && empty($items[$key]['image']));
        if ($replace) {
            if ($image === '' && isset($items[$key]['image'])) {
                $image = (string) $items[$key]['image'];
            }
            $items[$key] = ['url' => $url, 'artist' => $who, 'song' => $song, 'image' => $image, 'sure' => $sure];
        }
    }
    $out = [];
    foreach ($items as $item) {
        unset($item['sure']);
        $out[] = $item;
    }
    return $out;
}

/**
 * ساخت آدرس صفحه‌ی n فهرست‌های Next.js سایت مبدأ: /genre/religious/page/2
 * اگر ورودی خودش صفحه‌ی دیگری باشد، ابتدا بخش /page/n حذف می‌شود.
 */
function bm_source_listing_page_url($url, $page) {
    $page  = max(1, (int) $page);
    $parts = parse_url((string) $url);
    if (empty($parts['host']) || !in_array(strtolower((string) ($parts['scheme'] ?? 'https')), ['http', 'https'], true)) {
        return '';
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
    $origin = $scheme . '://' . $parts['host'] . (isset($parts['port']) ? ':' . (int) $parts['port'] : '');
    $path   = isset($parts['path']) ? (string) $parts['path'] : '/';
    $path   = preg_replace('#/page/\d+/?$#i', '', $path);
    $path   = rtrim((string) $path, '/');
    if ($path === '') {
        $path = '';
    }
    return $origin . $path . ($page > 1 ? '/page/' . $page : '');
}

/** ویژگی HTML ساده (بدون نیاز به DOM extension) */
function bm_source_html_attr($attributes, $name) {
    $name = preg_quote((string) $name, '#');
    if (preg_match('#(?:^|\s)' . $name . '\s*=\s*(["\'])(.*?)\1#isu', (string) $attributes, $m)) {
        return html_entity_decode((string) $m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    return '';
}

/**
 * آدرس بعدیِ فهرست: اول rel=next / برچسب «بعدی»، سپس مسیر /page/n که MyBia2Music در آرشیو genre به‌کار می‌برد.
 * فقط همان میزبان دنبال می‌شود تا لینک یک صفحه‌ی مبدأ ما را به دامنه‌ی دیگری نبرد.
 */
function bm_source_listing_next_url($html, $base, $next_page, $row_count = 0) {
    $base_host = strtolower((string) parse_url((string) $base, PHP_URL_HOST));
    $html      = (string) $html;
    $tags      = [];
    if (preg_match_all('#<a\b([^>]*)>(.*?)</a>#isu', $html, $anchors, PREG_SET_ORDER)) {
        foreach ($anchors as $anchor) {
            $attributes = (string) $anchor[1];
            $href       = bm_source_html_attr($attributes, 'href');
            $rel        = strtolower(bm_source_html_attr($attributes, 'rel'));
            $label      = bm_source_text((string) $anchor[2] . ' ' . bm_source_html_attr($attributes, 'aria-label') . ' ' . bm_source_html_attr($attributes, 'title'));
            $is_next    = preg_match('/(?:^|\s)next(?:\s|$)/i', $rel)
                || preg_match('/\bnext\b|صفحه\s*بعد|بعدی/iu', $label);
            if ($href !== '' && $is_next) {
                $tags[] = $href;
            }
        }
    }
    if (preg_match_all('#<link\b([^>]*)>#isu', $html, $links, PREG_SET_ORDER)) {
        foreach ($links as $link) {
            $attributes = (string) $link[1];
            $rel        = strtolower(bm_source_html_attr($attributes, 'rel'));
            $href       = bm_source_html_attr($attributes, 'href');
            if ($href !== '' && preg_match('/(?:^|\s)next(?:\s|$)/i', $rel)) {
                $tags[] = $href;
            }
        }
    }
    foreach ($tags as $href) {
        $candidate = bm_source_abs_url($href, $base);
        $host      = strtolower((string) parse_url($candidate, PHP_URL_HOST));
        if ($host !== '' && $host === $base_host && preg_match('#^https?://#i', $candidate)) {
            return $candidate;
        }
    }
    if ((int) $row_count >= 10) {
        return bm_source_listing_page_url($base, $next_page);
    }
    return '';
}

/**
 * خواندن فهرست سایت مبدأ. صفحات بعدی با rel=next یا مسیر /page/n دنبال می‌شوند؛
 * $max_pages=1 فقط همان صفحه را می‌خواند (برای پردازش مرحله‌ای آرشیو بزرگ).
 * خروجی: ['items' => [url => ['artist', 'song', 'title', 'image']], 'error', 'pages', 'warnings'].
 */
function bm_source_listing_items($url, $max = 10, $max_pages = 50) {
    $out       = ['items' => [], 'error' => '', 'pages' => 0, 'warnings' => []];
    $max       = max(1, (int) $max);
    $max_pages = max(1, min(250, (int) $max_pages));
    $current   = (string) $url;
    $seen_urls = [];
    $seen_sets = [];

    for ($page = 1; $page <= $max_pages; $page++) {
        if ($current === '' || isset($seen_urls[$current])) {
            $out['warnings'][] = 'صفحه‌بندی تکراری شد؛ خواندن برای جلوگیری از حلقه متوقف شد.';
            break;
        }
        $seen_urls[$current] = true;
        $response = bm_source_http_get($current, 30, ['memo' => false]);
        if ($response['body'] === '' || $response['code'] >= 400) {
            $message = ($response['error'] !== '' ? 'cURL: ' . $response['error'] : 'HTTP ' . $response['code']);
            if ($page === 1) {
                $out['error'] = $message;
            } elseif (in_array((int) $response['code'], [404, 410], true)) {
                // نبودن صفحه‌ی بعدی پایان طبیعی فهرست است.
                break;
            } else {
                $out['warnings'][] = 'صفحه‌ی ' . $page . ': ' . $message;
            }
            break;
        }
        $base = $response['url'] !== '' ? $response['url'] : $current;
        $rows = bm_source_artist_listing($response['body'], $base);
        if (empty($rows)) {
            if ($page === 1) {
                $out['error'] = 'آیتمی در صفحه پیدا نشد (ساختار صفحه عوض شده؟)';
            } else {
                $out['warnings'][] = 'صفحه‌ی ' . $page . ' بارگذاری شد ولی لینک پستی پیدا نشد؛ خواندن متوقف شد.';
            }
            break;
        }
        $page_urls = [];
        foreach ($rows as $row) {
            if (empty($row['url'])) {
                continue;
            }
            $item_url = rtrim((string) $row['url'], '/');
            $page_urls[] = $item_url;
            if (!isset($out['items'][$item_url])) {
                $out['items'][$item_url] = [
                    'artist' => (string) $row['artist'],
                    'song'   => (string) $row['song'],
                    'title'  => trim(($row['artist'] !== '' ? $row['artist'] . ' – ' : '') . $row['song']),
                    'image'  => isset($row['image']) ? (string) $row['image'] : '',
                ];
            }
            if (count($out['items']) >= $max) {
                break;
            }
        }
        $signature = sha1(implode("\n", array_values(array_unique($page_urls))));
        if (isset($seen_sets[$signature])) {
            $out['warnings'][] = 'صفحه‌ی ' . $page . ' همان ردیف‌های صفحه‌ی قبلی را برگرداند؛ صفحه‌بندی متوقف شد.';
            break;
        }
        $seen_sets[$signature] = true;
        $out['pages'] = $page;
        if (count($out['items']) >= $max || $page >= $max_pages) {
            if ($page >= $max_pages && $max_pages > 1 && count($out['items']) < $max) {
                $out['warnings'][] = 'حد مجاز صفحات (' . $max_pages . ') رسید.';
            }
            break;
        }
        $next = bm_source_listing_next_url($response['body'], $base, $page + 1, count($rows));
        if ($next === '') {
            break;
        }
        $current = $next;
    }
    return $out;
}

/* -------------------------------------------------------
 |  موزیک ویدیو و آلبوم (آرشیو هنرمندان → پست‌ساز)
 * ------------------------------------------------------ */

/**
 * لینک‌های کیفیت‌های موزیک ویدیو از صفحه‌ی ویدیو: ['1080' => url, '720' => url, '480' => url] (فقط کیفیت‌های موجود)
 * کیفیت از متن دکمه («1080p Full HD»، «720p HD»، «480p SD»؛ ویدیوهای قدیمی «HD»/«HQ») یا نام فایل («… 1080.mp4») خوانده می‌شود؛
 * لینکی که کیفیتش معلوم نشد به بالاترین جای خالی می‌رود (صفحه بالاترین کیفیت را اول می‌گذارد)
 */
function bm_source_video_links($body, $base = '') {
    $out     = ['1080' => '', '720' => '', '480' => ''];
    $unknown = [];
    $seen    = [];
    if (preg_match_all('#<a\b[^>]*\bhref=(["\'])(.*?)\1[^>]*>(.*?)</a>#isu', (string) $body, $anchors, PREG_SET_ORDER)) {
        foreach ($anchors as $anchor) {
            $href = html_entity_decode($anchor[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (!preg_match('#\.(?:mp4|mkv|webm|mov)(?:$|[?\#])#i', $href)) {
                continue;
            }
            $href = bm_source_abs_url($href, $base);
            if (isset($seen[$href])) {
                continue;
            }
            $seen[$href] = true;
            $quality = bm_source_video_quality_of($href, bm_source_text(preg_replace('#<[^>]+>#', ' ', $anchor[3])));
            if ($quality !== '' && $out[$quality] === '') {
                $out[$quality] = $href;
            } else {
                $unknown[] = $href;
            }
        }
    }
    if (empty($seen) && preg_match_all('#https?://[^\s"\'<>\\\\]+?\.(?:mp4|mkv|webm|mov)(?=$|["\'<>\s?\#])#iu', (string) $body, $m)) {
        // دکمه‌ای نبود: هر آدرس ویدیو داخل صفحه (مثلاً src پخش‌کننده)
        foreach (array_unique($m[0]) as $href) {
            $href    = html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $quality = bm_source_video_quality_of($href, '');
            if ($quality !== '' && $out[$quality] === '') {
                $out[$quality] = $href;
            } else {
                $unknown[] = $href;
            }
        }
    }
    foreach (array_unique($unknown) as $href) {
        if (in_array($href, $out, true)) {
            continue;
        }
        foreach (['1080', '720', '480'] as $quality) {
            if ($out[$quality] === '') {
                $out[$quality] = $href;
                break;
            }
        }
    }
    return array_filter($out);
}

/** کیفیت ویدیو از متن دکمه یا نام فایل: '1080' | '720' | '480' | '' (نامشخص) */
function bm_source_video_quality_of($href, $text) {
    $name = rawurldecode((string) basename((string) parse_url((string) $href, PHP_URL_PATH)));
    foreach ([bm_source_latin_digits($text), $name] as $hay) {
        if ($hay === '') {
            continue;
        }
        if (preg_match('/(?<!\d)(?:1080|2160)(?!\d)|\b4k\b|full\s*hd/iu', $hay)) {
            return '1080';
        }
        if (preg_match('/(?<!\d)720(?!\d)/u', $hay)) {
            return '720';
        }
        if (preg_match('/(?<!\d)(?:480|360|240)(?!\d)/u', $hay)) {
            return '480';
        }
        if (preg_match('/(?<![a-z])hd(?![a-z])/iu', $hay)) {
            return '720'; // ویدیوهای قدیمی: «- HD [Bia2Music].mp4»
        }
        if (preg_match('/(?<![a-z])(?:hq|sd|lq|low|mobile)(?![a-z])/iu', $hay)) {
            return '480'; // «- HQ [Bia2Music].mp4»
        }
    }
    return '';
}

/**
 * نام انگلیسی خواننده و اثر از نام فایل ویدیو: «Farzad Farzin - Gel Gel 1080.mp4» یا «Farzad Farzin - Nagi ke Nagoftam - HD [Bia2Music].mp4»
 * خروجی: ['artist_en', 'song_en'] (خالی اگر نام لاتین نداشت)
 */
function bm_source_names_from_video($href) {
    $out  = ['artist_en' => '', 'song_en' => ''];
    $href = trim((string) $href);
    if ($href === '') {
        return $out;
    }
    $name = (string) basename((string) parse_url($href, PHP_URL_PATH));
    for ($i = 0; $i < 2 && preg_match('/%[0-9A-Fa-f]{2}/', $name); $i++) {
        $name = rawurldecode($name);
    }
    $name = preg_replace('/\.(?:mp4|mkv|webm|mov|avi)$/i', '', $name);
    $name = preg_replace('/\s*[\[\(][^\[\]\(\)]*(?:bia2music|b2m|www\.|\.com|\.ir|\.net)[^\[\]\(\)]*[\]\)]\s*/iu', ' ', (string) $name); // «[Bia2Music]»
    $name = trim(preg_replace('/\s+/', ' ', str_replace('_', ' ', (string) $name)));
    for ($i = 0; $i < 3; $i++) {
        // کیفیت در انتها: «1080»، «720p»، «- HD»، «Full HD»، «HQ»، «SD»، «4K»
        $next = preg_replace('/(?:\s*[\-–]\s*|\s+)(?:(?:full\s*)?hd|hq|sd|lq|4k|(?:2160|1080|720|480|360|240)p?)\s*$/iu', '', $name);
        if ($next === $name) {
            break;
        }
        $name = trim((string) $next);
    }
    $name = trim((string) $name, " -–");
    if ($name === '' || !preg_match('/[A-Za-z]/', $name)) {
        return $out;
    }
    if (strpos($name, ' - ') !== false) {
        list($artist, $song) = explode(' - ', $name, 2);
        $out['artist_en'] = trim($artist);
        $out['song_en']   = trim(str_replace(' - ', ' ', $song));
    } else {
        $out['song_en'] = $name;
    }
    return $out;
}

/**
 * نام انگلیسی خواننده و آلبوم از پوشه‌ی فایل قطعه: «…/Reza Bahram - Nimi Az Man/Reza Bahram - 04 - Janam.mp3» یا پوشه‌ی «… [128]»
 * خروجی: ['artist_en', 'album_en'] (خالی اگر پوشه به شکل «Artist - Album» نبود)
 */
function bm_source_names_from_folder($href) {
    $out  = ['artist_en' => '', 'album_en' => ''];
    $path = (string) parse_url(trim((string) $href), PHP_URL_PATH);
    $dir  = (string) basename((string) dirname($path));
    for ($i = 0; $i < 2 && preg_match('/%[0-9A-Fa-f]{2}/', $dir); $i++) {
        $dir = rawurldecode($dir);
    }
    $dir = preg_replace('/\s*[\[\(](?:128|320|64|192)(?:\s*kbps)?[\]\)]\s*$/i', '', $dir);
    $dir = trim(preg_replace('/\s+/', ' ', str_replace('_', ' ', (string) $dir)));
    if ($dir === '' || !preg_match('/[A-Za-z]/', $dir) || strpos($dir, ' - ') === false) {
        return $out;
    }
    list($artist, $album) = explode(' - ', $dir, 2);
    $out['artist_en'] = trim($artist);
    $out['album_en']  = trim($album);
    return $out;
}

/** نام قطعه بدون شماره‌ی ابتدای نام فایل: «04 - Janam» / «04. Janam» / «04 Janam» → «Janam»؛ شماره در ['no'] برمی‌گردد (0 = نداشت) */
function bm_source_track_name_en($song_en) {
    $song_en = trim((string) $song_en);
    $no      = 0;
    if (preg_match('/^(\d{1,3})\s*(?:[\-–.)_]\s*|\s+)(?=\S)(.+)$/u', $song_en, $m) && preg_match('/[A-Za-z]/', $m[2])) {
        $no      = (int) $m[1];
        $song_en = trim($m[2]);
    }
    return ['name' => $song_en, 'no' => $no];
}

/**
 * قطعه‌های یک آلبوم از صفحه‌ی آلبوم سایت مبدأ: بخش «ترک‌های آلبوم» (تا تیتر بعدی)؛ هر قطعه لینک /{id}/{slug} با نام قطعه
 * (صفحه‌ی آلبوم خودش لینک mp3 ندارد؛ لینک‌های 320/128 هر قطعه در صفحه‌ی همان قطعه است — bm_source_read)
 * خروجی: [['url' => …, 'song' => …], …] به ترتیب صفحه، بدون تکرار و بدون خود صفحه؛ اگر بخش پیدا نشد آرایه‌ی خالی
 */
function bm_source_album_tracks($html, $base = '', $self_url = '') {
    $html = (string) $html;
    if (trim($html) === '') {
        return [];
    }
    if (!preg_match('//u', $html)) {
        $html = (string) @iconv('UTF-8', 'UTF-8//IGNORE', $html);
    }
    $body    = bm_source_body($html);
    $self_id = preg_match('#/(\d{4,})/[^/]+#', (string) $self_url, $m) ? $m[1] : '';

    // هر جایی که «ترک‌های آلبوم» آمده (تیتر بخش): از آن‌جا تا تیتر بعدی یا «نظرات»؛ اولین محدوده‌ای که لینک قطعه دارد
    if (!preg_match_all('/ترک[\s\x{200C}]*های\s+آلبوم/u', $body, $heads, PREG_OFFSET_CAPTURE)) {
        return [];
    }
    foreach ($heads[0] as $head) {
        $region = substr($body, $head[1] + strlen($head[0]));
        $region = preg_replace('#^[^<]*</h[1-6]>#iu', '', $region, 1); // پایان تگ تیتر خود بخش
        $cut    = strlen($region);
        foreach (['#<h[12]\b#iu', '#<footer\b#iu', '/>\s*نظرات\s*</u', '/(?:آهنگ|آلبوم|ویدیو)[\s\x{200C}]*های\s+(?:مشابه|دیگر|بیشتر|پیشنهادی)/u'] as $stop) {
            if (preg_match($stop, $region, $sm, PREG_OFFSET_CAPTURE) && $sm[0][1] < $cut) {
                $cut = $sm[0][1];
            }
        }
        $region = substr($region, 0, $cut);
        if (!preg_match_all('#<a\b[^>]*\bhref=(["\'])([^"\']*?/\d{4,}/[^"\'/?\#]+/?)\1[^>]*>(.*?)</a>#isu', $region, $anchors, PREG_SET_ORDER)) {
            continue;
        }
        $items = [];
        foreach ($anchors as $anchor) {
            $url = rtrim(bm_source_abs_url(html_entity_decode($anchor[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'), $base), '/');
            $key = preg_match('#/(\d{4,})/[^/]+$#', $url, $m) ? $m[1] : $url;
            if ($self_id !== '' && $key === $self_id) {
                continue;
            }
            $inner = $anchor[3];
            $song  = preg_match('#<(strong|b|h[1-6])\b[^>]*>(.*?)</\1>#isu', $inner, $m) ? bm_source_text($m[2]) : bm_source_text(preg_replace('#<img\b[^>]*>#iu', ' ', $inner));
            $song  = trim((string) preg_replace('/^[0-9۰-۹]{1,2}\s*[.\-–)]\s+(?=\S)/u', '', $song)); // «01. نام» → «نام»
            if (!isset($items[$key])) {
                $items[$key] = ['url' => $url, 'song' => $song];
            } elseif ($items[$key]['song'] === '' && $song !== '') {
                $items[$key]['song'] = $song;
            }
        }
        if (!empty($items)) {
            return array_values($items);
        }
    }
    return [];
}

/** برچسب فارسی نوع صفحه برای گزارش */
function bm_source_kind_label($kind) {
    $labels = [
        'album'    => 'آلبوم (یا قطعه‌ای از آلبوم)',
        'video'    => 'موزیک ویدیو',
        'playlist' => 'پلی‌لیست',
        'music'    => 'تک‌آهنگ',
        'podcast'  => 'پادکست',
        'remix'    => 'ریمیکس',
        'madahi'   => 'مداحی / نوحه',
        'track'    => 'قطعه‌ی داخل آلبوم',
    ];
    return isset($labels[$kind]) ? $labels[$kind] : '';
}

/**
 * زیرنوع صفحه‌ی music از ژانر: /genre/religious و برچسب‌های مذهبی/اسلامی/نوحه/مداحی → madahi؛ پادکست → podcast، ریمیکس → remix؛ وگرنه ''
 * سایت مبدأ این صفحه‌ها را از نظر نوع پایه «آهنگ» می‌بیند؛ genre_slug مسیر ثبت دسته‌بندی‌شده را تعیین می‌کند.
 */
function bm_source_subkind(array $result) {
    $page_kind = isset($result['kind']) ? (string) $result['kind'] : '';
    if ($page_kind !== '' && $page_kind !== 'music') {
        return '';
    }
    $slug  = strtolower(isset($result['genre_slug']) ? (string) $result['genre_slug'] : '');
    $style = isset($result['style']) ? (string) $result['style'] : '';
    if (in_array($slug, ['religious', 'islamic', 'madahi', 'nohe', 'noheh', 'noha'], true)
        || preg_match('/مذهبی|اسلامی|نوحه|مداحی|religious|islamic|madahi|noheh?|noha/iu', $style)) {
        return 'madahi';
    }
    if ($slug === 'podcast' || $slug === 'podcasts' || preg_match('/پادکست|podcast/iu', $style)) {
        return 'podcast';
    }
    if (strpos($slug, 'remix') !== false || preg_match('/ر[یي]?میکس|remix/iu', $style)) {
        return 'remix';
    }
    return '';
}

/**
 * نام اثر ریمیکس بدون برچسب خالیِ «(ریمیکس)» / «ریمیکس» در انتها: «برقصا (ریمیکس)» → «برقصا»، «ستمگر ریمیکس» → «ستمگر»
 * — چون عنوان پست خودش «دانلود ریمیکس … از …» است. «برقصا (ریمیکس عابد)» دست نمی‌خورد (نام ریمیکسر اطلاعات است).
 */
function bm_source_strip_remix_tag($song) {
    $song    = trim((string) $song);
    $cleaned = preg_replace('/\s*[\(\[（]\s*ر[یي]?میکس\s*[\)\]）]\s*$/u', '', $song);
    if ($cleaned === $song) {
        $cleaned = preg_replace('/\s+ر[یي]?میکس\s*$/u', '', $song);
    }
    $cleaned = trim((string) $cleaned);
    return ($cleaned !== '' && preg_match('/\p{L}|\d/u', $cleaned)) ? $cleaned : $song;
}
