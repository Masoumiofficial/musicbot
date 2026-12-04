<?php
// ورود با یوزر/رمز پنل ربات (config.php و auth.php در پوشه bot کنار پوشه archive)
$bm_bot_dir = is_file(dirname(__DIR__) . '/bot/auth.php')
    ? dirname(__DIR__) . '/bot'
    : rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), '/\\') . '/bot';
if (!is_file($bm_bot_dir . '/auth.php')) {
    http_response_code(500);
    exit('auth.php not found: the archive folder must be deployed next to the bot folder.');
}
require_once $bm_bot_dir . '/config.php';
require_once $bm_bot_dir . '/auth.php';
require_once __DIR__ . '/core/archive.php';
bm_require_auth();

// وردپرس (برای $wpdb و توابع کمکی) — پوشه‌ی archive کنار wp-load.php است
$bm_wp_load = is_file(dirname(__DIR__) . '/wp-load.php')
    ? dirname(__DIR__) . '/wp-load.php'
    : rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), '/\\') . '/wp-load.php';
require_once $bm_wp_load;
require_once $bm_bot_dir . '/source.php'; // خواندن صفحه‌ی هنرمند سایت مبدأ (ساختار جدید بیاتوموزیک)
// الگوی عنوان موزیک ویدیو / آلبوم / پادکست / ریمیکس از تنظیمات پست‌ساز (postsaz/config.php) — برای تشخیص «ثبت شده / هم‌نام» در آن تب‌ها
if (is_file(dirname(__DIR__) . '/postsaz/config.php')) {
    require_once dirname(__DIR__) . '/postsaz/config.php';
}
set_time_limit(0);

// نمای اولیه‌ی فهرست: all (همه‌ی آثار به تفکیک نوع) یا یکی از نوع‌ها — ?type=music|video|album|podcast|remix (لینک‌های قدیمی هم کار می‌کنند)
$archive_types = bm_archive_types();
$archive_view  = isset($_GET['type']) ? strtolower(trim((string) $_GET['type'])) : 'all';
if ($archive_view !== 'all' && !isset($archive_types[$archive_view])) {
    $archive_view = 'all';
}

// یک جستجو = همه‌ی آثار هنرمند: پنج فهرست سایت مبدأ (آهنگ‌ها، موزیک ویدیوها، آلبوم‌ها، پادکست‌ها، ریمیکس‌ها) هم‌زمان خوانده می‌شوند
// و هر کدام با وضعیتشان در سایت (ثبت شده / قدیمی / هم‌نام / جدید) در یک صفحه و به تفکیک نوع نشان داده می‌شوند
$archive_groups    = []; // type => ['items', 'error', 'url', 'stats']
$archive_query     = '';
$archive_error     = '';
$archive_artist_en = '';
$archive_listing   = ''; // آدرس فهرست آهنگ‌ها (برای پیام خطا)
if (!empty($_GET['artist'])) {
    $archive_query     = sanitize_text_field(wp_unslash($_GET['artist']));
    $artist_slug       = strtolower(trim(preg_replace('/[\s_]+/u', '-', trim($archive_query)), '-'));
    $archive_artist_en = bm_source_slug_words($artist_slug); // «farzad-farzin» → «Farzad Farzin» (پشتیبان نام انگلیسی برای ویدیو/آلبوم/پادکست/ریمیکس)
    // آدرس صفحه‌های هنرمند: bot/config.php ($bot_source_artist_url / _video_url / _album_url / _podcast_url / _remix_url، {artist} = نامک)
    $archive_urls = [];
    foreach ($archive_types as $type_key => $type_info) {
        $archive_urls[$type_key] = bm_archive_listing_url($type_key, $artist_slug);
    }
    $archive_listing   = $archive_urls['music'];
    $archive_responses = bm_source_http_get_many(array_values($archive_urls), 40); // پنج درخواست هم‌زمان
    $archive_failed    = 0;
    foreach ($archive_types as $type_key => $type_info) {
        $url      = $archive_urls[$type_key];
        $response = isset($archive_responses[$url]) ? $archive_responses[$url] : ['body' => '', 'code' => 0, 'error' => 'پاسخی از سرور نرسید'];
        $group    = ['items' => [], 'error' => '', 'url' => $url, 'stats' => ['total' => 0, 'published' => 0, 'legacy' => 0, 'dup_title' => 0, 'pending' => 0, 'ready' => 0]];
        if ($response['body'] === '' || $response['code'] >= 400) {
            if ((int) $response['code'] === 404) {
                $group['error'] = 'صفحه‌ی ' . $type_info['plural'] . 'ی این هنرمند در سایت مبدأ نیست (404).';
            } else {
                $group['error'] = 'فهرست ' . $type_info['plural'] . ' از سایت مبدأ دریافت نشد (' . ($response['error'] !== '' ? 'cURL: ' . $response['error'] : 'HTTP ' . $response['code']) . ').';
                $archive_failed++;
            }
        } else {
            $group['items'] = bm_archive_classify_items(bm_archive_parse_listing($response['body'], $url, $type_key), $wpdb);
        }
        $group['stats']['total'] = count($group['items']);
        foreach ($group['items'] as $item) {
            $group['stats'][$item['state']]++;
        }
        $group['stats']['ready']   = $group['stats']['pending'] + $group['stats']['dup_title'];
        $archive_groups[$type_key] = $group;
    }
    $archive_total = 0;
    foreach ($archive_groups as $group) {
        $archive_total += $group['stats']['total'];
    }
    if ($archive_total === 0) {
        if ($archive_failed === count($archive_types)) {
            $archive_error = 'صفحه‌های هنرمند از سایت مبدأ دریافت نشد (' . $archive_groups['music']['error'] . ')؛ اتصال سرور به سایت مبدأ و نام انگلیسی هنرمند را بررسی کنید.';
        } else {
            $archive_error = 'برای این نام در سایت مبدأ هیچ اثری (آهنگ، موزیک ویدیو، آلبوم، پادکست یا ریمیکس) پیدا نشد؛ نام انگلیسی هنرمند (نامک صفحه‌ی او در سایت مبدأ) را بررسی کنید.';
        }
    }
}

