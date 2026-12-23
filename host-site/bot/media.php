<?php
/**
 * ثبت موزیک ویدیو، آلبوم، پادکست و ریمیکس از صفحه‌ی سایت مبدأ با موتور پست‌ساز (postsaz/engine.php)
 * — مشترک بین «آرشیو هنرمندان» (تب‌های موزیک ویدیوها / آلبوم‌ها / پادکست‌ها / ریمیکس‌ها؛ archive/core/script.php)،
 *   «ارسال خودکار» (bot/auto.php) و «فول آرشیو» (full-archive/ از راه bot/send.php)
 *
 * script.php ربات فقط تک‌آهنگ (با عنوان «دانلود آهنگ …») ثبت می‌کند؛ این فایل برای بقیه‌ی نوع‌ها:
 *   ۱) صفحه‌ی مبدأ را می‌خواند (bot/source.php): نام‌ها، کاور، تاریخ انتشار، ژانر/حال‌وهوا/عوامل
 *   ۲) ویدیو: لینک کیفیت‌های 1080/720/480 — آلبوم: فهرست قطعه‌ها از صفحه‌ی آلبوم و لینک 320/128 هر قطعه از صفحه‌ی خودش —
 *      پادکست / ریمیکس (و هر نوع تک‌فایلی postsaz/config.php): لینک 320/128 خود صفحه + متن ترانه
 *   ۳) همان فیلدهای فرم پست‌ساز را پر می‌کند و ps_run('video' | 'album' | 'single') را صدا می‌زند (عنوان الگوی همان نوع —
 *      «دانلود پادکست … از …»، «دانلود ریمیکس … از …» — دسته، ACF، متاها، کاور، پوشه‌ی هاست دانلود همان نوع،
 *      انتقال فایل‌ها با hostdl/video.php، album.php و music.php — همه مثل ثبت دستی در پست‌ساز)
 *   ۴) مثل ربات، متای _bm_source_url را روی پست می‌گذارد (وضعیت «ثبت شده» در آرشیو؛ تشخیص تکراری در ارسال خودکار)
 *      و ترم‌های ژانر/حال‌وهوا/عوامل را می‌سازد
 *
 * پیش‌نیاز (فایل صدازننده این‌ها را بارگذاری می‌کند): bot/config.php، postsaz/config.php، wp-load.php،
 * postsaz/engine.php (که bot/script.php را در حالت «فقط توابع» می‌آورد) — bm_media_load() همین کار را می‌کند
 *
 * خروجی همه‌ی توابع ورودی: آرایه‌ی نتیجه مثل JSON مسیر تک‌آهنگ
 *   status: ok | exists | error — reason: created | source | title | kind | nofile | names | tracks | engine | config | input | setup | fatal
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/source.php';

/** آرایه‌ی نتیجه با کلیدهای ثابت (همان ساختار JSON مسیر تک‌آهنگ + warning) */
function bm_media_result($status, $reason, $message, array $extra = []) {
    $data = array_merge([
        'status'  => $status,
        'reason'  => $reason,
        'message' => $message,
        'post_id' => 0,
        'link'    => '',
        'title'   => '',
        'note'    => '',
        'html'    => '',
        'warning' => '',
    ], $extra);
    $data['status']  = $status;
    $data['reason']  = $reason;
    $data['message'] = $message;
    return $data;
}

/**
 * پوشه‌ی پست‌ساز (postsaz/config.php + engine.php): کنار پوشه‌ی bot یا در ریشه‌ی سایت؛ '' = نصب نیست
 * صدازننده باید (بعد از wp-load.php) این دو را در سطح بالای فایل require کند تا $postsaz سراسری بماند:
 *   require_once $dir . '/config.php';  require_once $dir . '/engine.php';
 */
function bm_media_postsaz_dir() {
    $candidates = [dirname(__DIR__) . '/postsaz'];
    if (!empty($_SERVER['DOCUMENT_ROOT'])) {
        $candidates[] = rtrim((string) $_SERVER['DOCUMENT_ROOT'], '/\\') . '/postsaz';
    }
    foreach ($candidates as $dir) {
        if (is_file($dir . '/engine.php') && is_file($dir . '/config.php')) {
            return $dir;
        }
    }
    return '';
}

/** نامک لاتین یک نام انگلیسی: «Farzad Farzin» → farzad-farzin */
function bm_media_slugify($text) {
    $slug = strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', (string) $text), '-'));
    return $slug;
}

