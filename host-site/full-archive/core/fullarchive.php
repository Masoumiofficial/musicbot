<?php
/**
 * فول آرشیو — توابع (پیشوند bmfa_؛ مستقل از پوشه‌ی archive)
 *
 * فهرست کامل همه‌ی پست‌های سایت مبدأ از نقشه‌ی سایت آن (sitemap.xml → post-sitemap*.xml و artists-sitemap*.xml) در دو جدول
 * محلی نگه داشته می‌شود تا بدون تماس با سایت مبدأ قابل مرور، جست‌وجو و فیلتر باشد و هر آیتم با یک کلیک (یا دسته‌ای) به سایت
 * فرستاده شود (bot/send.php: تک‌آهنگ → ربات، بقیه → موتور پست‌ساز).
 *
 *   {prefix}bm_fullarchive          هر پست مبدأ: شناسه‌ی عددی (source_id = /{id}/{slug})، لینک، نامک، نامک هنرمند (تطبیق پیشوند نامک با
 *                                   فهرست هنرمندان)، نوع (حدسی از نامک یا قطعی بعد از خواندن صفحه/فهرست هنرمند)، نام فارسی خواننده و اثر
 *                                   (اگر از فهرست هنرمند یا بعد از ارسال معلوم شده باشد)، تصویر بندانگشتی، تاریخ، وضعیت ارسال و پست ساخته‌شده
 *   {prefix}bm_fullarchive_artists  هنرمندان: نامک، نام انگلیسی (از نامک)، نام فارسی (بعد از خواندن فهرست هنرمند)، تعداد آیتم
 *   option bm_fullarchive_state     کدام نقشه با کدام lastmod خوانده شده (به‌روزرسانی فقط نقشه‌های تغییرکرده را دوباره می‌خواند)
 *
 * پیش‌نیاز: وردپرس ($wpdb)، bot/source.php (bm_source_http_get، bm_source_listing_items …)، bot/send.php (bm_send_guess_kind، bm_send_import)
 */

