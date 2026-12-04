<?php
/**
 * توابع آرشیو هنرمندان
 *  - خواندن فهرست آهنگ‌ها / موزیک ویدیوها / آلبوم‌ها / پادکست‌ها / ریمیکس‌های یک هنرمند از صفحه‌ی سایت مبدأ
 *  - تعیین وضعیت هر مورد در سایت (ثبت شده / قدیمی / هم‌نام / آماده‌ی ارسال)
 *  - خواندن نتیجه‌ی واقعی manual.php (نشانگر BM_RESULT که ربات در خروجی می‌گذارد)
 *
 * نوع آرشیو ($type): music (تک‌آهنگ؛ ارسال با ربات bot/manual.php) | video (موزیک ویدیو) | album (آلبوم) | podcast (پادکست) | remix (ریمیکس)
 * — همه‌ی نوع‌ها جز music با موتور پست‌ساز ثبت می‌شوند (bot/media.php) و عنوانشان از الگوی همان نوع در postsaz/config.php است
 *   («دانلود موزیک ویدیو … از …»، «دانلود آلبوم …»، «دانلود پادکست …»، «دانلود ریمیکس …»).
 *
 * این فایل بدون وردپرس هم قابل include است؛ فقط bm_archive_classify_items به $wpdb نیاز دارد.
 */