/**
 * نام انگلیسی اثر از نامک لینک مبدأ: «/114816049/farzad-farzin-gel-gel-video» (نامک خواننده farzad-farzin) → «Gel Gel»
 * پسوندهای -video / -clip / -teaser / -tizer(-album) و شماره‌ی تمایز «-2» حذف می‌شوند (اگر چیزی باقی بماند)
 */
function bm_media_slug_name($url, $artist_slug = '') {
    $slug = strtolower(bm_source_last_segment($url));
    if ($slug === '') {
        return '';
    }
    $artist_slug = strtolower(trim((string) $artist_slug, '-'));
    if ($artist_slug !== '' && strpos($slug, $artist_slug . '-') === 0) {
        $slug = substr($slug, strlen($artist_slug) + 1);
    }
    $slug = (string) preg_replace('/-(?:video|clip|teaser|tizer(?:-album)?|music-video)$/', '', $slug);
    $trimmed = (string) preg_replace('/-\d{1,2}$/', '', $slug);
    if ($trimmed !== '' && preg_match('/[a-z]/', $trimmed)) {
        $slug = $trimmed;
    }
    return bm_source_slug_words($slug);
}

/**
 * عنوان تکراری (مثل ربات): اگر پستی با عنوان همین نوع هست و «ثبت با شماره» خواسته نشده → exists؛
 * با «ثبت با شماره»، «(2)» / «(3)» … به نام اثر اضافه می‌شود تا عنوان یکتا شود (نام انگلیسی هم شماره می‌گیرد)
 * خروجی: ['exists' => post_id|0, 'song', 'song_en', 'title', 'note']
 */
function bm_media_duplicate(array $type_cfg, $artist, $song, $artist_en, $song_en, $same_title) {
    $names = ps_names($type_cfg, $artist, $song, $artist_en, $song_en);
    $out   = ['exists' => 0, 'song' => $song, 'song_en' => $song_en, 'title' => $names['title'], 'note' => ''];
    $dup   = ps_duplicate_post_id($names['titles']); // عنوان فعلی + عنوان‌های الگوی قدیمی
    if (!$dup) {
        return $out;
    }
    if (!$same_title) {
        $out['exists'] = (int) $dup;
        return $out;
    }
    $n = 2;
    while ($n < 100 && ps_duplicate_post_id(ps_names($type_cfg, $artist, "{$song} ({$n})", $artist_en, "{$song_en} {$n}")['titles'])) {
        $n++;
    }
    $out['song']    = "{$song} ({$n})";
    $out['song_en'] = "{$song_en} {$n}";
    $out['title']   = ps_names($type_cfg, $artist, $out['song'], $artist_en, $out['song_en'])['title'];
    $out['note']    = "عنوان تکراری بود (پست ID {$dup})؛ با شماره‌ی {$n} ثبت شد";
    return $out;
}

/** فیلدهای فرم پست‌ساز به‌جای $_POST (ps_in با wp_unslash می‌خواند، پس اسلش‌گذاری می‌شود) */
function bm_media_set_post(array $fields) {
    $_POST  = wp_slash($fields);
    $_FILES = [];
}

/** گزارش پست‌ساز به HTML فشرده برای پنل نتیجه‌ی آرشیو */
function bm_media_report_html(array $report) {
    $h   = function ($text) {
        return esc_html((string) $text);
    };
    $out = '<div class="media-report">';
    if (!empty($report['errors'])) {
        $out .= '<div class="media-report-errors">' . implode('<br>', array_map($h, (array) $report['errors'])) . '</div>';
    }
    if (!empty($report['rows'])) {
        $out .= '<table>';
        foreach ((array) $report['rows'] as $row) {
            $status = isset($row['status']) ? (string) $row['status'] : 'ok';
            $out   .= '<tr class="is-' . $h($status) . '"><th>' . $h($row['label']) . '</th><td>' . nl2br($h($row['value'])) . '</td></tr>';
        }
        $out .= '</table>';
    }
    if (!empty($report['links'])) {
        $out .= '<ul class="media-report-links">';
        foreach ((array) $report['links'] as $link) {
            $out .= '<li><a href="' . esc_url($link['url']) . '" target="_blank" rel="noopener">' . $h($link['label']) . '</a></li>';
        }
        $out .= '</ul>';
    }
    return $out . '</div>';
}

/** مقدار آخرین سطر گزارش با این برچسب: ['value', 'status'] یا null */
function bm_media_report_row(array $report, $label) {
    $found = null;
    foreach ((array) $report['rows'] as $row) {
        if (isset($row['label']) && $row['label'] === $label) {
            $found = $row;
        }
    }
    return $found;
}

