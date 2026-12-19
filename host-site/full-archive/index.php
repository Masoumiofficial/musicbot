<?php
/**
 * فول آرشیو — همه‌ی پست‌های سایت مبدأ (بیاتوموزیک) در یک فهرست محلی، با امکان ارسال تکی/دسته‌ای هر پست به سایت
 * (بخش جدا از archive/ — هیچ فایلی با آن مشترک نیست؛ فقط کتابخانه‌های پوشه‌ی bot و موتور پست‌ساز را به کار می‌گیرد)
 *
 * منبع فهرست: نقشه‌ی سایت مبدأ (sitemap.xml → post-sitemap*.xml برای پست‌ها و artists-sitemap*.xml برای هنرمندان)
 * همه‌ی کارها (ساخت/به‌روزرسانی فهرست، فیلتر، جست‌وجو، ارسال) با جاوااسکریپت و از طریق core/api.php انجام می‌شود.
 */

/*
 * درخواست‌های API از همین آدرس یک‌راست به core/api.php سپرده می‌شوند: index.php?bmfa=stats، کلید بی‌مقدار (index.php?bmfa_stats یا index.php?stats)،
 * index.php/stats، POST با بدنه‌ی JSON یا هدر X-BMFA-Action. صفحه از همین مسیر استفاده می‌کند: روی بعضی هاست‌ها درخواست مستقیم به
 * core/api.php با پارامتر «action» خالی به PHP می‌رسید؛ چند راه هم‌زمان فرستاده می‌شود تا یکی حتماً برسد (core/api.php خودش انتخاب می‌کند).
 */
$bmfa_qs = (string) ($_SERVER['QUERY_STRING'] ?? '');
if (strpos((string) ($_SERVER['REQUEST_URI'] ?? ''), '?') !== false) {
    $bmfa_qs .= '&' . substr((string) $_SERVER['REQUEST_URI'], strpos((string) $_SERVER['REQUEST_URI'], '?') + 1);
}
if (isset($_GET['bmfa']) || isset($_POST['bmfa']) || strpos($bmfa_qs, 'bmfa') !== false
    || isset($_GET['stats']) || isset($_GET['diag']) || isset($_GET['env'])
    || !empty($_SERVER['HTTP_X_BMFA_ACTION']) || !empty($_SERVER['REDIRECT_HTTP_X_BMFA_ACTION'])
    || trim((string) ($_SERVER['PATH_INFO'] ?? ''), '/') !== ''
    || stripos((string) ($_SERVER['CONTENT_TYPE'] ?? ($_SERVER['HTTP_CONTENT_TYPE'] ?? '')), 'application/json') !== false) {
    define('BMFA_VIA_INDEX', true);
    require __DIR__ . '/core/api.php';
    exit;
}

$bm_root    = __DIR__ . '/..';
$bm_docroot = rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), '/\\');
$bm_bot_dir = is_file(dirname(__DIR__) . '/bot/auth.php') ? dirname(__DIR__) . '/bot' : $bm_docroot . '/bot';
if (!is_file($bm_bot_dir . '/auth.php')) {
    http_response_code(500);
    exit('auth.php not found: the full-archive folder must be deployed next to the bot folder.');
}
require_once $bm_bot_dir . '/config.php';
require_once $bm_bot_dir . '/auth.php';
bm_require_auth();

$bm_wp_load = is_file(dirname(__DIR__) . '/wp-load.php') ? dirname(__DIR__) . '/wp-load.php' : $bm_docroot . '/wp-load.php';
if (!is_file($bm_wp_load)) {
    http_response_code(500);
    exit('wp-load.php not found: the full-archive folder must be deployed next to wp-load.php.');
}
require_once $bm_wp_load;
require_once __DIR__ . '/core/fullarchive.php';

