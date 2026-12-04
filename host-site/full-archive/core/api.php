<?php
/**
 * فول آرشیو — واسط JSON (همه‌ی کارها از صفحه‌ی index.php با جاوااسکریپت صدا زده می‌شوند)
 *
 * نام عملیات در پارامتر «bmfa» می‌آید (?bmfa=stats) — نه «action»: روی بعضی هاست‌ها پارامتری به نام action خالی به PHP می‌رسد
 * (فایروال/قانون بازنویسی هاست). پارامترها از سه جا خوانده می‌شوند: بدنه‌ی JSON درخواست (روش صفحه: POST با Content-Type: application/json)،
 * بعد $_POST / $_GET، بعد خودِ رشته‌ی پرس‌وجو؛ نام عملیات از هدر X-BMFA-Action هم پذیرفته می‌شود. «action» هنوز به عنوان نام قدیمی قبول است.
 * index.php هم هر درخواستی که bmfa داشته باشد را به همین فایل می‌سپارد (full-archive/index.php?bmfa=stats) — صفحه از همین مسیر استفاده می‌کند.
 *
 * عملیات (GET یا POST):
 *   stats                      آمار فهرست محلی + وضعیت نقشه‌ها
 *   plan     [force=1]         (POST) فهرست فایل‌های نقشه‌ی سایت مبدأ که باید خوانده شوند (فقط تازه/تغییرکرده؛ force = همه)
 *   step     url,lastmod,group (POST) خواندن یک فایل نقشه و ثبت ردیف‌هایش
 *   finish                     (POST) بعد از آخرین step: تطبیق دوباره‌ی هنرمندان و شمارش
 *   list     kind,status,artist,q,page,per,sort,id    فهرست صفحه‌بندی‌شده
 *   ids      همان فیلترها (+limit)                    شناسه‌های قابل ارسال فیلتر جاری (برای ارسال دسته‌ای)
 *   artists  q                 جست‌وجوی هنرمند
 *   enrich   slug              (POST) خواندن پنج فهرست هنرمند در سایت مبدأ → نام فارسی و نوع قطعی ردیف‌های او
 *   probe    id                (POST) خواندن صفحه‌ی یک آیتم → نوع واقعی، نام فارسی، کاور (بدون ارسال)
 *   send     id,same_title     (POST) ارسال یک آیتم (تک‌آهنگ → ربات، بقیه → پست‌ساز)؛ نتیجه روی ردیف می‌نشیند
 *   reset    confirm=1         (POST) پاک کردن فهرست محلی
 *   diag                       عیب‌یابی اتصال سرور به سایت مبدأ (نسخه‌ها، جدول‌ها، نتیجه‌ی خواندن نقشه با همه‌ی راه‌ها، یک صفحه‌ی HTML برای مقایسه)
 *
 * خروجی همیشه JSON با کد 200 (وضعیت در خود پاسخ: ok / error …)؛ همان ورود پنل ربات (HTTP Basic)
 */

// شماره‌ی نسخه‌ی این فایل (index.php آن را از متن فایل می‌خواند؛ باید با bmfa_version() در fullarchive.php یکی باشد)
define('BMFA_API_VERSION', 3);

$bm_root    = dirname(__DIR__, 2);
$bm_docroot = rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), '/\\');
$bm_bot_dir = is_file($bm_root . '/bot/auth.php') ? $bm_root . '/bot' : $bm_docroot . '/bot';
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

/** بدنه‌ی JSON درخواست (روش صفحه) — [] اگر JSON نبود */
function bmfa_body() {
    static $body = null;
    if ($body === null) {
        $body = [];
        $type = (string) ($_SERVER['CONTENT_TYPE'] ?? ($_SERVER['HTTP_CONTENT_TYPE'] ?? ''));
        if (stripos($type, 'application/json') !== false) {
            $decoded = json_decode((string) @file_get_contents('php://input'), true);
            if (is_array($decoded)) {
                $body = $decoded;
            }
        }
    }
    return $body;
}

/** یک مقدار اسکالر → رشته (bool هم '1'/'' می‌شود) */
function bmfa_scalar($value, $default) {
    if (is_array($value) || is_object($value) || $value === null) {
        return $default;
    }
    return is_bool($value) ? ($value ? '1' : '') : (string) $value;
}