// جمع کل همه‌ی نوع‌ها (کارت‌های آمار با جاوااسکریپت بر اساس تبِ فعال به‌روز می‌شوند)
$archive_stats = ['total' => 0, 'published' => 0, 'legacy' => 0, 'dup_title' => 0, 'pending' => 0, 'ready' => 0];
foreach ($archive_groups as $group) {
    foreach ($group['stats'] as $key => $value) {
        $archive_stats[$key] += $value;
    }
}
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#0f172a">
<title>اسکریپت آرشیو هنرمندان<?php echo $archive_query !== '' ? ' — ' . esc_html($archive_query) : ''; ?></title>
<link href="assets/style.css" rel="stylesheet" type="text/css">
<script src="assets/jquery.js"></script>
<script>
// تب فعال فهرست: all یا music | video | album | podcast | remix — نوع هر ردیف (data-type دکمه‌ی ارسال) با آن به core/script.php فرستاده می‌شود
window.bmArchiveView  = <?php echo wp_json_encode($archive_view); ?>;
window.bmArchiveKinds = <?php echo wp_json_encode(array_map(function ($t) { return ['label' => $t['label'], 'plural' => $t['plural'], 'icon' => $t['icon']]; }, $archive_types)); ?>;
// ارسال یک مطلب به ربات/پست‌ساز و به‌روزرسانی ردیف بر اساس نتیجه‌ی واقعی (ok / exists / error)
window.bmArchive = (function ($) {
    "use strict";

    // مهلت هر ارسال: دانلود فایل‌های بزرگ روی هاست دانلود طول می‌کشد — ویدیو (چند کیفیت) و آلبوم (همه‌ی قطعه‌ها + ZIP) بیشتر؛
    // پادکست (میکس‌های طولانی) هم بیشتر از آهنگ
    const SEND_TIMEOUTS = {music: 600000, video: 1500000, album: 1800000, podcast: 900000, remix: 600000}; // ۱۰ / ۲۵ / ۳۰ / ۱۵ / ۱۰ دقیقه
    // متن پنجره‌ی انتظار بر اساس نوع ردیف
    const LOADER_TEXTS = {
        music:   'لطفاً تا پایان عملیات صفحه را نبندید...',
        video:   'کیفیت‌های ویدیو به هاست دانلود منتقل می‌شوند؛ ممکن است چند دقیقه طول بکشد — صفحه را نبندید...',
        album:   'صفحه‌ی آلبوم و صفحه‌ی هر قطعه خوانده می‌شود و فایل‌ها به هاست دانلود منتقل می‌شوند؛ ممکن است چند دقیقه طول بکشد — صفحه را نبندید...',
        podcast: 'فایل‌های 320/128 پادکست به هاست دانلود منتقل می‌شوند؛ پادکست‌های طولانی چند دقیقه طول می‌کشند — صفحه را نبندید...',
        remix:   'فایل‌های 320/128 ریمیکس به هاست دانلود منتقل می‌شوند — صفحه را نبندید...'
    };

    function kindInfo(type) {
        return (window.bmArchiveKinds && window.bmArchiveKinds[type]) || {label: 'مطلب', plural: 'مطالب', icon: '♪'};
    }

    // پنجره‌ی انتظار را برای نوع ردیف در حال ارسال تنظیم می‌کند
    function setLoader(type) {
        $(".MTFloader strong").text('در حال ارسال ' + kindInfo(type).label);
        $(".MTFloader span").text(LOADER_TEXTS[type] || LOADER_TEXTS.music);
    }

    // ردیف‌ها و سرگروه‌های نمای فعال (all = همه)
    function visibleItems() {
        return $(".music-item").not(".kind-hidden");
    }

    // تغییر تب: فقط ردیف‌های همان نوع دیده می‌شوند؛ آمار و دکمه‌ها بر اساس نمای فعال به‌روز می‌شوند
    function setView(view) {
        const kinds = window.bmArchiveKinds || {};
        if (view !== 'all' && !kinds[view]) view = 'all';
        window.bmArchiveView = view;
        $(".kind-tab").each(function () {
            $(this).toggleClass("is-active", $(this).attr("data-kind") === view).attr("aria-selected", $(this).attr("data-kind") === view ? "true" : "false");
        });
        $(".music-item, .kind-head").each(function () {
            const kind = $(this).attr("data-kind");
            $(this).toggleClass("kind-hidden", view !== 'all' && kind !== view);
        });
        $(".music-list").attr("data-view", view);
        $("#sendAllPosts span").last().text(view === 'all' ? 'ارسال همه‌ی آثار' : 'ارسال همه‌ی ' + kinds[view].plural);
        $(".list-view-label").text(view === 'all' ? 'همه‌ی آثار به تفکیک نوع' : kinds[view].plural);
        if (window.history && window.history.replaceState) {
            const base = window.location.pathname + window.location.search;
            window.history.replaceState(null, '', view === 'all' ? base : base + '#' + view);
        }
        updateCount();
    }

    function esc(text) {
        return $('<div>').text(text == null ? '' : String(text)).html();
    }

    function messageBlock(kind, title, small) {
        const icon = kind === 'ok' ? '✓' : (kind === 'exists' ? '=' : (kind === 'warn' ? '⚠' : '!'));
        return '<div class="result-message ' + kind + '">' +
            '<span class="result-icon">' + icon + '</span>' +
            '<div><strong>' + esc(title) + '</strong><small>' + esc(small || '') + '</small></div>' +
            '</div>';
    }

    function showResult(res) {
        const $result = $(".MTForumBlock");
        let html = '';
        if (res.status === 'ok') {
            html = messageBlock(res.warning ? 'warn' : 'ok', (res.warning ? 'ثبت شد ولی فایل‌ها منتقل نشد: ' : 'ثبت شد: ') + (res.title || ''), res.message || '');
            if (res.html) html += '<div class="bot-report">' + res.html + '</div>';
            if (res.link) html += '<div class="result-link"><a href="' + esc(res.link) + '" target="_blank" rel="noopener">مشاهده پست ↗</a></div>';
        } else if (res.status === 'exists') {
            html = messageBlock('exists', 'قبلاً ثبت شده بود: ' + (res.title || ''), res.message || '');
            if (res.link) html += '<div class="result-link"><a href="' + esc(res.link) + '" target="_blank" rel="noopener">مشاهده پست موجود ↗</a></div>';
        } else {
            html = messageBlock('error', 'ثبت نشد: ' + (res.title || ''), res.message || 'خطای نامشخص');
        }
        $result.stop(true, true).css({opacity: 0}).html(html).animate({opacity: 1}, 220);
    }

    function applyResult($item, res) {
        const $status = $item.find(".item-status");
        const $note   = $item.find(".item-note");
        const $action = $item.find(".item-action");

        $item.removeClass("failed warn");
        if (res.status === 'ok') {
            $item.removeClass("dup-title").addClass("published just-sent");
            if (res.warning) {
                // پست ساخته شد ولی فایل‌ها به هاست دانلود نرسید (پیش‌نویس ماند)؛ ارسال دوباره «تکراری» می‌شود، باید از bot/dl-repair.php رفت
                $item.addClass("warn");
                $status.attr("class", "item-status warn").text("ثبت شد — بدون فایل");
            } else {
                $status.attr("class", "item-status ok").text("ثبت شد");
            }
            $note.text(res.message || 'پست ساخته شد.');
            $action.replaceWith($('<div class="item-action done' + (res.warning ? ' warn' : '') + '"></div>')
                .html(res.link ? '<a href="' + esc(res.link) + '" target="_blank" rel="noopener">' + (res.warning ? '⚠ بدون فایل' : '✓ ثبت شد') + ' ↗</a>' : (res.warning ? '⚠ بدون فایل' : '✓ ثبت شد')));
        } else if (res.status === 'exists') {
            $item.removeClass("dup-title").addClass("published exists");
            $status.attr("class", "item-status exists").text("قبلاً ثبت شده");
            $note.text(res.message || 'این آهنگ قبلاً در سایت ثبت شده است.');
            $action.replaceWith($('<div class="item-action done exists"></div>')
                .html(res.link ? '<a href="' + esc(res.link) + '" target="_blank" rel="noopener">= تکراری ↗</a>' : '= تکراری'));
        } else {
            $item.addClass("failed");
            $status.attr("class", "item-status error").text("خطا");
            $note.text(res.message || 'ثبت نشد.');
            $action.addClass("failed").html('ارسال دوباره <b>↻</b>');
        }
        $item.attr("data-last-message", res.message || '');
    }

    // ارسال یک ردیف؛ خروجی Promise با نتیجه‌ی {status, reason, message, post_id, link, title, html}
    function sendItem($item) {
        const $btn = $item.find(".send-post").first();
        const title = $item.find("h3").text().trim();
        const type = $btn.attr("data-type") || $item.attr("data-kind") || "music";
        setLoader(type);
        const payload = {
            req: "LastTopics",
            type: type,
            p: $btn.attr("links"),
            song: $btn.attr("song"),
            artist: $btn.attr("artist"),
            artist_en: $btn.attr("artist_en") || "",
            same_title: $btn.attr("same_title") || "0"
        };

        return new Promise(function (resolve) {
            $.ajax({
                type: "POST",
                url: "core/script.php",
                data: payload,
                dataType: "json",
                timeout: SEND_TIMEOUTS[type] || SEND_TIMEOUTS.music
            }).done(function (res) {
                if (!res || typeof res !== 'object' || !res.status) {
                    res = {status: 'error', reason: 'unknown', message: 'پاسخ نامعتبر از سرور'};
                }
                if (!res.title) res.title = title;
                resolve(res);
            }).fail(function (xhr, textStatus) {
                let message;
                if (textStatus === 'timeout') {
                    message = 'زمان انتظار تمام شد؛ ممکن است پست در حال ساخته شدن باشد — با «ارسال دوباره» وضعیت مشخص می‌شود.';
                } else if (textStatus === 'parsererror') {
                    message = 'پاسخ سرور JSON نبود (خطای PHP یا صفحه‌ی ورود): ' + String(xhr.responseText || '').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 200);
                } else {
                    message = 'ارتباط با سرور برقرار نشد' + (xhr && xhr.status ? ' (HTTP ' + xhr.status + ')' : '') + '.';
                }
                resolve({status: 'error', reason: textStatus || 'network', message: message, title: title});
            });
        });
    }

    // آمار نمای فعال + شمارنده‌ی هر تب (آماده‌ی ارسال) + سرگروه‌ها
    function updateCount() {
        const $items = visibleItems();
        const pending = $items.filter(function () { return $(this).find(".send-post").length > 0; }).length;
        $(".remaining-count").text(pending);
        $(".published-count").text($items.filter(".published").length);
        $(".failed-count").text($items.filter(".failed").length);
        $(".dup-count").text($items.filter(".dup-title").length);
        $("#sendFailedPosts").prop("hidden", $items.filter(".failed").length === 0);
        $(".kind-tab").each(function () {
            const kind = $(this).attr("data-kind");
            const $all = kind === 'all' ? $(".music-item") : $(".music-item[data-kind='" + kind + "']");
            const ready = $all.filter(function () { return $(this).find(".send-post").length > 0; }).length;
            $(this).find(".tab-ready").text(ready ? ready + ' آماده' : '').toggle(ready > 0);
        });
        $(".kind-head").each(function () {
            const kind = $(this).attr("data-kind");
            const $all = $(".music-item[data-kind='" + kind + "']");
            const ready = $all.filter(function () { return $(this).find(".send-post").length > 0; }).length;
            $(this).find(".kind-head-ready").text(ready ? ready + ' آماده‌ی ارسال' : ($all.length ? 'همه ثبت شده' : ''));
        });
    }

    return {esc: esc, showResult: showResult, applyResult: applyResult, sendItem: sendItem, updateCount: updateCount, setView: setView, visibleItems: visibleItems, kindInfo: kindInfo};
})(jQuery);