/**
 * ورودی اصلی: ثبت یک موزیک ویدیو، آلبوم، پادکست یا ریمیکس از لینک صفحه‌ی مبدأ
 *   $type  : video | album | podcast | remix | madahi (کلید نوع در postsaz/config.php؛ هر نوع تک‌فایلی دیگر آن فایل هم پذیرفته می‌شود)
 *   $hints : ['artist' => نام فارسی خواننده از فهرست, 'song' => نام فارسی اثر از فهرست, 'artist_en' => نام انگلیسی خواننده (از نامک جستجو)]
 *            نام‌های فارسی فهرست (همان‌هایی که وضعیت و عنوان در آرشیو با آن‌ها حساب شده) بر نام‌های صفحه مقدم‌اند
 *   $same_title : true = اگر عنوان تکراری بود با شماره ثبت شود
 */
function bm_media_import($type, $url, array $hints, $same_title) {
    $url = trim((string) $url);
    if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
        return bm_media_result('error', 'input', 'لینک مبدأ معتبر نیست.');
    }
    $type     = (string) $type;
    $type_cfg = $type !== '' ? ps_type($type) : null;
    if (!$type_cfg && in_array($type, ['video', 'album'], true)) {
        $type_cfg = ps_module_type($type); // کلید نوع در config عوض شده ولی ماژول هست
    }
    if (!$type_cfg) {
        return bm_media_result('error', 'config', 'نوع «' . $type . '» در postsaz/config.php تعریف نشده است (video، album، podcast، remix، madahi …).');
    }
    if (!in_array($type_cfg['module'], ['video', 'album', 'single'], true)) {
        return bm_media_result('error', 'input', 'نوع «' . $type . '» قابل ثبت از لینک مبدأ نیست (ماژول ' . $type_cfg['module'] . ').');
    }

    // قفل canonical بین auto، manual، Full Archive و postsaz مشترک است؛ در صورت اشغال/خطای قفل امن متوقف می‌شویم.
    if (!function_exists('bm_source_lock_hold') || !bm_source_lock_hold($url, 15)) {
        return bm_media_result('error', 'busy', 'ارسال همین لینک در مسیر دیگری هم‌زمان در حال انجام است یا قفل دیتابیس در دسترس نیست؛ چیزی ساخته نشد. چند لحظه بعد دوباره تلاش کنید.');
    }

    // همین لینک قبلاً ثبت شده (متای _bm_source_url یا کلید canonical) → مثل ربات همیشه رد می‌شود
    $source_exists = bm_post_id_by_source_url($url);
    if ($source_exists) {
        return bm_media_result('exists', 'source', 'همین لینک قبلاً ثبت شده (ID ' . $source_exists . ')', [
            'post_id' => (int) $source_exists,
            'link'    => get_permalink($source_exists),
            'title'   => get_the_title($source_exists),
        ]);
    }

    $response = bm_source_http_get($url, 40);
    if ($response['body'] === '' || $response['code'] >= 400) {
        return bm_media_result('error', 'source', 'صفحه‌ی مبدأ خوانده نشد (' . ($response['error'] !== '' ? 'cURL: ' . $response['error'] : 'HTTP ' . $response['code']) . ')');
    }
    $html   = $response['body'];
    $base   = $response['url'] !== '' ? $response['url'] : $url;
    $parsed = bm_source_parse($html, $base);
    $page   = is_array($parsed['result']) ? $parsed['result'] : [];
    $body   = bm_source_body($html);

    $artist = bm_clean_text(!empty($hints['artist']) ? $hints['artist'] : (isset($page['artist']) ? $page['artist'] : ''));
    $song   = bm_clean_text(!empty($hints['song']) ? $hints['song'] : (isset($page['song']) ? $page['song'] : ''));
    if ($artist === '' || $song === '') {
        return bm_media_result('error', 'names', 'نام خواننده یا نام اثر از صفحه‌ی مبدأ به دست نیامد' . (!empty($parsed['error']) ? ' — ' . $parsed['error'] : ''));
    }
    if ($type_cfg['key'] === 'remix' && function_exists('bm_source_strip_remix_tag')) {
        $song = bm_source_strip_remix_tag($song); // «برقصا (ریمیکس)» → «برقصا»؛ عنوان خودش «دانلود ریمیکس … از …» است (آرشیو هم همین را حساب می‌کند)
    }

    $ctx = [
        'type'       => $type,
        'type_cfg'   => $type_cfg,
        'url'        => $url,
        'base'       => $base,
        'html'       => $html,
        'body'       => $body,
        'page'       => $page,
        'kind'       => (string) $parsed['kind'],
        'artist'     => $artist,
        'song'       => $song,
        'artist_en'  => bm_clean_text(isset($hints['artist_en']) ? $hints['artist_en'] : ''),
        'same_title' => (bool) $same_title,
    ];
    // موتور موجود دست‌نخورده می‌ماند؛ فقط منبع را به ps_insert_draft می‌دهیم تا نشانگر تکرار بلافاصله بعد از ساخت draft ذخیره شود.
    $had_source_url = array_key_exists('bm_source_import_url', $GLOBALS);
    $previous_source_url = $had_source_url ? $GLOBALS['bm_source_import_url'] : null;
    $GLOBALS['bm_source_import_url'] = $url;
    try {
        if ($type_cfg['module'] === 'video') {
            $result = bm_media_video($ctx);
        } else {
            $result = $type_cfg['module'] === 'album' ? bm_media_album($ctx) : bm_media_single($ctx);
        }
    } finally {
        if ($had_source_url) {
            $GLOBALS['bm_source_import_url'] = $previous_source_url;
        } else {
            unset($GLOBALS['bm_source_import_url']);
        }
    }
    return $result;
}