/* ---- هم‌نسخه بودن فایل‌های پوشه‌ی core (وقتی فقط بعضی فایل‌ها روی هاست جایگزین شده باشند) ---- */
$bmfa_expect     = 9; // باید با نسخه‌های core/fullarchive.php، core/jobs.php، core/api.php و assets/app.js یکی باشد
$bmfa_asset_version = $bmfa_expect . '.1'; // نسخه‌ی cache برای رابط صف و دارایی‌های سازگار
$bmfa_lib_ver    = function_exists('bmfa_version') ? (int) bmfa_version() : 1;
$bmfa_api_file   = __DIR__ . '/core/api.php';
$bmfa_api_src    = is_file($bmfa_api_file) ? (string) @file_get_contents($bmfa_api_file) : '';
if (!is_file($bmfa_api_file)) {
    $bmfa_api_ver = 0; // فایل اصلاً نیست
} elseif ($bmfa_api_src === '') {
    $bmfa_api_ver = $bmfa_expect; // خواندنی نبود (دسترسی)؛ حدس نمی‌زنیم — جاوااسکریپت از پاسخ خودِ api.php می‌فهمد
} else {
    $bmfa_api_ver = preg_match('/BMFA_API_VERSION\'\s*,\s*(\d+)/', $bmfa_api_src, $bmfa_m) ? (int) $bmfa_m[1] : 1;
}
$bmfa_jobs_file = __DIR__ . '/core/jobs.php';
$bmfa_jobs_src = is_file($bmfa_jobs_file) ? (string) @file_get_contents($bmfa_jobs_file) : '';
$bmfa_jobs_ver = $bmfa_jobs_src === ''
    ? 0
    : (preg_match('/function bmfa_jobs_version\(\)\s*\{\s*return\s+(\d+)/', $bmfa_jobs_src, $bmfa_jm) ? (int) $bmfa_jm[1] : 1);
$bmfa_app_file = __DIR__ . '/assets/app.js';
$bmfa_app_src = is_file($bmfa_app_file) ? (string) @file_get_contents($bmfa_app_file) : '';
$bmfa_app_ver = $bmfa_app_src === ''
    ? 0
    : (preg_match('/BMFA_APP_VERSION\s+(\d+)/', $bmfa_app_src, $bmfa_am) ? (int) $bmfa_am[1] : 1);
$bmfa_core_stale = [];
if ($bmfa_lib_ver < $bmfa_expect) {
    $bmfa_core_stale[] = 'core/fullarchive.php (نسخه ' . $bmfa_lib_ver . ')';
}
if ($bmfa_api_ver < $bmfa_expect) {
    $bmfa_core_stale[] = $bmfa_api_ver === 0 ? 'core/api.php (پیدا نشد!)' : 'core/api.php (نسخه ' . $bmfa_api_ver . ')';
}
if ($bmfa_jobs_ver < $bmfa_expect) {
    $bmfa_core_stale[] = $bmfa_jobs_ver === 0 ? 'core/jobs.php (پیدا نشد!)' : 'core/jobs.php (نسخه ' . $bmfa_jobs_ver . ')';
}
if ($bmfa_app_ver < $bmfa_expect) {
    $bmfa_core_stale[] = $bmfa_app_ver === 0 ? 'assets/app.js (پیدا نشد!)' : 'assets/app.js (نسخه ' . $bmfa_app_ver . ')';
}