$(function () {
    const $body = $("body");
    const $loader = $(".MTFloader");
    const bm = window.bmArchive;

    // تب‌های نوع (همه / آهنگ‌ها / موزیک ویدیوها / آلبوم‌ها / پادکست‌ها / ریمیکس‌ها) — بدون بارگذاری دوباره
    $(".kind-tabs").on("click", ".kind-tab", function () {
        bm.setView($(this).attr("data-kind"));
    });
    const hashView = (window.location.hash || '').replace('#', '');
    bm.setView(hashView && window.bmArchiveKinds && window.bmArchiveKinds[hashView] ? hashView : (window.bmArchiveView || 'all'));

    $(".movielinks").on("click", ".send-post", function (e) {
        e.preventDefault();
        const $item = $(this).closest(".music-item");
        if ($item.hasClass("is-sending")) return;

        $item.addClass("is-sending");
        $body.addClass("is-loading");
        $loader.fadeIn(180);

        bm.sendItem($item).then(function (res) {
            bm.showResult(res);
            bm.applyResult($item, res);
            bm.updateCount();
            $("html, body").animate({scrollTop: 0}, 450);
        }).finally(function () {
            $item.removeClass("is-sending");
            $loader.fadeOut(180);
            $body.removeClass("is-loading");
        });
    });

    $(".clear-search").on("click", function () {
        $("input[name=artist]").val("").focus();
    });
});
</script>
</head>
<body>

