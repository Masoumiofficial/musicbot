/**
 * فول آرشیو — منطق صفحه (jQuery)
 *  - همگام‌سازی فهرست با نقشه‌ی سایت مبدأ (plan → step × n → finish) با نوار پیشرفت و امکان توقف
 *  - فیلتر / جست‌وجو / صفحه‌بندی فهرست (index.php?bmfa=list → core/api.php)
 *  - ارسال تکی، انتخاب‌شده‌ها، ناموفق‌ها و «همه‌ی ارسال‌نشده‌های فیلتر جاری» با پنجره‌ی پیشرفت
 *  - بررسی یک آیتم (probe) و خواندن فهرست‌های یک هنرمند از مبدأ (enrich)
 */
// BMFA_APP_VERSION 5 — شماره‌ی نسخه‌ی این فایل؛ core/api.php آن را از متن فایل می‌خواند (باید با BMFA_API_VERSION یکی باشد)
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
    const SEND_TIMEOUTS = {music: 600000, "": 600000, video: 1500000, album: 1800000, podcast: 900000, remix: 600000, madahi: 600000, track: 600000, playlist: 600000};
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
        bulkStop: false,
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

    /* ---------- ارسال دسته‌ای ---------- */
    function setBulkProgress(done, total) {
        const v = total ? Math.round(done / total * 100) : 0;
        $("#bulkBar").css("width", v + "%");
        $("#bulkPercent").text(v + "%");
        $("#bulkCurrent").text(fa(done));
        $("#bulkTotal").text(fa(total));
    }
    function openBulk(total) {
        state.bulkRunning = true;
        state.bulkStop = false;
        $("#bulkModal").addClass("is-open").attr("aria-hidden", "false");
        $("body").addClass("modal-open");
        $("#bulkFinish").prop("hidden", true);
        $("#bulkStop").prop("hidden", false).prop("disabled", false).text("توقف بعد از مطلب جاری");
        $("#bulkClose").hide();
        $("#bulkOk, #bulkExists, #bulkSkipped, #bulkFail").text("0");
        $("#bulkFailedList").empty();
        $("#bulkFailed").prop("hidden", true);
        setBulkProgress(0, total);
        $("#bulkStatus").text("مطالب تک‌به‌تک و پشت‌سرهم ارسال می‌شوند؛ نوع هر مطلب از خود صفحه‌ی مبدأ تشخیص داده می‌شود (تک‌آهنگ → ربات، بقیه → پست‌ساز).");
        $("#bulkCurrentPost").html('<span class="bulk-current-dot"></span><span>آماده‌سازی ارسال...</span>');
    }
    function closeBulk() {
        if (state.bulkRunning) return;
        $("#bulkModal").removeClass("is-open").attr("aria-hidden", "true");
        $("body").removeClass("modal-open");
    }
    function addFailed(n, title, message) {
        $("#bulkFailed").prop("hidden", false);
        $("#bulkFailedList").append("<li><b>" + fa(n) + ".</b> " + esc(title) + "<small>" + esc(message || "خطای نامشخص") + "</small></li>");
    }
    async function runBulk(ids, what) {
        const total = ids.length;
        if (!total) { alert("مطلبی برای ارسال نیست."); return; }
        if (!confirm("تعداد " + total + " " + what + " به‌صورت تکی و پشت‌سرهم ارسال می‌شود. ادامه می‌دهید؟")) return;
        openBulk(total);
        const counts = {ok: 0, exists: 0, skipped: 0, error: 0, warn: 0};
        let done = 0, stopped = false;
        for (let i = 0; i < ids.length; i++) {
            const id = ids[i];
            const row = state.rows[id];
            $("#bulkCurrentPost").html('<span class="bulk-current-dot"></span><span>' + esc(row ? rowTitle(row) : "#" + id) + "</span>");
            const res = await sendOne(id, false);
            const title = res.title || (row ? rowTitle(row) : "#" + id);
            showSendResult(res);
            applyRowResult(id, res);
            if (res.status === "ok") { counts.ok++; if (res.warning) { counts.warn++; addFailed(i + 1, title, "⚠ " + res.warning); } }
            else if (res.status === "exists") counts.exists++;
            else if (res.status === "skipped") { counts.skipped++; addFailed(i + 1, title, "رد شد: " + (res.message || "")); }
            else { counts.error++; addFailed(i + 1, title, res.message); }
            done = i + 1;
            $("#bulkOk").text(fa(counts.ok)); $("#bulkExists").text(fa(counts.exists)); $("#bulkSkipped").text(fa(counts.skipped)); $("#bulkFail").text(fa(counts.error));
            setBulkProgress(done, total);
            if (state.bulkStop && i < ids.length - 1) { stopped = true; break; }
        }
        state.bulkRunning = false;
        $("#bulkStatus").text(stopped ? "ارسال متوقف شد. " + fa(done) + " از " + fa(total) + " مطلب پردازش شد." : "عملیات ارسال به پایان رسید.");
        $("#bulkCurrentPost").html('<span class="bulk-current-check">✓</span><span>' + fa(counts.ok) + " ثبت شد" + (counts.warn ? " (" + fa(counts.warn) + " مورد بدون فایل)" : "") + "، " + fa(counts.exists) + " تکراری، " + fa(counts.skipped) + " رد شد، " + fa(counts.error) + " خطا" + (stopped ? " (ناتمام)" : "") + "</span>");
        $("#bulkStop").prop("hidden", true);
        $("#bulkFinish").prop("hidden", false);
        $("#bulkClose").show();
        loadStats();
    }
    function selectedIds() {
        return $(".row-check:checked").closest(".post-item").map(function () { return parseInt($(this).attr("data-id"), 10); }).get();
    }
    function updateSelected() {
        const n = selectedIds().length;
        $("#sendSelected").prop("disabled", n === 0).find("span").last().text(n ? "ارسال " + fa(n) + " انتخاب‌شده" : "ارسال انتخاب‌شده‌ها");
    }

    /* ---------- همگام‌سازی با نقشه‌ی سایت ---------- */
    async function sync(force) {
        if (state.syncing) return;
        if (force && !confirm("همه‌ی فایل‌های نقشه‌ی سایت مبدأ (ده‌ها فایل) دوباره خوانده می‌شوند؛ وضعیت ارسال‌ها و نام‌های خوانده‌شده حفظ می‌شود. ادامه می‌دهید؟")) return;
        state.syncing = true;
        state.syncStop = false;
        $("#syncBtn, #rebuildBtn").prop("disabled", true);
        $("#syncCard").prop("hidden", false);
        $("#syncErrors").empty().prop("hidden", true);
        $("#syncBar").css("width", "0%");
        $("#syncDone, #syncTotal, #syncRows, #syncNew").text("0");
        $("#syncTitle").text("در حال خواندن نقشه‌ی سایت مبدأ");
        $("#syncCurrent").text("بررسی نسخه‌ی فایل‌های سرور...");
        $("#syncStop").prop("hidden", false).prop("disabled", false).text("توقف بعد از فایل جاری");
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
    function finishSyncUi() {
        state.syncing = false;
        $("#syncBtn, #rebuildBtn, #diagBtn").prop("disabled", false);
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
        $("#syncBtn, #rebuildBtn, #diagBtn").prop("disabled", true);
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
        $("#syncBtn, #rebuildBtn, #diagBtn").prop("disabled", false);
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

        checkCore(null);
        renderStats(cfg.stats);
        if (cfg.ready) loadList(state.filters.page);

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
        $("#sendSelected").on("click", function () {
            if (state.bulkRunning || state.busy) return;
            runBulk(selectedIds(), "مطلب انتخاب‌شده");
        });
        $("#sendFailed").on("click", function () {
            if (state.bulkRunning || state.busy) return;
            runBulk($(".post-item.st-failed").map(function () { return parseInt($(this).attr("data-id"), 10); }).get(), "مطلب ناموفق این صفحه");
        });
        $("#sendFiltered").on("click", function () {
            if (state.bulkRunning || state.busy) return;
            readFilters();
            const limit = parseInt($("#bulkLimit").val(), 10) || 100;
            const f = $.extend({}, state.filters, {limit: limit, sort: state.filters.sort === "oldest" ? "oldest" : "newest"});
            api("ids", f).then(function (res) {
                if (res.status !== "ok") { toast("error", "فهرست ارسال گرفته نشد", res.message); return; }
                runBulk(res.ids || [], "مطلب ارسال‌نشده‌ی این فیلتر (حداکثر " + fa(limit) + "، " + (f.sort === "oldest" ? "از قدیمی‌ترین" : "از جدیدترین") + ")").then(function () { loadList(state.filters.page); });
            });
        });

        // دسته‌ای
        $("#bulkStop").on("click", function () {
            if (!state.bulkRunning) return;
            state.bulkStop = true;
            $(this).prop("disabled", true).text("بعد از مطلب جاری متوقف می‌شود...");
        });
        $("#bulkFinish, #bulkClose").on("click", closeBulk);
        $("#bulkModal .bulk-modal-backdrop").on("click", function () { if (!state.bulkRunning) closeBulk(); });
        $(document).on("keydown", function (e) { if (e.key === "Escape" && !state.bulkRunning) closeBulk(); });

        // همگام‌سازی
        $("#syncBtn").on("click", function () { sync(false); });
        $("#rebuildBtn").on("click", function () { sync(true); });
        $("#diagBtn").on("click", runDiag);
        $("#syncStop").on("click", function () {
            if (!state.syncing) return;
            state.syncStop = true;
            $(this).prop("disabled", true).text("بعد از فایل جاری متوقف می‌شود...");
        });

        window.addEventListener("beforeunload", function (e) {
            if (state.bulkRunning || state.syncing || state.busy) { e.preventDefault(); e.returnValue = ""; }
        });
    });
})(jQuery);