$bmfa_postsaz = false;
$bmfa_postsaz_dirs = [dirname(__DIR__) . '/postsaz'];
if ($bm_docroot !== '') {
    $bmfa_postsaz_dirs[] = $bm_docroot . '/postsaz';
}
foreach (array_unique($bmfa_postsaz_dirs) as $bmfa_postsaz_dir) {
    if (is_file($bmfa_postsaz_dir . '/engine.php') && is_file($bmfa_postsaz_dir . '/config.php') && is_file($bm_bot_dir . '/media.php')) {
        $bmfa_postsaz = true;
        break;
    }
}
$bmfa_mu_worker_file = (defined('WPMU_PLUGIN_DIR') ? WPMU_PLUGIN_DIR : dirname(__DIR__) . '/wp-content/mu-plugins') . '/bmfa-fullarchive-worker.php';
$bmfa_mu_worker_ready = is_file($bmfa_mu_worker_file);
$bmfa_ready   = bmfa_install();
$bmfa_stats   = $bmfa_ready ? bmfa_stats() : null;
$bmfa_kinds   = bmfa_kinds();
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#0b1324">
<title>فول آرشیو — همه‌ی آثار سایت مبدأ</title>
<link href="assets/style.css?v=<?php echo esc_attr($bmfa_asset_version); ?>" rel="stylesheet" type="text/css">
<script src="assets/jquery.js"></script>
<script>
window.bmfaConfig = <?php echo wp_json_encode([
    'postsaz'  => $bmfa_postsaz,
    'ready'    => $bmfa_ready,
    // آدرس مطلق (نه نسبی) تا با/بی اسلش پایانی و پشت هر وب‌سرور درست باشد؛ API اصلی همین index.php است (?bmfa=…) و core/api.php پشتیبان
    'apiUrl'   => rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/full-archive/index.php'))), '/') . '/core/api.php',
    'pageUrl'  => str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/full-archive/index.php')),
    'version'  => $bmfa_expect,
    'coreStale' => $bmfa_core_stale,
    'indexUrl' => bmfa_index_url(),
    'kinds'    => $bmfa_kinds,
    'stats'    => $bmfa_stats,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>;
</script>
</head>
<body>

<header class="app-header">
    <div class="header-inner">
        <a class="brand" href="./" aria-label="فول آرشیو">
            <span class="brand-mark">▦</span>
            <span>
                <strong>فول آرشیو</strong>
                <small>همه‌ی پست‌های سایت مبدأ</small>
            </span>
        </a>
        <nav class="top-nav">
            <a class="active" href="./">فول آرشیو</a>
            <a href="../archive/">آرشیو هنرمندان</a>
            <a href="../postsaz/" target="_blank" rel="noopener">پست‌ساز</a>
        </nav>
    </div>
</header>

<main class="app-shell">

    <section class="hero">
        <div class="hero-content">
            <span class="eyebrow">FULL ARCHIVE</span>
            <h1>فول آرشیو — همه‌ی آثار سایت مبدأ</h1>
            <p>فهرست کامل پست‌های سایت مبدأ (تک‌آهنگ، موزیک ویدیو، آلبوم، پادکست، ریمیکس، مداحی/نوحه) از نقشه‌ی سایت آن خوانده و این‌جا نگه داشته می‌شود؛
               آرشیو مداحیِ <b>religious</b> هم صفحه‌به‌صفحه از خودِ دسته کامل می‌شود. خواندن آرشیو فقط ردیف‌های محلی را می‌سازد/به‌روز می‌کند و هیچ پستی را منتشر نمی‌کند.</p>
            <div class="hero-actions">
                <button type="button" class="hero-btn primary" id="syncBtn"><i>⟳</i> به‌روزرسانی فهرست</button>
                <button type="button" class="hero-btn" id="rebuildBtn" title="همه‌ی فایل‌های نقشه دوباره خوانده می‌شوند (وضعیت ارسال‌ها حفظ می‌شود)"><i>⚙</i> خواندن کامل از نو</button>
                <button type="button" class="hero-btn ghost" id="madahiSyncBtn" title="صفحه‌های /genre/religious/page/n را می‌خواند و ردیف‌ها را با نوع مداحی به فهرست محلی می‌افزاید؛ هیچ پستی ارسال یا منتشر نمی‌شود"><i>☾</i> خواندن آرشیو مداحی</button>
                <button type="button" class="hero-btn ghost" id="diagBtn" title="اگر نقشه خوانده نمی‌شود: بررسی اتصال سرور به سایت مبدأ با گزارش دقیق"><i>⌕</i> عیب‌یابی اتصال</button>
                <span class="hero-note" id="syncNote"></span>
            </div>
        </div>
        <div class="hero-decoration"><span>▦</span><span>♫</span><span>▶</span></div>
    </section>

    <?php if (!empty($bmfa_core_stale)) : ?>
    <div class="info-card danger-card">
        <span class="info-dot red"></span>
        <div>
            <strong>فایل‌های فول آرشیو روی هاست هم‌نسخه نیستند: <?php echo esc_html(implode(' و ', $bmfa_core_stale)); ?> — نسخه‌ی لازم: <?php echo (int) $bmfa_expect; ?></strong>
            <small>نسخه‌های صفحه و فایل‌های Full Archive با هم تطبیق ندارند؛ فایل‌های قدیمی را در مسیر دقیق خود (core/ یا assets/) جایگزین کنید. تا آپلود کامل، به‌روزرسانی فهرست، عیب‌یابی اتصال یا صف پایدار ممکن است درست کار نکنند؛ سپس صفحه را با Ctrl+F5 باز کنید.</small>
        </div>
    </div>
    <?php endif; ?>
    <?php if (!$bmfa_ready) : ?>
    <div class="info-card danger-card">
        <span class="info-dot red"></span>
        <div><strong>جدول‌های فول آرشیو ساخته نشد</strong><small>کاربر دیتابیس باید دسترسی CREATE TABLE داشته باشد.</small></div>
    </div>
    <?php endif; ?>
    <?php if (!$bmfa_postsaz) : ?>
    <div class="info-card warn-card">
        <span class="info-dot amber"></span>
        <div><strong>موتور پست‌ساز پیدا نشد</strong><small>پوشه‌ی کامل postsaz (config.php و engine.php) یا bot/media.php پیدا نشد؛ فقط تک‌آهنگ‌ها (مسیر ربات) ارسال می‌شوند و موزیک ویدیو / آلبوم / پادکست / ریمیکس / مداحی با خطای «setup» رد می‌شوند.</small></div>
    </div>
    <?php endif; ?>
    <?php if (!$bmfa_mu_worker_ready) : ?>
    <div class="info-card warn-card">
        <span class="info-dot amber"></span>
        <div><strong>بازیابی خودکار صف فعال نیست</strong><small>worker غیرمسدودکننده صف را مستقل از مرورگر اجرا می‌کند؛ برای بازیابی WP-Cron پس از قطع worker، فایل <b>bmfa-fullarchive-worker.php</b> را در <b>wp-content/mu-plugins/</b> قرار دهید و WP-Cron یا cron سرور را فعال نگه دارید. برای اجرای خودکار تک‌آهنگ‌ها از WP-Cron، مقدار <b>BM_AUTH_PASS</b> را در <b>wp-config.php</b> تعریف کنید؛ در غیر این صورت با ورود معتبر دوباره صفحه‌ی فول آرشیو را باز کنید تا صف ادامه یابد.</small></div>
    </div>
    <?php endif; ?>

    <section class="sync-card" id="syncCard" hidden>
        <div class="sync-head">
            <div>
                <span class="panel-kicker">SYNC</span>
                <h2 id="syncTitle">در حال خواندن نقشه‌ی سایت مبدأ</h2>
            </div>
            <button type="button" class="sync-stop" id="syncStop">توقف بعد از فایل جاری</button>
        </div>
        <div class="sync-progress"><div class="sync-progress-bar" id="syncBar"></div></div>
        <div class="sync-meta">
            <span><b id="syncDone">0</b> از <b id="syncTotal">0</b> فایل</span>
            <span><b id="syncRows">0</b> آدرس خوانده شد</span>
            <span><b id="syncNew">0</b> ردیف تازه</span>
            <span id="syncCurrent" class="sync-current">آماده‌سازی...</span>
        </div>
        <ol class="sync-errors" id="syncErrors" hidden></ol>
    </section>

    <section class="dashboard-grid">
        <div class="stat-card">
            <span class="stat-icon">▦</span>
            <div><small>کل پست‌های مبدأ</small><strong id="statTotal">0</strong></div>
        </div>
        <div class="stat-card">
            <span class="stat-icon">☺</span>
            <div><small>هنرمندان</small><strong id="statArtists">0</strong></div>
        </div>
        <div class="stat-card accent">
            <span class="stat-icon">✓</span>
            <div><small>ثبت‌شده در سایت</small><strong id="statPosted">0</strong></div>
        </div>
        <div class="stat-card">
            <span class="stat-icon">◌</span>
            <div><small>هنوز ارسال‌نشده</small><strong id="statPending">0</strong></div>
        </div>
        <div class="stat-card danger">
            <span class="stat-icon">!</span>
            <div><small>خطا</small><strong id="statFailed">0</strong></div>
        </div>
    </section>
    <div class="kind-chips" id="kindChips"></div>

    <section class="queue-card" id="queueCard">
        <div class="queue-head">
            <div>
                <span class="panel-kicker">BACKGROUND QUEUE</span>
                <h2>پردازش‌های پس‌زمینه</h2>
                <p>صف‌ها روی سرور ذخیره می‌شوند؛ بستن تب یا قطع اینترنت ارسال را متوقف نمی‌کند. فهرست آهنگ‌های منتظر را ببینید، صف را امن متوقف/ادامه دهید و در صورت نیاز آهنگ مشخصی را از صف کنار بگذارید. پس از پایان توقف امن می‌توانید صف تازه بسازید؛ صف قبلی حفظ می‌شود و بعداً قابل ادامه است، اما هم‌زمان فقط یک صف اجرا می‌شود.</p>
            </div>
            <button type="button" class="queue-refresh" id="refreshJobs">⟳ تازه‌سازی صف‌ها</button>
        </div>
        <div class="job-list" id="jobList"><div class="job-empty">در حال خواندن صف‌ها...</div></div>
    </section>

    <section class="filter-card">
        <div class="filter-row">
            <div class="input-wrap grow">
                <input type="text" id="fQ" placeholder="جست‌وجو در نام اثر / خواننده / نامک (مثلاً chavoshi یا محسن چاوشی)" autocomplete="off">
                <button type="button" class="clear-input" data-for="fQ" aria-label="پاک کردن">×</button>
            </div>
            <div class="input-wrap artist-wrap">
                <input type="text" id="fArtist" placeholder="هنرمند (نامک انگلیسی)" autocomplete="off">
                <button type="button" class="clear-input" data-for="fArtist" aria-label="پاک کردن">×</button>
                <div class="artist-suggest" id="artistSuggest" hidden></div>
            </div>
            <select id="fKind" class="select">
                <option value="all">همه‌ی نوع‌ها</option>
                <option value="music">تک‌آهنگ</option>
                <option value="video">موزیک ویدیو</option>
                <option value="album">آلبوم</option>
                <option value="podcast">پادکست</option>
                <option value="remix">ریمیکس</option>
                <option value="madahi">مداحی / نوحه</option>
                <option value="other">قطعه‌ی آلبوم / پلی‌لیست</option>
            </select>
            <select id="fStatus" class="select">
                <option value="all">همه‌ی وضعیت‌ها</option>
                <option value="new">ارسال‌نشده</option>
                <option value="posted">ثبت‌شده (جدید + قدیمی)</option>
                <option value="ok">ثبت‌شده از همین‌جا</option>
                <option value="exists">قبلاً در سایت بوده</option>
                <option value="failed">خطا</option>
                <option value="skipped">رد شده</option>
            </select>
            <select id="fSort" class="select">
                <option value="newest">جدیدترین اول</option>
                <option value="oldest">قدیمی‌ترین اول</option>
                <option value="updated">آخرین تغییر مبدأ</option>
                <option value="sent">آخرین ارسال</option>
            </select>
            <select id="fPer" class="select small">
                <option value="50">۵۰</option>
                <option value="100">۱۰۰</option>
                <option value="200">۲۰۰</option>
            </select>
            <button type="button" class="apply-btn" id="applyBtn"><span>نمایش</span><i class="icon-search"></i></button>
        </div>
        <div class="artist-chip" id="artistChip" hidden>
            <img id="chipImage" alt="" hidden>
            <div class="chip-text">
                <strong id="chipName"></strong>
                <small id="chipMeta"></small>
            </div>
            <button type="button" class="chip-btn" id="enrichBtn" title="پنج فهرست این هنرمند (آهنگ، ویدیو، آلبوم، پادکست، ریمیکس) از سایت مبدأ خوانده می‌شود تا نام فارسی و نوع دقیق هر اثر معلوم شود">⤓ خواندن فهرست‌های هنرمند از مبدأ</button>
            <a class="chip-btn ghost" id="chipArchive" href="#" target="_blank" rel="noopener">آرشیو هنرمندان ↗</a>
            <button type="button" class="chip-btn ghost" id="chipClear">× حذف فیلتر</button>
        </div>
    </section>

    <section class="result-panel">
        <div class="panel-head">
            <div>
                <span class="panel-kicker">RESULT</span>
                <h2>نتیجه عملیات</h2>
            </div>
            <span class="panel-badge">Live</span>
        </div>
        <div class="result-block" id="resultBlock">
            <div class="empty-result">
                <span>⌁</span>
                <strong>هنوز عملیاتی انجام نشده است</strong>
                <small>پس از ارسال هر مطلب، نتیجه اینجا نمایش داده می‌شود.</small>
            </div>
        </div>
    </section>

    <section class="list-card">
        <div class="panel-head list-head">
            <div class="list-head-title">
                <div>
                    <span class="panel-kicker">ARCHIVE</span>
                    <h2>فهرست پست‌ها <small id="listSummary"></small></h2>
                </div>
                <span class="count-badge"><b id="listTotal">0</b> مورد</span>
            </div>
            <div class="list-actions">
                <label class="select-all"><input type="checkbox" id="selectAll"> انتخاب همه‌ی این صفحه</label>
                <button type="button" class="send-all-posts secondary" id="sendSelected" disabled><span class="send-all-icon">☑</span><span>ارسال انتخاب‌شده‌ها</span></button>
                <button type="button" class="send-all-posts secondary" id="sendFailed" hidden><span class="send-all-icon">↻</span><span>ارسال دوباره‌ی ناموفق‌ها</span></button>
                <div class="send-filtered">
                    <label class="bulk-limit-label" for="bulkLimit">تعداد در صف:</label>
                    <input id="bulkLimit" class="select small bulk-limit-input" type="number" min="1" max="2000" step="1" value="100" inputmode="numeric" title="تعداد قابل تنظیم برای این صف؛ از ۱ تا ۲۰۰۰ آهنگ">
                    <button type="button" class="send-all-posts" id="sendFiltered"><span class="send-all-icon">⇧</span><span>ارسال همه‌ی ارسال‌نشده‌های این فیلتر</span></button>
                </div>
            </div>
        </div>
        <div class="post-list" id="postList">
            <div class="no-results"><span>▦</span><strong>در حال بارگذاری فهرست…</strong><small></small></div>
        </div>
        <div class="pager" id="pager"></div>
    </section>

</main>

<footer class="app-footer">
    <div>ساخته شده با <i class="icon-heart"></i> توسط اتحاد وردپرس <a href="https://etehadwp.com/" target="_blank" rel="noopener" dir="ltr">https://etehadwp.com/</a></div>
    <span>Full Archive Manager</span>
</footer>

<div class="loader" id="loader" aria-live="polite">
    <div class="loader-card">
        <div class="loader-ring"></div>
        <strong id="loaderTitle">در حال ارسال</strong>
        <span id="loaderText">لطفاً تا پایان عملیات صفحه را نبندید...</span>
    </div>
</div>

<div class="bulk-modal" id="bulkModal" aria-hidden="true">
    <div class="bulk-modal-backdrop"></div>
    <div class="bulk-modal-card" role="dialog" aria-modal="true" aria-labelledby="bulkTitle">
        <button type="button" class="bulk-modal-close" id="bulkClose" aria-label="بستن">×</button>
        <div class="bulk-modal-icon">⇧</div>
        <div class="bulk-modal-kicker">BULK SEND</div>
        <h3 id="bulkTitle">در حال ارسال مطالب</h3>
        <p id="bulkStatus">صف روی سرور ذخیره می‌شود؛ بستن پنجره یا قطع اینترنت پردازش را متوقف نمی‌کند.</p>
        <div class="bulk-progress"><div class="bulk-progress-bar" id="bulkBar"></div></div>
        <div class="bulk-progress-meta">
            <strong id="bulkPercent">0%</strong>
            <span><b id="bulkCurrent">0</b> از <b id="bulkTotal">0</b> مطلب</span>
        </div>
        <div class="bulk-current" id="bulkCurrentPost"><span class="bulk-current-dot"></span><span>آماده‌سازی...</span></div>
        <div class="bulk-result">
            <span class="ok"><b id="bulkOk">0</b> ثبت شد</span>
            <span class="exists"><b id="bulkExists">0</b> تکراری</span>
            <span class="skip"><b id="bulkSkipped">0</b> رد شد</span>
            <span class="error"><b id="bulkFail">0</b> خطا</span>
            <span class="warn"><b id="bulkWarn">0</b> هشدار</span>
        </div>
        <div class="bulk-failed" id="bulkFailed" hidden>
            <strong>ثبت‌نشده‌ها و دلیل:</strong>
            <ol id="bulkFailedList"></ol>
        </div>
        <button type="button" class="bulk-stop" id="bulkStop">توقف بعد از مطلب جاری</button>
        <div class="bulk-buttons">
            <button type="button" class="bulk-finish" id="bulkResume" hidden>ادامه‌ی صف</button>
            <button type="button" class="bulk-finish" id="bulkFinish" hidden>بستن</button>
        </div>
    </div>
</div>

<script src="assets/app.js?v=<?php echo esc_attr($bmfa_asset_version); ?>"></script>
</body>
</html>
