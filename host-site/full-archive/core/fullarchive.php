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
        return $state + ['sitemaps' => [], 'built_at' => 0, 'updated_at' => 0, 'index_url' => ''];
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

    /**
     * خواندن sitemap index: [['url', 'lastmod', 'group', 'order'], …] فقط گروه‌های post و artist
     * خروجی: ['ok' => bool, 'error' => '', 'sitemaps' => [...]]
     */
    function bmfa_sitemap_index($index_url) {
        $out      = ['ok' => false, 'error' => '', 'sitemaps' => []];
        $response = bm_source_http_get($index_url, 40);
        if ($response['body'] === '' || $response['code'] >= 400) {
            $out['error'] = 'نقشه‌ی سایت مبدأ خوانده نشد (' . ($response['error'] !== '' ? 'cURL: ' . $response['error'] : 'HTTP ' . $response['code']) . ')';
            return $out;
        }
        if (!preg_match_all('#<sitemap>(.*?)</sitemap>#is', $response['body'], $blocks)) {
            // خودش یک urlset است (نه index): همان یک فایل
            if (strpos($response['body'], '<urlset') !== false) {
                $out['ok']         = true;
                $out['sitemaps'][] = ['url' => $index_url, 'lastmod' => '', 'group' => 'post', 'order' => 1];
                return $out;
            }
            $out['error'] = 'ساختار نقشه‌ی سایت مبدأ شناخته نشد (نه sitemapindex است نه urlset)';
            return $out;
        }
        foreach ($blocks[1] as $block) {
            if (!preg_match('#<loc>\s*(.*?)\s*</loc>#is', $block, $m)) {
                continue;
            }
            $url   = html_entity_decode(trim($m[1]), ENT_QUOTES, 'UTF-8');
            $group = bmfa_sitemap_group($url);
            if ($group === 'skip') {
                continue;
            }
            $lastmod = preg_match('#<lastmod>\s*(.*?)\s*</lastmod>#is', $block, $lm) ? trim($lm[1]) : '';
            $out['sitemaps'][] = ['url' => $url, 'lastmod' => $lastmod, 'group' => $group, 'order' => bmfa_sitemap_order($url)];
        }
        $out['ok'] = !empty($out['sitemaps']);
        if (!$out['ok']) {
            $out['error'] = 'در نقشه‌ی سایت مبدأ فایلی از نوع post-sitemap / artists-sitemap نبود';
        }
        return $out;
    }

    /**
     * برنامه‌ی خواندن: کدام فایل‌ها باید (دوباره) خوانده شوند — فایل تازه یا فایلی که lastmod آن در index عوض شده (force = همه)
     * ترتیب: هنرمندان اول (برای تطبیق نامک هنرمند)، بعد پست‌ها از جدیدترین فایل (new-sitemap، post-sitemap با شماره‌ی بزرگ‌تر)
     * خروجی: ['ok', 'error', 'queue' => [...], 'total' => تعداد کل فایل‌های index, 'done' => تعداد قبلاً خوانده‌شده‌ی بدون تغییر]
     */
    function bmfa_plan($force = false) {
        $index = bmfa_sitemap_index(bmfa_index_url());
        if (!$index['ok']) {
            return ['ok' => false, 'error' => $index['error'], 'queue' => [], 'total' => 0, 'done' => 0];
        }
        $state = bmfa_state();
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
        return ['ok' => true, 'error' => '', 'queue' => $queue, 'total' => count($index['sitemaps']), 'done' => $done];
    }

    /** url های یک فایل نقشه: [['loc', 'lastmod', 'image'], …] */
    function bmfa_parse_urlset($xml) {
        $rows = [];
        if (!preg_match_all('#<url>(.*?)</url>#is', (string) $xml, $blocks)) {
            return $rows;
        }
        foreach ($blocks[1] as $block) {
            if (!preg_match('#<loc>\s*(.*?)\s*</loc>#is', $block, $m)) {
                continue;
            }
            $rows[] = [
                'loc'     => html_entity_decode(trim($m[1]), ENT_QUOTES, 'UTF-8'),
                'lastmod' => preg_match('#<lastmod>\s*(.*?)\s*</lastmod>#is', $block, $lm) ? trim($lm[1]) : '',
                'image'   => preg_match('#<image:loc>\s*(.*?)\s*</image:loc>#is', $block, $im) ? html_entity_decode(trim($im[1]), ENT_QUOTES, 'UTF-8') : '',
            ];
        }
        return $rows;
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
        $response = bm_source_http_get($url, 90);
        if ($response['body'] === '' || $response['code'] >= 400) {
            $out['error'] = 'خوانده نشد (' . ($response['error'] !== '' ? 'cURL: ' . $response['error'] : 'HTTP ' . $response['code']) . ')';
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
        $check = [];
        foreach ($rows as $i => $row) {
            if ((string) $row->status === '' && (string) $row->url !== '') {
                $check[(string) $row->url] = $i;
                $check[esc_url_raw((string) $row->url)] = $i;
            }
        }
        if (empty($check)) {
            return $rows;
        }
        $urls    = array_keys($check);
        $holders = implode(', ', array_fill(0, count($urls), '%s'));
        $found   = $wpdb->get_results($wpdb->prepare(
            "SELECT m.post_id, m.meta_value, p.post_status FROM {$wpdb->postmeta} m
             INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
             WHERE m.meta_key = '_bm_source_url' AND m.meta_value IN ({$holders})
             AND p.post_type = 'post' AND p.post_status IN ('publish', 'draft', 'pending', 'future')
             ORDER BY m.post_id ASC",
            $urls
        ));
        $t = bmfa_table();
        foreach ((array) $found as $hit) {
            $key = (string) $hit->meta_value;
            if (!isset($check[$key])) {
                continue;
            }
            $i   = $check[$key];
            $row = $rows[$i];
            if ((string) $row->status !== '') {
                continue;
            }
            $note = 'همین لینک قبلاً در سایت ثبت شده (پست ' . (int) $hit->post_id . ($hit->post_status !== 'publish' ? ' — ' . $hit->post_status : '') . ')';
            $wpdb->update($t, ['status' => 'exists', 'post_id' => (int) $hit->post_id, 'note' => $note, 'sent_at' => current_time('mysql')], ['source_id' => (int) $row->source_id], ['%s', '%d', '%s', '%s'], ['%d']);
            $rows[$i]->status  = 'exists';
            $rows[$i]->post_id = (int) $hit->post_id;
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
        $forced = ((int) $row->sure === 1 && in_array((string) $row->kind, ['video', 'album', 'podcast', 'remix'], true)) ? (string) $row->kind : '';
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
            if ($row->artist === '' && !empty($result['title']) && preg_match('/^دانلود\s+(?:آهنگ|ریمیکس|مداحی|پادکست|موزیک[\s\x{200C}]*وید[یئ]و|آلبوم)\s+(.+?)\s+از\s+(.+)$/u', (string) $result['title'], $m)) {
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
}