<header class="app-header">
    <div class="header-inner">
        <a class="brand" href="./" aria-label="صفحه اصلی">
            <span class="brand-mark">♫</span>
            <span>
                <strong>آرشیو هنرمندان</strong>
                <small>مدیریت و ارسال مطالب</small>
            </span>
        </a>

        <nav class="top-nav">
            <a class="active" href="./">آرشیو هنرمندان</a>
            <a href="../full-archive/">فول آرشیو</a>
            <a href="../postsaz/" target="_blank" rel="noopener">پست‌ساز</a>
        </nav>
    </div>
</header>

<main class="app-shell">

    <section class="hero">
        <div class="hero-content">
            <span class="eyebrow">ARTIST ARCHIVE</span>
            <h1>مدیریت آرشیو هنرمندان</h1>
            <p>نام انگلیسی هنرمند را وارد کنید تا همه‌ی آثار او — آهنگ‌ها، موزیک ویدیوها، آلبوم‌ها، پادکست‌ها و ریمیکس‌ها — یک‌جا از سایت مبدأ دریافت و به تفکیک نوع برای ارسال آماده شوند. آهنگ‌ها با ربات و بقیه با موتور پست‌ساز (با عنوان و دسته‌ی نوع خودشان) ثبت می‌شوند.</p>
        </div>
        <div class="hero-decoration"><span>♪</span><span>♫</span><span>♬</span></div>
    </section>

    <section class="search-card">
        <div class="search-title">
            <span class="search-icon">⌕</span>
            <div>
                <strong>جستجوی هنرمند</strong>
                <small>نام انگلیسی و صحیح هنرمند را وارد کنید</small>
            </div>
        </div>

        <form method="get" action="" class="artist-search">
            <div class="input-wrap">
                <input
                    name="artist"
                    value="<?php echo isset($_GET['artist']) ? htmlspecialchars($_GET['artist'], ENT_QUOTES, 'UTF-8') : ''; ?>"
                    placeholder="مثلاً: Mohsen Yeganeh"
                    type="text"
                    required
                    autocomplete="off"
                >
                <button type="button" class="clear-search" aria-label="پاک کردن">×</button>
            </div>
            <button class="search-submit" type="submit">
                <span>دریافت همه‌ی آثار</span>
                <i class="icon-search"></i>
            </button>
        </form>
    </section>

    <section class="dashboard-grid stats-4">
        <div class="stat-card">
            <span class="stat-icon">♪</span>
            <div>
                <small>آماده‌ی ارسال</small>
                <strong class="remaining-count">0</strong>
            </div>
        </div>
        <div class="stat-card accent">
            <span class="stat-icon">✓</span>
            <div>
                <small>ثبت‌شده در سایت</small>
                <strong class="published-count"><?php echo (int) ($archive_stats['published'] + $archive_stats['legacy']); ?></strong>
            </div>
        </div>
        <div class="stat-card warn">
            <span class="stat-icon">≈</span>
            <div>
                <small>هم‌نام (با شماره ثبت می‌شود)</small>
                <strong class="dup-count"><?php echo (int) $archive_stats['dup_title']; ?></strong>
            </div>
        </div>
        <div class="stat-card danger">
            <span class="stat-icon">!</span>
            <div>
                <small>خطا در این نشست</small>
                <strong class="failed-count">0</strong>
            </div>
        </div>
    </section>
    <?php if ($archive_query !== '' && $archive_stats['total'] > 0): ?>
    <div class="info-card archive-summary">
        <span class="info-dot"></span>
        <div class="summary-body">
            <strong><?php echo esc_html($archive_query); ?> — <?php echo (int) $archive_stats['total']; ?> اثر در سایت مبدأ</strong>
            <div class="summary-kinds">
                <?php foreach ($archive_groups as $type_key => $group) : if ($group['stats']['total'] > 0) : ?>
                <span class="summary-kind k-<?php echo esc_attr($type_key); ?>"><i><?php echo $archive_types[$type_key]['icon']; ?></i> <?php echo (int) $group['stats']['total']; ?> <?php echo esc_html($archive_types[$type_key]['label']); ?></span>
                <?php endif; endforeach; ?>
            </div>
            <small class="summary-line">
                <span><b><?php echo (int) $archive_stats['published']; ?></b> ثبت‌شده با همین لینک</span>
                <span><b><?php echo (int) $archive_stats['legacy']; ?></b> ثبت‌شده‌ی قدیمی (تطبیق عنوان)</span>
                <span><b><?php echo (int) $archive_stats['dup_title']; ?></b> هم‌نام</span>
                <span><b><?php echo (int) $archive_stats['pending']; ?></b> جدید</span>
            </small>
            <?php foreach ($archive_groups as $type_key => $group) : if ($group['error'] !== '') : ?>
            <span class="summary-warn">⚠ <?php echo esc_html($group['error']); ?></span>
            <?php endif; endforeach; ?>
            <details class="summary-details">
                <summary>هر نوع چطور ثبت می‌شود؟</summary>
                <p>
                    آهنگ‌ها با ربات ثبت می‌شوند (نتیجه از پاسخ واقعی ربات). موزیک ویدیو («<?php echo esc_html(bm_archive_title('{artist}', '{song}', 'video')); ?>» — کیفیت‌های 1080/720/480)،
                    آلبوم («<?php echo esc_html(bm_archive_title('{artist}', '{song}', 'album')); ?>» — همه‌ی قطعه‌ها + ZIP)، پادکست («<?php echo esc_html(bm_archive_title('{artist}', '{song}', 'podcast')); ?>»)
                    و ریمیکس («<?php echo esc_html(bm_archive_title('{artist}', '{song}', 'remix')); ?>» — دسته‌ی ریمیکس) با موتور پست‌ساز ساخته می‌شوند؛ هر ارسال ویدیو/آلبوم/پادکست ممکن است چند دقیقه طول بکشد.
                    پادکست و ریمیکسی که قبلاً با ربات به شکل «دانلود آهنگ …» ثبت شده باشد هم «ثبت شده» دیده می‌شود. در هر نوع، ردیف‌ها از قدیمی‌ترین به جدیدترین مرتب‌اند و «ارسال همه» به همین ترتیب می‌فرستد.
                </p>
            </details>
        </div>
    </div>
    <?php endif; ?>

    <section class="result-panel">
        <div class="panel-head">
            <div>
                <span class="panel-kicker">RESULT</span>
                <h2>نتیجه عملیات</h2>
            </div>
            <span class="panel-badge">Live</span>
        </div>
        <div class="MTForumBlock">
            <div class="empty-result">
                <span>⌁</span>
                <strong>هنوز عملیاتی انجام نشده است</strong>
                <small>پس از ارسال هر مطلب، نتیجه اینجا نمایش داده می‌شود.</small>
            </div>
        </div>
    </section>

    <section class="movielinks">
        <div class="panel-head list-head">
            <div class="list-head-title">
                <div>
                    <span class="panel-kicker">ARCHIVE</span>
                    <h2>لیست آثار — <span class="list-view-label">همه‌ی آثار به تفکیک نوع</span></h2>
                    <small class="list-order-note">در هر نوع از قدیمی‌ترین به جدیدترین؛ «ارسال همه» هم به همین ترتیب می‌فرستد</small>
                </div>
                <span class="count-badge"><b class="remaining-count">0</b> آماده‌ی ارسال</span>
            </div>
            <div class="list-actions">
                <button type="button" class="send-all-posts secondary" id="sendFailedPosts" hidden>
                    <span class="send-all-icon">↻</span>
                    <span>ارسال دوباره‌ی ناموفق‌ها</span>
                </button>
                <button type="button" class="send-all-posts" id="sendAllPosts">
                    <span class="send-all-icon">⇧</span>
                    <span>ارسال همه‌ی آثار</span>
                </button>
            </div>
        </div>
        <?php if ($archive_stats['total'] > 0) : ?>
        <div class="kind-tabs" role="tablist" aria-label="نوع اثر">
            <button type="button" class="kind-tab is-active" role="tab" data-kind="all"><i>☰</i> همه <b><?php echo (int) $archive_stats['total']; ?></b><small class="tab-ready"></small></button>
            <?php foreach ($archive_types as $type_key => $type_info) : $group = $archive_groups[$type_key]; ?>
            <button type="button" class="kind-tab<?php echo $group['stats']['total'] === 0 ? ' is-empty' : ''; ?>" role="tab" data-kind="<?php echo esc_attr($type_key); ?>" title="<?php echo esc_attr($group['error'] !== '' ? $group['error'] : $type_info['plural']); ?>"><i><?php echo $type_info['icon']; ?></i> <?php echo esc_html($type_info['plural']); ?> <b><?php echo (int) $group['stats']['total']; ?></b><small class="tab-ready"></small></button>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <div class="music-list" data-view="<?php echo esc_attr($archive_view); ?>">
        <?php
        $shown = 0;
        foreach ($archive_stats['total'] > 0 ? $archive_groups : [] as $type_key => $group) {
            $type_info = $archive_types[$type_key];
            $x         = 0;

            // سرگروه نوع (در نمای «همه» جداکننده‌ی گروه‌هاست؛ در نمای یک نوع، عنوان همان نوع)
            if ($group['stats']['total'] === 0) {
                $empty_text = $group['error'] !== '' ? $group['error'] : 'این هنرمند در سایت مبدأ ' . $type_info['label'] . ' ندارد.';
                echo '<div class="kind-head kind-empty" data-kind="' . esc_attr($type_key) . '"><span class="kind-head-icon">' . $type_info['icon'] . '</span><strong>' . esc_html($type_info['plural']) . '</strong><small>' . esc_html($empty_text) . '</small></div>';
                continue;
            }
            echo '<div class="kind-head" data-kind="' . esc_attr($type_key) . '"><span class="kind-head-icon">' . $type_info['icon'] . '</span><strong>' . esc_html($type_info['plural']) . '</strong>'
                . '<small>' . (int) $group['stats']['total'] . ' مورد — ' . (int) ($group['stats']['published'] + $group['stats']['legacy']) . ' ثبت‌شده · <span class="kind-head-ready">' . (int) $group['stats']['ready'] . ' آماده‌ی ارسال</span></small>'
                . '<a class="kind-head-link" href="' . esc_url($group['url']) . '" target="_blank" rel="noopener">صفحه‌ی مبدأ ↗</a></div>';

            foreach ($group['items'] as $item) {
                $x++;
                $shown++;
                $safeTitle = esc_html($item['title']);
                $index     = sprintf('%02d', $x);
                $post_link = $item['post_id'] ? get_permalink($item['post_id']) : '';
                $note      = esc_html($item['note']);
                $kind_tag  = '<span class="item-kind">' . $type_info['icon'] . ' ' . esc_html($type_info['label']) . '</span>';

                if ($item['state'] === 'published' || $item['state'] === 'legacy') {
                    $label = $item['state'] === 'legacy' ? 'ثبت شده (قدیمی)' : 'ثبت شده';
                    echo '<article class="music-item published ' . esc_attr($item['state']) . '" data-kind="' . esc_attr($type_key) . '" data-url="' . esc_attr($item['url']) . '">';
                    echo '<div class="item-index">' . $index . '</div>';
                    echo '<div class="item-main"><span class="item-status ok">' . $label . '</span>' . $kind_tag . '<h3>' . $safeTitle . '</h3><small class="item-note">' . $note . '</small></div>';
                    echo '<div class="item-action done">' . ($post_link ? '<a href="' . esc_url($post_link) . '" target="_blank" rel="noopener">✓ منتشر شده ↗</a>' : '✓ منتشر شده') . '</div>';
                    echo '</article>';
                    continue;
                }

                $is_dup    = ($item['state'] === 'dup_title');
                $label     = $is_dup ? 'هم‌نام — با شماره ثبت می‌شود' : 'آماده ارسال';
                $note_html = $note;
                if ($is_dup && $post_link) {
                    $note_html .= ' <a href="' . esc_url($post_link) . '" target="_blank" rel="noopener">(پست موجود ↗)</a>';
                }
                echo '<article class="music-item' . ($is_dup ? ' dup-title' : '') . '" data-kind="' . esc_attr($type_key) . '" data-url="' . esc_attr($item['url']) . '">';
                echo '<div class="item-index">' . $index . '</div>';
                echo '<div class="item-main"><span class="item-status ' . ($is_dup ? 'dup' : 'ready') . '">' . $label . '</span>' . $kind_tag . '<h3>' . $safeTitle . '</h3><small class="item-note">' . $note_html . '</small></div>';
                echo '<a class="item-action send-post" data-id="' . (int) $x . '" data-type="' . esc_attr($type_key) . '" links="' . esc_attr($item['url']) . '" artist="' . esc_attr($item['artist']) . '" song="' . esc_attr($item['song']) . '" artist_en="' . esc_attr($archive_artist_en) . '" same_title="' . ($is_dup ? '1' : '0') . '" href="#">ارسال پست <b>←</b></a>';
                echo '</article>';
            }
        }

        if ($shown === 0) {
            if ($archive_error !== '') {
                echo '<div class="no-results"><span>!</span><strong>' . esc_html($archive_error) . '</strong><small>آدرس بررسی‌شده: ' . esc_html($archive_listing) . '</small></div>';
            } else {
                echo '<div class="no-results"><span>♪</span><strong>هنوز هنرمندی جستجو نشده است</strong><small>نام انگلیسی هنرمند (نامک صفحه‌ی او در سایت مبدأ، مثلاً Mohsen Chavoshi) را وارد کنید؛ همه‌ی آثارش به تفکیک آهنگ، موزیک ویدیو، آلبوم، پادکست و ریمیکس فهرست می‌شود.</small></div>';
            }
        }
        ?>
        </div>
    </section>