/* -------------------------------------------------------
 |  تک‌فایلی: پادکست / ریمیکس / مداحی (ماژول single پست‌ساز با نوع متناظر از postsaz/config.php)
 * ------------------------------------------------------ */

function bm_media_single(array $ctx) {
    $page = $ctx['page'];
    $u320 = isset($page['music320']) ? trim((string) $page['music320']) : '';
    $u128 = isset($page['music128']) ? trim((string) $page['music128']) : '';
    if ($u320 === '' && $u128 === '') {
        $kind_note = ($ctx['kind'] !== '' && $ctx['kind'] !== 'music') ? ' (نوع صفحه: ' . bm_source_kind_label($ctx['kind']) . ')' : '';
        return bm_media_result('error', 'nofile', 'در صفحه‌ی مبدأ لینک فایل (320/128) پیدا نشد؛ پست ساخته نشد' . $kind_note
            . ' — bot/source-test.php?url=… را روی همین لینک باز کنید');
    }

    // نام‌های انگلیسی: نام فایل «Artist - Song.mp3» → صفحه (JSON-LD / نامک خواننده) → نامک جستجو / نامک لینک
    $file      = bm_source_names_from_file($u320 !== '' ? $u320 : $u128);
    $artist_en = $file['artist_en'] !== '' ? $file['artist_en'] : (!empty($page['artist_en']) ? $page['artist_en'] : $ctx['artist_en']);
    $song_en   = $file['song_en'] !== '' ? $file['song_en'] : (!empty($page['song_en']) ? $page['song_en'] : '');
    if ($song_en === '') {
        $song_en = bm_media_slug_name($ctx['url'], bm_media_slugify($artist_en));
    }
    $artist_en = bm_clean_text($artist_en);
    $song_en   = bm_clean_text($song_en);
    $english   = ps_check_english($artist_en, $song_en);
    if ($english !== '') {
        return bm_media_result('error', 'names', 'نام انگلیسی خواننده/اثر از صفحه‌ی مبدأ به دست نیامد (' . $english . ')');
    }

    $isrc = function_exists('bm_song_identity_isrc') ? bm_song_identity_isrc($page['isrc'] ?? '') : '';
    $identity_song = function_exists('bm_song_identity_track_title')
        ? bm_song_identity_track_title($ctx['song'], $ctx['type_cfg']['key'])
        : $ctx['song'];
    $identity_song_en = function_exists('bm_song_identity_track_title')
        ? bm_song_identity_track_title($song_en, $ctx['type_cfg']['key'])
        : $song_en;
    $identity_keys = function_exists('bm_song_identity_keys')
        ? bm_song_identity_keys($ctx['artist'], $identity_song, $isrc, $artist_en, $identity_song_en)
        : [];
    if (!$identity_keys || !function_exists('bm_song_identity_lock_hold') || !bm_song_identity_lock_hold($identity_keys, 5)) {
        return bm_media_result('error', 'identity_busy', 'قفل هویت آهنگ در دسترس نیست یا منبع دیگری همین قطعه را ثبت می‌کند؛ چیزی ساخته نشد.');
    }
    $identity_exists = function_exists('bm_song_identity_find_post')
        ? bm_song_identity_find_post($identity_keys, $isrc)
        : 0;
    if ($identity_exists) {
        return bm_media_result('exists', 'song_identity', 'همین آهنگ قبلاً ثبت شده است (ID ' . (int) $identity_exists . ': ' . get_the_title($identity_exists) . ')', [
            'post_id' => (int) $identity_exists,
            'link'    => get_permalink($identity_exists),
            'title'   => get_the_title($identity_exists),
            'isrc'    => $isrc !== '',
        ]);
    }

    $dup = bm_media_duplicate($ctx['type_cfg'], $ctx['artist'], $ctx['song'], $artist_en, $song_en, $ctx['same_title']);
    if ($dup['exists']) {
        return bm_media_result('exists', 'title', 'پستی با همین عنوان هست (ID ' . $dup['exists'] . ': ' . get_the_title($dup['exists']) . ')', [
            'post_id' => (int) $dup['exists'],
            'link'    => get_permalink($dup['exists']),
            'title'   => $dup['title'],
        ]);
    }

    $fields = [
        'module'       => 'single',
        'type'         => $ctx['type_cfg']['key'],
        'artist'       => $ctx['artist'],
        'song'         => $dup['song'],
        'artist_en'    => $artist_en,
        'song_en'      => $dup['song_en'],
        'isrc'         => $isrc,
        'cover_url'    => isset($page['image']) ? (string) $page['image'] : '',
        'release_date' => !empty($page['date_jalali']) ? (string) $page['date_jalali'] : (isset($page['date']) ? (string) $page['date'] : ''),
        'post_status'  => 'publish',
        'music320_url' => $u320,
        'music128_url' => $u128,
        'music_text'   => isset($page['matnmusic']) ? (string) $page['matnmusic'] : '',
        'composer'     => isset($page['composer']) ? (string) $page['composer'] : '',
        'arranger'     => isset($page['regulator']) ? (string) $page['regulator'] : '',
        'lyricist'     => isset($page['songwriter']) ? (string) $page['songwriter'] : '',
        'mixmaster'    => isset($page['mix']) ? (string) $page['mix'] : '',
        'guitar'       => isset($page['guitar']) ? (string) $page['guitar'] : '',
        'publisher'    => isset($page['publisher']) ? (string) $page['publisher'] : '',
        'genre'        => isset($page['style']) ? (string) $page['style'] : '',
        'mood'         => isset($page['mood']) ? (string) $page['mood'] : '',
        'info'         => '',
    ];
    bm_media_set_post($fields);

    $report  = ps_run('single');
    $notes   = [];
    $notes[] = 'کیفیت‌ها: ' . implode('، ', array_filter([$u320 !== '' ? '320' : '', $u128 !== '' ? '128' : '']));
    if ($dup['note'] !== '') {
        $notes[] = $dup['note'];
    }
    return bm_media_finish($ctx, $report, $notes);
}

