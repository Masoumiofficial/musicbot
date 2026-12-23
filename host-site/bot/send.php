<?php
/**
 * ارسال یک لینک صفحه‌ی سایت مبدأ به سایت — تشخیص نوع صفحه و انتخاب مسیر ثبت (کتابخانه‌ی مشترک)
 *   تک‌آهنگ            → ربات (bot/manual.php با همان یوزر/رمز؛ همان مسیر آرشیو هنرمندان)
 *   موزیک ویدیو / آلبوم / پادکست / ریمیکس → موتور پست‌ساز (bot/media.php → postsaz/engine.php)
 *   قطعه‌ی داخل آلبوم / پلی‌لیست → رد می‌شود (status = skipped) و برای قطعه، لینک صفحه‌ی آلبوم پیشنهاد می‌شود
 *
 * استفاده: «فول آرشیو» (full-archive/core/api.php). پیش‌نیاز صدازننده (در سطح بالای فایل، به همین ترتیب):
 *   bot/config.php، bot/auth.php (+ bm_require_auth)، postsaz/config.php، wp-load.php، postsaz/engine.php، bot/source.php، bot/media.php
 *   — بدون postsaz/engine.php فقط تک‌آهنگ (مسیر ربات) کار می‌کند و بقیه «error / setup» می‌شوند
 *
 * خروجی bm_send_import: آرایه‌ی نتیجه مثل JSON آرشیو — status: ok | exists | error | skipped،
 *   reason، message، post_id، link، title، note، html، warning + kind (نوع تشخیص‌داده‌شده) و album_url (برای قطعه‌ی آلبوم)
 */