</main>

<footer class="app-footer">
    <div>ساخته شده با <i class="icon-heart"></i> توسط اتحاد وردپرس <a href="https://etehadwp.com/" target="_blank" rel="noopener" dir="ltr">https://etehadwp.com/</a></div>
    <span>Music Archive Manager</span>
</footer>

<div class="MTFloader" aria-live="polite">
    <div class="loader-card">
        <div class="loader-ring"></div>
        <strong>در حال ارسال</strong>
        <span>لطفاً تا پایان عملیات صفحه را نبندید...</span>
    </div>
</div>


<div class="bulk-modal" id="bulkSendModal" aria-hidden="true">
    <div class="bulk-modal-backdrop"></div>
    <div class="bulk-modal-card" role="dialog" aria-modal="true" aria-labelledby="bulkSendTitle">
        <button type="button" class="bulk-modal-close" id="bulkSendClose" aria-label="بستن">×</button>
        <div class="bulk-modal-icon">⇧</div>
        <div class="bulk-modal-kicker">BULK SEND</div>
        <h3 id="bulkSendTitle">در حال ارسال مطالب</h3>
        <p id="bulkSendStatus">لطفاً تا پایان عملیات این پنجره را نبندید.</p>

        <div class="bulk-progress">
            <div class="bulk-progress-bar" id="bulkProgressBar"></div>
        </div>

        <div class="bulk-progress-meta">
            <strong id="bulkProgressPercent">0%</strong>
            <span><b id="bulkProgressCurrent">0</b> از <b id="bulkProgressTotal">0</b> مطلب</span>
        </div>

        <div class="bulk-current" id="bulkCurrentPost">
            <span class="bulk-current-dot"></span>
            <span>آماده‌سازی...</span>
        </div>

        <div class="bulk-result bulk-result-3" id="bulkResult">
            <span class="ok"><b id="bulkSuccessCount">0</b> ثبت شد</span>
            <span class="exists"><b id="bulkExistsCount">0</b> تکراری</span>
            <span class="error"><b id="bulkFailCount">0</b> خطا</span>
        </div>

        <div class="bulk-failed" id="bulkFailed" hidden>
            <strong>ثبت‌نشده‌ها و دلیل:</strong>
            <ol id="bulkFailedList"></ol>
        </div>

        <button type="button" class="bulk-stop" id="bulkStop">توقف بعد از مطلب جاری</button>
        <div class="bulk-buttons">
            <button type="button" class="bulk-retry" id="bulkRetry" hidden>ارسال دوباره‌ی ناموفق‌ها</button>
            <button type="button" class="bulk-finish" id="bulkFinish" hidden>بستن و پایان</button>
        </div>
    </div>
