/**
 * فول آرشیو — منطق صفحه (jQuery)
 *  - همگام‌سازی فهرست با نقشه‌ی سایت مبدأ (plan → step × n → finish) با نوار پیشرفت و امکان توقف
 *  - فیلتر / جست‌وجو / صفحه‌بندی فهرست (index.php?bmfa=list → core/api.php)
 *  - ارسال تکی، انتخاب‌شده‌ها، ناموفق‌ها و «همه‌ی ارسال‌نشده‌های فیلتر جاری» با پنجره‌ی پیشرفت
 *  - بررسی یک آیتم (probe) و خواندن فهرست‌های یک هنرمند از مبدأ (enrich)
 */
// BMFA_APP_VERSION 9 — شماره‌ی نسخه‌ی این فایل؛ core/api.php آن را از متن فایل می‌خواند (باید با BMFA_API_VERSION یکی باشد)
(function ($) {
    "use strict";

    const cfg = window.bmfaConfig || {};
    // API اصلی: خودِ index.php (?bmfa=…) که درخواست را به core/api.php می‌سپارد؛ core/api.php مستقیم فقط پشتیبان است
    // (روی بعضی هاست‌ها درخواست مستقیم به core/api.php با پارامتر «action» خالی به PHP می‌رسید)
    const API = cfg.pageUrl || "index.php";
    const API_FALLBACK = cfg.apiUrl || "core/api.php";
    const KINDS = $.extend({"": "تک‌آهنگ؟"}, cfg.kinds || {});
    const KIND_ICONS = {music: "♪", "": "♪", video: "▶", album: "▤", podcast: "◉", remix: "⟳", madahi: "☾", track: "▫", playlist: "≡"};
    // مهلت هر ارسال (مثل آرشیو هنرمندان): ویدیو/آلبوم/پادکست طولانی‌ترند
    const SEND_TIMEOUTS = {music: 960000, "": 960000, video: 1500000, album: 1800000, podcast: 900000, remix: 600000, madahi: 600000, track: 600000, playlist: 600000};
    const LOADER_TEXTS = {
        music: "لطفاً تا پایان عملیات صفحه را نبندید...",
        video: "کیفیت‌های ویدیو به هاست دانلود منتقل می‌شوند؛ ممکن است چند دقیقه طول بکشد — صفحه را نبندید...",
        album: "صفحه‌ی آلبوم و صفحه‌ی هر قطعه خوانده می‌شود و فایل‌ها به هاست دانلود منتقل می‌شوند؛ ممکن است چند دقیقه طول بکشد — صفحه را نبندید...",
        podcast: "فایل‌های 320/128 پادکست به هاست دانلود منتقل می‌شوند؛ پادکست‌های طولانی چند دقیقه طول می‌کشند — صفحه را نبندید...",
        remix: "فایل‌های 320/128 ریمیکس به هاست دانلود منتقل می‌شوند — صفحه را نبندید...",
        madahi: "فایل‌های 320/128 نوحه (مداحی) به هاست دانلود منتقل می‌شوند — صفحه را نبندید..."
    };

    const state = {
        filters: {q: "", artist: "", kind: "all", status: "all", sort: "newest", per: 50, page: 1, id: 0},
        rows: {},
        total: 0,
        pages: 1,
        busy: false,
        syncing: false,
        syncStop: false,
        bulkRunning: false,
        bulkJobId: 0,
        jobPollTimer: null,
        jobsRefreshTimer: null,
        jobs: {},
        jobQueueViews: {},
        coreStale: ""  // توضیح وقتی فایل‌های پوشه‌ی core روی هاست قدیمی مانده‌اند ("" = همه هم‌نسخه)
    };

    /* ---------- ابزار ---------- */
    function esc(text) {
        return $("<div>").text(text == null ? "" : String(text)).html();
    }
    function fa(n) {
        return String(n == null ? 0 : n).replace(/\d/g, function (d) { return "۰۱۲۳۴۵۶۷۸۹"[d]; });
    }
    // میلادی → جلالی (برای نمایش تاریخ نقشه‌ی سایت)
    function jalali(dateStr) {
        if (!dateStr) return "";
        const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(dateStr);
        if (!m) return dateStr;
        let gy = +m[1], gm = +m[2], gd = +m[3];
        const gdm = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
        let jy = gy <= 1600 ? 0 : 979;
        gy -= gy <= 1600 ? 621 : 1600;
        const gy2 = gm > 2 ? gy + 1 : gy;
        let days = 365 * gy + Math.floor((gy2 + 3) / 4) - Math.floor((gy2 + 99) / 100) + Math.floor((gy2 + 399) / 400) - 80 + gd + gdm[gm - 1];
        jy += 33 * Math.floor(days / 12053);
        days %= 12053;
        jy += 4 * Math.floor(days / 1461);
        days %= 1461;
        if (days > 365) { jy += Math.floor((days - 1) / 365); days = (days - 1) % 365; }
        const jm = days < 186 ? 1 + Math.floor(days / 31) : 7 + Math.floor((days - 186) / 30);
        const jd = 1 + (days < 186 ? days % 31 : (days - 186) % 30);
        return fa(jy) + "/" + fa(("0" + jm).slice(-2)) + "/" + fa(("0" + jd).slice(-2));
    }
    /*
     * همه‌ی درخواست‌ها POST با بدنه‌ی JSON هستند (نه فرم): نام عملیات در پارامتر bmfa آدرس، در یک کلید بی‌مقدار (bmfa_<نام>؛ برای هاستی که
     * «مقدار» پارامترها را خراب می‌کند)، در بدنه و در هدر X-BMFA-Action — چهار راه، تا فایروال/بازنویسی هاست نتواند همه را خالی کند؛ سرور اولین راه
     * سالم را برمی‌دارد. اگر index.php پاسخ JSON نداد (مثلاً 404 یا صفحه‌ی HTML)، یک بار با core/api.php تکرار می‌شود.
     * method فقط برای سازگاری نگه داشته شده (سرور برای خواندنی‌ها GET را هم می‌پذیرد).
     */
    function api(action, data, method, timeout, endpoint) {
        const payload = $.extend({bmfa: action}, data || {});
        const base = endpoint || API;
        return new Promise(function (resolve) {
            $.ajax({
                type: "POST",
                url: base + (base.indexOf("?") >= 0 ? "&" : "?") + "bmfa=" + encodeURIComponent(action) + "&bmfa_" + action + "=1",
                data: JSON.stringify(payload),
                contentType: "application/json; charset=utf-8",
                processData: false,
                headers: {"X-BMFA-Action": action},
                dataType: "json",
                timeout: timeout || 60000
            })
                .done(function (res) {
                    if (!res || typeof res !== "object" || !res.status) res = {status: "error", reason: "unknown", message: "پاسخ نامعتبر از سرور"};
                    resolve(res);
                })
                .fail(function (xhr, textStatus) {
                    const code = xhr && xhr.status ? xhr.status : 0;
                    if (!endpoint && textStatus !== "timeout" && (textStatus === "parsererror" || code === 404 || code === 405 || code === 403)) {
                        // index.php به عنوان API جواب نداد → همان درخواست مستقیم به core/api.php
                        api(action, data, method, timeout, API_FALLBACK).then(resolve);
                        return;
                    }
                    let message;
                    if (textStatus === "timeout") message = "زمان انتظار تمام شد؛ ممکن است عملیات روی سرور هنوز ادامه داشته باشد.";
                    else if (textStatus === "parsererror") message = "پاسخ سرور JSON نبود (خطای PHP یا صفحه‌ی ورود): " + String(xhr.responseText || "").replace(/<[^>]+>/g, " ").replace(/\s+/g, " ").trim().slice(0, 200);
                    else message = "ارتباط با سرور برقرار نشد" + (code ? " (HTTP " + code + ")" : "") + ".";
                    resolve({status: "error", reason: textStatus || "network", message: message});
                });
        });
    }
    function setLoader(on, kind) {
        if (on) {
            $("#loaderTitle").text("در حال ارسال " + (KINDS[kind] || "مطلب").replace("؟", ""));
            $("#loaderText").text(LOADER_TEXTS[kind] || LOADER_TEXTS.music);
            $("#loader").stop(true, true).fadeIn(160);
            $("body").addClass("is-loading");
        } else {
            $("#loader").stop(true, true).fadeOut(160);
            $("body").removeClass("is-loading");
        }
    }
    function toast(kind, title, small) {
        const icon = kind === "ok" ? "✓" : (kind === "exists" ? "=" : (kind === "warn" ? "⚠" : (kind === "info" ? "i" : "!")));
        $("#resultBlock").stop(true, true).css({opacity: 0}).html(
            '<div class="result-message ' + kind + '"><span class="result-icon">' + icon + '</span><div><strong>' + esc(title) + '</strong><small>' + esc(small || "") + '</small></div></div>'
        ).animate({opacity: 1}, 220);
    }

    /* ---------- آمار ---------- */
    function renderStats(stats) {
        if (!stats) return;
        $("#statTotal").text(fa(stats.total));
        $("#statArtists").text(fa(stats.artists));
        $("#statPosted").text(fa(stats.posted));
        $("#statPending").text(fa(stats.pending));
        $("#statFailed").text(fa((stats.status && stats.status.failed) || 0));
        const chips = [];
        const order = ["music", "video", "album", "podcast", "remix", "madahi", "track", "playlist"];
        const counts = $.extend({}, stats.kind || {});
        counts.music = (counts.music || 0) + (counts[""] || 0);
        order.forEach(function (k) {
            if (!counts[k]) return;
            chips.push('<button type="button" class="kind-chip' + (state.filters.kind === k ? " is-active" : "") + '" data-kind="' + k + '"><i>' + KIND_ICONS[k] + '</i> ' + esc(KINDS[k]) + ' <b>' + fa(counts[k]) + '</b></button>');
        });
        if (state.coreStale) {
            $("#syncNote").addClass("is-error").text("⚠ " + state.coreStale);
        } else if (stats.updated_at) {
            const d = new Date(stats.updated_at * 1000);
            $("#syncNote").removeClass("is-error").text("آخرین به‌روزرسانی: " + jalali(d.toISOString()) + " — " + fa(stats.sitemaps) + " فایل نقشه" + (stats.newest ? " — جدیدترین شناسه: " + fa(stats.newest.id) : ""));
        } else {
            $("#syncNote").removeClass("is-error").text("هنوز فهرستی ساخته نشده؛ روی «به‌روزرسانی فهرست» بزنید (بار اول چند دقیقه طول می‌کشد).");
        }
        $("#kindChips").html(chips.join(""));
    }
    // هم‌نسخه بودن core/api.php و core/fullarchive.php با این صفحه (از پاسخ stats یا تشخیص خودِ index.php)
    function checkCore(res) {
        const need = parseInt(cfg.version, 10) || 0;
        if (!need) return "";
        const fromServer = (cfg.coreStale || []).join(" ");
        let apiStale = fromServer.indexOf("api.php") >= 0 ? fromServer.replace(/.*?(core\/api\.php[^)]*\)).*/, "$1") : "";
        let libStale = fromServer.indexOf("fullarchive.php") >= 0 ? fromServer.replace(/.*?(core\/fullarchive\.php[^)]*\)).*/, "$1") : "";
        if (res && res.status === "ok") {
            // پاسخ خودِ api.php معتبرتر از حدس index.php است (مثلاً وقتی index.php اجازه‌ی خواندن فایل را نداشته)
            const apiVer = parseInt(res.version, 10) || 1;
            apiStale = apiVer < need ? "core/api.php (نسخه " + apiVer + ")" : "";
            if (res.lib !== undefined) { // api.php قدیمی نسخه‌ی کتابخانه را نمی‌فرستد؛ آن‌وقت تشخیص index.php می‌ماند
                const libVer = parseInt(res.lib, 10) || 1;
                libStale = libVer < need ? "core/fullarchive.php (نسخه " + libVer + ")" : "";
            }
        }
        const stale = [apiStale, libStale].filter(Boolean);
        state.coreStale = stale.length ? "فایل‌های پوشه‌ی core روی هاست قدیمی‌اند: " + stale.join(" و ") + " (نسخه‌ی لازم: " + need + ") — نسخه‌ی جدید را دقیقاً داخل پوشه‌ی full-archive/core آپلود کنید؛ تا آن موقع به‌روزرسانی فهرست و عیب‌یابی درست کار نمی‌کنند." : "";
        if (state.coreStale) $("#syncNote").addClass("is-error").text("⚠ " + state.coreStale);
        else if ($("#syncNote").hasClass("is-error")) $("#syncNote").removeClass("is-error").text("");
        return state.coreStale;
    }
    function loadStats() {
        return api("stats").then(function (res) {
            checkCore(res);
            if (res.status === "ok") renderStats(res.stats);
            else showServerReport(res);
            return res;
        });
    }
    // سرور نام عملیات را نشناخت (یا خطای دیگری با گزارش «lines» داد): گزارش محیط درخواست در کارت همگام‌سازی نشان داده می‌شود
    function showServerReport(res, title) {
        if (!res || res.status === "ok" || !res.lines || !res.lines.length) return false;
        if (!state.syncing) {
            $("#syncCard").prop("hidden", false);
            $("#syncStop").prop("hidden", true);
            $("#syncBar").css("width", "0%");
            $("#syncTitle").text(title || (res.unknown_action ? "سرور نام عملیات را نمی‌فهمد" : "خطای سرور"));
            $("#syncCurrent").text(res.message || "");
        }
        const lines = res.lines.slice();
        if (state.coreStale) lines.unshift({label: "توجه", text: state.coreStale, state: "error"});
        showSyncDetail(lines, "error", res.unknown_action ? "این فهرست نشان می‌دهد درخواست چگونه به PHP رسیده و کدام فایل‌ها روی هاست هم‌نسخه‌اند — همین را کپی و گزارش کنید:" : "");
        return true;
    }

    /* ---------- فهرست ---------- */
    function rowTitle(row) {
        if (row.title) return row.title;
        if (row.song_en || row.artist_en) return (row.song_en || row.slug) + (row.artist_en ? " — " + row.artist_en : "");
        return row.slug;
    }
    function statusInfo(row) {
        switch (row.status) {
            case "ok": return {cls: "ok", label: "ثبت شد"};
            case "exists": return {cls: "exists", label: "قبلاً ثبت شده"};
            case "failed": return {cls: "error", label: "خطا"};
            case "skipped": return {cls: "skip", label: "رد شد"};
            default: return {cls: "ready", label: "ارسال‌نشده"};
        }
    }
    function renderRow(row) {
        const st = statusInfo(row);
        const kindLabel = KINDS[row.kind] || row.kind;
        const canSend = row.status === "" || row.status === "failed" || row.status === "skipped";
        const classes = ["post-item", "st-" + (row.status || "new")];
        if (row.sure) classes.push("is-sure");
        let actions = "";
        if (canSend) {
            actions += '<button type="button" class="item-action send-post' + (row.status === "failed" ? " failed" : "") + '">' + (row.status === "failed" ? "ارسال دوباره <b>↻</b>" : (row.status === "skipped" ? "بررسی دوباره <b>↻</b>" : "ارسال پست <b>←</b>")) + "</button>";
        } else if (row.post_link) {
            actions += '<a class="item-action done' + (row.status === "exists" ? " exists" : "") + '" href="' + esc(row.post_link) + '" target="_blank" rel="noopener">' + (row.status === "exists" ? "= تکراری ↗" : "✓ ثبت شد ↗") + "</a>";
        } else {
            actions += '<div class="item-action done">✓ ثبت شد</div>';
        }
        const meta = [];
        meta.push('<a href="' + esc(row.url) + '" target="_blank" rel="noopener" title="صفحه در سایت مبدأ">#' + fa(row.id) + " ↗</a>");
        if (row.artist_slug) meta.push('<a href="#" class="meta-artist" data-slug="' + esc(row.artist_slug) + '" title="فقط آثار این هنرمند">' + esc(row.artist_en || row.artist_slug) + "</a>");
        if (row.lastmod) meta.push('<span title="آخرین تغییر در سایت مبدأ">' + jalali(row.lastmod) + "</span>");
        if (row.sent_at) meta.push('<span title="زمان ارسال">ارسال: ' + jalali(row.sent_at) + "</span>");
        const thumb = row.image
            ? '<img class="item-thumb" loading="lazy" src="' + esc(row.image) + '" alt="" onerror="this.replaceWith(Object.assign(document.createElement(\'span\'),{className:\'item-thumb empty\',textContent:\'' + KIND_ICONS[row.kind] + '\'}))">'
            : '<span class="item-thumb empty">' + KIND_ICONS[row.kind] + "</span>";
        return '<article class="' + classes.join(" ") + '" data-id="' + row.id + '" data-kind="' + esc(row.kind) + '">' +
            '<label class="item-check"><input type="checkbox" class="row-check"' + (canSend ? "" : " disabled") + "></label>" +
            thumb +
            '<div class="item-main">' +
                '<div class="item-top"><span class="item-status ' + st.cls + '">' + st.label + '</span><span class="item-kind k-' + (row.kind || "music") + (row.sure ? " sure" : "") + '" title="' + (row.sure ? "نوع قطعی (از صفحه/فهرست هنرمند)" : "حدس از نامک؛ هنگام ارسال از خود صفحه تشخیص داده می‌شود") + '">' + KIND_ICONS[row.kind] + " " + esc(kindLabel) + "</span></div>" +
                "<h3>" + esc(rowTitle(row)) + "</h3>" +
                '<small class="item-note">' + esc(row.note || "") + "</small>" +
                '<div class="item-meta">' + meta.join('<i class="dot"></i>') + "</div>" +
            "</div>" +
            '<div class="item-actions">' +
                '<button type="button" class="item-mini probe-post" title="خواندن صفحه‌ی مبدأ: نوع واقعی، نام فارسی و کاور (بدون ارسال)">بررسی</button>' +
                actions +
            "</div>" +
        "</article>";
    }
    function renderList(data) {
        state.rows = {};
        const html = [];
        (data.rows || []).forEach(function (row) {
            state.rows[row.id] = row;
            html.push(renderRow(row));
        });
        if (!html.length) {
            const hasFilter = state.filters.q || state.filters.artist || state.filters.kind !== "all" || state.filters.status !== "all" || state.filters.id;
            html.push('<div class="no-results"><span>▦</span><strong>' + (state.total === 0 && !hasFilter && !(cfg.stats && cfg.stats.total) ? "فهرست خالی است" : "موردی با این فیلتر پیدا نشد") + '</strong><small>' +
                (state.total === 0 && !hasFilter && !(cfg.stats && cfg.stats.total) ? "روی «به‌روزرسانی فهرست» بالای صفحه بزنید تا همه‌ی پست‌های سایت مبدأ از نقشه‌ی سایت آن خوانده شوند." : "فیلترها را تغییر دهید یا جست‌وجوی دیگری انجام دهید.") + "</small></div>");
        }
        $("#postList").html(html.join(""));
        $("#listTotal").text(fa(data.total));
        state.total = data.total;
        state.pages = data.pages;
        state.filters.page = data.page;
        renderPager(data.page, data.pages);
        const parts = [];
        if (state.filters.kind !== "all") parts.push(KINDS[state.filters.kind === "other" ? "track" : state.filters.kind] || state.filters.kind);
        if (state.filters.status !== "all") parts.push($("#fStatus option[value='" + state.filters.status + "']").text());
        if (state.filters.q) parts.push("«" + state.filters.q + "»");
        if (state.filters.id) parts.push("#" + fa(state.filters.id));
        $("#listSummary").text(parts.length ? "(" + parts.join(" · ") + ")" : "");
        $("#sendFailed").prop("hidden", $(".post-item.st-failed").length === 0);
        $("#selectAll").prop("checked", false);
        updateSelected();
        renderArtistChip(data.artist_info);
    }
    function renderPager(page, pages) {
        if (pages <= 1) { $("#pager").empty(); return; }
        const btn = function (p, label, cls) {
            return '<button type="button" class="pager-btn ' + (cls || "") + (p === page ? " is-active" : "") + '" data-page="' + p + '"' + (p < 1 || p > pages ? " disabled" : "") + ">" + label + "</button>";
        };
        const out = [btn(page - 1, "‹ قبلی", "nav")];
        const set = new Set([1, 2, pages - 1, pages, page - 2, page - 1, page, page + 1, page + 2]);
        let last = 0;
        Array.from(set).filter(function (p) { return p >= 1 && p <= pages; }).sort(function (a, b) { return a - b; }).forEach(function (p) {
            if (p - last > 1) out.push('<span class="pager-gap">…</span>');
            out.push(btn(p, fa(p)));
            last = p;
        });
        out.push(btn(page + 1, "بعدی ›", "nav"));
        $("#pager").html(out.join(""));
    }
    function renderArtistChip(info) {
        const $chip = $("#artistChip");
        if (!state.filters.artist) { $chip.prop("hidden", true); return; }
        const slug = state.filters.artist;
        $chip.prop("hidden", false);
        $("#chipName").text(info ? (info.name_fa ? info.name_fa + " — " + info.name_en : info.name_en) : slug);
        $("#chipMeta").text(info ? fa(info.items) + " اثر در فهرست" + (info.enriched ? " · فهرست‌های مبدأ خوانده شده" : " · نام فارسی و نوع دقیق بعد از خواندن فهرست‌های مبدأ معلوم می‌شود") : "این نامک در فهرست هنرمندان نیست (می‌توانید فهرست‌هایش را از مبدأ بخوانید)");
        $("#chipArchive").attr("href", "../archive/?artist=" + encodeURIComponent(slug.replace(/-/g, " ")));
        if (info && info.image) $("#chipImage").attr("src", info.image).prop("hidden", false); else $("#chipImage").prop("hidden", true);
    }
    function readFilters() {
        state.filters.q = $.trim($("#fQ").val());
        state.filters.kind = $("#fKind").val();
        state.filters.status = $("#fStatus").val();
        state.filters.sort = $("#fSort").val();
        state.filters.per = parseInt($("#fPer").val(), 10) || 50;
        const artist = $.trim($("#fArtist").val()).toLowerCase().replace(/[\s_]+/g, "-");
        if (artist !== state.filters.artist) state.filters.artist = artist;
    }
    function writeUrl() {
        if (!window.history || !window.history.replaceState) return;
        const p = new URLSearchParams();
        ["q", "artist", "kind", "status", "sort"].forEach(function (k) {
            const v = state.filters[k];
            if (v && v !== "all" && v !== "newest") p.set(k, v);
        });
        if (state.filters.page > 1) p.set("page", state.filters.page);
        if (state.filters.id) p.set("id", state.filters.id);
        const qs = p.toString();
        try { window.history.replaceState(null, "", window.location.pathname + (qs ? "?" + qs : "")); } catch (e) { /* file:// یا iframe محدود */ }
    }
    function loadList(page) {
        if (page) state.filters.page = page;
        const f = $.extend({}, state.filters);
        $("#postList").addClass("is-busy");
        return api("list", f).then(function (res) {
            $("#postList").removeClass("is-busy");
            if (res.status !== "ok") { toast("error", "فهرست خوانده نشد", res.message); showServerReport(res); return res; }
            renderList(res);
            writeUrl();
            return res;
        });
    }
    function applyFilters() {
        readFilters();
        state.filters.id = 0;
        loadList(1);
    }

    /* ---------- ارسال ---------- */
    function applyRowResult(id, res, highlight) {
        if (res.row) {
            state.rows[id] = res.row;
            const $old = $(".post-item[data-id='" + id + "']");
            if ($old.length) {
                const $new = $(renderRow(res.row));
                $old.replaceWith($new);
                if (highlight !== false) $new.addClass(res.status === "ok" ? "just-sent" : (res.status === "error" ? "just-failed" : ""));
            }
        }
        $("#sendFailed").prop("hidden", $(".post-item.st-failed").length === 0);
        updateSelected();
    }
    function showSendResult(res) {
        const title = res.title || (res.row ? rowTitle(res.row) : "");
        if (res.status === "ok") {
            toast(res.warning ? "warn" : "ok", (res.warning ? "ثبت شد ولی فایل‌ها منتقل نشد: " : "ثبت شد: ") + title, res.message || "");
            let extra = "";
            if (res.html) extra += '<div class="bot-report">' + res.html + "</div>";
            if (res.link) extra += '<div class="result-link"><a href="' + esc(res.link) + '" target="_blank" rel="noopener">مشاهده پست ↗</a></div>';
            if (extra) $("#resultBlock").append(extra);
        } else if (res.status === "exists") {
            toast("exists", "قبلاً ثبت شده بود: " + title, res.message || "");
            if (res.link) $("#resultBlock").append('<div class="result-link"><a href="' + esc(res.link) + '" target="_blank" rel="noopener">مشاهده پست موجود ↗</a></div>');
        } else if (res.status === "skipped") {
            toast("warn", "رد شد: " + title, res.message || "");
            if (res.album_id) $("#resultBlock").append('<div class="result-link"><a href="#" class="goto-id" data-id="' + res.album_id + '">نمایش آلبوم این قطعه در فهرست ←</a></div>');
        } else {
            toast("error", "ثبت نشد: " + title, res.message || "خطای نامشخص");
        }
    }
    function sendOne(id, sameTitle) {
        const row = state.rows[id] || {};
        const kind = row.kind || "music";
        return api("send", {id: id, same_title: sameTitle ? 1 : 0}, "POST", SEND_TIMEOUTS[kind] || SEND_TIMEOUTS.music).then(function (res) {
            if (!res.title && row.id) res.title = rowTitle(row);
            return res;
        });
    }
    function sendSingle($item) {
        if (state.busy || state.bulkRunning) return;
        const id = parseInt($item.attr("data-id"), 10);
        const row = state.rows[id] || {};
        state.busy = true;
        $item.addClass("is-sending");
        setLoader(true, row.kind || "music");
        sendOne(id, false).then(function (res) {
            showSendResult(res);
            applyRowResult(id, res);
            loadStats();
            $("html, body").animate({scrollTop: $(".result-panel").offset().top - 90}, 400);
        }).finally(function () {
            state.busy = false;
            setLoader(false);
        });
    }

    /* ---------- صف ارسال سمت سرور ---------- */
    function setBulkProgress(done, total) {
        const v = total ? Math.round(done / total * 100) : 0;
        $("#bulkBar").css("width", v + "%");
        $("#bulkPercent").text(v + "%");
        $("#bulkCurrent").text(fa(done));
        $("#bulkTotal").text(fa(total));
    }
    function openBulk(total) {
        state.bulkRunning = true;
        state.bulkJobId = 0;
        $("#bulkModal").addClass("is-open").attr("aria-hidden", "false");
        $("body").addClass("modal-open");
        $("#bulkFinish, #bulkResume").prop("hidden", true);
        $("#bulkStop").prop("hidden", false).prop("disabled", false).text("توقف بعد از آیتم جاری");
        $("#bulkClose").show();
        $("#bulkOk, #bulkExists, #bulkSkipped, #bulkFail, #bulkWarn").text("0");
        $("#bulkFailedList").empty();
        $("#bulkFailed").prop("hidden", true);
        setBulkProgress(0, total);
        $("#bulkStatus").text("صف در سرور ذخیره می‌شود؛ پس از شروع، بستن تب یا قطع اینترنت آن را متوقف نمی‌کند.");
        $("#bulkCurrentPost").html('<span class="bulk-current-dot"></span><span>در حال ساخت صف پایدار...</span>');
    }
    function closeBulk() {
        $("#bulkModal").removeClass("is-open").attr("aria-hidden", "true");
        $("body").removeClass("modal-open");
    }
    function addFailed(n, title, message) {
        $("#bulkFailed").prop("hidden", false);
        $("#bulkFailedList").append("<li><b>" + fa(n) + ".</b> " + esc(title) + "<small>" + esc(message || "خطای نامشخص") + "</small></li>");
    }
    function renderBulkIssues(issues, total, truncated) {
        const items = Array.isArray(issues) ? issues : [];
        $("#bulkFailedList").empty();
        items.forEach(function (issue) {
            const prefix = issue.status === "skipped" ? "رد شد: " : (issue.warning ? "⚠ " : "");
            let message = issue.message || "خطای نامشخص";
            if (issue.warning) message += " — هشدار: " + issue.warning;
            addFailed((parseInt(issue.seq, 10) || 0) + 1, issue.title || ("#" + issue.source_id), prefix + message);
        });
        const hidden = items.length === 0 && !(parseInt(truncated, 10) > 0);
        $("#bulkFailed").prop("hidden", hidden);
        if (!hidden && parseInt(truncated, 10) > 0) {
            $("#bulkFailedList").append("<li><small>" + fa(truncated) + " مورد دیگر از " + fa(total || (items.length + truncated)) + " مورد در این نمایش خلاصه شده است.</small></li>");
        }
    }
    function jobStateLabel(job) {
        if (job.status === "queued") return "در صف";
        if (job.status === "running") return job.worker_active ? "در حال اجرا" : "نیازمند بررسی worker";
        if (job.status === "paused") return job.worker_active ? "در حال توقف امن" : "متوقف‌شده";
        if (job.status === "complete") return job.failed ? "تمام‌شده با خطا" : "تمام‌شده";
        return "نیازمند بازیابی";
    }
    function jobStateClass(job) {
        if (job.status === "running" || job.status === "queued") return job.worker_active ? "is-running" : "is-queued";
        if (job.status === "paused") return "is-paused";
        if (job.status === "complete" && !job.failed) return "is-complete";
        return "is-failed";
    }
    function jobQueueView(jobId) {
        const key = String(parseInt(jobId, 10) || 0);
        if (!state.jobQueueViews[key]) state.jobQueueViews[key] = {open: false, page: 1, loading: false, error: "", data: null, requestId: 0};
        return state.jobQueueViews[key];
    }
    function jobQueuePanelHtml(job, view) {
        const jobId = parseInt(job.id, 10) || 0;
        const data = view.data;
        const queued = data ? (parseInt(data.queued, 10) || 0) : (parseInt(job.queued, 10) || 0);
        const processing = data ? (parseInt(data.processing, 10) || 0) : (parseInt(job.processing, 10) || 0);
        let html = '<div class="job-queue-tools"><span><b>' + fa(queued) + '</b> منتظر · <b>' + fa(processing) + '</b> در حال پردازش</span>' +
            '<button type="button" class="job-queue-refresh" data-job="' + jobId + '">⟳ تازه‌سازی فهرست</button></div>' +
            '<p class="job-queue-note">برای کنار گذاشتن یک آهنگ، صف را «توقف امن» کنید؛ پس از پایان آهنگ جاری، فهرست را تازه کنید. این کار پست یا ردیف آرشیو را حذف نمی‌کند.</p>';
        if (view.loading) return html + '<div class="job-queue-message">در حال خواندن آهنگ‌های منتظر…</div>';
        if (view.error) return html + '<div class="job-queue-message is-error">' + esc(view.error) + '</div>';
        if (!data) return html + '<div class="job-queue-message">برای دیدن آهنگ‌های صف، فهرست را تازه کنید.</div>';
        const items = Array.isArray(data.items) ? data.items : [];
        if (!items.length) return html + '<div class="job-queue-message">در حال حاضر آهنگی در انتظار یا در حال پردازش نیست.</div>';
        html += '<ol class="job-queue-items">' + items.map(function (item) {
            const itemId = parseInt(item.id, 10) || 0;
            const sourceId = parseInt(item.source_id, 10) || 0;
            const processingItem = item.status === "processing";
            const canRemove = !processingItem && !job.worker_active && ["queued", "running", "paused"].indexOf(job.status) >= 0;
            const itemState = processingItem ? "is-processing" : "is-waiting";
            const stateLabel = processingItem ? "در حال پردازش" : "در انتظار";
            const removeButton = processingItem
                ? '<span class="job-queue-locked">آیتم جاری</span>'
                : '<button type="button" class="job-action danger job-queue-remove" data-job="' + jobId + '" data-item="' + itemId + '"' + (canRemove ? '' : ' disabled title="برای تغییر امن صف، ابتدا توقف امن را بزنید و پس از پایان آیتم جاری تازه‌سازی کنید."') + '>برداشتن از صف</button>';
            return '<li class="job-queue-item ' + itemState + '"><div class="job-queue-item-main"><span class="job-queue-seq">#' + fa((parseInt(item.seq, 10) || 0) + 1) + '</span>' +
                '<div class="job-queue-item-copy"><strong>' + esc(item.title || ("#" + sourceId)) + '</strong><small>شناسه‌ی مبدأ: #' + fa(sourceId) + '</small></div></div>' +
                '<span class="job-queue-item-state ' + itemState + '">' + stateLabel + '</span>' + removeButton + '</li>';
        }).join("") + '</ol>';
        const page = parseInt(data.page, 10) || 1;
        const pages = parseInt(data.pages, 10) || 1;
        if (pages > 1) {
            html += '<div class="job-queue-pager"><button type="button" class="job-queue-page" data-job="' + jobId + '" data-page="' + Math.max(1, page - 1) + '"' + (page <= 1 ? ' disabled' : '') + '>قبلی</button>' +
                '<span>صفحه‌ی ' + fa(page) + ' از ' + fa(pages) + '</span><button type="button" class="job-queue-page" data-job="' + jobId + '" data-page="' + Math.min(pages, page + 1) + '"' + (page >= pages ? ' disabled' : '') + '>بعدی</button></div>';
        }
        return html;
    }
    function updateJobQueuePanel(jobId) {
        const key = String(parseInt(jobId, 10) || 0);
        const job = state.jobs[key];
        if (!job) return;
        const view = jobQueueView(key);
        const $card = $("#jobList .job-card").filter(function () { return String($(this).attr("data-job")) === key; });
        if (!$card.length) return;
        const waiting = parseInt(job.queued, 10) || 0;
        $card.find(".job-queue-toggle").attr("aria-expanded", view.open ? "true" : "false").text(view.open ? "بستن فهرست آهنگ‌ها" : "مشاهده‌ی صف انتظار (" + fa(waiting) + ")");
        $card.find(".job-queue-panel").prop("hidden", !view.open).html(view.open ? jobQueuePanelHtml(job, view) : "");
    }
    async function loadJobQueue(jobId, page, force) {
        jobId = parseInt(jobId, 10) || 0;
        if (!jobId) return;
        const view = jobQueueView(jobId);
        if (view.loading && !force) return;
        if (page !== undefined && page !== null) view.page = Math.max(1, parseInt(page, 10) || 1);
        view.open = true;
        view.loading = true;
        view.error = "";
        const requestId = ++view.requestId;
        updateJobQueuePanel(jobId);
        const res = await api("job_queue", {job_id: jobId, page: view.page, per: 50}, "POST", 30000);
        if (requestId !== view.requestId) return;
        view.loading = false;
        if (res.status !== "ok") {
            view.error = res.message || "فهرست آهنگ‌های صف خوانده نشد.";
            updateJobQueuePanel(jobId);
            return;
        }
        view.data = res;
        view.page = parseInt(res.page, 10) || 1;
        view.error = "";
        updateJobQueuePanel(jobId);
    }
    async function skipJobQueueItem(jobId, itemId, button) {
        jobId = parseInt(jobId, 10) || 0;
        itemId = parseInt(itemId, 10) || 0;
        if (!jobId || !itemId || !confirm("این آهنگ از صف فعلی کنار گذاشته شود؟ پست و ردیف آرشیو حذف نمی‌شود.")) return;
        $(button).prop("disabled", true).text("در حال برداشتن…");
        const res = await api("job_item_skip", {job_id: jobId, item_id: itemId}, "POST", 30000);
        if (res.status !== "ok") {
            toast("warn", "آهنگ از صف برداشته نشد", res.message || "فهرست صف را تازه کنید و دوباره تلاش کنید.");
            await loadJobs();
            return;
        }
        toast("ok", "آهنگ از صف برداشته شد", res.message || "این مورد از صف فعلی کنار گذاشته شد.");
        await loadJobs();
    }
    function renderJobCard(job) {
        const total = parseInt(job.total, 10) || 0;
        const done = parseInt(job.done, 10) || 0;
        const jobId = parseInt(job.id, 10) || 0;
        const percent = total ? Math.min(100, Math.round(done / total * 100)) : 0;
        const view = jobQueueView(jobId);
        let actions = '<button type="button" class="job-action job-watch" data-job="' + jobId + '">نمایش پیشرفت</button>';
        if (job.status === "queued" || job.status === "running") {
            actions += '<button type="button" class="job-action danger job-pause" data-job="' + jobId + '">توقف امن</button>';
        }
        if (job.can_resume && !hasActiveQueue(jobId)) {
            const retry = job.status === "complete" && job.failed > 0;
            actions += '<button type="button" class="job-action primary job-resume" data-job="' + jobId + '" data-retry="' + (retry ? "1" : "0") + '">' + (retry ? "تلاش دوباره‌ی خطاها" : (job.status === "running" || job.status === "queued" ? "بازیابی worker" : "ادامه‌ی صف")) + '</button>';
        }
        actions += '<button type="button" class="job-action job-queue-toggle" data-job="' + jobId + '" aria-controls="job-queue-' + jobId + '" aria-expanded="' + (view.open ? "true" : "false") + '">' +
            (view.open ? "بستن فهرست آهنگ‌ها" : "مشاهده‌ی صف انتظار (" + fa(job.queued) + ")") + '</button>';
        const current = job.current_id
            ? '<div class="job-current">' + (job.processing ? "در حال پردازش: " : "آینده: ") + '<b>#' + fa(job.current_id) + '</b> ' + esc(job.current_title || "") + '</div>'
            : "";
        const error = job.last_error ? '<div class="job-error">' + esc(job.last_error) + '</div>' : "";
        return '<article class="job-card" data-job="' + jobId + '">' +
            '<div class="job-top"><span class="job-name">صف #' + fa(jobId) + ' — ' + fa(done) + ' از ' + fa(total) + ' مورد</span><span class="job-state ' + jobStateClass(job) + '">' + jobStateLabel(job) + '</span></div>' +
            '<div class="job-progress"><i style="width:' + percent + '%"></i></div>' +
            '<div class="job-details"><span><b>' + fa(job.ok) + '</b> ثبت‌شده</span><span><b>' + fa(job.exists) + '</b> تکراری</span><span><b>' + fa(job.skipped) + '</b> ردشده</span><span><b>' + fa(job.failed) + '</b> ناموفق</span><span><b>' + fa(job.warnings) + '</b> هشدار</span><span>آخرین به‌روزرسانی: ' + esc(job.updated_at || "—") + '</span></div>' +
            current + error + '<div class="job-actions">' + actions + '</div><div class="job-queue-panel" id="job-queue-' + jobId + '"' + (view.open ? '' : ' hidden') + '>' + (view.open ? jobQueuePanelHtml(job, view) : '') + '</div></article>';
    }
    function queueBlocksNewJobs(job) {
        return !!job && (job.status === "queued" || job.status === "running"
            || (job.status === "paused" && !!job.worker_active));
    }
    function hasActiveQueue(exceptId) {
        return Object.keys(state.jobs).some(function (id) {
            return (exceptId === undefined || String(id) !== String(exceptId)) && queueBlocksNewJobs(state.jobs[id]);
        });
    }
    function renderJobs(jobs) {
        state.jobs = {};
        (jobs || []).forEach(function (job) { state.jobs[job.id] = job; });
        const html = (jobs || []).map(renderJobCard);
        $("#jobList").html(html.length ? html.join("") : '<div class="job-empty">صفی ثبت نشده است. ارسال دسته‌ای بعد از تأیید در همین‌جا ذخیره می‌شود.</div>');
        const active = hasActiveQueue() || state.bulkRunning || state.busy;
        $("#sendSelected, #sendFiltered, #sendFailed").prop("disabled", active);
    }
    async function loadJobs() {
        const res = await api("jobs", {}, "POST", 30000);
        if (res.status === "ok") {
            renderJobs(res.jobs || []);
            Object.keys(state.jobQueueViews).forEach(function (jobId) {
                const view = state.jobQueueViews[jobId];
                if (view.open && !view.loading && state.jobs[jobId]) loadJobQueue(jobId, view.page, false);
            });
        } else {
            $("#jobList").html('<div class="job-empty">خواندن صف‌ها ناموفق بود: ' + esc(res.message || "خطای نامشخص") + '</div>');
        }
        return res;
    }
    function updateBulkFromJob(job, startMessage) {
        if (!job) return;
        state.bulkJobId = parseInt(job.id, 10) || 0;
        const total = parseInt(job.total, 10) || 0;
        const done = parseInt(job.done, 10) || 0;
        setBulkProgress(done, total);
        $("#bulkOk").text(fa(job.ok));
        $("#bulkExists").text(fa(job.exists));
        $("#bulkSkipped").text(fa(job.skipped));
        $("#bulkFail").text(fa(job.failed));
        $("#bulkWarn").text(fa(job.warnings));
        const title = job.current_title ? esc(job.current_title) : "";
        if (job.processing && job.current_id) {
            $("#bulkCurrentPost").html('<span class="bulk-current-dot"></span><span>در حال پردازش #' + fa(job.current_id) + ' — ' + title + '</span>');
        } else if (job.queued > 0) {
            $("#bulkCurrentPost").html('<span class="bulk-current-dot"></span><span>' + fa(job.queued) + ' مورد در صف امن سرور مانده است.</span>');
        } else if (job.status === "complete") {
            $("#bulkCurrentPost").html('<span class="bulk-current-check">✓</span><span>' + fa(job.ok) + ' ثبت شد، ' + fa(job.exists) + ' تکراری، ' + fa(job.skipped) + ' رد شد، ' + fa(job.failed) + ' ناموفق، ' + fa(job.warnings) + ' هشدار.</span>');
        }
        const active = job.status === "queued" || job.status === "running";
        state.bulkRunning = active;
        if (job.status === "paused") {
            $("#bulkStatus").text(job.worker_active
                ? (job.processing > 0
                    ? "درخواست توقف ثبت شد؛ آیتم جاری در حال پایان است و پس از آن صف متوقف می‌شود."
                    : "توقف امن در حال نهایی‌شدن است؛ پس از آزادشدن worker می‌توانید صف تازه بسازید.")
                : ("صف متوقف شد؛ " + fa(job.done) + ' از ' + fa(job.total) + ' مورد تکمیل شده است. می‌توانید بعداً ادامه دهید.'));
        } else if (job.status === "complete") {
            $("#bulkStatus").text("پردازش سمت سرور کامل شد." + (job.failed ? ' ' + fa(job.failed) + ' مورد ناموفق ماند.' : "") + (job.last_error ? " " + job.last_error : ""));
        } else if (job.status === "failed") {
            $("#bulkStatus").text("worker متوقف شد؛ پیشرفت در دیتابیس حفظ شده است. از «بازیابی» صف را ادامه دهید.");
        } else if (job.status === "running" && !job.worker_active) {
            $("#bulkStatus").text("صف در دیتابیس امن است؛ worker پاسخ نمی‌دهد و تلاش بازیابی انجام می‌شود." + (job.last_error ? " " + job.last_error : ""));
        } else {
            $("#bulkStatus").text(startMessage || (job.worker_active ? "سرور در حال پردازش است؛ این پنجره را می‌توانید ببندید." : "صف ذخیره شد؛ اتصال worker در حال بازیابی است."));
        }
        $("#bulkStop").prop("hidden", !active).prop("disabled", false).text("توقف بعد از آیتم جاری");
        $("#bulkFinish").prop("hidden", active);
        const canResume = !!job.can_resume && !hasActiveQueue(job.id);
        $("#bulkResume").prop("hidden", !canResume).text(job.status === "complete" && job.failed ? "تلاش دوباره‌ی خطاها" : "ادامه‌ی صف").attr("data-retry", job.status === "complete" && job.failed ? "1" : "0");
        if (job.status === "complete" || job.status === "paused" || job.status === "failed") {
            state.bulkRunning = false;
            loadStats();
            loadList(state.filters.page);
        }
        renderJobs([job].concat(Object.keys(state.jobs).map(function (id) { return state.jobs[id]; }).filter(function (other) { return String(other.id) !== String(job.id); })));
    }
    function watchJob(jobId, showModal) {
        jobId = parseInt(jobId, 10) || 0;
        if (!jobId) return;
        if (state.jobPollTimer) clearInterval(state.jobPollTimer);
        state.bulkJobId = jobId;
        if (showModal) {
            $("#bulkModal").addClass("is-open").attr("aria-hidden", "false");
            $("body").addClass("modal-open");
        }
        let inFlight = false;
        const poll = async function () {
            if (inFlight) return;
            inFlight = true;
            const res = await api("job_status", {job_id: jobId}, "POST", 30000);
            if (res.status === "ok" && res.job) {
                updateBulkFromJob(res.job);
                renderBulkIssues(res.issues || [], res.issues_total, res.issues_truncated);
                const settled = res.job.status === "complete" || res.job.status === "failed"
                    || (res.job.status === "paused" && !res.job.worker_active);
                if (settled) {
                    clearInterval(state.jobPollTimer);
                    state.jobPollTimer = null;
                    loadJobs();
                }
            } else {
                $("#bulkStatus").text("ارتباط پنل موقتاً قطع شد؛ صف ذخیره‌شده روی سرور می‌تواند ادامه پیدا کند. با بازکردن دوباره‌ی صفحه پیشرفت را ببینید.");
            }
            inFlight = false;
        };
        poll();
        state.jobPollTimer = setInterval(poll, 5000);
    }
    async function runBulk(ids, what) {
        const total = ids.length;
        if (!total) { alert("مطلبی برای ارسال نیست."); return; }
        if (state.bulkRunning || state.busy || hasActiveQueue()) { alert("یک صف در حال اجرا یا هنوز در حال توقف امن است، یا ارسال تکی در این صفحه انجام می‌شود؛ ابتدا بگذارید صف به توقف امن کامل برسد یا ارسال تمام شود. صف‌های متوقف‌شده‌ی آماده حفظ می‌شوند و مانع ساخت صف تازه نیستند."); return; }
        if (!confirm("تعداد " + total + " " + what + " در صف پایدار سرور ثبت می‌شود. پس از شروع می‌توانید تب را ببندید یا اینترنت را قطع کنید؛ پردازش و پیشرفت از داخل پنل قابل پیگیری و بازیابی است. ادامه می‌دهید؟")) return;
        openBulk(total);
        const res = await api("job_start", {ids: ids, same_title: 0}, "POST", 60000);
        if (res.status !== "ok" || !res.job) {
            state.bulkRunning = false;
            closeBulk();
            toast("error", "صف ارسال ساخته نشد", res.message || "خطای نامشخص؛ اگر ارتباط قطع شد، فهرست صف‌ها را تازه کنید.");
            loadJobs();
            return;
        }
        const startMessage = (res.message || "") + (res.ignored ? " " + fa(res.ignored) + " شناسه‌ی نامعتبر/غیرقابل ارسال کنار گذاشته شد." : "");
        updateBulkFromJob(res.job, startMessage);
        if (!res.dispatch_ok) {
            $("#bulkStatus").text(startMessage || "صف ذخیره شد؛ worker را از فهرست صف‌ها بازیابی کنید.");
        }
        await loadJobs();
        watchJob(res.job.id, true);
    }
    async function pauseJob(jobId) {
        const res = await api("job_pause", {job_id: jobId}, "POST", 30000);
        if (res.status !== "ok") { toast("error", "توقف صف انجام نشد", res.message); return; }
        if (String(state.bulkJobId) === String(jobId) && res.job) updateBulkFromJob(res.job);
        loadJobs();
    }
    async function resumeJob(jobId, retryFailed) {
        const res = await api("job_resume", {job_id: jobId, retry_failed: retryFailed ? 1 : 0}, "POST", 30000);
        if (res.status !== "ok" || !res.job) { toast("error", "ادامه‌ی صف ناموفق بود", res.message); loadJobs(); return; }
        if (!res.dispatch_ok) toast("warn", "صف ذخیره شد ولی worker شروع نشد", res.message || "از تازه‌سازی صف‌ها یا WP-Cron برای بازیابی استفاده کنید.");
        updateBulkFromJob(res.job, "صف برای ادامه به worker داده شد.");
        await loadJobs();
        watchJob(jobId, true);
    }
    function selectedIds() {
        return $(".row-check:checked").closest(".post-item").map(function () { return parseInt($(this).attr("data-id"), 10); }).get();
    }
    function updateSelected() {
        const n = selectedIds().length;
        $("#sendSelected").prop("disabled", n === 0 || hasActiveQueue() || state.bulkRunning || state.busy).find("span").last().text(n ? "ارسال " + fa(n) + " انتخاب‌شده" : "ارسال انتخاب‌شده‌ها");
    }

    /* ---------- همگام‌سازی با نقشه‌ی سایت ---------- */
    async function sync(force) {
        if (state.syncing) return;
        if (force && !confirm("همه‌ی فایل‌های نقشه‌ی سایت مبدأ (ده‌ها فایل) دوباره خوانده می‌شوند؛ وضعیت ارسال‌ها و نام‌های خوانده‌شده حفظ می‌شود. ادامه می‌دهید؟")) return;
        state.syncing = true;
        state.syncStop = false;
        $("#syncBtn, #rebuildBtn, #madahiSyncBtn").prop("disabled", true);
        $("#syncCard").prop("hidden", false);
        $("#syncErrors").empty().prop("hidden", true);
        $("#syncBar").css("width", "0%");
        $("#syncDone, #syncTotal, #syncRows, #syncNew").text("0");
        $("#syncTitle").text("در حال خواندن نقشه‌ی سایت مبدأ");
        $("#syncCurrent").text("بررسی نسخه‌ی فایل‌های سرور...");
        $("#syncStop").prop("hidden", false).prop("disabled", false).text("توقف بعد از مورد جاری");
        const st = await api("stats");
        if (st.status !== "ok") {
            // خودِ stats جواب نداد (مثلاً سرور نام عملیات را نشناخت): شروع نکردن و نشان دادن گزارش سرور
            $("#syncTitle").text(st.unknown_action ? "سرور نام عملیات را نمی‌فهمد" : "به‌روزرسانی انجام نشد");
            $("#syncCurrent").text("خطا: " + st.message + (st.stray ? " — خروجی ناخواسته‌ی PHP: " + st.stray : ""));
            if (!showServerReport(st)) showSyncDetail(state.coreStale ? [{label: "توجه", text: state.coreStale, state: "error"}] : [], "error");
            finishSyncUi();
            return;
        }
        if (checkCore(st)) {
            // فایل‌های core قدیمی‌اند: شروع نکردن بهتر از خطاهای گنگ است
            $("#syncTitle").text("به‌روزرسانی انجام نشد");
            $("#syncCurrent").text("فایل‌های پوشه‌ی core روی هاست با این صفحه هم‌نسخه نیستند.");
            showSyncDetail([{label: "توجه", text: state.coreStale, state: "error"}, {label: "بررسی", text: "بعد از آپلود، آدرس full-archive/index.php?bmfa=stats را در مرورگر باز کنید؛ باید در پاسخ «\"version\":" + cfg.version + "» دیده شود.", state: "info"}], "error");
            finishSyncUi();
            return;
        }
        $("#syncCurrent").text("خواندن فهرست فایل‌های نقشه (sitemap.xml)...");
        const plan = await api("plan", {force: force ? 1 : 0}, "POST", 300000);
        if (plan.status !== "ok") {
            $("#syncCurrent").text("خطا: " + plan.message + (plan.stray ? " — خروجی ناخواسته‌ی PHP: " + plan.stray : ""));
            $("#syncTitle").text("نقشه‌ی سایت خوانده نشد");
            const detail = (plan.detail || []).slice();
            if (state.coreStale) detail.unshift({label: "توجه", text: state.coreStale, state: "error"});
            else if (!plan.detail) detail.push({label: "توجه", text: "سرور گزارش تلاش‌ها را نفرستاد؛ یعنی core/api.php یا core/fullarchive.php روی هاست هنوز نسخه‌ی قدیمی است. هر دو فایل را داخل پوشه‌ی full-archive/core جایگزین کنید.", state: "error"});
            showSyncDetail(detail, "error", "گزارش تلاش‌ها (هر آدرس با سه راه خوانده می‌شود: cURL، cURL با HTTP/1.1، HTTP وردپرس):", "برای بررسی کامل‌تر (نسخه‌ها، جدول‌ها، مقایسه با یک صفحه‌ی HTML مبدأ) دکمه‌ی «عیب‌یابی اتصال» را بزنید.");
            finishSyncUi();
            return;
        }
        const queue = plan.queue || [];
        $("#syncTotal").text(fa(queue.length));
        if (!queue.length) {
            $("#syncTitle").text("فهرست به‌روز است");
            $("#syncCurrent").text("هیچ فایل تازه یا تغییرکرده‌ای در نقشه‌ی سایت مبدأ نبود (" + fa(plan.done) + " فایل قبلاً خوانده شده).");
            $("#syncBar").css("width", "100%");
            finishSyncUi();
            return;
        }
        let rows = 0, fresh = 0, errors = 0, stopped = false, newArtists = 0;
        $("#syncErrors").attr("class", "sync-errors");
        for (let i = 0; i < queue.length; i++) {
            const sm = queue[i];
            $("#syncCurrent").text((sm.group === "artist" ? "هنرمندان: " : "پست‌ها: ") + sm.name);
            // فقط نام فایل فرستاده می‌شود (آدرس کامل را سرور از فهرست plan برمی‌دارد — بعضی فایروال‌های هاست پارامتر حاوی لینک را مسدود می‌کنند)
            const stepData = {name: sm.name, lastmod: sm.lastmod, group: sm.group};
            if (sm.url) stepData.url = sm.url; // فقط اگر سرور خودش آدرس داده باشد (سازگاری)
            const res = await api("step", stepData, "POST", 300000);
            if (res.status === "ok") { rows += res.count; fresh += res.new; if (res.group === "artist") newArtists += res.new; }
            else {
                errors++;
                $("#syncErrors").prop("hidden", false).append("<li>" + esc(sm.name + ": " + res.message) + (res.stray ? " <small>(" + esc(res.stray) + ")</small>" : "") + "</li>");
            }
            $("#syncDone").text(fa(i + 1)); $("#syncRows").text(fa(rows)); $("#syncNew").text(fa(fresh));
            $("#syncBar").css("width", Math.round((i + 1) / queue.length * 100) + "%");
            if (state.syncStop && i < queue.length - 1) { stopped = true; break; }
        }
        $("#syncCurrent").text("تطبیق هنرمندان و شمارش...");
        // اگر هنرمند تازه اضافه شده، ردیف‌های قبلاً بی‌هنرمند هم دوباره تطبیق داده می‌شوند (all=1)
        const fin = await api("finish", {all: newArtists > 0 || force ? 1 : 0}, "POST", 300000);
        if (fin.status === "ok") renderStats(fin.stats);
        $("#syncTitle").text(stopped ? "خواندن متوقف شد (ادامه با «به‌روزرسانی فهرست»)" : (errors ? "خواندن با چند خطا تمام شد" : "فهرست به‌روز شد"));
        $("#syncCurrent").text(fa(rows) + " آدرس خوانده شد، " + fa(fresh) + " ردیف تازه" + (fin.status === "ok" && fin.matched > 0 ? "، " + fa(fin.matched) + " ردیف دیگر به هنرمند وصل شد" : "") + (fin.status === "ok" ? "، " + fa(fin.artists_with_items) + " هنرمند دارای اثر" : "، تطبیق هنرمندان انجام نشد: " + fin.message) + (errors ? "، " + fa(errors) + " فایل خطا داد" : "") + ".");
        finishSyncUi();
        loadList(1);
    }
    /* ---------- همگام‌سازی آرشیو دسته‌ی religious (صفحه‌به‌صفحه) ---------- */
    async function syncMadahi() {
        if (state.syncing) return;
        if (!confirm("آرشیو /genre/religious کامل صفحه‌به‌صفحه خوانده می‌شود. ردیف‌های تازه یا موجود در فهرست محلی به‌عنوان مداحی علامت می‌خورند؛ وضعیت ارسال‌ها حفظ می‌شود و هیچ پستی ساخته یا منتشر نمی‌شود. ادامه می‌دهید؟")) return;
        state.syncing = true;
        state.syncStop = false;
        $("#syncBtn, #rebuildBtn, #madahiSyncBtn, #diagBtn").prop("disabled", true);
        $("#syncCard").prop("hidden", false);
        $("#syncErrors").empty().prop("hidden", true).attr("class", "sync-errors");
        $("#syncBar").css("width", "0%");
        $("#syncDone, #syncRows, #syncNew").text("0");
        $("#syncTotal").text("؟");
        $("#syncTitle").text("در حال خواندن آرشیو مداحی / religious");
        $("#syncCurrent").text("بررسی نسخه‌ی فایل‌های سرور...");
        $("#syncStop").prop("hidden", false).prop("disabled", false).text("توقف بعد از صفحه‌ی جاری");

        const st = await api("stats");
        if (st.status !== "ok" || checkCore(st)) {
            $("#syncTitle").text("خواندن آرشیو مداحی شروع نشد");
            $("#syncCurrent").text(st.status !== "ok" ? ("خطا: " + (st.message || "آمار سرور خوانده نشد")) : "فایل‌های core روی هاست با این صفحه هم‌نسخه نیستند.");
            if (st.status !== "ok") showServerReport(st);
            finishSyncUi();
            return;
        }

        let pages = 0, rows = 0, fresh = 0, updated = 0;
        const seenSignatures = new Set();
        let done = false, stopped = false, error = "";
        const maxPages = 250;
        for (let page = 1; page <= maxPages; page++) {
            if (state.syncStop && pages > 0) { stopped = true; break; }
            $("#syncCurrent").text("آرشیو مذهبی — صفحه‌ی " + fa(page));
            const res = await api("madahi_step", {page: page}, "POST", 60000);
            if (res.status !== "ok") {
                error = "صفحه‌ی " + fa(page) + ": " + (res.message || "خطای نامشخص");
                $("#syncErrors").prop("hidden", false).append("<li>" + esc(error) + "</li>");
                break;
            }
            if (res.done) { done = true; break; }
            if (!res.count) {
                error = "صفحه‌ی " + fa(page) + " ردیفی برنگرداند؛ برای جلوگیری از پایان زودهنگام، ادامه متوقف شد.";
                $("#syncErrors").prop("hidden", false).append("<li>" + esc(error) + "</li>");
                break;
            }
            if (res.signature && seenSignatures.has(res.signature)) {
                error = "صفحه‌ی " + fa(page) + " آیتم‌های صفحه‌ای را که پیش‌تر خوانده شد دوباره برگرداند؛ مسیر صفحه‌بندی را بررسی کنید.";
                $("#syncErrors").prop("hidden", false).append("<li>" + esc(error) + "</li>");
                break;
            }
            if (res.signature) seenSignatures.add(res.signature);
            pages++;
            rows += parseInt(res.count, 10) || 0;
            fresh += parseInt(res.new, 10) || 0;
            updated += parseInt(res.updated, 10) || 0;
            $("#syncDone").text(fa(pages));
            $("#syncRows").text(fa(rows));
            $("#syncNew").text(fa(fresh));
            $("#syncBar").css("width", Math.min(94, 4 + pages * 4) + "%");
            if (state.syncStop) { stopped = true; break; }
        }
        if (pages >= maxPages && !done && !stopped && !error) {
            error = "به سقف ایمنیِ " + fa(maxPages) + " صفحه رسیدیم؛ برای تأیید ادامه‌ی آرشیو صفحه‌بندی منبع را بررسی کنید.";
            $("#syncErrors").prop("hidden", false).append("<li>" + esc(error) + "</li>");
        }
        if (done) {
            $("#syncTitle").text("آرشیو مذهبی کامل خوانده شد");
            $("#syncBar").css("width", "100%");
        } else if (stopped) {
            $("#syncTitle").text("خواندن آرشیو مذهبی متوقف شد؛ اجرای دوباره امن است");
        } else if (error) {
            $("#syncTitle").text("آرشیو مذهبی ناقص ماند");
        }
        $("#syncCurrent").text(fa(pages) + " صفحه، " + fa(rows) + " ردیف خوانده شد؛ " + fa(fresh) + " تازه و " + fa(updated) + " ردیف موجود به‌روز شد. وضعیت ارسال‌ها حفظ شد؛ هیچ پستی منتشر نشد." + (stopped ? " (متوقف‌شده)" : ""));
        if (pages > 0) {
            state.filters.kind = "madahi";
            state.filters.status = "all";
            $("#fKind").val("madahi");
            $("#fStatus").val("all");
        }
        finishSyncUi();
        if (pages > 0) loadList(1);
    }

    function finishSyncUi() {
        state.syncing = false;
        $("#syncBtn, #rebuildBtn, #madahiSyncBtn, #diagBtn").prop("disabled", false);
        $("#syncStop").prop("hidden", true);
        loadStats();
    }
    // فهرست جزئیات زیر کارت همگام‌سازی (گزارش تلاش‌ها / عیب‌یابی)؛ lines: رشته یا {label, text, state}
    function showSyncDetail(lines, cls, intro, outro) {
        const $box = $("#syncErrors").empty().attr("class", "sync-errors " + (cls || "")).prop("hidden", true);
        if (!lines || !lines.length) return;
        if (intro) $box.append('<li class="sync-detail-intro">' + esc(intro) + "</li>");
        lines.forEach(function (line) {
            if (typeof line === "string") { $box.append("<li>" + esc(line) + "</li>"); return; }
            $box.append('<li class="st-' + esc(line.state || "info") + '"><b>' + esc(line.label || "") + ":</b> " + esc(line.text || "") + "</li>");
        });
        if (outro) $box.append('<li class="sync-detail-intro">' + esc(outro) + "</li>");
        $box.prop("hidden", false);
    }
    // عیب‌یابی اتصال سرور به سایت مبدأ (index.php?bmfa=diag) — نتیجه در همان کارت همگام‌سازی
    async function runDiag() {
        if (state.syncing) return;
        state.syncing = true;
        $("#syncBtn, #rebuildBtn, #madahiSyncBtn, #diagBtn").prop("disabled", true);
        $("#syncCard").prop("hidden", false);
        $("#syncErrors").empty().prop("hidden", true);
        $("#syncBar").css("width", "0%");
        $("#syncStop").prop("hidden", true);
        $("#syncTitle").text("عیب‌یابی اتصال به سایت مبدأ");
        $("#syncCurrent").text("در حال بررسی (چند آدرس با چند راه خوانده می‌شود؛ ممکن است تا یک دقیقه طول بکشد)...");
        const res = await api("diag", {}, "POST", 300000);
        if (res.status !== "ok") {
            $("#syncCurrent").text("عیب‌یابی انجام نشد: " + res.message + (res.stray ? " — " + res.stray : ""));
            if (!showServerReport(res) && state.coreStale) showSyncDetail([{label: "توجه", text: state.coreStale, state: "error"}], "error");
        } else {
            $("#syncBar").css("width", "100%");
            $("#syncCurrent").text(res.ok ? "نقشه‌ی سایت مبدأ از این سرور خوانده می‌شود؛ حالا «به‌روزرسانی فهرست» را بزنید." : "نقشه‌ی سایت مبدأ از این سرور خوانده نمی‌شود — جزئیات:");
            const lines = (res.lines || []).slice();
            if (state.coreStale) lines.unshift({label: "توجه", text: state.coreStale, state: "error"});
            showSyncDetail(lines, res.ok && !state.coreStale ? "ok" : "error");
        }
        state.syncing = false;
        $("#syncBtn, #rebuildBtn, #madahiSyncBtn, #diagBtn").prop("disabled", false);
    }

    /* ---------- هنرمند: پیشنهاد و خواندن فهرست‌ها ---------- */
    let suggestTimer = null;
    function suggestArtists(q) {
        api("artists", {q: q}).then(function (res) {
            const $box = $("#artistSuggest");
            if (res.status !== "ok" || !res.artists || !res.artists.length) { $box.prop("hidden", true).empty(); return; }
            $box.html(res.artists.map(function (a) {
                return '<button type="button" class="suggest-item" data-slug="' + esc(a.slug) + '">' +
                    (a.image ? '<img src="' + esc(a.image) + '" alt="" loading="lazy">' : '<span class="suggest-avatar">☺</span>') +
                    "<span><strong>" + esc(a.name_fa || a.name_en) + "</strong><small>" + esc(a.slug) + " · " + fa(a.items) + " اثر</small></span></button>";
            }).join("")).prop("hidden", false);
        });
    }
    function pickArtist(slug) {
        $("#fArtist").val(slug);
        $("#artistSuggest").prop("hidden", true).empty();
        state.filters.artist = slug;
        state.filters.id = 0;
        readFilters();
        loadList(1);
    }
    function enrichArtist() {
        const slug = state.filters.artist;
        if (!slug || state.busy) return;
        state.busy = true;
        $("#enrichBtn").prop("disabled", true).text("در حال خواندن فهرست‌های مبدأ...");
        api("enrich", {slug: slug}, "POST", 180000).then(function (res) {
            toast(res.status === "ok" ? "ok" : "error", res.status === "ok" ? "فهرست‌های هنرمند خوانده شد" : "فهرست‌های هنرمند خوانده نشد", res.message);
            if (res.status === "ok" && res.types) {
                const parts = [];
                $.each(res.types, function (k, n) { if (n) parts.push(fa(n) + " " + KINDS[k]); });
                if (parts.length) $("#resultBlock .result-message small").text(res.message + " — " + parts.join("، "));
            }
            loadList(state.filters.page);
            loadStats();
        }).finally(function () {
            state.busy = false;
            $("#enrichBtn").prop("disabled", false).text("⤓ خواندن فهرست‌های هنرمند از مبدأ");
        });
    }
    function probeItem($item) {
        if (state.busy) return;
        const id = parseInt($item.attr("data-id"), 10);
        state.busy = true;
        $item.addClass("is-sending");
        api("probe", {id: id}, "POST", 90000).then(function (res) {
            if (res.status !== "ok") { toast("error", "صفحه خوانده نشد", res.message); return; }
            const row = res.row || state.rows[id];
            toast("info", (res.label || "") + (res.sendable ? "" : " — قابل ارسال نیست") + ": " + (row ? rowTitle(row) : ""),
                [res.artist_en && res.song_en ? res.song_en + " — " + res.artist_en : "", res.date ? "تاریخ انتشار: " + res.date : "", res.has_file ? "فایل 320/128 دارد" : "", res.album_url ? "آلبوم: " + res.album_url : ""].filter(Boolean).join(" · "));
            applyRowResult(id, res, false); // فقط به‌روزرسانی ردیف؛ بدون هایلایت «ارسال شد»
        }).finally(function () {
            state.busy = false;
            $item.removeClass("is-sending");
        });
    }

    /* ---------- رویدادها ---------- */
    $(function () {
        // فیلترها از آدرس صفحه
        const p = new URLSearchParams(window.location.search);
        if (p.get("q")) { state.filters.q = p.get("q"); $("#fQ").val(state.filters.q); }
        if (p.get("artist")) { state.filters.artist = p.get("artist").toLowerCase(); $("#fArtist").val(state.filters.artist); }
        if (p.get("kind")) { state.filters.kind = p.get("kind"); $("#fKind").val(state.filters.kind); }
        if (p.get("status")) { state.filters.status = p.get("status"); $("#fStatus").val(state.filters.status); }
        if (p.get("sort")) { state.filters.sort = p.get("sort"); $("#fSort").val(state.filters.sort); }
        if (p.get("page")) state.filters.page = parseInt(p.get("page"), 10) || 1;
        if (p.get("id")) state.filters.id = parseInt(p.get("id"), 10) || 0;
        if (!$("#fKind").val()) $("#fKind").val("all");
        if (!$("#fStatus").val()) $("#fStatus").val("all");
        if (!$("#fSort").val()) $("#fSort").val("newest");
        try {
            const savedBulkLimit = Number(window.localStorage.getItem("bmfaFullArchiveBulkLimit"));
            if (Number.isInteger(savedBulkLimit) && savedBulkLimit >= 1 && savedBulkLimit <= 2000) $("#bulkLimit").val(savedBulkLimit);
        } catch (e) {}

        checkCore(null);
        renderStats(cfg.stats);
        if (cfg.ready) loadList(state.filters.page);
        loadJobs();
        state.jobsRefreshTimer = setInterval(loadJobs, 30000);

        $("#applyBtn").on("click", applyFilters);
        $("#fQ, #fArtist").on("keydown", function (e) { if (e.key === "Enter") { e.preventDefault(); $("#artistSuggest").prop("hidden", true); applyFilters(); } });
        $("#fKind, #fStatus, #fSort, #fPer").on("change", applyFilters);
        $(".clear-input").on("click", function () {
            const $in = $("#" + $(this).attr("data-for"));
            $in.val("").focus();
            if ($in.attr("id") === "fArtist") { state.filters.artist = ""; }
            applyFilters();
        });
        $("#kindChips").on("click", ".kind-chip", function () {
            const k = $(this).attr("data-kind");
            $("#fKind").val(state.filters.kind === k ? "all" : k);
            applyFilters();
        });
        $("#pager").on("click", ".pager-btn", function () {
            loadList(parseInt($(this).attr("data-page"), 10));
            $("html, body").animate({scrollTop: $(".list-card").offset().top - 90}, 300);
        });

        // هنرمند
        $("#fArtist").on("input", function () {
            const q = $.trim($(this).val());
            clearTimeout(suggestTimer);
            if (q.length < 2) { $("#artistSuggest").prop("hidden", true); return; }
            suggestTimer = setTimeout(function () { suggestArtists(q); }, 250);
        }).on("focus", function () {
            if ($("#artistSuggest").children().length) $("#artistSuggest").prop("hidden", false);
        });
        $("#artistSuggest").on("click", ".suggest-item", function () { pickArtist($(this).attr("data-slug")); });
        $(document).on("click", function (e) {
            if (!$(e.target).closest(".artist-wrap").length) $("#artistSuggest").prop("hidden", true);
        });
        $("#postList").on("click", ".meta-artist", function (e) { e.preventDefault(); pickArtist($(this).attr("data-slug")); });
        $("#chipClear").on("click", function () { $("#fArtist").val(""); state.filters.artist = ""; applyFilters(); });
        $("#enrichBtn").on("click", enrichArtist);

        // ارسال
        $("#postList").on("click", ".send-post", function (e) { e.preventDefault(); sendSingle($(this).closest(".post-item")); });
        $("#postList").on("click", ".probe-post", function (e) { e.preventDefault(); probeItem($(this).closest(".post-item")); });
        $("#postList").on("change", ".row-check", updateSelected);
        $("#selectAll").on("change", function () {
            $(".row-check:not(:disabled)").prop("checked", this.checked);
            updateSelected();
        });
        $("#resultBlock").on("click", ".goto-id", function (e) {
            e.preventDefault();
            state.filters.id = parseInt($(this).attr("data-id"), 10) || 0;
            loadList(1);
            $("html, body").animate({scrollTop: $(".list-card").offset().top - 90}, 300);
        });
        $("#refreshJobs").on("click", loadJobs);
        $("#jobList").on("click", ".job-watch", function () { watchJob($(this).attr("data-job"), true); });
        $("#jobList").on("click", ".job-pause", function () { pauseJob($(this).attr("data-job")); });
        $("#jobList").on("click", ".job-resume", function () { resumeJob($(this).attr("data-job"), $(this).attr("data-retry") === "1"); });
        $("#jobList").on("click", ".job-queue-toggle", function () {
            const jobId = parseInt($(this).attr("data-job"), 10) || 0;
            const view = jobQueueView(jobId);
            view.open = !view.open;
            updateJobQueuePanel(jobId);
            if (view.open) loadJobQueue(jobId, view.page, true);
        });
        $("#jobList").on("click", ".job-queue-refresh", function () { loadJobQueue($(this).attr("data-job"), null, true); });
        $("#jobList").on("click", ".job-queue-page", function () { loadJobQueue($(this).attr("data-job"), $(this).attr("data-page"), true); });
        $("#jobList").on("click", ".job-queue-remove", function () { skipJobQueueItem($(this).attr("data-job"), $(this).attr("data-item"), this); });
        $("#sendSelected").on("click", function () {
            if (state.bulkRunning || state.busy) return;
            runBulk(selectedIds(), "مطلب انتخاب‌شده");
        });
        $("#sendFailed").on("click", function () {
            if (state.bulkRunning || state.busy) return;
            runBulk($(".post-item.st-failed").map(function () { return parseInt($(this).attr("data-id"), 10); }).get(), "مطلب ناموفق این صفحه");
        });
        $("#bulkLimit").on("change", function () {
            const value = Number(this.value);
            if (Number.isInteger(value) && value >= 1 && value <= 2000) {
                try { window.localStorage.setItem("bmfaFullArchiveBulkLimit", String(value)); } catch (e) {}
            }
        });
        $("#sendFiltered").on("click", function () {
            if (state.bulkRunning || state.busy) return;
            const limitInput = $("#bulkLimit")[0];
            const limit = Number(limitInput.value);
            if (!limitInput.checkValidity() || !Number.isInteger(limit) || limit < 1 || limit > 2000) {
                toast("warn", "تعداد نامعتبر است", "برای هر صف یک عدد صحیح بین ۱ تا ۲۰۰۰ وارد کنید.");
                limitInput.focus();
                return;
            }
            readFilters();
            const f = $.extend({}, state.filters, {limit: limit, sort: state.filters.sort === "oldest" ? "oldest" : "newest"});
            api("ids", f).then(function (res) {
                if (res.status !== "ok") { toast("error", "فهرست ارسال گرفته نشد", res.message); return; }
                runBulk(res.ids || [], "مطلب ارسال‌نشده‌ی این فیلتر (حداکثر " + fa(limit) + "، " + (f.sort === "oldest" ? "از قدیمی‌ترین" : "از جدیدترین") + ")").then(function () { loadList(state.filters.page); });
            });
        });

        // دسته‌ای
        $("#bulkStop").on("click", function () {
            const id = state.bulkJobId;
            if (!id || !state.bulkRunning) return;
            $(this).prop("disabled", true).text("درخواست توقف ثبت می‌شود...");
            pauseJob(id);
        });
        $("#bulkResume").on("click", function () { resumeJob(state.bulkJobId, $(this).attr("data-retry") === "1"); });
        $("#bulkFinish, #bulkClose").on("click", closeBulk);
        $("#bulkModal .bulk-modal-backdrop").on("click", closeBulk);
        $(document).on("keydown", function (e) { if (e.key === "Escape") closeBulk(); });

        // همگام‌سازی
        $("#syncBtn").on("click", function () { sync(false); });
        $("#rebuildBtn").on("click", function () { sync(true); });
        $("#madahiSyncBtn").on("click", syncMadahi);
        $("#diagBtn").on("click", runDiag);
        $("#syncStop").on("click", function () {
            if (!state.syncing) return;
            state.syncStop = true;
            $(this).prop("disabled", true).text("بعد از مورد جاری متوقف می‌شود...");
        });

        window.addEventListener("beforeunload", function (e) {
            if (state.syncing || state.busy) { e.preventDefault(); e.returnValue = ""; }
        });
    });
})(jQuery);