if (!function_exists('bmfa_table')) {

    /**
     * شماره‌ی نسخه‌ی این کتابخانه — index.php و api.php با آن می‌فهمند فایل‌های پوشه‌ی core هم‌نسخه‌اند یا یکی قدیمی مانده
     * (وقتی فقط بعضی فایل‌ها روی هاست جایگزین شوند، به‌جای خطای گنگ «action ناشناخته» پیام روشن داده می‌شود)
     */
function bmfa_version() {
        return 8;
    }

    function bmfa_table() {
        global $wpdb;
        return $wpdb->prefix . 'bm_fullarchive';
    }

    function bmfa_artists_table() {
        global $wpdb;
        return $wpdb->prefix . 'bm_fullarchive_artists';
    }

    /** نوع‌های آیتم: کلید → برچسب (kind خالی = تک‌آهنگ/نامعلوم تا صفحه خوانده شود) */
    function bmfa_kinds() {
        return [
            'music'    => 'تک‌آهنگ',
            'video'    => 'موزیک ویدیو',
            'album'    => 'آلبوم',
            'podcast'  => 'پادکست',
            'remix'    => 'ریمیکس',
            'madahi'   => 'مداحی / نوحه',
            'track'    => 'قطعه‌ی آلبوم',
            'playlist' => 'پلی‌لیست',
        ];
    }

    /** وضعیت‌های ارسال: '' (جدید) | ok (ثبت شد) | exists (قبلاً در سایت) | failed (خطا) | skipped (رد شد) */
    function bmfa_statuses() {
        return ['' => 'جدید', 'ok' => 'ثبت شد', 'exists' => 'قبلاً ثبت شده', 'failed' => 'خطا', 'skipped' => 'رد شد'];
    }

    /** جدول‌ها اگر نبودند ساخته می‌شوند (و ستون‌های نسخه‌های بعدی اضافه می‌شوند) */
    function bmfa_install() {
        global $wpdb;
        $t       = bmfa_table();
        $a       = bmfa_artists_table();
        $charset = $wpdb->get_charset_collate();
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($t))) !== $t) {
            $wpdb->query("CREATE TABLE {$t} (
                source_id BIGINT UNSIGNED NOT NULL,
                url VARCHAR(500) NOT NULL DEFAULT '',
                slug VARCHAR(300) NOT NULL DEFAULT '',
                artist_slug VARCHAR(190) NOT NULL DEFAULT '',
                kind VARCHAR(16) NOT NULL DEFAULT '',
                sure TINYINT UNSIGNED NOT NULL DEFAULT 0,
                artist VARCHAR(190) NOT NULL DEFAULT '',
                song VARCHAR(300) NOT NULL DEFAULT '',
                image VARCHAR(500) NOT NULL DEFAULT '',
                lastmod DATETIME NULL DEFAULT NULL,
                status VARCHAR(12) NOT NULL DEFAULT '',
                post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                note VARCHAR(600) NOT NULL DEFAULT '',
                sent_at DATETIME NULL DEFAULT NULL,
                sitemap VARCHAR(80) NOT NULL DEFAULT '',
                PRIMARY KEY (source_id),
                KEY artist_slug (artist_slug),
                KEY kind (kind),
                KEY status (status),
                KEY lastmod (lastmod)
            ) {$charset}");
        }
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($a))) !== $a) {
            $wpdb->query("CREATE TABLE {$a} (
                slug VARCHAR(190) NOT NULL,
                name_en VARCHAR(190) NOT NULL DEFAULT '',
                name_fa VARCHAR(190) NOT NULL DEFAULT '',
                items INT UNSIGNED NOT NULL DEFAULT 0,
                image VARCHAR(500) NOT NULL DEFAULT '',
                lastmod DATETIME NULL DEFAULT NULL,
                enriched_at DATETIME NULL DEFAULT NULL,
                PRIMARY KEY (slug),
                KEY items (items)
            ) {$charset}");
        }
        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($t))) === $t
            && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($a))) === $a;
    }

    function bmfa_state() {
        $state = get_option('bm_fullarchive_state', []);
        if (!is_array($state)) {
            $state = [];
        }
        return $state + ['sitemaps' => [], 'built_at' => 0, 'updated_at' => 0, 'index_url' => '', 'index_effective' => '', 'index' => []];
    }

    function bmfa_save_state(array $state) {
        update_option('bm_fullarchive_state', $state, false);
    }

    /** آدرس نقشه‌ی سایت اصلی مبدأ ($bot_fullarchive_sitemap در bot/config.php) */
    function bmfa_index_url() {
        $url = isset($GLOBALS['bot_fullarchive_sitemap']) && is_string($GLOBALS['bot_fullarchive_sitemap']) ? trim($GLOBALS['bot_fullarchive_sitemap']) : '';
        return $url !== '' ? $url : 'https://www.mybia2music.com/sitemap.xml';
    }

    /** «2026-11-17T07:43:05+00:00» → «2026-11-17 07:43:05» (یا '' = نامعلوم؛ در SQL با NULLIF به NULL تبدیل می‌شود) */
    function bmfa_datetime($value) {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }
        $time = strtotime($value);
        return $time ? gmdate('Y-m-d H:i:s', $time) : '';
    }

    /** پاک‌سازی متن فهرست مبدأ: بدون تگ، nbsp/نیم‌فاصله → فاصله، فاصله‌های تکراری یکی */
    function bmfa_norm($text) {
        $text = is_string($text) ? $text : '';
        $text = function_exists('wp_strip_all_tags') ? wp_strip_all_tags($text) : strip_tags($text);
        $text = str_replace(["\xC2\xA0", "\xE2\x80\x8C"], ' ', $text);
        $text = preg_replace('/\s+/u', ' ', $text);
        return trim((string) $text);
    }

    /** نامک → کلمه‌های انگلیسی با حرف اول بزرگ: «dj-darush-malmir» → «Dj Darush Malmir» */
    function bmfa_slug_words($slug) {
        if (function_exists('bm_source_slug_words')) {
            return bm_source_slug_words($slug);
        }
        return ucwords(str_replace('-', ' ', (string) $slug));
    }

    /* -------------------------------------------------------
     |  نقشه‌ی سایت مبدأ
     * ------------------------------------------------------ */

    /** گروه یک فایل نقشه از نامش: post | artist | skip */
    function bmfa_sitemap_group($url) {
        $name = strtolower(basename((string) parse_url((string) $url, PHP_URL_PATH)));
        if (preg_match('/^(?:post-sitemap\d*|new-sitemap)\.xml$/', $name)) {
            return 'post';
        }
        if (preg_match('/^artists?-sitemap\d*\.xml$/', $name)) {
            return 'artist';
        }
        return 'skip';
    }

    /** شماره‌ی فایل برای مرتب‌سازی (post-sitemap137.xml → 137؛ new-sitemap.xml → 100000 تا اول خوانده شود) */
    function bmfa_sitemap_order($url) {
        $name = strtolower(basename((string) parse_url((string) $url, PHP_URL_PATH)));
        if ($name === 'new-sitemap.xml') {
            return 100000;
        }
        return preg_match('/(\d+)\.xml$/', $name, $m) ? (int) $m[1] : 1;
    }

    /** پاسخ HTTP موفق و غیرخالی؟ */
    function bmfa_http_ok(array $r) {
        return isset($r['body'], $r['code']) && $r['body'] !== '' && (string) (isset($r['error']) ? $r['error'] : '') === '' && (int) $r['code'] > 0 && (int) $r['code'] < 400;
    }

    /** «12345» → «12.1 KB» */
    function bmfa_human_bytes($n) {
        $n = (int) $n;
        if ($n >= 1048576) {
            return round($n / 1048576, 1) . ' MB';
        }
        if ($n >= 1024) {
            return round($n / 1024, 1) . ' KB';
        }
        return $n . ' B';
    }

    /**
     * اگر به‌جای فایل، صفحه‌ی چالش/مسدودسازی (Cloudflare، ArvanCloud، WAF) یا — وقتی XML انتظار داریم — یک صفحه‌ی HTML برگشته باشد،
     * توضیح کوتاه برمی‌گرداند؛ وگرنه '' (پاسخ قابل استفاده است)
     */
    function bmfa_block_reason($body, $code, $expect_xml = true) {
        $code = (int) $code;
        $head = substr((string) $body, 0, 6000);
        if ($head !== '') {
            if (preg_match('/cf-browser-verification|cf_chl_opt|<title>\s*Just a moment|Checking your browser before|Attention Required!|cf-error-details|error code: 10[0-9]{2}/i', $head)
                || ($code >= 400 && preg_match('/cloudflare/i', $head) && preg_match('/Ray ID/i', $head))) {
                return 'صفحه‌ی چالش/مسدودسازی Cloudflare به‌جای فایل برگشت (سایت مبدأ، IP سرور شما را ربات تشخیص می‌دهد)';
            }
            if (preg_match('/ddos-guard|ddos protection|g-recaptcha|h-captcha|arvancloud.*(challenge|captcha|protect)/i', $head)) {
                return 'صفحه‌ی محافظت ضد ربات (CAPTCHA / DDoS protection) به‌جای فایل برگشت';
            }
        }
        if ($code === 403) {
            return 'سایت مبدأ درخواست سرور را رد کرد (403)';
        }
        if ($code === 429) {
            return 'سایت مبدأ درخواست‌ها را محدود کرده است (429 — چند دقیقه بعد دوباره بزنید)';
        }
        if ($code === 503) {
            return 'سایت مبدأ موقتاً در دسترس نیست یا صفحه‌ی چالش داده است (503)';
        }
        if ($expect_xml && $head !== '' && stripos($head, '<urlset') === false && stripos($head, '<sitemapindex') === false && preg_match('/<html|<!doctype html/i', $head)) {
            $title = preg_match('#<title>(.*?)</title>#is', $head, $m) ? trim(preg_replace('/\s+/u', ' ', strip_tags($m[1]))) : '';
            return 'به‌جای فایل XML یک صفحه‌ی HTML برگشت' . ($title !== '' ? ' («' . mb_substr($title, 0, 60) . '»)' : '');
        }
        return '';
    }

    /** گزارش یک تلاش برای عیب‌یابی: «cURL: HTTP 403 · 1.2 KB · صفحه‌ی چالش Cloudflare …» */
    function bmfa_describe_attempt(array $r) {
        $names = ['curl' => 'cURL', 'curl-http1' => 'cURL (HTTP/1.1)', 'wp-http' => 'HTTP وردپرس'];
        $via   = isset($r['via']) ? (string) $r['via'] : 'curl';
        $s     = (isset($names[$via]) ? $names[$via] : $via) . ': ';
        if (!empty($r['error'])) {
            return $s . 'خطا — ' . $r['error'];
        }
        $s .= 'HTTP ' . (int) $r['code'] . ' · ' . bmfa_human_bytes(strlen((string) $r['body']));
        if (!empty($r['block'])) {
            return $s . ' · ' . $r['block'];
        }
        if ($r['body'] !== '' && (int) $r['code'] < 400) {
            $s .= ' · ' . (stripos($r['body'], '<sitemapindex') !== false ? 'sitemapindex' : (stripos($r['body'], '<urlset') !== false ? 'urlset' : (preg_match('/<html|<!doctype html/i', substr($r['body'], 0, 2000)) ? 'HTML' : 'محتوای ناشناخته')));
        }
        return $s;
    }

    /** اگر همه‌ی راه‌ها یک نتیجه داشتند، گزارش‌ها در یک خط خلاصه می‌شود */
    function bmfa_compact_attempts(array $attempts) {
        if (count($attempts) < 2) {
            return $attempts;
        }
        $texts = [];
        foreach ($attempts as $a) {
            $texts[] = preg_replace('/^[^:]+: /u', '', $a);
        }
        if (count(array_unique($texts)) === 1) {
            return ['هر ' . count($attempts) . ' راه: ' . $texts[0]];
        }
        return $attempts;
    }

    /** متن خطای یک پاسخ ناموفق برای پیام کاربر */
    function bmfa_error_text(array $r) {
        if (!empty($r['error'])) {
            return 'cURL: ' . $r['error'];
        }
        if (!empty($r['block'])) {
            return $r['block'] . ' (HTTP ' . (int) $r['code'] . ')';
        }
        if ((string) $r['body'] === '') {
            return 'پاسخ خالی (HTTP ' . (int) $r['code'] . ')';
        }
        return 'HTTP ' . (int) $r['code'];
    }

    /**
     * GET با چند راه پشت‌سرهم تا یکی جواب درست بدهد:
     *   1) cURL معمولی (bm_source_http_get — همان که آرشیو با آن فهرست هنرمند را می‌خواند)
     *   2) cURL با HTTP/1.1 و Accept مخصوص XML (بعضی سرورها با HTTP/2 خطای پروتکل می‌دهند)
     *   3) واسط HTTP وردپرس (wp_remote_get؛ تنظیمات پراکسی/SSL وردپرس را دارد)
     * خروجی مثل bm_source_http_get + 'via' (راه موفق)، 'block' (دلیل مسدودسازی یا '')، 'attempts' (گزارش هر تلاش برای عیب‌یابی)
     */
    function bmfa_http_get($url, $timeout = 90, $expect_xml = true) {
        $url      = (string) $url;
        $accept   = $expect_xml ? 'application/xml,text/xml;q=0.9,*/*;q=0.8' : 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8';
        $attempts = [];
        $best     = null;
        $tries    = [
            ['via' => 'curl', 'opts' => []],
            ['via' => 'curl-http1', 'opts' => ['http1' => true, 'accept' => $accept, 'memo' => false]],
        ];
        foreach ($tries as $try) {
            $r          = bm_source_http_get($url, $timeout, $try['opts']);
            $r['via']   = $try['via'];
            $r['block'] = bmfa_block_reason($r['body'], $r['code'], $expect_xml);
            $attempts[] = bmfa_describe_attempt($r);
            if (bmfa_http_ok($r) && $r['block'] === '') {
                $r['attempts'] = $attempts;
                return $r;
            }
            if ($best === null || (bmfa_http_ok($r) && !bmfa_http_ok($best))) {
                $best = $r;
            }
            if ($r['error'] === '' && (int) $r['code'] === 404) {
                break; // 404 واقعی: تلاش با راه دیگر فایده ندارد
            }
        }
        if (function_exists('wp_remote_get') && !($best['error'] === '' && (int) $best['code'] === 404)) {
            $wp = wp_remote_get($url, [
                'timeout'     => min(60, max(10, (int) $timeout)),
                'redirection' => 8,
                'sslverify'   => false,
                'user-agent'  => bm_source_user_agent(),
                'headers'     => ['Accept' => $accept, 'Accept-Language' => 'fa-IR,fa;q=0.9,en;q=0.7'],
                'decompress'  => true,
            ]);
            $r = ['body' => '', 'code' => 0, 'error' => '', 'url' => $url, 'via' => 'wp-http'];
            if (is_wp_error($wp)) {
                $r['error'] = (string) $wp->get_error_message();
            } else {
                $r['body'] = (string) wp_remote_retrieve_body($wp);
                $r['code'] = (int) wp_remote_retrieve_response_code($wp);
            }
            $r['block'] = bmfa_block_reason($r['body'], $r['code'], $expect_xml);
            $attempts[] = bmfa_describe_attempt($r);
            if (bmfa_http_ok($r) && $r['block'] === '') {
                $r['attempts'] = $attempts;
                return $r;
            }
            if ($best === null || (bmfa_http_ok($r) && !bmfa_http_ok($best))) {
                $best = $r;
            }
        }
        $best['attempts'] = bmfa_compact_attempts($attempts);
        return $best;
    }

    /** آدرس‌های نامزد برای نقشه‌ی اصلی: آدرسی که دفعه‌ی قبل جواب داد، آدرس config، و نام‌های رایج روی همان دامنه */
    function bmfa_index_candidates($configured) {
        $list  = [];
        $state = bmfa_state();
        if (!empty($state['index_effective']) && is_string($state['index_effective'])) {
            $list[] = $state['index_effective'];
        }
        $list[] = (string) $configured;
        $p = parse_url((string) $configured);
        if (!empty($p['host'])) {
            $base = (isset($p['scheme']) ? $p['scheme'] : 'https') . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
            foreach (['/sitemap_index.xml', '/sitemap.xml', '/wp-sitemap.xml'] as $alt) {
                $list[] = $base . $alt;
            }
        }
        return array_values(array_unique(array_filter($list, 'strlen')));
    }

    /** آدرس‌های «Sitemap:» در robots.txt همان دامنه (پشتیبان وقتی نام‌های رایج جواب ندادند) */
    function bmfa_robots_sitemaps($configured, array $skip = []) {
        $p = parse_url((string) $configured);
        if (empty($p['host'])) {
            return [];
        }
        $base = (isset($p['scheme']) ? $p['scheme'] : 'https') . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
        $r    = bm_source_http_get($base . '/robots.txt', 30, ['memo' => false]);
        if (!bmfa_http_ok($r) || !preg_match_all('/^\s*sitemap\s*:\s*(\S+)/im', $r['body'], $m)) {
            return [];
        }
        $out = [];
        foreach ($m[1] as $url) {
            $url = trim($url);
            if (filter_var($url, FILTER_VALIDATE_URL) && !in_array($url, $skip, true) && !in_array($url, $out, true)) {
                $out[] = $url;
            }
        }
        return array_slice($out, 0, 3);
    }

    /** بدنه‌ی یک sitemapindex (یا urlset تکی) → [['url', 'lastmod', 'group', 'order'], …] فقط گروه‌های post و artist؛ [] = چیزی پیدا نشد */
    function bmfa_parse_index($body, $self_url) {
        $list = [];
        $body = bmfa_xml_plain($body);
        if (!preg_match_all('#<sitemap(?:\s[^>]*)?>(.*?)</sitemap>#is', $body, $blocks)) {
            if (stripos($body, '<urlset') !== false && preg_match('#<url(?:\s[^>]*)?>#i', $body)) {
                return [['url' => (string) $self_url, 'lastmod' => '', 'group' => 'post', 'order' => 1]]; // خودش یک urlset است (نه index)
            }
            return [];
        }
        foreach ($blocks[1] as $block) {
            if (!preg_match('#<loc(?:\s[^>]*)?>\s*(.*?)\s*</loc>#is', $block, $m)) {
                continue;
            }
            $url   = html_entity_decode(trim($m[1]), ENT_QUOTES, 'UTF-8');
            $group = bmfa_sitemap_group($url);
            if ($group === 'skip') {
                continue;
            }
            $lastmod = preg_match('#<lastmod(?:\s[^>]*)?>\s*(.*?)\s*</lastmod>#is', $block, $lm) ? trim($lm[1]) : '';
            $list[]  = ['url' => $url, 'lastmod' => $lastmod, 'group' => $group, 'order' => bmfa_sitemap_order($url)];
        }
        return $list;
    }

    /**
     * خواندن sitemap index: [['url', 'lastmod', 'group', 'order'], …] فقط گروه‌های post و artist
     * اگر آدرس config جواب نداد، نام‌های رایج (sitemap_index.xml، wp-sitemap.xml) و آدرس‌های robots.txt هم امتحان می‌شوند.
     * خروجی: ['ok' => bool, 'error' => '', 'sitemaps' => [...], 'url' => آدرسی که جواب داد, 'detail' => [گزارش تلاش‌ها برای عیب‌یابی]]
     */
    function bmfa_sitemap_index($index_url) {
        $out        = ['ok' => false, 'error' => '', 'sitemaps' => [], 'url' => '', 'detail' => []];
        $candidates = bmfa_index_candidates($index_url);
        $queue      = $candidates;
        $first      = null;
        $robots     = false;
        $tried      = 0;
        while (!empty($queue) && $tried < 7) {
            $url = array_shift($queue);
            $tried++;
            $r    = bmfa_http_get($url, 90, true);
            $name = basename((string) parse_url($url, PHP_URL_PATH));
            foreach ($r['attempts'] as $attempt) {
                $out['detail'][] = $name . ' — ' . $attempt;
            }
            if ($first === null) {
                $first = $r;
            }
            $parsed = (bmfa_http_ok($r) && $r['block'] === '') ? bmfa_parse_index($r['body'], $url) : [];
            if (!empty($parsed)) {
                $out['ok']       = true;
                $out['sitemaps'] = $parsed;
                $out['url']      = $url;
                break;
            }
            if (bmfa_http_ok($r) && $r['block'] === '') {
                $out['detail'][] = $name . ' — فایلی از نوع post-sitemap / artists-sitemap در آن نبود (ساختار عوض شده؟)';
            }
            if ($r['error'] !== '' && (int) $r['code'] === 0) {
                $out['detail'][] = 'سرور اصلاً به دامنه‌ی مبدأ وصل نشد؛ آدرس‌های دیگر امتحان نمی‌شوند';
                break; // اتصال برقرار نمی‌شود (DNS/فایروال/قطعی): امتحان مسیرهای دیگرِ همان دامنه فایده ندارد
            }
            if (empty($queue) && !$robots) {
                $robots = true;
                $queue  = bmfa_robots_sitemaps($index_url, $candidates);
                if (!empty($queue)) {
                    $out['detail'][] = 'robots.txt — ' . count($queue) . ' آدرس نقشه پیدا شد؛ امتحان می‌شود';
                }
            }
        }
        if (!$out['ok']) {
            $out['error'] = 'نقشه‌ی سایت مبدأ خوانده نشد — ' . ($first ? bmfa_error_text($first) : 'آدرسی برای بررسی نبود');
        }
        return $out;
    }

    /** مشخصات یک فایل نقشه از روی نامش (post-sitemap12.xml) — از فهرست ذخیره‌شده در آخرین plan؛ null = ناشناخته */
    function bmfa_resolve_sitemap($name) {
        $name  = basename(trim((string) $name));
        $state = bmfa_state();
        if ($name !== '' && !empty($state['index'][$name]) && is_array($state['index'][$name]) && !empty($state['index'][$name]['url'])) {
            return $state['index'][$name];
        }
        return null;
    }

    /**
     * برنامه‌ی خواندن: کدام فایل‌ها باید (دوباره) خوانده شوند — فایل تازه یا فایلی که lastmod آن در index عوض شده (force = همه)
     * ترتیب: هنرمندان اول (برای تطبیق نامک هنرمند)، بعد پست‌ها از جدیدترین فایل (new-sitemap، post-sitemap با شماره‌ی بزرگ‌تر)
     * خروجی: ['ok', 'error', 'queue' => [...], 'total' => تعداد کل فایل‌های index, 'done' => تعداد قبلاً خوانده‌شده‌ی بدون تغییر]
     */
    function bmfa_plan($force = false) {
        $index = bmfa_sitemap_index(bmfa_index_url());
        if (!$index['ok']) {
            return ['ok' => false, 'error' => $index['error'], 'detail' => $index['detail'], 'queue' => [], 'total' => 0, 'done' => 0];
        }
        $state = bmfa_state();
        // فهرست فایل‌ها با نامشان ذخیره می‌شود تا هر step فقط «نام» بفرستد (نه آدرس کامل — بعضی فایروال‌های هاست، پارامتر حاوی لینک را مسدود می‌کنند)
        $state['index']           = [];
        $state['index_effective'] = $index['url'];
        foreach ($index['sitemaps'] as $sm) {
            $state['index'][basename((string) parse_url($sm['url'], PHP_URL_PATH))] = ['url' => $sm['url'], 'lastmod' => $sm['lastmod'], 'group' => $sm['group']];
        }
        bmfa_save_state($state);
        $queue = [];
        $done  = 0;
        foreach ($index['sitemaps'] as $sm) {
            $known = isset($state['sitemaps'][$sm['url']]) ? $state['sitemaps'][$sm['url']] : null;
            if (!$force && $known && isset($known['lastmod']) && (string) $known['lastmod'] === (string) $sm['lastmod'] && !empty($known['done_at'])) {
                $done++;
                continue;
            }
            $queue[] = $sm;
        }
        usort($queue, function ($x, $y) {
            if ($x['group'] !== $y['group']) {
                return $x['group'] === 'artist' ? -1 : 1;
            }
            return $y['order'] - $x['order'];
        });
        return ['ok' => true, 'error' => '', 'detail' => $index['detail'], 'queue' => $queue, 'total' => count($index['sitemaps']), 'done' => $done, 'index_url' => $index['url']];
    }

    /** url های یک فایل نقشه: [['loc', 'lastmod', 'image'], …] */
    function bmfa_parse_urlset($xml) {
        $rows = [];
        $xml  = bmfa_xml_plain($xml);
        if (!preg_match_all('#<url(?:\s[^>]*)?>(.*?)</url>#is', $xml, $blocks)) {
            return $rows;
        }
        foreach ($blocks[1] as $block) {
            if (!preg_match('#<loc(?:\s[^>]*)?>\s*(.*?)\s*</loc>#is', $block, $m)) {
                continue;
            }
            $rows[] = [
                'loc'     => html_entity_decode(trim($m[1]), ENT_QUOTES, 'UTF-8'),
                'lastmod' => preg_match('#<lastmod(?:\s[^>]*)?>\s*(.*?)\s*</lastmod>#is', $block, $lm) ? trim($lm[1]) : '',
                'image'   => preg_match('#<image:loc(?:\s[^>]*)?>\s*(.*?)\s*</image:loc>#is', $block, $im) ? html_entity_decode(trim($im[1]), ENT_QUOTES, 'UTF-8') : '',
            ];
        }
        return $rows;
    }

    /**
     * XML نقشه را برای regexهای ساده آماده می‌کند: BOM و CDATA حذف، پیشوند namespace تگ‌های اصلی (<sm:url>، <s:loc>) برداشته می‌شود
     * (image:loc دست نمی‌خورد)
     */
    function bmfa_xml_plain($xml) {
        $xml = (string) $xml;
        if (strncmp($xml, "\xEF\xBB\xBF", 3) === 0) {
            $xml = substr($xml, 3);
        }
        $xml = preg_replace('/<!\[CDATA\[(.*?)\]\]>/s', '$1', $xml);
        return preg_replace('#<(/?)(?!image:)[A-Za-z][\w.-]*:(sitemapindex|sitemap|urlset|url|loc|lastmod)\b#i', '<$1$2', $xml);
    }

    /** شناسه‌ی عددی و نامک از لینک پست مبدأ /{id}/{slug} — یا null */
    function bmfa_post_key($url) {
        $path = (string) parse_url((string) $url, PHP_URL_PATH);
        if (preg_match('#/(\d{4,})/([^/?\#]+)/?$#', $path, $m)) {
            return ['id' => (int) $m[1], 'slug' => strtolower(rawurldecode($m[2]))];
        }
        return null;
    }

    /** مجموعه‌ی نامک هنرمندان (برای تطبیق پیشوند): [slug => true] */
    function bmfa_artist_set() {
        global $wpdb;
        static $set = null;
        if ($set === null) {
            $set = [];
            foreach ((array) $wpdb->get_col('SELECT slug FROM ' . bmfa_artists_table()) as $slug) {
                $set[(string) $slug] = true;
            }
        }
        return $set;
    }

    /** طولانی‌ترین پیشوند نامک پست که نامک یک هنرمند است: «mohsen-chavoshi-beraghsa-abed-remix» → «mohsen-chavoshi»؛ '' = پیدا نشد */
    function bmfa_match_artist($slug, array $set) {
        if (empty($set)) {
            return '';
        }
        $parts = explode('-', (string) $slug);
        $n     = count($parts);
        for ($len = min($n - 1, 8); $len >= 1; $len--) {
            $prefix = implode('-', array_slice($parts, 0, $len));
            if (isset($set[$prefix])) {
                return $prefix;
            }
        }
        return isset($set[(string) $slug]) ? (string) $slug : '';
    }

    /**
     * خواندن یک فایل نقشه و ثبت ردیف‌هایش
     * خروجی: ['ok', 'error', 'count' => ردیف‌های فایل, 'new' => ردیف‌های تازه‌ی جدول, 'group']
     */
    function bmfa_step($url, $lastmod = '', $group = '') {
        global $wpdb;
        $group = $group !== '' ? $group : bmfa_sitemap_group($url);
        $out   = ['ok' => false, 'error' => '', 'count' => 0, 'new' => 0, 'group' => $group];
        if ($group === 'skip') {
            $out['error'] = 'این فایل جزو نقشه‌های پست/هنرمند نیست';
            return $out;
        }
        $response = bmfa_http_get($url, 90, true);
        if (!bmfa_http_ok($response) || $response['block'] !== '') {
            $out['error'] = 'خوانده نشد (' . bmfa_error_text($response) . ')';
            return $out;
        }
        $rows = bmfa_parse_urlset($response['body']);
        if (empty($rows)) {
            $out['error'] = 'آدرسی در فایل نبود (ساختار عوض شده؟)';
            return $out;
        }
        $out['count'] = count($rows);
        $name         = basename((string) parse_url($url, PHP_URL_PATH));

        if ($group === 'artist') {
            $table  = bmfa_artists_table();
            $before = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
            foreach (array_chunk($rows, 200) as $chunk) {
                $values = [];
                $args   = [];
                foreach ($chunk as $row) {
                    $path = trim((string) parse_url($row['loc'], PHP_URL_PATH), '/');
                    if (!preg_match('#^artists?/([^/]+)$#i', $path, $m)) {
                        continue;
                    }
                    $slug = strtolower(rawurldecode($m[1]));
                    if ($slug === '' || strlen($slug) > 190) {
                        continue;
                    }
                    $values[] = "(%s, %s, %s, NULLIF(%s, ''))";
                    array_push($args, $slug, bmfa_slug_words($slug), substr($row['image'], 0, 500), (string) bmfa_datetime($row['lastmod']));
                }
                if (empty($values)) {
                    continue;
                }
                $wpdb->query($wpdb->prepare(
                    "INSERT INTO {$table} (slug, name_en, image, lastmod) VALUES " . implode(', ', $values)
                    . ' ON DUPLICATE KEY UPDATE image = IF(VALUES(image) = \'\', image, VALUES(image)), lastmod = VALUES(lastmod)',
                    $args
                ));
            }
            $out['new'] = max(0, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}") - $before);
        } else {
            $table  = bmfa_table();
            $set    = bmfa_artist_set();
            $before = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
            foreach (array_chunk($rows, 200) as $chunk) {
                $values = [];
                $args   = [];
                foreach ($chunk as $row) {
                    $key = bmfa_post_key($row['loc']);
                    if (!$key || strlen($key['slug']) > 300) {
                        continue;
                    }
                    $artist = bmfa_match_artist($key['slug'], $set);
                    $kind   = function_exists('bm_send_guess_kind') ? bm_send_guess_kind($row['loc']) : '';
                    $values[] = "(%d, %s, %s, %s, %s, %s, NULLIF(%s, ''), %s)";
                    array_push($args, $key['id'], substr($row['loc'], 0, 500), $key['slug'], $artist !== '' ? $artist : '-', $kind, substr($row['image'], 0, 500), (string) bmfa_datetime($row['lastmod']), $name);
                }
                if (empty($values)) {
                    continue;
                }
                $wpdb->query($wpdb->prepare(
                    "INSERT INTO {$table} (source_id, url, slug, artist_slug, kind, image, lastmod, sitemap) VALUES " . implode(', ', $values)
                    . ' ON DUPLICATE KEY UPDATE lastmod = VALUES(lastmod), sitemap = VALUES(sitemap),'
                    . ' image = IF(image = \'\', VALUES(image), image),'
                    . ' artist_slug = IF(artist_slug = \'\' OR artist_slug = \'-\', VALUES(artist_slug), artist_slug),'
                    . ' kind = IF(sure = 0 AND kind = \'\', VALUES(kind), kind)',
                    $args
                ));
            }
            $out['new'] = max(0, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}") - $before);
        }

        $state = bmfa_state();
        $state['sitemaps'][$url] = ['lastmod' => (string) $lastmod, 'done_at' => time(), 'count' => $out['count'], 'group' => $group];
        $state['updated_at']     = time();
        if (empty($state['built_at'])) {
            $state['built_at'] = time();
        }
        $state['index_url'] = bmfa_index_url();
        bmfa_save_state($state);
        $out['ok'] = true;
        return $out;
    }

    /**
     * تطبیق دوباره‌ی نامک هنرمند برای ردیف‌هایی که هنرمندشان پیدا نشده بود ('-') — بعد از اضافه شدن هنرمندان تازه
     * خروجی: ['scanned', 'matched', 'remaining']
     */
    function bmfa_rematch($limit = 3000, $all = false) {
        global $wpdb;
        $table = bmfa_table();
        if ($all) {
            $wpdb->query("UPDATE {$table} SET artist_slug = '' WHERE artist_slug = '-'");
        }
        $set  = bmfa_artist_set();
        $rows = $wpdb->get_results($wpdb->prepare("SELECT source_id, slug FROM {$table} WHERE artist_slug = '' ORDER BY source_id DESC LIMIT %d", max(100, (int) $limit)));
        $matched = 0;
        $no      = [];
        foreach ((array) $rows as $row) {
            $artist = bmfa_match_artist((string) $row->slug, $set);
            if ($artist !== '') {
                $wpdb->update($table, ['artist_slug' => $artist], ['source_id' => (int) $row->source_id], ['%s'], ['%d']);
                $matched++;
            } else {
                $no[] = (int) $row->source_id;
            }
        }
        foreach (array_chunk($no, 500) as $chunk) {
            $wpdb->query("UPDATE {$table} SET artist_slug = '-' WHERE source_id IN (" . implode(',', array_map('intval', $chunk)) . ')');
        }
        $remaining = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE artist_slug = ''");
        return ['scanned' => count((array) $rows), 'matched' => $matched, 'remaining' => $remaining];
    }

    /** شمارش آیتم‌های هر هنرمند (یک پرس‌وجو) */
    function bmfa_recount_artists() {
        global $wpdb;
        $t = bmfa_table();
        $a = bmfa_artists_table();
        $wpdb->query("UPDATE {$a} SET items = 0");
        $wpdb->query("UPDATE {$a} x INNER JOIN (SELECT artist_slug s, COUNT(*) c FROM {$t} WHERE artist_slug <> '' AND artist_slug <> '-' GROUP BY artist_slug) y ON y.s = x.slug SET x.items = y.c");
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$a} WHERE items > 0");
    }

    /* -------------------------------------------------------
     |  آمار و فهرست
     * ------------------------------------------------------ */

    function bmfa_stats() {
        global $wpdb;
        $t     = bmfa_table();
        $a     = bmfa_artists_table();
        $state = bmfa_state();
        $out   = [
            'total'      => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t}"),
            'artists'    => (int) $wpdb->get_var("SELECT COUNT(*) FROM {$a}"),
            'status'     => [],
            'kind'       => [],
            'sitemaps'   => count($state['sitemaps']),
            'built_at'   => (int) $state['built_at'],
            'updated_at' => (int) $state['updated_at'],
            'newest'     => null,
        ];
        foreach ((array) $wpdb->get_results("SELECT status, COUNT(*) c FROM {$t} GROUP BY status") as $row) {
            $out['status'][(string) $row->status] = (int) $row->c;
        }
        foreach ((array) $wpdb->get_results("SELECT kind, COUNT(*) c FROM {$t} GROUP BY kind") as $row) {
            $out['kind'][(string) $row->kind] = (int) $row->c;
        }
        $newest = $wpdb->get_row("SELECT source_id, slug, lastmod FROM {$t} ORDER BY source_id DESC LIMIT 1");
        if ($newest) {
            $out['newest'] = ['id' => (int) $newest->source_id, 'slug' => (string) $newest->slug, 'lastmod' => (string) $newest->lastmod];
        }
        $out['posted']  = (isset($out['status']['ok']) ? $out['status']['ok'] : 0) + (isset($out['status']['exists']) ? $out['status']['exists'] : 0);
        $out['pending'] = isset($out['status']['']) ? $out['status'][''] : 0;
        return $out;
    }

    /** شرط‌های WHERE از فیلترها: [sql, args] */
    function bmfa_where(array $f) {
        global $wpdb;
        $where = ['1=1'];
        $args  = [];
        $kind  = isset($f['kind']) ? (string) $f['kind'] : '';
        if ($kind === 'music') {
            $where[] = "(kind = '' OR kind = 'music')";
        } elseif ($kind === 'other') {
            $where[] = "kind IN ('track', 'playlist')";
        } elseif ($kind !== '' && $kind !== 'all') {
            $where[] = 'kind = %s';
            $args[]  = $kind;
        }
        $status = isset($f['status']) ? (string) $f['status'] : 'all';
        if ($status === 'new') {
            $where[] = "status = ''";
        } elseif ($status === 'posted') {
            $where[] = "status IN ('ok', 'exists')";
        } elseif ($status === 'sendable') {
            $where[] = "status IN ('', 'failed')";
        } elseif (in_array($status, ['ok', 'exists', 'failed', 'skipped'], true)) {
            $where[] = 'status = %s';
            $args[]  = $status;
        }
        $artist = isset($f['artist']) ? trim((string) $f['artist']) : '';
        if ($artist !== '') {
            $where[] = 'artist_slug = %s';
            $args[]  = $artist;
        }
        $q = isset($f['q']) ? trim((string) $f['q']) : '';
        if ($q !== '') {
            $like = '%' . $wpdb->esc_like($q) . '%';
            $slug = '%' . $wpdb->esc_like(strtolower(trim(preg_replace('/[\s_]+/u', '-', $q), '-'))) . '%';
            $where[] = '(slug LIKE %s OR artist LIKE %s OR song LIKE %s OR artist_slug LIKE %s)';
            array_push($args, $slug, $like, $like, $slug);
        }
        $id = isset($f['id']) ? (int) $f['id'] : 0;
        if ($id > 0) {
            $where[] = 'source_id = %d';
            $args[]  = $id;
        }
        $sql = implode(' AND ', $where);
        if (!empty($args)) {
            $sql = $wpdb->prepare($sql, $args);
        }
        return $sql;
    }

    /** فهرست صفحه‌بندی‌شده: ['rows' => [...], 'total' => n, 'page', 'per', 'pages'] */
    function bmfa_list(array $f) {
        global $wpdb;
        $t     = bmfa_table();
        $per   = max(10, min(200, isset($f['per']) ? (int) $f['per'] : 50));
        $page  = max(1, isset($f['page']) ? (int) $f['page'] : 1);
        $sort  = isset($f['sort']) ? (string) $f['sort'] : 'newest';
        $order = $sort === 'oldest' ? 'source_id ASC' : ($sort === 'updated' ? 'lastmod DESC, source_id DESC' : ($sort === 'sent' ? 'sent_at DESC, source_id DESC' : 'source_id DESC'));
        $where = bmfa_where($f);
        $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$t} WHERE {$where}");
        $pages = max(1, (int) ceil($total / $per));
        if ($page > $pages) {
            $page = $pages;
        }
        $offset = (int) (($page - 1) * $per);
        // $where خودش prepare شده (ممکن است «%» داشته باشد) → prepare دوباره نمی‌شود؛ offset/per عدد صحیح‌اند
        $rows = $wpdb->get_results(
            "SELECT source_id, url, slug, artist_slug, kind, sure, artist, song, image, lastmod, status, post_id, note, sent_at
             FROM {$t} WHERE {$where} ORDER BY {$order} LIMIT {$offset}, " . (int) $per
        );
        $rows = bmfa_sync_status((array) $rows);
        $out  = [];
        foreach ($rows as $row) {
            $out[] = bmfa_row_json($row);
        }
        return ['rows' => $out, 'total' => $total, 'page' => $page, 'per' => $per, 'pages' => $pages];
    }

    /** شناسه‌های قابل ارسال فیلتر جاری (برای «ارسال همه‌ی فیلترشده‌ها»)؛ حداکثر $limit، از قدیمی به جدید یا طبق sort */
    function bmfa_ids(array $f, $limit = 300) {
        global $wpdb;
        $t     = bmfa_table();
        $sort  = isset($f['sort']) ? (string) $f['sort'] : 'newest';
        $order = $sort === 'oldest' ? 'source_id ASC' : 'source_id DESC';
        $f['status'] = isset($f['status']) && in_array($f['status'], ['new', 'failed'], true) ? $f['status'] : 'sendable';
        $where = bmfa_where($f);
        $limit = max(1, min(2000, (int) $limit));
        return array_map('intval', (array) $wpdb->get_col("SELECT source_id FROM {$t} WHERE {$where} ORDER BY {$order} LIMIT {$limit}"));
    }

    /**
     * ردیف‌های «جدید» که همین لینکشان قبلاً در سایت ثبت شده (متای _bm_source_url — ربات، ارسال خودکار، آرشیو) → exists
     * (یک پرس‌وجو برای کل صفحه؛ نتیجه در جدول می‌ماند)
     */
    function bmfa_sync_status(array $rows) {
        global $wpdb;
        $urls = [];
        $indexes = [];
        foreach ($rows as $i => $row) {
            if ((string) $row->status === '' && (string) $row->url !== '') {
                $urls[] = (string) $row->url;
                $indexes[$i] = true;
            }
        }
        if (empty($urls)) {
            return $rows;
        }

        $matches = [];
        $post_statuses = [];
        if (function_exists('bm_source_post_ids_by_urls') && function_exists('bm_source_identity')) {
            // کلید canonical هم پست‌های جدید را می‌گیرد و هم URLهای قدیمی با میزبان/اسلاگ متفاوت را.
            $matches = bm_source_post_ids_by_urls($urls);
            $post_ids = array_values(array_unique(array_map('intval', array_values($matches))));
            if ($post_ids) {
                $holders = implode(', ', array_fill(0, count($post_ids), '%d'));
                foreach ((array) $wpdb->get_results($wpdb->prepare(
                    "SELECT ID, post_status FROM {$wpdb->posts} WHERE ID IN ({$holders}) AND post_type = 'post' AND post_status IN ('publish', 'draft', 'pending', 'future')",
                    $post_ids
                )) as $post) {
                    $post_statuses[(int) $post->ID] = (string) $post->post_status;
                }
            }
        } else {
            // سازگاری اگر این کتابخانه به‌تنهایی در محیط قدیمی بارگذاری شود.
            $check = [];
            foreach ($rows as $i => $row) {
                if (!isset($indexes[$i])) {
                    continue;
                }
                $check[(string) $row->url] = $i;
                $check[esc_url_raw((string) $row->url)] = $i;
            }
            $legacy_urls = array_keys($check);
            $holders = implode(', ', array_fill(0, count($legacy_urls), '%s'));
            foreach ((array) $wpdb->get_results($wpdb->prepare(
                "SELECT m.post_id, m.meta_value, p.post_status FROM {$wpdb->postmeta} m
                 INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
                 WHERE m.meta_key = '_bm_source_url' AND m.meta_value IN ({$holders})
                 AND p.post_type = 'post' AND p.post_status IN ('publish', 'draft', 'pending', 'future')
                 ORDER BY m.post_id ASC",
                $legacy_urls
            )) as $hit) {
                $matches[(string) $hit->meta_value] = (int) $hit->post_id;
                $post_statuses[(int) $hit->post_id] = (string) $hit->post_status;
            }
        }

        $t = bmfa_table();
        foreach ($rows as $i => $row) {
            if (!isset($indexes[$i]) || (string) $row->status !== '') {
                continue;
            }
            $identity = function_exists('bm_source_identity') ? bm_source_identity((string) $row->url) : (string) $row->url;
            $post_id = isset($matches[$identity]) ? (int) $matches[$identity] : 0;
            if (!$post_id && !function_exists('bm_source_identity')) {
                $post_id = isset($matches[(string) $row->url]) ? (int) $matches[(string) $row->url] : 0;
            }
            if (!$post_id || !isset($post_statuses[$post_id])) {
                continue;
            }
            $post_status = $post_statuses[$post_id];
            $note = 'همین لینک قبلاً در سایت ثبت شده (پست ' . $post_id . ($post_status !== 'publish' ? ' — ' . $post_status : '') . ')';
            $wpdb->update($t, ['status' => 'exists', 'post_id' => $post_id, 'note' => $note, 'sent_at' => current_time('mysql')], ['source_id' => (int) $row->source_id], ['%s', '%d', '%s', '%s'], ['%d']);
            $rows[$i]->status  = 'exists';
            $rows[$i]->post_id = $post_id;
            $rows[$i]->note    = $note;
        }
        return $rows;
    }

    /** ردیف جدول → آرایه برای JSON (با عنوان نمایشی و لینک پست) */
    function bmfa_row_json($row) {
        $slug_words = bmfa_slug_words((string) $row->slug);
        $artist_en  = ($row->artist_slug !== '' && $row->artist_slug !== '-') ? bmfa_slug_words((string) $row->artist_slug) : '';
        $rest_en    = $artist_en !== '' && stripos($slug_words, $artist_en . ' ') === 0 ? trim(substr($slug_words, strlen($artist_en))) : $slug_words;
        $title      = ($row->artist !== '' || $row->song !== '') ? trim($row->artist . ' – ' . $row->song, ' –') : '';
        return [
            'id'          => (int) $row->source_id,
            'url'         => (string) $row->url,
            'slug'        => (string) $row->slug,
            'artist_slug' => $row->artist_slug === '-' ? '' : (string) $row->artist_slug,
            'artist_en'   => $artist_en,
            'song_en'     => $rest_en,
            'kind'        => (string) $row->kind,
            'sure'        => (int) $row->sure,
            'artist'      => (string) $row->artist,
            'song'        => (string) $row->song,
            'title'       => $title,
            'image'       => (string) $row->image,
            'lastmod'     => $row->lastmod ? (string) $row->lastmod : '',
            'status'      => (string) $row->status,
            'post_id'     => (int) $row->post_id,
            'post_link'   => $row->post_id ? (string) get_permalink((int) $row->post_id) : '',
            'note'        => (string) $row->note,
            'sent_at'     => $row->sent_at ? (string) $row->sent_at : '',
        ];
    }

    /** جست‌وجوی هنرمند (نامک / نام انگلیسی / نام فارسی) — پرآیتم‌ترین‌ها اول */
    function bmfa_artists($q, $limit = 30) {
        global $wpdb;
        $a    = bmfa_artists_table();
        $q    = trim((string) $q);
        $like = '%' . $wpdb->esc_like($q) . '%';
        $slug = '%' . $wpdb->esc_like(strtolower(trim(preg_replace('/[\s_]+/u', '-', $q), '-'))) . '%';
        if ($q === '') {
            $rows = $wpdb->get_results($wpdb->prepare("SELECT slug, name_en, name_fa, items, image, enriched_at FROM {$a} ORDER BY items DESC, slug ASC LIMIT %d", (int) $limit));
        } else {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT slug, name_en, name_fa, items, image, enriched_at FROM {$a} WHERE slug LIKE %s OR name_en LIKE %s OR name_fa LIKE %s
                 ORDER BY (slug = %s) DESC, items DESC, slug ASC LIMIT %d",
                $slug, $like, $like, strtolower(trim(preg_replace('/[\s_]+/u', '-', $q), '-')), (int) $limit
            ));
        }
        $out = [];
        foreach ((array) $rows as $row) {
            $out[] = [
                'slug'     => (string) $row->slug,
                'name_en'  => (string) $row->name_en,
                'name_fa'  => (string) $row->name_fa,
                'items'    => (int) $row->items,
                'image'    => (string) $row->image,
                'enriched' => !empty($row->enriched_at),
            ];
        }
        return $out;
    }

    /** یک هنرمند (برای سربرگ فیلتر) */
    function bmfa_artist($slug) {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT slug, name_en, name_fa, items, image, enriched_at FROM ' . bmfa_artists_table() . ' WHERE slug = %s', (string) $slug));
        if (!$row) {
            return null;
        }
        return ['slug' => (string) $row->slug, 'name_en' => (string) $row->name_en, 'name_fa' => (string) $row->name_fa, 'items' => (int) $row->items, 'image' => (string) $row->image, 'enriched' => !empty($row->enriched_at)];
    }

    /* -------------------------------------------------------
     |  نام‌های فارسی و نوع قطعی از فهرست‌های هنرمند در سایت مبدأ
     * ------------------------------------------------------ */

    /** آدرس فهرست‌های یک هنرمند در سایت مبدأ: [type => url] (همان قالب‌های $bot_source_artist_*_url آرشیو هنرمندان) */
    function bmfa_artist_listing_urls($slug) {
        $music = isset($GLOBALS['bot_source_artist_url']) && is_string($GLOBALS['bot_source_artist_url']) && trim($GLOBALS['bot_source_artist_url']) !== ''
            ? trim($GLOBALS['bot_source_artist_url'])
            : 'https://www.mybia2music.com/artists/{artist}/musics';
        $paths = ['music' => 'musics', 'video' => 'videos', 'album' => 'albums', 'podcast' => 'podcasts', 'remix' => 'remix'];
        $out   = [];
        foreach ($paths as $type => $path) {
            $template = $music;
            if ($type !== 'music') {
                $key      = 'bot_source_artist_' . $type . '_url';
                $template = isset($GLOBALS[$key]) && is_string($GLOBALS[$key]) ? trim($GLOBALS[$key]) : '';
                if ($template === '') {
                    $template = preg_replace('#/musics/?(?=$|[?\#])#', '/' . $path, $music, 1, $n);
                    if (!$n) {
                        $template = rtrim($music, '/') . '/' . $path;
                    }
                }
            }
            $out[$type] = str_replace('{artist}', rawurlencode((string) $slug), $template);
        }
        return $out;
    }

    /** آدرس پایه‌ی آرشیو مذهبی: فقط دامنه و مسیر ثابت MyBia2Music پذیرفته می‌شود. */
    function bmfa_madahi_source_url() {
        $url   = isset($GLOBALS['bot_source_madahi_url']) && is_string($GLOBALS['bot_source_madahi_url'])
            ? trim($GLOBALS['bot_source_madahi_url'])
            : 'https://www.mybia2music.com/genre/religious';
        $parts = parse_url($url);
        $host  = strtolower((string) ($parts['host'] ?? ''));
        $path  = rtrim((string) ($parts['path'] ?? ''), '/');
        if (!in_array($host, ['mybia2music.com', 'www.mybia2music.com'], true) || $path !== '/genre/religious') {
            return '';
        }
        return 'https://' . $host . '/genre/religious';
    }

    /**
     * خواندن و ثبت یک صفحه از آرشیو /genre/religious؛ فراخوانی دوباره امن است و وضعیت ارسال قبلی را عوض نمی‌کند.
     * خروجی: ['ok', 'error', 'done', 'page', 'count', 'new', 'updated', 'signature'].
     */
    function bmfa_madahi_page_step($page) {
        global $wpdb;
        $page = max(1, min(250, (int) $page));
        $out  = ['ok' => false, 'error' => '', 'done' => false, 'page' => $page, 'count' => 0, 'new' => 0, 'updated' => 0, 'signature' => ''];
        $base = bmfa_madahi_source_url();
        if ($base === '') {
            $out['error'] = 'آدرس آرشیو religious باید روی mybia2music.com/genre/religious باشد.';
            return $out;
        }
        $url = $page === 1 ? $base : bm_source_listing_page_url($base, $page);
        if ($url === '') {
            $out['error'] = 'ساخت آدرس صفحه‌ی آرشیو ناموفق بود.';
            return $out;
        }
        $read = bm_source_listing_items($url, 5000, 1);
        if ($read['error'] !== '') {
            if ($page > 1 && (strpos($read['error'], 'HTTP 404') !== false || strpos($read['error'], 'HTTP 410') !== false)) {
                $out['ok']   = true;
                $out['done'] = true;
                return $out;
            }
            $out['error'] = 'صفحه‌ی ' . $page . ': ' . $read['error'];
            return $out;
        }
        if (empty($read['items'])) {
            if ($page > 1) {
                $out['ok']   = true;
                $out['done'] = true;
                return $out;
            }
            $out['error'] = 'در صفحه‌ی اول آیتمی پیدا نشد؛ ساختار آرشیو عوض شده است؟';
            return $out;
        }

        $table = bmfa_table();
        $set   = bmfa_artist_set();
        $before = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
        $values = [];
        $args   = [];
        $ids    = [];
        $valid  = 0;
        foreach ($read['items'] as $item_url => $item) {
            $item_parts = parse_url((string) $item_url);
            $item_host  = strtolower((string) ($item_parts['host'] ?? ''));
            $item_path  = (string) ($item_parts['path'] ?? '');
            if (!in_array(strtolower((string) ($item_parts['scheme'] ?? '')), ['http', 'https'], true)
                || !in_array($item_host, ['mybia2music.com', 'www.mybia2music.com'], true)
                || !preg_match('#^/\d{4,}/[^/?\#]+/?$#', $item_path)) {
                continue;
            }
            // لینک‌های صفحه‌ی فهرست را به شکل یکنواخت و بدون query/hash ذخیره می‌کنیم.
            $item_url = 'https://www.mybia2music.com' . rtrim($item_path, '/');
            $key = bmfa_post_key($item_url);
            if (!$key || (int) $key['id'] < 1 || strlen($key['slug']) > 300 || isset($ids[$key['id']])) {
                continue;
            }
            $ids[$key['id']] = true;
            $artist = bmfa_norm((string) ($item['artist'] ?? ''));
            $song   = bmfa_norm((string) ($item['song'] ?? ''));
            $image  = substr((string) ($item['image'] ?? ''), 0, 500);
            $artist_slug = bmfa_match_artist($key['slug'], $set);
            $values[] = "(%d, %s, %s, %s, 'madahi', 1, %s, %s, %s, NULL, %s)";
            array_push($args, $key['id'], substr((string) $item_url, 0, 500), $key['slug'], $artist_slug !== '' ? $artist_slug : '-', mb_substr($artist, 0, 190), mb_substr($song, 0, 300), $image, 'genre:religious');
            $valid++;
        }
        if (empty($values)) {
            $out['error'] = 'از صفحه‌ی ' . $page . ' لینک پست معتبر استخراج نشد.';
            return $out;
        }
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$table} (source_id, url, slug, artist_slug, kind, sure, artist, song, image, lastmod, sitemap) VALUES " . implode(', ', $values)
            . " ON DUPLICATE KEY UPDATE url = VALUES(url), slug = VALUES(slug),"
            . " artist_slug = IF(VALUES(artist_slug) = '-', artist_slug, VALUES(artist_slug)),"
            . " kind = 'madahi', sure = 1,"
            . " artist = IF(VALUES(artist) = '', artist, VALUES(artist)),"
            . " song = IF(VALUES(song) = '', song, VALUES(song)),"
            . " image = IF(VALUES(image) = '', image, VALUES(image)), sitemap = 'genre:religious'",
            $args
        ));
        if (!empty($wpdb->last_error)) {
            $out['error'] = 'ذخیره‌ی صفحه‌ی ' . $page . ' در جدول فول آرشیو ناموفق بود: ' . $wpdb->last_error;
            return $out;
        }
        $after            = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
        $out['ok']        = true;
        $out['count']     = $valid;
        $out['new']       = max(0, $after - $before);
        $out['updated']   = max(0, $valid - $out['new']);
        $out['signature'] = sha1(implode(',', array_keys($ids)));
        return $out;
    }

    /**
     * خواندن پنج فهرست هنرمند (آهنگ‌ها، ویدیوها، آلبوم‌ها، پادکست‌ها، ریمیکس‌ها) و ثبت نام فارسی خواننده/اثر و نوع قطعی روی ردیف‌های او
     * (ردیفی که در نقشه‌ی سایت نبود اضافه می‌شود). خروجی: ['ok', 'artist' => نام فارسی, 'types' => [type => تعداد], 'errors' => [...], 'updated', 'added']
     */
    function bmfa_enrich_artist($slug) {
        global $wpdb;
        $slug = strtolower(trim((string) $slug));
        $out  = ['ok' => false, 'artist' => '', 'types' => [], 'errors' => [], 'updated' => 0, 'added' => 0];
        if ($slug === '' || !preg_match('/^[a-z0-9][a-z0-9\-_.]*$/', $slug)) {
            $out['errors'][] = 'نامک هنرمند معتبر نیست';
            return $out;
        }
        $t = bmfa_table();
        $a = bmfa_artists_table();
        foreach (bmfa_artist_listing_urls($slug) as $type => $url) {
            $read = bm_source_listing_items($url, 2000);
            if ($read['error'] !== '') {
                if (strpos($read['error'], 'آیتمی در صفحه پیدا نشد') === false) {
                    $out['errors'][] = bmfa_kinds()[$type] . ': ' . $read['error'];
                }
                $out['types'][$type] = 0;
                continue;
            }
            $out['types'][$type] = count($read['items']);
            if (!empty($read['warnings'])) {
                foreach ($read['warnings'] as $warning) {
                    $out['errors'][] = bmfa_kinds()[$type] . ': ' . $warning;
                }
            }
            foreach ($read['items'] as $item_url => $item) {
                $key = bmfa_post_key($item_url);
                if (!$key) {
                    continue;
                }
                $artist = bmfa_norm((string) $item['artist']);
                $song   = bmfa_norm((string) $item['song']);
                if ($artist !== '' && $out['artist'] === '') {
                    $out['artist'] = $artist;
                }
                $exists = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t} WHERE source_id = %d", $key['id']));
                if ($exists) {
                    $wpdb->update($t, ['artist' => mb_substr($artist, 0, 190), 'song' => mb_substr($song, 0, 300), 'kind' => $type, 'sure' => 1, 'artist_slug' => $slug], ['source_id' => $key['id']], ['%s', '%s', '%s', '%d', '%s'], ['%d']);
                    $out['updated']++;
                } else {
                    $wpdb->insert($t, [
                        'source_id'   => $key['id'],
                        'url'         => substr((string) $item_url, 0, 500),
                        'slug'        => $key['slug'],
                        'artist_slug' => $slug,
                        'kind'        => $type,
                        'sure'        => 1,
                        'artist'      => mb_substr($artist, 0, 190),
                        'song'        => mb_substr($song, 0, 300),
                        'sitemap'     => 'artist:' . $type,
                    ], ['%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s']);
                    $out['added']++;
                }
            }
        }
        $count = (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$t} WHERE artist_slug = %s", $slug));
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$a} (slug, name_en, name_fa, items, enriched_at) VALUES (%s, %s, %s, %d, %s)
             ON DUPLICATE KEY UPDATE name_fa = IF(VALUES(name_fa) = '', name_fa, VALUES(name_fa)), items = VALUES(items), enriched_at = VALUES(enriched_at)",
            $slug, bmfa_slug_words($slug), mb_substr($out['artist'], 0, 190), $count, current_time('mysql')
        ));
        $out['ok']    = array_sum($out['types']) > 0;
        $out['count'] = $count;
        if (!$out['ok'] && empty($out['errors'])) {
            $out['errors'][] = 'در صفحه‌های این هنرمند آیتمی پیدا نشد (نامک هنرمند را در سایت مبدأ بررسی کنید)';
        }
        return $out;
    }

    /* -------------------------------------------------------
     |  ارسال
     * ------------------------------------------------------ */

    /** ردیف یک آیتم */
    function bmfa_row($source_id) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . bmfa_table() . ' WHERE source_id = %d', (int) $source_id));
    }

    /** ثبت نتیجه‌ی ارسال روی ردیف */
    function bmfa_mark($source_id, array $result) {
        global $wpdb;
        $status = (string) $result['status'];
        $data   = [
            'status'  => $status === 'error' ? 'failed' : ($status === 'ok' ? 'ok' : ($status === 'exists' ? 'exists' : 'skipped')),
            'post_id' => (int) $result['post_id'],
            'note'    => mb_substr((string) ($result['warning'] !== '' ? $result['message'] . ' — ' . $result['warning'] : $result['message']), 0, 600),
            'sent_at' => current_time('mysql'),
        ];
        $format = ['%s', '%d', '%s', '%s'];
        if (!empty($result['kind']) && isset(bmfa_kinds()[$result['kind']])) {
            $data['kind'] = (string) $result['kind'];
            $data['sure'] = 1;
            array_push($format, '%s', '%d');
        }
        if (!empty($result['artist_fa']) || !empty($result['song_fa'])) {
            $data['artist'] = mb_substr((string) $result['artist_fa'], 0, 190);
            $data['song']   = mb_substr((string) $result['song_fa'], 0, 300);
            array_push($format, '%s', '%s');
        }
        $wpdb->update(bmfa_table(), $data, ['source_id' => (int) $source_id], $format, ['%d']);
    }

    /**
     * ارسال یک آیتم: نوع از خود صفحه تشخیص داده می‌شود (bm_send_import) و نتیجه روی ردیف می‌نشیند
     * خروجی: نتیجه‌ی bm_send_import + 'row' (ردیف به‌روزشده) + 'album_id' (اگر قطعه‌ی آلبوم بود و آلبومش در فهرست هست)
     */
    function bmfa_send($source_id, $same_title = false) {
        $row = bmfa_row($source_id);
        if (!$row) {
            return bm_send_result('error', 'input', 'آیتم در فهرست پیدا نشد (' . (int) $source_id . ')');
        }
        $hints = ['artist' => '', 'song' => '', 'artist_en' => ''];
        if ((int) $row->sure === 1 && $row->artist !== '' && $row->song !== '') {
            $hints['artist'] = (string) $row->artist;
            $hints['song']   = (string) $row->song;
        }
        if ($row->artist_slug !== '' && $row->artist_slug !== '-') {
            $hints['artist_en'] = bmfa_slug_words((string) $row->artist_slug);
        }
        $forced = ((int) $row->sure === 1 && in_array((string) $row->kind, ['video', 'album', 'podcast', 'remix', 'madahi'], true)) ? (string) $row->kind : '';
        $result = bm_send_import((string) $row->url, $hints, (bool) $same_title, $forced);
        if ($forced !== '' && $result['status'] === 'error' && in_array($result['reason'], ['nofile', 'tracks', 'kind'], true)) {
            // نوعِ فهرست هنرمند با صفحه نخواند (مثلاً «ویدیو»یی که فقط mp3 دارد): یک بار با تشخیص خودِ صفحه
            $result = bm_send_import((string) $row->url, $hints, (bool) $same_title, '');
        }
        // نام فارسی از صفحه (برای نمایش بعدی در فهرست)
        if (empty($result['title']) && $row->artist !== '') {
            $result['title'] = trim($row->artist . ' – ' . $row->song, ' –');
        }
        if ($result['status'] === 'ok' || $result['status'] === 'exists') {
            if ($row->artist === '' && !empty($result['title']) && preg_match('/^دانلود\s+(?:آهنگ|ریمیکس|مداحی|پادکست|نوحه\s+\(مداحی\)\s+جدید|موزیک[\s\x{200C}]*وید[یئ]و|آلبوم)\s+(.+?)\s+از\s+(.+)$/u', (string) $result['title'], $m)) {
                $result['song_fa']   = trim($m[1]);
                $result['artist_fa'] = trim($m[2]);
            }
        }
        bmfa_mark((int) $row->source_id, $result);
        $fresh         = bmfa_row($source_id);
        $result['row'] = $fresh ? bmfa_row_json($fresh) : null;
        $result['album_id'] = 0;
        if ($result['status'] === 'skipped' && !empty($result['album_url'])) {
            $key = bmfa_post_key($result['album_url']);
            if ($key && bmfa_row($key['id'])) {
                $result['album_id'] = $key['id'];
            }
        }
        return $result;
    }

    /** پاک کردن کل فهرست (جدول‌ها و وضعیت نقشه‌ها) — برای ساخت دوباره از صفر */
    function bmfa_reset() {
        global $wpdb;
        $wpdb->query('TRUNCATE TABLE ' . bmfa_table());
        $wpdb->query('TRUNCATE TABLE ' . bmfa_artists_table());
        delete_option('bm_fullarchive_state');
        return true;
    }

    /**
     * عیب‌یابی اتصال سرور به سایت مبدأ (برای وقتی «به‌روزرسانی فهرست» خطا می‌دهد): نسخه‌ی PHP/cURL، وضعیت جدول‌ها، نتیجه‌ی خواندن نقشه‌ی اصلی
     * با همه‌ی راه‌ها، یک فایل نقشه‌ی پست، و یک صفحه‌ی HTML معمولی سایت مبدأ (برای مقایسه: اگر HTML می‌آید ولی XML نه، مشکل از مسدودسازی نقشه است)
     * خروجی: ['ok' => نقشه خوانده شد؟, 'lines' => [['label', 'text', 'state' => ok|error|info], …]]
     */
    function bmfa_diag() {
        global $wpdb;
        $lines = [];
        $curl  = function_exists('curl_version') ? curl_version() : null;
        $lines[] = ['label' => 'سرور', 'text' => 'PHP ' . PHP_VERSION . ' · cURL ' . ($curl ? $curl['version'] . ' (' . $curl['ssl_version'] . ')' : 'ندارد!') . ' · HTTP وردپرس: ' . (function_exists('wp_remote_get') ? 'هست' : 'نیست'), 'state' => $curl ? 'info' : 'error'];
        $tables  = bmfa_install();
        $lines[] = ['label' => 'جدول‌ها', 'text' => $tables ? bmfa_table() . ' و ' . bmfa_artists_table() . ' آماده‌اند' : 'ساخته نشد' . ($wpdb->last_error !== '' ? ' — ' . $wpdb->last_error : ''), 'state' => $tables ? 'ok' : 'error'];
        $state   = bmfa_state();
        $lines[] = ['label' => 'آدرس نقشه', 'text' => bmfa_index_url() . (!empty($state['index_effective']) && $state['index_effective'] !== bmfa_index_url() ? ' (آخرین آدرس موفق: ' . $state['index_effective'] . ')' : ''), 'state' => 'info'];

        $index = bmfa_sitemap_index(bmfa_index_url());
        foreach ($index['detail'] as $d) {
            $lines[] = ['label' => 'نقشه‌ی اصلی', 'text' => $d, 'state' => 'info'];
        }
        $lines[] = ['label' => 'نتیجه', 'text' => $index['ok'] ? count($index['sitemaps']) . ' فایل نقشه‌ی پست/هنرمند در ' . basename((string) parse_url($index['url'], PHP_URL_PATH)) . ' پیدا شد' : $index['error'], 'state' => $index['ok'] ? 'ok' : 'error'];

        if ($index['ok']) {
            $sample = null;
            foreach ($index['sitemaps'] as $sm) {
                if ($sm['group'] === 'post' && ($sample === null || $sm['order'] > $sample['order'])) {
                    $sample = $sm;
                }
            }
            if ($sample) {
                $t0   = microtime(true);
                $r    = bmfa_http_get($sample['url'], 120, true);
                $rows = (bmfa_http_ok($r) && $r['block'] === '') ? count(bmfa_parse_urlset($r['body'])) : 0;
                $lines[] = ['label' => 'فایل نقشه‌ی پست', 'text' => basename((string) parse_url($sample['url'], PHP_URL_PATH)) . ' — ' . end($r['attempts']) . ' · ' . round(microtime(true) - $t0, 1) . ' ثانیه' . ($rows ? ' · ' . $rows . ' آدرس' : ''), 'state' => $rows ? 'ok' : 'error'];
            }
        }

        // صفحه‌ی HTML معمولی سایت مبدأ (فهرست آهنگ‌های یک هنرمند) — همان مسیری که آرشیو هنرمندان استفاده می‌کند
        $urls = bmfa_artist_listing_urls('mohsen-chavoshi');
        $t0   = microtime(true);
        $r    = bmfa_http_get($urls['music'], 60, false);
        $ok   = bmfa_http_ok($r) && $r['block'] === '';
        $lines[] = ['label' => 'صفحه‌ی HTML مبدأ', 'text' => $urls['music'] . ' — ' . end($r['attempts']) . ' · ' . round(microtime(true) - $t0, 1) . ' ثانیه', 'state' => $ok ? 'ok' : 'error'];
        if (!$index['ok']) {
            $lines[] = ['label' => 'راهنما', 'state' => 'info', 'text' => $ok
                ? 'صفحه‌های HTML خوانده می‌شود ولی نقشه‌ی XML نه: سایت مبدأ احتمالاً نقشه‌ی سایت را برای IP سرور/ربات‌ها مسدود کرده است. راه‌حل: $bot_fullarchive_sitemap را در bot/config.php روی نسخه‌ی دیگری از نقشه (مثلاً زیردامنه‌ی اصلی وردپرس مبدأ) بگذارید، یا از هاست بخواهید IP خروجی دیگری بدهد.'
                : 'سرور شما اصلاً به سایت مبدأ وصل نمی‌شود (DNS/فایروال/محدودیت هاست). از پشتیبانی هاست بخواهید دسترسی خروجی HTTPS به دامنه‌ی مبدأ را باز کند؛ آرشیو هنرمندان هم با همین مشکل کار نمی‌کند.'];
        }
        return ['ok' => $index['ok'], 'lines' => $lines];
    }
}