</div>


<script>
(function($){
    "use strict";

    const bm = window.bmArchive;
    const modal = $("#bulkSendModal");
    const progressBar = $("#bulkProgressBar");
    const percent = $("#bulkProgressPercent");
    const currentEl = $("#bulkProgressCurrent");
    const totalEl = $("#bulkProgressTotal");
    const currentPost = $("#bulkCurrentPost");
    const statusEl = $("#bulkSendStatus");
    const successEl = $("#bulkSuccessCount");
    const existsEl = $("#bulkExistsCount");
    const failEl = $("#bulkFailCount");
    const failedBox = $("#bulkFailed");
    const failedList = $("#bulkFailedList");
    const finishBtn = $("#bulkFinish");
    const retryBtn = $("#bulkRetry");
    const stopBtn = $("#bulkStop");
    const closeBtn = $("#bulkSendClose");

    let bulkRunning = false;
    let stopRequested = false;

    // ردیف‌های قابل ارسالِ نمای فعال (تب «همه» = همه‌ی نوع‌ها به ترتیب گروه‌ها): دکمه‌ی ارسال دارند (جدید، هم‌نام، یا خطادار)
    function getPendingItems(){
        return bm.visibleItems().filter(function(){
            return $(this).find(".send-post").length > 0;
        });
    }

    function getFailedItems(){
        return bm.visibleItems().filter(".failed").filter(function(){
            return $(this).find(".send-post").length > 0;
        });
    }

    function setProgress(done, total){
        const value = total ? Math.round((done / total) * 100) : 0;
        progressBar.css("width", value + "%");
        percent.text(value + "%");
        currentEl.text(done);
        totalEl.text(total);
    }

    function openBulkModal(total){
        bulkRunning = true;
        stopRequested = false;
        modal.addClass("is-open").attr("aria-hidden","false");
        $("body").addClass("modal-open");
        finishBtn.prop("hidden", true);
        retryBtn.prop("hidden", true);
        stopBtn.prop("hidden", false).prop("disabled", false).text("توقف بعد از مطلب جاری");
        closeBtn.hide();
        successEl.text("0");
        existsEl.text("0");
        failEl.text("0");
        failedList.empty();
        failedBox.prop("hidden", true);
        setProgress(0, total);
        statusEl.text("مطالب تک‌به‌تک و پشت‌سرهم، در هر نوع از قدیمی‌ترین به جدیدترین ارسال می‌شوند. نتیجه‌ی هر مطلب از پاسخ واقعی ربات/پست‌ساز خوانده می‌شود.");
        currentPost.html('<span class="bulk-current-dot"></span><span>آماده‌سازی ارسال...</span>');
    }

    function finishBulk(done, total, counts, stopped){
        bulkRunning = false;
        setProgress(done, total);
        statusEl.text(stopped
            ? "ارسال متوقف شد. " + done + " از " + total + " مطلب پردازش شد."
            : "عملیات ارسال همه مطالب به پایان رسید.");
        currentPost.html('<span class="bulk-current-check">✓</span><span>' +
            counts.ok + ' ثبت شد' + (counts.warn ? ' (' + counts.warn + ' مورد بدون فایل — پیش‌نویس)' : '') + '، ' + counts.exists + ' تکراری، ' + counts.error + ' خطا' +
            (stopped ? ' (ناتمام)' : '') + '</span>');
        successEl.text(counts.ok);
        existsEl.text(counts.exists);
        failEl.text(counts.error);
        stopBtn.prop("hidden", true);
        finishBtn.prop("hidden", false);
        retryBtn.prop("hidden", counts.error === 0);
        closeBtn.show();
    }

    function closeBulkModal(){
        if (bulkRunning) return;
        modal.removeClass("is-open").attr("aria-hidden","true");
        $("body").removeClass("modal-open");
    }

    function addFailed(index, title, message){
        failedBox.prop("hidden", false);
        failedList.append(
            '<li><b>' + bm.esc(index) + '.</b> ' + bm.esc(title) +
            '<small>' + bm.esc(message || 'خطای نامشخص') + '</small></li>'
        );
    }

    async function runBulk(items, label){
        const total = items.length;
        if (!total) {
            alert(label === 'failed' ? "مطلب ناموفقی برای ارسال دوباره وجود ندارد." : "مطلب آماده ارسالی وجود ندارد.");
            return;
        }
        const view = window.bmArchiveView || 'all';
        const what = view === 'all' ? 'اثر (همه‌ی نوع‌ها)' : bm.kindInfo(view).label;
        if (!confirm("تعداد " + total + " " + what + " به‌صورت تکی و پشت‌سرهم ارسال می‌شود. ادامه می‌دهید؟")) {
            return;
        }

        openBulkModal(total);
        const counts = {ok: 0, exists: 0, error: 0, warn: 0};
        let done = 0;
        let stopped = false;

        for (let i = 0; i < items.length; i++) {
            const $item = $(items[i]);
            const title = $item.find("h3").text().trim();
            const index = bm.kindInfo($item.attr("data-kind")).label + ' ' + $item.find(".item-index").text().trim();

            currentPost.html('<span class="bulk-current-dot"></span><span>' + bm.esc(title || "در حال ارسال مطلب") + '</span>');

            const res = await bm.sendItem($item);
            bm.showResult(res);
            bm.applyResult($item, res);

            if (res.status === 'ok') {
                counts.ok++;
                if (res.warning) { counts.warn++; addFailed(index, title, '⚠ ' + res.warning); }
            }
            else if (res.status === 'exists') counts.exists++;
            else { counts.error++; addFailed(index, title, res.message); }

            done = i + 1;
            successEl.text(counts.ok);
            existsEl.text(counts.exists);
            failEl.text(counts.error);
            setProgress(done, total);
            bm.updateCount();

            if (stopRequested && i < items.length - 1) { stopped = true; break; }
        }

        finishBulk(done, total, counts, stopped);
        bm.updateCount();
    }

    function startBulkSend(){
        if (bulkRunning) return;
        runBulk(getPendingItems(), 'all');
    }

    function startFailedSend(){
        if (bulkRunning) return;
        runBulk(getFailedItems(), 'failed');
    }

    $("#sendAllPosts").on("click", startBulkSend);
    $("#sendFailedPosts").on("click", startFailedSend);
    retryBtn.on("click", function(){
        if (bulkRunning) return;
        closeBulkModal();
        startFailedSend();
    });
    stopBtn.on("click", function(){
        if (!bulkRunning) return;
        stopRequested = true;
        stopBtn.prop("disabled", true).text("بعد از مطلب جاری متوقف می‌شود...");
    });
    finishBtn.on("click", closeBulkModal);
    closeBtn.on("click", closeBulkModal);
    modal.find(".bulk-modal-backdrop").on("click", function(){
        if (!bulkRunning) closeBulkModal();
    });

    $(document).on("keydown", function(e){
        if (e.key === "Escape" && !bulkRunning) closeBulkModal();
    });

    window.addEventListener("beforeunload", function(e){
        if (bulkRunning) { e.preventDefault(); e.returnValue = ""; }
    });
})(jQuery);
</script>

</body>
</html>