if (!function_exists('bm_archive_norm')) {

    /** نوع‌های آرشیو: برچسب‌ها برای رابط کاربری و کلید نوع متناظر در postsaz/config.php */
    function bm_archive_types() {
        return [
            'music'   => ['label' => 'آهنگ', 'plural' => 'آهنگ‌ها', 'icon' => '♪', 'postsaz' => 'music', 'listing' => 'musics'],
            'video'   => ['label' => 'موزیک ویدیو', 'plural' => 'موزیک ویدیوها', 'icon' => '▶', 'postsaz' => 'video', 'listing' => 'videos'],
            'album'   => ['label' => 'آلبوم', 'plural' => 'آلبوم‌ها', 'icon' => '▤', 'postsaz' => 'album', 'listing' => 'albums'],
            'podcast' => ['label' => 'پادکست', 'plural' => 'پادکست‌ها', 'icon' => '◉', 'postsaz' => 'podcast', 'listing' => 'podcasts'],
            'remix'   => ['label' => 'ریمیکس', 'plural' => 'ریمیکس‌ها', 'icon' => '⟳', 'postsaz' => 'remix', 'listing' => 'remix'],
        ];
    }

    /** نوع معتبر یا music */
    function bm_archive_type($type) {
        $types = bm_archive_types();
        $type  = (string) $type;
        return isset($types[$type]) ? $type : 'music';
    }

    /**
     * آدرس صفحه‌ی فهرست هنرمند در سایت مبدأ برای یک نوع
     * music: $bot_source_artist_url — بقیه: $bot_source_artist_{type}_url (video / album / podcast / remix در bot/config.php)،
     * و اگر خالی بود از آدرس آهنگ‌ها ساخته می‌شود (…/musics → …/videos، …/albums، …/podcasts، …/remix)
     */
    function bm_archive_listing_url($type, $artist_slug) {
        $type  = bm_archive_type($type);
        $types = bm_archive_types();
        $music = isset($GLOBALS['bot_source_artist_url']) && is_string($GLOBALS['bot_source_artist_url']) && $GLOBALS['bot_source_artist_url'] !== ''
            ? $GLOBALS['bot_source_artist_url']
            : 'https://www.mybia2music.com/artists/{artist}/musics';
        $template = $music;
        if ($type !== 'music') {
            $key      = 'bot_source_artist_' . $type . '_url';
            $template = isset($GLOBALS[$key]) && is_string($GLOBALS[$key]) ? trim($GLOBALS[$key]) : '';
            if ($template === '') {
                $suffix   = $types[$type]['listing'];
                $template = preg_replace('#/musics/?(?=$|[?\#])#', '/' . $suffix, $music, 1, $n);
                if (!$n) {
                    $template = rtrim($music, '/') . '/' . $suffix;
                }
            }
        }
        return str_replace('{artist}', rawurlencode((string) $artist_slug), $template);
    }

    /** فاصله‌های تکراری/نیم‌فاصله‌های اضافه را یکی می‌کند تا «ساز و آواز  1» و «ساز و آواز 1» یکی شوند */
    function bm_archive_norm($text) {
        $text = (string) $text;
        $text = str_replace(["\xC2\xA0", "\xE2\x80\x8C"], ' ', $text); // nbsp و نیم‌فاصله
        $text = preg_replace('/\s+/u', ' ', $text);
        return trim((string) $text);
    }

    /**
     * کلید مقایسه‌ی عنوان: بدون هیچ فاصله/نیم‌فاصله‌ای، تا «محمد رضا شجریان» و «محمدرضا شجریان» و
     * «ساز و آواز  1» و «ساز و آواز 1» یکی شوند (همان کاری که در SQL با REPLACE انجام می‌شود)
     */
    function bm_archive_title_key($text) {
        return str_replace([' ', "\xC2\xA0", "\xE2\x80\x8C", "\t", "\n", "\r"], '', (string) $text);
    }

    /**
     * الگوهای عنوان پست یک نوع
     *   music : اولی الگوی فعلی ربات ($bot_title_template در bot/config.php، پیش‌فرض «دانلود آهنگ {song} از {artist}»)،
     *           بقیه الگوهای قدیمی ($bot_title_legacy) که پست‌های قبلی سایت با آن ساخته شده‌اند
     *   video / album : الگوی همان نوع در postsaz/config.php (title + title_legacy؛ همان قاعده‌ی ps_title_templates:
     *           پیش‌فرض «دانلود {label} {song} از {artist}» و قدیمی «دانلود {label} {artist} {song}») — {label} همین‌جا پر می‌شود
     */
    function bm_archive_title_templates($type = 'music') {
        $type = bm_archive_type($type);
        if ($type === 'music') {
            $current = isset($GLOBALS['bot_title_template']) ? trim((string) $GLOBALS['bot_title_template']) : '';
            if ($current === '' || strpos($current, '{song}') === false) {
                $current = 'دانلود آهنگ {song} از {artist}';
            }
            $legacy = isset($GLOBALS['bot_title_legacy']) ? array_values((array) $GLOBALS['bot_title_legacy']) : ['دانلود آهنگ {artist} {song}'];
            return array_merge([$current], $legacy);
        }
        $types  = bm_archive_types();
        $key    = $types[$type]['postsaz'];
        $config = isset($GLOBALS['postsaz']['types'][$key]) && is_array($GLOBALS['postsaz']['types'][$key]) ? $GLOBALS['postsaz']['types'][$key] : [];
        $label  = !empty($config['label']) ? (string) $config['label'] : $types[$type]['label'];
        $current = !empty($config['title']) ? (string) $config['title'] : 'دانلود {label} {song} از {artist}';
        $legacy  = isset($config['title_legacy']) ? array_values((array) $config['title_legacy']) : ['دانلود {label} {artist} {song}'];
        $out = [];
        foreach (array_merge([$current], $legacy) as $template) {
            $template = trim(str_replace('{label}', $label, (string) $template));
            if ($template !== '' && !in_array($template, $out, true)) {
                $out[] = $template;
            }
        }
        return $out;
    }

    /** پر کردن الگوی عنوان (مثل bm_fill_title در اسکریپت ربات / ps_fill_template در پست‌ساز) */
    function bm_archive_fill_title($template, $artist, $song, $artist_en = '', $song_en = '') {
        $title = strtr((string) $template, [
            '{artist}'    => (string) $artist,
            '{song}'      => (string) $song,
            '{artist_en}' => (string) $artist_en,
            '{song_en}'   => (string) $song_en,
        ]);
        return trim((string) preg_replace('/\s+/u', ' ', $title));
    }

    /** عنوان پستی که ربات/پست‌ساز برای این مورد می‌سازد (مثل بخش 4 اسکریپت ربات / ps_names) */
    function bm_archive_title($artist, $song, $type = 'music') {
        $templates = bm_archive_title_templates($type);
        return bm_archive_fill_title($templates[0], $artist, $song);
    }

    /** همه‌ی عنوان‌های ممکن این مورد (الگوی فعلی + قدیمی) برای پیدا کردن پست‌های هم‌عنوان */
    function bm_archive_title_variants($artist, $song, $type = 'music') {
        $titles = [];
        foreach (bm_archive_title_templates($type) as $template) {
            $title = bm_archive_fill_title($template, $artist, $song);
            if ($title !== '' && !in_array($title, $titles, true)) {
                $titles[] = $title;
            }
        }
        return $titles;
    }

    /**
     * نام اثر و عنوان‌های مقایسه برای یک ردیف فهرست
     *   ریمیکس: برچسب خالیِ «(ریمیکس)» از انتهای نام برداشته می‌شود (عنوان خودش «دانلود ریمیکس … از …» است — bot/media.php هم همین را می‌کند)
     *   پادکست / ریمیکس: علاوه بر عنوان‌های نوع خودشان، عنوان‌های «دانلود آهنگ …» (الگوی ربات، با نام خامِ فهرست) هم مقایسه می‌شود —
     *   پست‌هایی که قبلاً با ربات/ارسال خودکار از همین صفحه‌ها ساخته شده‌اند «ثبت شده» دیده شوند، نه «جدید»
     * خروجی: ['song' => نام نهایی, 'title' => عنوان پست, 'titles' => همه‌ی عنوان‌های مقایسه]
     */
    function bm_archive_item_titles($artist, $song, $type) {
        $type = bm_archive_type($type);
        $raw  = $song;
        if ($type === 'remix' && function_exists('bm_source_strip_remix_tag')) {
            $song = bm_source_strip_remix_tag($song);
        }
        $titles = bm_archive_title_variants($artist, $song, $type);
        if ($type === 'podcast' || $type === 'remix') {
            foreach (bm_archive_title_variants($artist, $raw, 'music') as $title) {
                if (!in_array($title, $titles, true)) {
                    $titles[] = $title;
                }
            }
        }
        return ['song' => $song, 'title' => $titles[0], 'titles' => $titles];
    }

    /**
     * فهرست آهنگ‌ها (یا موزیک ویدیوها / آلبوم‌ها / پادکست‌ها / ریمیکس‌ها — $type) از HTML صفحه‌ی هنرمند در سایت مبدأ
     * خروجی: آرایه‌ای از ['url', 'artist', 'song', 'title', 'titles', 'type'] از قدیمی‌ترین به جدیدترین
     * (title = عنوانی که ربات/پست‌ساز می‌سازد؛ titles = همان + عنوان‌های الگوی قدیمی برای مقایسه با پست‌های موجود)
     * (سایت مبدأ جدیدترین را اول نشان می‌دهد؛ «ارسال همه» باید از قدیمی‌ترین شروع کند)
     */
    function bm_archive_parse_listing($html, $base_url = '', $type = 'music') {
        $items = [];
        $type  = bm_archive_type($type);
        if (!is_string($html) || $html === '') {
            return $items;
        }

        // ساختار قدیمی (وردپرس): <article class="item ">…<span class="txt">خواننده</span>…<span class="songname">آهنگ</span>
        preg_match_all('/(<article class="item ">.*<\/article>)/isU', $html, $blocks);
        $seen = [];
        foreach ($blocks[0] as $block) {
            preg_match('/<a[^>]*href="([^"]*)"[^>]*>/i', $block, $m);
            $url = isset($m[1]) ? trim(html_entity_decode($m[1], ENT_QUOTES, 'UTF-8')) : '';

            preg_match('/(<span class="txt">.*<\/span>)/isU', $block, $a);
            $artist = isset($a[0]) ? bm_archive_norm(html_entity_decode(strip_tags($a[0]), ENT_QUOTES, 'UTF-8')) : '';

            preg_match('/(<span class="songname">.*<\/span>)/isU', $block, $s);
            $song = isset($s[0]) ? bm_archive_norm(html_entity_decode(strip_tags($s[0]), ENT_QUOTES, 'UTF-8')) : '';

            if ($url === '' || isset($seen[$url])) {
                continue;
            }
            $seen[$url] = true;

            $named   = bm_archive_item_titles($artist, $song, $type);
            $items[] = [
                'url'    => $url,
                'artist' => $artist,
                'song'   => $named['song'],
                'title'  => $named['title'],
                'titles' => $named['titles'],
                'type'   => $type,
            ];
        }

        // ساختار جدید (Next.js، آذر ۱۴۰۵): لینک‌های /{id}/{slug} با «<strong>آهنگ</strong> خواننده» — bot/source.php
        // (صفحه‌های /videos، /albums، /podcasts و /remix هنرمند همین ساختار را دارند)
        if (empty($items) && function_exists('bm_source_artist_listing')) {
            foreach (bm_source_artist_listing($html, $base_url) as $row) {
                $artist = bm_archive_norm($row['artist']);
                $song   = bm_archive_norm($row['song']);
                if ($row['url'] === '' || $song === '') {
                    continue;
                }
                $named   = bm_archive_item_titles($artist, $song, $type);
                $items[] = [
                    'url'    => $row['url'],
                    'artist' => $artist,
                    'song'   => $named['song'],
                    'title'  => $named['title'],
                    'titles' => $named['titles'],
                    'type'   => $type,
                ];
            }
        }

        return array_reverse($items); // صفحه جدیدترین اول است؛ آرشیو از قدیمی به جدید می‌فرستد
    }

    /**
     * وضعیت هر آهنگ در سایت. به هر آیتم این کلیدها اضافه می‌شود:
     *   state      : published | legacy | dup_title | pending
     *   post_id    : شناسه‌ی پست مرتبط (یا پست هم‌عنوان برای dup_title) یا 0
     *   same_title : 1 اگر باید با گزینه‌ی «ثبت با شماره» فرستاده شود
     *   note       : توضیح کوتاه برای نمایش زیر عنوان
     *
     * منطق:
     *   - پستی که متای _bm_source_url آن همین لینک است → published (قطعی)
     *   - وگرنه اگر پستی با همین عنوان هست:
     *       · پست قدیمی بدون لینک مبدأ که هنوز به آیتمی نسبت داده نشده → legacy (قدیمی‌ترین آیتم هم‌عنوان
     *         صاحب آن می‌شود؛ ارسال‌های قبلی هم از قدیمی به جدید بوده‌اند)
     *       · در غیر این صورت → dup_title: قطعه‌ی دیگری با همین نام (مثل «ساز و آواز» در چند آلبوم)؛
     *         قابل ارسال است و ربات آن را با شماره‌ی تمایز «(2)» ثبت می‌کند
     *   - وگرنه → pending
     */
    function bm_archive_classify_items(array $items, $wpdb) {
        $statuses = "'publish', 'draft', 'pending', 'future'";

        // ---- 1) پست‌هایی که از همین لینک‌ها ساخته شده‌اند (_bm_source_url)
        $url_keys = [];
        foreach ($items as $item) {
            $url_keys[$item['url']] = true;
            if (function_exists('esc_url_raw')) {
                $url_keys[esc_url_raw($item['url'])] = true;
            }
        }
        $by_url = [];
        foreach (array_chunk(array_keys($url_keys), 200) as $chunk) {
            $holders = implode(', ', array_fill(0, count($chunk), '%s'));
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT m.post_id, m.meta_value, p.post_status
                 FROM {$wpdb->postmeta} m
                 INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
                 WHERE m.meta_key = '_bm_source_url' AND m.meta_value IN ($holders)
                 AND p.post_type = 'post' AND p.post_status IN ($statuses)
                 ORDER BY m.post_id ASC",
                $chunk
            ));
            foreach ((array) $rows as $row) {
                if (!isset($by_url[$row->meta_value])) {
                    $by_url[$row->meta_value] = ['id' => (int) $row->post_id, 'status' => (string) $row->post_status];
                }
            }
        }

        // ---- 2) پست‌های هم‌عنوان (فاصله/نیم‌فاصله در مقایسه‌ی عنوان نادیده گرفته می‌شود)
        //         با عنوان الگوی فعلی و الگوهای قدیمی («دانلود آهنگ {artist} {song}» پست‌های قبلی سایت)
        $title_keys = [];
        foreach ($items as $i => $item) {
            if (empty($item['titles']) || !is_array($item['titles'])) {
                $items[$i]['titles'] = !empty($item['title']) ? [$item['title']] : bm_archive_title_variants($item['artist'], $item['song'], isset($item['type']) ? $item['type'] : 'music');
            }
            foreach ($items[$i]['titles'] as $title) {
                $title_keys[bm_archive_title_key($title)] = true;
            }
        }
        $by_title = [];
        foreach (array_chunk(array_keys($title_keys), 200) as $chunk) {
            $holders = implode(', ', array_fill(0, count($chunk), '%s'));
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT ID, post_title, post_status
                 FROM {$wpdb->posts}
                 WHERE post_type = 'post' AND post_status IN ($statuses)
                 AND REPLACE(REPLACE(REPLACE(post_title, ' ', ''), %s, ''), %s, '') IN ($holders)
                 ORDER BY ID ASC",
                array_merge(["\xE2\x80\x8C", "\xC2\xA0"], $chunk)
            ));
            foreach ((array) $rows as $row) {
                $by_title[bm_archive_title_key($row->post_title)][] = [
                    'id'     => (int) $row->ID,
                    'status' => (string) $row->post_status,
                    'source' => '',
                ];
            }
        }

        // لینک مبدأ پست‌های هم‌عنوان (برای تشخیص پست قدیمی از پست قطعه‌ی دیگر)
        $ids = [];
        foreach ($by_title as $group) {
            foreach ($group as $p) {
                $ids[] = $p['id'];
            }
        }
        $source_of = [];
        foreach (array_chunk($ids, 200) as $chunk) {
            $holders = implode(', ', array_fill(0, count($chunk), '%d'));
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT post_id, meta_value FROM {$wpdb->postmeta}
                 WHERE meta_key = '_bm_source_url' AND post_id IN ($holders)",
                $chunk
            ));
            foreach ((array) $rows as $row) {
                $source_of[(int) $row->post_id] = (string) $row->meta_value;
            }
        }
        foreach ($by_title as $title => $group) {
            foreach ($group as $i => $p) {
                $by_title[$title][$i]['source'] = isset($source_of[$p['id']]) ? $source_of[$p['id']] : '';
            }
        }

        // ---- 3) تعیین وضعیت
        $claimed        = [];
        $pending_titles = []; // عنوان‌هایی که در همین فهرست آماده‌ی ارسال‌اند (برای هم‌نام‌های داخل خود فهرست)
        foreach ($items as $i => $item) {
            $items[$i] += ['state' => 'pending', 'post_id' => 0, 'post_status' => '', 'same_title' => 0, 'note' => ''];

            $hit = null;
            if (isset($by_url[$item['url']])) {
                $hit = $by_url[$item['url']];
            } elseif (function_exists('esc_url_raw') && isset($by_url[esc_url_raw($item['url'])])) {
                $hit = $by_url[esc_url_raw($item['url'])];
            }
            if ($hit) {
                $claimed[$hit['id']] = true;
                $items[$i]['state']       = 'published';
                $items[$i]['post_id']     = $hit['id'];
                $items[$i]['post_status'] = $hit['status'];
                $items[$i]['note']        = 'همین لینک قبلاً ثبت شده است (پست ' . $hit['id'] . ($hit['status'] !== 'publish' ? ' — ' . $hit['status'] : '') . ').';
                continue;
            }

            // هم‌عنوان با الگوی فعلی یا قدیمی؛ کلید عنوان فعلی برای هم‌نام‌های داخل همین فهرست
            $title_key = bm_archive_title_key($item['title']);
            $group     = [];
            foreach ($items[$i]['titles'] as $title) {
                $key = bm_archive_title_key($title);
                if (!empty($by_title[$key])) {
                    $group = $by_title[$key];
                    break;
                }
            }
            if (empty($group)) {
                if (isset($pending_titles[$title_key])) {
                    // قطعه‌ی دیگری با همین نام چند ردیف بالاتر در همین فهرست آماده‌ی ارسال است؛ این یکی بعد از آن
                    // عنوان تکراری می‌شود و باید با شماره ثبت شود
                    $items[$i]['state']      = 'dup_title';
                    $items[$i]['same_title'] = 1;
                    $items[$i]['note']       = 'هم‌نام با ردیف ' . $pending_titles[$title_key] . ' همین فهرست؛ با شماره‌ی تمایز مثل «(2)» ثبت می‌شود.';
                } else {
                    $pending_titles[$title_key] = $i + 1;
                    $items[$i]['note'] = 'برای ثبت این مطلب روی دکمه ارسال کلیک کنید.';
                }
                continue;
            }

            $legacy = null;
            foreach ($group as $p) {
                if ($p['source'] === '' && empty($claimed[$p['id']])) {
                    $legacy = $p;
                    break;
                }
            }
            if ($legacy) {
                $claimed[$legacy['id']] = true;
                $items[$i]['state']       = 'legacy';
                $items[$i]['post_id']     = $legacy['id'];
                $items[$i]['post_status'] = $legacy['status'];
                $items[$i]['note']        = 'پستی با همین عنوان از قبل هست (پست ' . $legacy['id'] . '، بدون لینک مبدأ)؛ همین قطعه در نظر گرفته شد.';
                continue;
            }

            $items[$i]['state']      = 'dup_title';
            $items[$i]['same_title'] = 1;
            $items[$i]['post_id']    = $group[0]['id'];
            $items[$i]['note']       = 'قطعه‌ی دیگری با همین نام قبلاً ثبت شده (پست ' . $group[0]['id'] . ')؛ این یکی با شماره‌ی تمایز مثل «(2)» ثبت می‌شود.';
        }

        return $items;
    }

    /**
     * خواندن نتیجه‌ی واقعی از خروجی manual.php
     * ربات در انتهای خروجی نشانگر  <!--BM_RESULT {...} -->  می‌گذارد (status: ok | exists | error).
     * اگر نبود (نسخه‌ی قدیمی ربات یا خطای PHP) از متن تشخیص داده می‌شود.
     * خروجی: ['status', 'reason', 'message', 'post_id', 'link', 'title', 'note', 'html']
     */
    function bm_archive_parse_bot_response($body) {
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