/* -------------------------------------------------------
 |  موزیک ویدیو
 * ------------------------------------------------------ */

function bm_media_video(array $ctx) {
    $page   = $ctx['page'];
    $videos = bm_source_video_links($ctx['body'], $ctx['base']);
    if (empty($videos)) {
        $kind_note = ($ctx['kind'] !== '' && $ctx['kind'] !== 'video') ? ' (نوع صفحه: ' . bm_source_kind_label($ctx['kind']) . ')' : '';
        return bm_media_result('error', 'nofile', 'در صفحه‌ی مبدأ لینک فایل ویدیو (1080/720/480) پیدا نشد؛ پست ساخته نشد' . $kind_note
            . ' — bot/source-test.php?url=… را روی همین لینک باز کنید');
    }

    // نام‌های انگلیسی: نام فایل ویدیو «Artist - Song 1080.mp4» → نامک جستجو / صفحه → نامک لینک
    $from_file   = bm_source_names_from_video(reset($videos));
    $artist_en   = $from_file['artist_en'] !== '' ? $from_file['artist_en'] : (!empty($page['artist_en']) ? $page['artist_en'] : $ctx['artist_en']);
    $artist_slug = bm_media_slugify($artist_en);
    $song_en     = $from_file['song_en'] !== '' ? $from_file['song_en'] : bm_media_slug_name($ctx['url'], $artist_slug);
    if ($song_en === '' && !empty($page['song_en'])) {
        $song_en = $page['song_en'];
    }
    $artist_en = bm_clean_text($artist_en);
    $song_en   = bm_clean_text($song_en);
    $english   = ps_check_english($artist_en, $song_en);
    if ($english !== '') {
        return bm_media_result('error', 'names', 'نام انگلیسی خواننده/اثر از صفحه‌ی مبدأ به دست نیامد (' . $english . ')');
    }

    $dup = bm_media_duplicate($ctx['type_cfg'], $ctx['artist'], $ctx['song'], $artist_en, $song_en, $ctx['same_title']);
    if ($dup['exists']) {
        return bm_media_result('exists', 'title', 'پستی با همین عنوان هست (ID ' . $dup['exists'] . ': ' . get_the_title($dup['exists']) . ')', [
            'post_id' => (int) $dup['exists'],
            'link'    => get_permalink($dup['exists']),
            'title'   => $dup['title'],
        ]);
    }

    $fields = [
        'module'       => 'video',
        'type'         => $ctx['type_cfg']['key'],
        'artist'       => $ctx['artist'],
        'song'         => $dup['song'],
        'artist_en'    => $artist_en,
        'song_en'      => $dup['song_en'],
        'cover_url'    => isset($page['image']) ? (string) $page['image'] : '',
        'release_date' => !empty($page['date_jalali']) ? (string) $page['date_jalali'] : (isset($page['date']) ? (string) $page['date'] : ''),
        'post_status'  => 'publish',
        'music_text'   => bm_source_lyrics($ctx['body'], $ctx['song']),
        'composer'     => isset($page['composer']) ? (string) $page['composer'] : '',
        'arranger'     => isset($page['regulator']) ? (string) $page['regulator'] : '',
        'lyricist'     => isset($page['songwriter']) ? (string) $page['songwriter'] : '',
        'mixmaster'    => isset($page['mix']) ? (string) $page['mix'] : '',
        'publisher'    => isset($page['publisher']) ? (string) $page['publisher'] : '',
        'info'         => '',
    ];
    foreach ($videos as $quality => $link) {
        $fields["video{$quality}_url"] = $link;
    }
    bm_media_set_post($fields);

    $report = ps_run('video');
    $notes  = [];
    $notes[] = 'کیفیت‌ها: ' . implode('، ', array_map(function ($q) {
        return $q . 'p';
    }, array_keys($videos)));
    if ($dup['note'] !== '') {
        $notes[] = $dup['note'];
    }
    return bm_media_finish($ctx, $report, $notes);
}