function bmfa_in($key, $default = '') {
    static $raw = null;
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
    // پشتیبان: اگر هاست/افزونه‌ای $_GET یا $_POST را خالی کرده باشد، خودِ رشته‌ی پرس‌وجو و بدنه‌ی فرم خوانده می‌شود
    if ($raw === null) {
        $raw = [];
        parse_str((string) ($_SERVER['QUERY_STRING'] ?? ''), $raw);
        if (empty($body)) {
            $form = (string) @file_get_contents('php://input');
            if ($form !== '' && strpos((string) ($_SERVER['CONTENT_TYPE'] ?? 'application/x-www-form-urlencoded'), 'application/x-www-form-urlencoded') !== false) {
                $from_form = [];
                parse_str($form, $from_form);
                $raw = $from_form + $raw;
            }
        }
    }
    if (isset($raw[$key]) && !is_array($raw[$key])) {
        return (string) $raw[$key];
    }
    return $default;
}

/** نام عملیات: bmfa (بدنه‌ی JSON / POST / GET) → action (نام قدیمی) → هدر X-BMFA-Action → پیش‌فرض stats */
function bmfa_action() {
    foreach (['bmfa', 'action'] as $key) {
        $value = strtolower(trim(bmfa_in($key, '')));
        if ($value !== '') {
            return $value;
        }
    }
    $header = strtolower(trim((string) ($_SERVER['HTTP_X_BMFA_ACTION'] ?? '')));
    return $header !== '' ? $header : 'stats';
}

$action  = preg_replace('/[^a-z_]/', '', bmfa_action());
$is_post = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
$writes  = ['plan', 'step', 'finish', 'enrich', 'probe', 'send', 'reset'];
if (in_array($action, $writes, true) && !$is_post) {
    bmfa_fail('method', 'این عملیات فقط با POST انجام می‌شود.');
}

/* ---- وردپرس + کتابخانه‌ها (همان ترتیب archive/core/script.php) ---- */
$bm_wp_load = is_file($bm_root . '/wp-load.php') ? $bm_root . '/wp-load.php' : $bm_docroot . '/wp-load.php';
$bm_postsaz = is_dir($bm_root . '/postsaz') ? $bm_root . '/postsaz' : $bm_docroot . '/postsaz';
if (!is_file($bm_wp_load)) {
    bmfa_fail('setup', 'wp-load.php پیدا نشد؛ پوشه‌ی full-archive باید کنار wp-load.php سایت باشد.');
}
$bm_has_postsaz = is_file($bm_postsaz . '/engine.php') && is_file($bm_postsaz . '/config.php') && is_file($bm_bot_dir . '/media.php');

ob_start(); // خروجی ناخواسته‌ی وردپرس/افزونه‌ها نباید JSON را خراب کند
if ($bm_has_postsaz) {
    require_once $bm_postsaz . '/config.php';
}
require_once $bm_wp_load;
if ($bm_has_postsaz) {
    require_once $bm_postsaz . '/engine.php'; // + bot/script.php در حالت «فقط توابع» (source.php، terms.php، …)
    require_once $bm_bot_dir . '/media.php';
} else {
    require_once $bm_bot_dir . '/source.php';
}
require_once $bm_bot_dir . '/send.php';
require_once __DIR__ . '/fullarchive.php';

if (!bmfa_install() && $action !== 'diag') {
    bmfa_fail('db', 'جدول‌های فول آرشیو ساخته نشد (دسترسی CREATE TABLE کاربر دیتابیس را بررسی کنید).' . (!empty($wpdb->last_error) ? ' خطای دیتابیس: ' . $wpdb->last_error : ''));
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

switch ($action) {
    case 'stats':
        bmfa_json(['status' => 'ok', 'stats' => bmfa_stats(), 'kinds' => bmfa_kinds(), 'index_url' => bmfa_index_url(), 'postsaz' => $bm_has_postsaz, 'version' => BMFA_API_VERSION, 'lib' => function_exists('bmfa_version') ? bmfa_version() : 1]);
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

    case 'reset':
        if (bmfa_in('confirm', '0') !== '1') {
            bmfa_fail('input', 'برای پاک کردن فهرست، confirm=1 لازم است.');
        }
        bmfa_reset();
        bmfa_install();
        bmfa_json(['status' => 'ok', 'stats' => bmfa_stats()]);
        // no break

    case 'diag':
        $diag = bmfa_diag();
        bmfa_json(['status' => 'ok', 'ok' => $diag['ok'], 'lines' => $diag['lines']]);
        // no break

    default:
        bmfa_fail('input', 'عملیات ناشناخته: «' . $action . '» — اگر این دکمه در صفحه هست ولی سرور آن را نمی‌شناسد، فایل full-archive/core/api.php روی هاست قدیمی است؛ نسخه‌ی جدید را در پوشه‌ی core آپلود کنید.');
}