if (!function_exists('bm_send_probe')) {

    /** برچسب فارسی نوع‌ها (نوع مسیر ثبت) */
    function bm_send_kind_label($kind) {
        $labels = [
            'music'    => 'تک‌آهنگ',
            'video'    => 'موزیک ویدیو',
            'album'    => 'آلبوم',
            'podcast'  => 'پادکست',
            'remix'    => 'ریمیکس',
            'madahi'   => 'مداحی / نوحه',
            'track'    => 'قطعه‌ی داخل آلبوم',
            'playlist' => 'پلی‌لیست',
        ];
        return isset($labels[$kind]) ? $labels[$kind] : (string) $kind;
    }

    /**
     * حدس نوع از نامک لینک (بدون خواندن صفحه؛ برای نمایش در فهرست‌ها): album | video | remix | podcast | madahi | ''
     */
    function bm_send_guess_kind($url) {
        $path = strtolower((string) parse_url((string) $url, PHP_URL_PATH));
        $slug = basename(trim($path, '/'));
        if (preg_match('#-album(?:-\d+)?$#', $slug) || preg_match('#^/albums?(?:/|$)#', $path)) {
            return 'album';
        }
        if (preg_match('#(?:^|-)(?:music-)?video(?:-\d+)?$#', $slug) || preg_match('#^/(?:videos?|teasers?|karaoke)(?:/|$)#', $path)) {
            return 'video';
        }
        if (strpos($path, '/playlist') !== false) {
            return 'playlist';
        }
        if (preg_match('#(?:^|-)(?:remix|ramix|rmx)(?:-|$)#', $slug)) {
            return 'remix';
        }
        if (preg_match('#(?:^|-)(?:religious|islamic|madahi|noheh?|noha)(?:-|$)#', $slug)) {
            return 'madahi';
        }
        if (preg_match('#(?:^|-)(?:podcast|podcasts|radio|mix|mixland|episode)(?:-|$)#', $slug)) {
            return 'podcast';
        }
        return '';
    }

    /** متن تمیز (بدون تگ و فاصله‌ی اضافه) — bm_clean_text ربات اگر بارگذاری شده باشد، وگرنه معادل ساده‌اش */
    function bm_send_clean($value) {
        if (function_exists('bm_clean_text')) {
            return bm_clean_text($value);
        }
        return is_string($value) ? trim(function_exists('wp_strip_all_tags') ? wp_strip_all_tags($value) : strip_tags($value)) : '';
    }

    /**
     * خواندن صفحه‌ی مبدأ و تشخیص نوع واقعی (همان قاعده‌ی auto.php):
     *   video → موزیک ویدیو؛ album بدون لینک 320/128 خودش و با بخش «ترک‌های آلبوم» → آلبوم؛ album با لینک فایل → قطعه‌ی آلبوم (track)؛
     *   playlist → پلی‌لیست؛ music → تک‌آهنگ، و اگر ژانر یا نامک صفحه پادکست/ریمیکس/مذهبی را نشان دهد → نوع همان‌گروه
     * خروجی: ['ok', 'error', 'kind', 'type' (کلید مسیر ثبت یا '' = رد), 'artist', 'song', 'artist_en', 'song_en', 'image', 'date',
     *          'album_url', 'has_file', 'page' (نتیجه‌ی bm_source_parse)]
     */
    function bm_send_probe($url) {
        $out = [
            'ok' => false, 'error' => '', 'kind' => '', 'type' => '', 'artist' => '', 'song' => '', 'artist_en' => '', 'song_en' => '',
            'image' => '', 'date' => '', 'album_url' => '', 'has_file' => false, 'page' => [],
        ];
        $response = bm_source_http_get($url, 40);
        if ($response['body'] === '' || $response['code'] >= 400) {
            $out['error'] = 'صفحه‌ی مبدأ خوانده نشد (' . ($response['error'] !== '' ? 'cURL: ' . $response['error'] : 'HTTP ' . $response['code']) . ')';
            return $out;
        }
        $base   = $response['url'] !== '' ? $response['url'] : (string) $url;
        $parsed = bm_source_parse($response['body'], $base);
        $page   = is_array($parsed['result']) ? $parsed['result'] : [];
        $kind   = (string) $parsed['kind'];
        $file   = trim((string) ($page['music320'] ?? '')) !== '' || trim((string) ($page['music128'] ?? '')) !== '';

        $out['ok']        = true;
        $out['page']      = $page;
        $out['has_file']  = $file;
        $out['artist']    = isset($page['artist']) ? bm_send_clean($page['artist']) : '';
        $out['song']      = isset($page['song']) ? bm_send_clean($page['song']) : '';
        $out['artist_en'] = isset($page['artist_en']) ? bm_send_clean($page['artist_en']) : '';
        $out['song_en']   = isset($page['song_en']) ? bm_send_clean($page['song_en']) : '';
        $out['image']     = isset($page['image']) ? (string) $page['image'] : '';
        $out['date']      = !empty($page['date_jalali']) ? (string) $page['date_jalali'] : (isset($page['date']) ? (string) $page['date'] : '');
        $out['album_url'] = isset($page['album_url']) ? (string) $page['album_url'] : '';

        if ($kind === 'video') {
            $out['kind'] = 'video';
            $out['type'] = 'video';
        } elseif ($kind === 'album') {
            if (!$file && !empty(bm_source_album_tracks($response['body'], $base, (string) $url))) {
                $out['kind'] = 'album';
                $out['type'] = 'album';
            } else {
                $out['kind'] = 'track'; // قطعه‌ی داخل آلبوم: لینک 320/128 خودش را دارد؛ ربات/آرشیو آن را تک‌آهنگ حساب نمی‌کند
                $out['type'] = '';
            }
        } elseif ($kind === 'playlist') {
            $out['kind'] = 'playlist';
            $out['type'] = '';
        } else {
            $sub = !empty($page) && function_exists('bm_source_subkind') ? bm_source_subkind($page) : '';
            if ($sub === '') {
                // بعضی صفحه‌های remix/podcast/religious در سایت مبدأ با kind=music و بدون ژانر قابل‌خواندن برمی‌گردند؛
                // نامک لینک را هم مثل تشخیص اولیه‌ی فول آرشیو بررسی کن تا قالب پست/دسته اشتباه نشود.
                $slug_kind = bm_send_guess_kind($base);
                if (in_array($slug_kind, ['podcast', 'remix', 'madahi'], true)) {
                    $sub = $slug_kind;
                }
            }
            $out['kind'] = $sub !== '' ? $sub : 'music';
            $out['type'] = $out['kind'];
            if ($parsed['error'] !== '' && empty($page)) {
                $out['error'] = (string) $parsed['error']; // نام‌ها خوانده نشد؛ مسیر ربات خودش پیام می‌دهد
            }
        }
        return $out;
    }

    /** آدرس bot/manual.php: $urlsite در config ربات، وگرنه همین درخواست (همان سایت) — مثل archive/core/script.php */
    function bm_send_manual_url() {
        $urlsite = isset($GLOBALS['urlsite']) && is_string($GLOBALS['urlsite']) ? trim($GLOBALS['urlsite']) : '';
        if ($urlsite !== '') {
            $home = rtrim($urlsite, '/');
        } elseif (function_exists('home_url')) {
            $home = rtrim((string) home_url('/'), '/');
        } else {
            return ''; // never derive a credential-bearing destination from the request Host header
        }
        $parts = @parse_url($home);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || empty($parts['host']) || !empty($parts['user']) || !empty($parts['pass'])
            || !empty($parts['query']) || !empty($parts['fragment'])) {
            return ''; // Basic Auth must not be sent over HTTP or to a user-controlled URL
        }
        return $home . '/bot/manual.php';
    }
    /**
     * تک‌آهنگ: ارسال به bot/manual.php با همان یوزر/رمز (مسیر کامل ربات: عنوان «دانلود آهنگ …»، ترم‌ها، واترمارک، هاست دانلود …)
     * خروجی: نتیجه‌ی خوانده‌شده از نشانگر BM_RESULT ربات (status ok | exists | error)
     */
    function bm_send_manual($url, $same_title) {
        $userpwd = function_exists('bm_auth_userpwd') ? bm_auth_userpwd() : '';
        if ($userpwd === '') {
            return bm_send_result('error', 'auth', 'یوزر/رمز پنل ربات در دسترس نیست (برای فراخوانی bot/manual.php لازم است).');
        }
        $manual_url = bm_send_manual_url();
        if ($manual_url === '') {
            return bm_send_result('error', 'setup', 'آدرس HTTPS معتبر سایت برای تماس امن با bot/manual.php تنظیم نشده است.');
        }
        if (!function_exists('curl_init') || !function_exists('curl_setopt_array')) {
            return bm_send_result('error', 'setup', 'cURL extension is unavailable; no authenticated request was sent.');
        }
        $ch = curl_init($manual_url);
        $options = [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => ['link' => (string) $url, 'same_title' => $same_title ? '1' : '0'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
            CURLOPT_USERPWD => $userpwd,
            CURLOPT_CONNECTTIMEOUT => 30,
            CURLOPT_TIMEOUT => 900,
        ];
        if (!curl_setopt_array($ch, $options)) {
            if (PHP_VERSION_ID < 80000) {
                curl_close($ch);
            }
            return bm_send_result('error', 'setup', 'تنظیمات امن cURL اعمال نشد؛ اطلاعات ورود ارسال نشد.');
        }
        if (!function_exists('bm_source_pin_curl') || !bm_source_pin_curl($ch, $manual_url, true)) {
            if (PHP_VERSION_ID < 80000) {
                curl_close($ch);
            }
            return bm_send_result('error', 'setup', 'مقصد HTTPS عمومی یا DNS قابل pin نیست؛ اطلاعات ورود ارسال نشد.');
        }
        $body  = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $code  = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch);
        }
        if ($errno !== 0) {
            return bm_send_result('error', 'curl', 'ارتباط با manual.php برقرار نشد: ' . $error . ' (' . $manual_url . ')');
        }
        if ($code === 401) {
            return bm_send_result('error', 'auth', 'یوزر یا رمز پنل ربات پذیرفته نشد (401).');
        }
        $parsed = bm_send_parse_bot_response(is_string($body) ? $body : '');
        if ($code < 200 || $code >= 300) {
            if ($parsed['status'] === 'ok' || $parsed['status'] === 'exists') {
                $parsed['message'] .= ' (HTTP ' . $code . ')';
                return $parsed;
            }
            return bm_send_result('error', 'http', 'manual.php با خطای HTTP ' . $code . ' پاسخ داد' . ($parsed['message'] !== '' ? ': ' . $parsed['message'] : ''));
        }
        return $parsed;
    }

    /** آرایه‌ی نتیجه با کلیدهای ثابت */
    function bm_send_result($status, $reason, $message, array $extra = []) {
        $data = array_merge([
            'status' => $status, 'reason' => $reason, 'message' => $message, 'post_id' => 0, 'link' => '', 'title' => '', 'note' => '',
            'html' => '', 'warning' => '', 'kind' => '', 'album_url' => '',
        ], $extra);
        $data['status']  = $status;
        $data['reason']  = $reason;
        $data['message'] = $message;
        return $data;
    }

    /**
     * ثبت یک لینک مبدأ
     *   $hints      : ['artist', 'song', 'artist_en'] نام‌های فهرست (اختیاری؛ برای مسیر پست‌ساز بر نام‌های صفحه مقدم‌اند)
     *   $same_title : عنوان تکراری با شماره ثبت شود
     *   $type       : '' = نوع از خودِ صفحه تشخیص داده می‌شود؛ یا music | video | album | podcast | remix | madahi برای اجبار مسیر
     */
    function bm_send_import($url, array $hints = [], $same_title = false, $type = '') {
        $url = trim((string) $url);
        if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
            return bm_send_result('error', 'input', 'لینک مبدأ معتبر نیست.');
        }
        $probe = null;
        $type  = (string) $type;
        if ($type === '') {
            $probe = bm_send_probe($url);
            if (!$probe['ok']) {
                return bm_send_result('error', 'source', $probe['error']);
            }
            $type = $probe['type'];
            if ($type === '') {
                $label = bm_send_kind_label($probe['kind']);
                $msg   = $probe['kind'] === 'track'
                    ? 'این صفحه قطعه‌ای از یک آلبوم است؛ به‌جای قطعه، خودِ آلبوم ثبت می‌شود' . ($probe['album_url'] !== '' ? ' (لینک آلبوم: ' . $probe['album_url'] . ')' : ' (لینک آلبوم در صفحه پیدا نشد؛ از فهرست آلبوم‌های هنرمند بفرستید)')
                    : 'این صفحه ' . $label . ' است و ثبت نمی‌شود.';
                return bm_send_result('skipped', 'kind', $msg, [
                    'kind'      => $probe['kind'],
                    'album_url' => $probe['album_url'],
                    'title'     => trim($probe['artist'] . ' – ' . $probe['song'], ' –'),
                ]);
            }
        }

        if ($type === 'music') {
            $result = bm_send_manual($url, (bool) $same_title);
        } else {
            if (!function_exists('bm_media_import') || !function_exists('ps_run')) {
                return bm_send_result('error', 'setup', 'موتور پست‌ساز بارگذاری نشده (پوشه‌ی postsaz کنار پوشه‌ی bot لازم است)؛ ' . bm_send_kind_label($type) . ' ثبت نشد.', ['kind' => $type]);
            }
            try {
                $result = bm_media_import($type, $url, [
                    'artist'    => isset($hints['artist']) ? (string) $hints['artist'] : '',
                    'song'      => isset($hints['song']) ? (string) $hints['song'] : '',
                    'artist_en' => isset($hints['artist_en']) ? (string) $hints['artist_en'] : '',
                ], (bool) $same_title);
            } catch (Throwable $e) {
                $result = bm_send_result('error', 'fatal', 'خطای اجرا: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
            }
        }
        $result            = bm_send_result($result['status'], $result['reason'], $result['message'], $result);
        $result['kind']    = $type;
        if ($result['title'] === '' && $probe !== null && ($probe['artist'] !== '' || $probe['song'] !== '')) {
            $result['title'] = trim($probe['artist'] . ' – ' . $probe['song'], ' –');
        }
        return $result;
    }

    /**
     * خواندن نتیجه‌ی واقعی از خروجی bot/manual.php (نشانگر <!--BM_RESULT {...} --> که ربات در انتهای خروجی می‌گذارد)
     * — همان bm_archive_parse_bot_response آرشیو هنرمندان (دو نسخه‌ی یکسان؛ آرشیو مستقل از این فایل می‌ماند)
     * خروجی: ['status', 'reason', 'message', 'post_id', 'link', 'title', 'note', 'html', 'warning']
     */
    function bm_send_parse_bot_response($body) {
        $body   = is_string($body) ? $body : '';
        $result = ['status' => 'error', 'reason' => 'unknown', 'message' => '', 'post_id' => 0, 'link' => '', 'title' => '', 'note' => '', 'html' => '', 'warning' => ''];

        if (preg_match_all('/<!--BM_RESULT\s+(\{.*?\})\s*-->/su', $body, $m) && !empty($m[1])) {
            $data = json_decode(end($m[1]), true);
            if (is_array($data) && !empty($data['status'])) {
                $result['status']  = in_array($data['status'], ['ok', 'exists', 'error'], true) ? $data['status'] : 'error';
                $result['reason']  = isset($data['reason']) ? (string) $data['reason'] : ($result['status'] === 'ok' ? 'created' : 'unknown');
                $result['message'] = isset($data['message']) ? (string) $data['message'] : '';
                $result['post_id'] = isset($data['post_id']) ? (int) $data['post_id'] : 0;
                $result['link']    = isset($data['link']) && is_string($data['link']) ? $data['link'] : '';
                $result['title']   = isset($data['title']) ? (string) $data['title'] : '';
                $result['note']    = isset($data['note']) ? (string) $data['note'] : '';
                if ($result['status'] === 'ok') {
                    $parts = ['پست ' . $result['post_id'] . ' ساخته شد'];
                    if (isset($data['published']) && !$data['published']) {
                        $parts[] = 'ولی منتشر نشد (پیش‌نویس ماند)';
                    }
                    if (array_key_exists('download', $data) && $data['download'] === false) {
                        $parts[] = 'فایل‌ها به هاست دانلود منتقل نشدند' . (!empty($data['download_error']) ? ' (' . (string) $data['download_error'] . ')' : '');
                        $result['warning'] = 'فایل‌ها به هاست دانلود منتقل نشدند — بعد از رفع مشکل از bot/dl-repair.php دوباره بفرستید';
                    } elseif (!empty($data['download_note'])) {
                        // فقط یکی از دو کیفیت رسیده و پست با همان منتشر شده (مثلاً لینک 320 مبدأ خراب بود)
                        $parts[] = (string) $data['download_note'];
                    }
                    if ($result['note'] !== '') {
                        $parts[] = $result['note'];
                    }
                    $result['message'] = implode('؛ ', $parts);
                }
            }
        }

        // متن خوانا برای پنل نتیجه (بدون اسکریپت ریدایرکت و نشانگر)
        $html = preg_replace('#<script\b[^>]*>.*?</script>#is', '', $body);
        $html = preg_replace('/<!--BM_RESULT\s+\{.*?\}\s*-->/su', '', $html);
        $html = trim((string) $html);

        if ($result['message'] === '' || ($result['status'] === 'error' && $result['reason'] === 'unknown')) {
            $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8')));
            if (strpos($text, 'پست با موفقیت ساخته شد') !== false) {
                $result['status'] = 'ok';
                $result['reason'] = 'created';
                if (preg_match('/ID پست:\s*(\d+)/u', $text, $pm)) {
                    $result['post_id'] = (int) $pm[1];
                }
                $result['message'] = 'پست ساخته شد' . ($result['post_id'] ? ' (ID ' . $result['post_id'] . ')' : '');
            } elseif (strpos($text, 'قبلاً ثبت شده') !== false) {
                $result['status'] = 'exists';
                $result['reason'] = 'title';
                if (preg_match('/ID:\s*(\d+)/u', $text, $pm)) {
                    $result['post_id'] = (int) $pm[1];
                }
                $result['message'] = 'قبلاً ثبت شده' . ($result['post_id'] ? ' (ID ' . $result['post_id'] . ')' : '');
            } else {
                $result['status']  = 'error';
                $result['message'] = $text !== '' ? mb_substr($text, 0, 300) : 'پاسخ خالی از سایت';
            }
        }

        // فقط گزارش خود ربات (div گزارش) نمایش داده می‌شود؛ خطاهای خام PHP به شکل متن
        if ($result['status'] === 'ok' && preg_match('#<div[^>]*>\s*<strong>پست با موفقیت ساخته شد\.</strong>.*?</div>#su', $html, $dm)) {
            $result['html'] = $dm[0];
        } else {
            $result['html'] = '';
        }

        return $result;
    }
}