/* -------------------------------------------------------
 |  آلبوم
 * ------------------------------------------------------ */

function bm_media_album(array $ctx) {
    $page   = $ctx['page'];
    $listed = bm_source_album_tracks($ctx['html'], $ctx['base'], $ctx['url']);
    if (empty($listed)) {
        $kind_note = ($ctx['kind'] !== '' && $ctx['kind'] !== 'album') ? ' (نوع صفحه: ' . bm_source_kind_label($ctx['kind']) . ')' : '';
        return bm_media_result('error', 'tracks', 'بخش «ترک‌های آلبوم» یا لینک قطعه‌ها در صفحه‌ی آلبوم پیدا نشد؛ پست ساخته نشد' . $kind_note
            . ' — bot/source-test.php?url=… را روی همین لینک باز کنید');
    }

    $max         = max(1, (int) ps_cfg('album.max_tracks', 30));
    $artist_slug = bm_media_slugify($ctx['artist_en']);
    $tracks      = [];
    $missing     = [];
    $artist_en   = '';
    $album_en    = '';
    $over_max    = 0;
    foreach ($listed as $row) {
        if (count($tracks) >= $max) {
            $over_max++;
            continue;
        }
        $read = bm_source_read($row['url']); // صفحه‌ی قطعه: لینک‌های «کیفیت ۳۲۰ / ۱۲۸»
        $r    = is_array($read['result']) ? $read['result'] : [];
        $u320 = isset($r['music320']) ? trim((string) $r['music320']) : '';
        $u128 = isset($r['music128']) ? trim((string) $r['music128']) : '';
        $name = $row['song'] !== '' ? $row['song'] : (isset($r['song']) ? bm_clean_text($r['song']) : '');
        if ($u320 === '' && $u128 === '') {
            $missing[] = ($name !== '' ? $name : $row['url']) . (!empty($read['error']) ? ' (' . $read['error'] . ')' : '');
            continue;
        }
        $file  = bm_source_names_from_file($u320 !== '' ? $u320 : $u128);
        $named = bm_source_track_name_en($file['song_en']);
        $en    = $named['name'];
        if ($en === '' || !preg_match('/[A-Za-z]/', $en)) {
            $en = bm_media_slug_name($row['url'], $artist_slug !== '' ? $artist_slug : bm_media_slugify($file['artist_en']));
        }
        if ($artist_en === '' && $file['artist_en'] !== '') {
            $artist_en = $file['artist_en'];
        }
        if ($album_en === '') {
            $folder = bm_source_names_from_folder($u320 !== '' ? $u320 : $u128);
            if ($folder['album_en'] !== '') {
                $album_en = $folder['album_en'];
                if ($artist_en === '') {
                    $artist_en = $folder['artist_en'];
                }
            }
        }
        $tracks[] = [
            'fa'  => $name !== '' ? $name : $en,
            'en'  => $en,
            '320' => $u320,
            '128' => $u128,
            'url' => $row['url'],
            'no'  => (int) $named['no'],
        ];
    }
    if (empty($tracks)) {
        return bm_media_result('error', 'nofile', 'هیچ‌کدام از ' . count($listed) . ' قطعه‌ی آلبوم لینک فایل (320/128) نداشت؛ پست ساخته نشد'
            . (!empty($missing) ? ' — ' . implode('؛ ', array_slice($missing, 0, 5)) : ''));
    }
    // ترتیب قطعه‌ها: شماره‌ی داخل نام فایل («Artist - 04 - Track») اگر برای همه هست و تکراری نیست؛ وگرنه ترتیب صفحه
    $numbers = array_column($tracks, 'no');
    if (!in_array(0, $numbers, true) && count(array_unique($numbers)) === count($numbers)) {
        usort($tracks, function ($a, $b) {
            return $a['no'] - $b['no'];
        });
    }

    if ($artist_en === '') {
        $artist_en = !empty($page['artist_en']) ? $page['artist_en'] : $ctx['artist_en'];
    }
    if ($album_en === '') {
        $album_en = bm_media_slug_name($ctx['url'], bm_media_slugify($artist_en));
        if ($album_en === '' && !empty($page['song_en'])) {
            $album_en = $page['song_en'];
        }
    }
    $artist_en = bm_clean_text($artist_en);
    $album_en  = bm_clean_text($album_en);
    $english   = ps_check_english($artist_en, $album_en);
    if ($english !== '') {
        return bm_media_result('error', 'names', 'نام انگلیسی خواننده/آلبوم از صفحه‌ی مبدأ به دست نیامد (' . $english . ')');
    }

    $dup = bm_media_duplicate($ctx['type_cfg'], $ctx['artist'], $ctx['song'], $artist_en, $album_en, $ctx['same_title']);
    if ($dup['exists']) {
        return bm_media_result('exists', 'title', 'پستی با همین عنوان هست (ID ' . $dup['exists'] . ': ' . get_the_title($dup['exists']) . ')', [
            'post_id' => (int) $dup['exists'],
            'link'    => get_permalink($dup['exists']),
            'title'   => $dup['title'],
        ]);
    }

    $fields = [
        'module'       => 'album',
        'type'         => $ctx['type_cfg']['key'],
        'artist'       => $ctx['artist'],
        'song'         => $dup['song'],
        'artist_en'    => $artist_en,
        'song_en'      => $dup['song_en'],
        'cover_url'    => isset($page['image']) ? (string) $page['image'] : '',
        'release_date' => !empty($page['date_jalali']) ? (string) $page['date_jalali'] : (isset($page['date']) ? (string) $page['date'] : ''),
        'post_status'  => 'publish',
        'info'         => '',
        'track_fa'     => array_column($tracks, 'fa'),
        'track_en'     => array_column($tracks, 'en'),
        'track_320'    => array_column($tracks, '320'),
        'track_128'    => array_column($tracks, '128'),
        // make_zip داده نمی‌شود → تنظیم album.zip در postsaz/config.php
    ];
    bm_media_set_post($fields);

    $report = ps_run('album');
    if (!empty($report['post_id'])) {
        update_post_meta((int) $report['post_id'], '_bm_source_tracks', wp_json_encode(array_map(function ($t) {
            return ['no' => $t['no'], 'name' => $t['en'], 'url' => $t['url']];
        }, $tracks), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
    $notes   = [];
    $notes[] = count($tracks) . ' قطعه';
    if (!empty($missing)) {
        $notes[] = count($missing) . ' قطعه بدون لینک فایل حذف شد: ' . implode('، ', array_slice($missing, 0, 5)) . (count($missing) > 5 ? '…' : '');
    }
    if ($over_max) {
        $notes[] = $over_max . ' قطعه‌ی آخر به‌خاطر سقف ' . $max . ' قطعه (album.max_tracks) ثبت نشد';
    }
    if ($dup['note'] !== '') {
        $notes[] = $dup['note'];
    }
    return bm_media_finish($ctx, $report, $notes);
}

/* -------------------------------------------------------
 |  بعد از موتور پست‌ساز
 * ------------------------------------------------------ */

/**
 * گزارش پست‌ساز → نتیجه‌ی آرشیو
 *   پست ساخته شد: متای _bm_source_url (مثل ربات)، ترم‌های ژانر/حال‌وهوا/عوامل، متای genre/mood؛
 *   اگر فایل‌ها به هاست دانلود نرسید پست پیش‌نویس مانده (ps_finish) → warning مثل مسیر تک‌آهنگ
 */
function bm_media_finish(array $ctx, array $report, array $notes) {
    $post_id = !empty($report['post_id']) ? (int) $report['post_id'] : 0;
    if (!$post_id) {
        $message = !empty($report['errors']) ? implode('؛ ', array_map('strval', (array) $report['errors'])) : 'پست ساخته نشد';
        if (preg_match('/پستی با همین عنوان وجود دارد \(ID (\d+)/u', $message, $m)) {
            // بین بررسی ما و موتور، پستی با همین عنوان ساخته شده
            return bm_media_result('exists', 'title', 'پستی با همین عنوان هست (ID ' . $m[1] . ')', [
                'post_id' => (int) $m[1],
                'link'    => get_permalink((int) $m[1]),
                'title'   => get_the_title((int) $m[1]),
                'html'    => bm_media_report_html($report),
            ]);
        }
        return bm_media_result('error', 'engine', $message, ['html' => bm_media_report_html($report)]);
    }

    update_post_meta($post_id, '_bm_source_url', esc_url_raw($ctx['url']));
    update_post_meta($post_id, '_bm_source_key', bm_source_identity($ctx['url']));
    $page = $ctx['page'];
    foreach (['genre' => 'style', 'mood' => 'mood'] as $meta => $key) {
        if (!empty($page[$key])) {
            update_post_meta($post_id, $meta, bm_clean_text($page[$key]));
        }
    }
    if (function_exists('bm_apply_role_terms') && !empty($page)) {
        // ژانر/حال‌وهوا/عوامل → ترم‌های قالب (نام‌ها طبق config ربات؛ نامک انگلیسی از لینک‌های مبدأ) — مثل ربات
        $role_terms = bm_apply_role_terms($post_id, $page);
        if (!empty($role_terms)) {
            ps_row($report, 'ژانر/حال‌وهوا/عوامل', bm_role_terms_summary($role_terms));
        }
    }

    $status_row = bm_media_report_row($report, 'وضعیت');
    $files_row  = bm_media_report_row($report, 'انتقال فایل‌ها');
    $published  = $status_row && strpos((string) $status_row['value'], 'منتشر شد') === 0;
    $files_ok   = $files_row ? ($files_row['status'] === 'ok') : $report['ok'];

    $parts   = ['پست ' . $post_id . ' ساخته شد'];
    $warning = '';
    if (!$files_ok) {
        $parts[]  = 'ولی منتشر نشد (پیش‌نویس ماند)';
        $parts[]  = 'فایل‌ها به هاست دانلود منتقل نشدند' . ($files_row ? ' (' . preg_replace('/^ناموفق:\s*/u', '', (string) $files_row['value']) . ')' : '');
        $warning  = 'فایل‌ها به هاست دانلود منتقل نشدند — پست پیش‌نویس ماند؛ بعد از رفع مشکل از پیشخوان منتشر کنید یا همین پست را پاک کنید و دوباره بفرستید';
    } elseif (!$published) {
        $parts[] = $status_row ? (string) $status_row['value'] : 'پیش‌نویس ماند';
    } else {
        $parts[] = 'منتشر شد';
    }
    foreach ($notes as $note) {
        if ($note !== '') {
            $parts[] = $note;
        }
    }

    return bm_media_result('ok', 'created', implode('؛ ', $parts), [
        'post_id' => $post_id,
        'link'    => !empty($report['link']) ? (string) $report['link'] : get_permalink($post_id),
        'title'   => !empty($report['title']) ? (string) $report['title'] : get_the_title($post_id),
        'note'    => implode('؛ ', array_filter($notes)),
        'html'    => bm_media_report_html($report),
        'warning' => $warning,
    ]);
}
