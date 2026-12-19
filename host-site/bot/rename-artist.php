<?php
/**
 * Rename one artist term without changing its slug or post assignments.
 *
 * Example:
 *   rename-artist.php?slug=amir-tataloo&name=%D8%A7%D9%85%DB%8C%D8%B1%20%D8%AA%D8%AA%D9%84%D9%88
 * Shows a preview first. A confirmed POST updates the term name and, optionally,
 * replaces the old term name in associated post titles, content, and artist/SEO meta.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
bm_require_auth();

require_once dirname(__DIR__) . '/wp-load.php';
set_time_limit(0);

header('Content-Type: text/html; charset=utf-8');

function bmr_h($text) {
    return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
}

function bmr_taxonomy($configured) {
    foreach (array_unique(array_filter([sanitize_key((string) $configured), 'artist', 'singer'])) as $tax) {
        if (taxonomy_exists($tax)) {
            return $tax;
        }
    }
    return '';
}

/** Verify that browser-origin headers, when present, belong to this site. */
function bmr_same_origin() {
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    foreach (['HTTP_ORIGIN', 'HTTP_REFERER'] as $header) {
        if (empty($_SERVER[$header])) {
            continue;
        }
        $from = strtolower((string) parse_url((string) $_SERVER[$header], PHP_URL_HOST));
        if ($from !== '' && $host !== '' && $from !== preg_replace('/:\d+$/', '', $host)) {
            return false;
        }
    }
    return true;
}

function bmr_meta_keys() {
    return [
        'artist',
        'rank_math_focus_keyword',
        'rank_math_title',
        'rank_math_description',
        '_yoast_wpseo_focuskw',
        '_yoast_wpseo_title',
        '_yoast_wpseo_metadesc',
    ];
}

function bmr_term_post_ids($term_id, $taxonomy) {
    $ids = get_objects_in_term((int) $term_id, $taxonomy);
    if (is_wp_error($ids)) {
        return ['ids' => [], 'error' => $ids->get_error_message()];
    }
    $ids = array_values(array_unique(array_map('intval', (array) $ids)));
    sort($ids, SORT_NUMERIC);
    return ['ids' => $ids, 'error' => ''];
}

/** Calculate exact text/meta replacements without writing anything. */
function bmr_post_change_plan($post, $old_name, $new_name) {
    $meta_before = [];
    $meta_after  = [];
    foreach (bmr_meta_keys() as $key) {
        $value = get_post_meta($post->ID, $key, true);
        $meta_before[$key] = $value;
        if (is_string($value) && $value !== '' && strpos($value, $old_name) !== false) {
            $meta_after[$key] = str_replace($old_name, $new_name, $value);
        }
    }

    return [
        'title_after'   => str_replace($old_name, $new_name, (string) $post->post_title),
        'content_after' => str_replace($old_name, $new_name, (string) $post->post_content),
        'meta_before'   => $meta_before,
        'meta_after'    => $meta_after,
    ];
}

/**
 * Build the visible preview and a fingerprint, so a stale preview cannot be
 * confirmed after the term, post set, titles, content, or selected meta changed.
 */
function bmr_build_preview($term, $new_name, array $post_ids) {
    $rows = [];
    $snapshot = [];
    $meta_keys = bmr_meta_keys();

    foreach ($post_ids as $post_id) {
        $post = get_post($post_id);
        if (!$post) {
            $snapshot[] = ['id' => (int) $post_id, 'missing' => true];
            continue;
        }

        $plan = bmr_post_change_plan($post, (string) $term->name, $new_name);
        $meta_hashes = [];
        foreach ($meta_keys as $key) {
            $meta_hashes[$key] = hash('sha256', serialize($plan['meta_before'][$key]));
        }
        $snapshot[] = [
            'id'           => (int) $post->ID,
            'type'         => (string) $post->post_type,
            'status'       => (string) $post->post_status,
            'post_name'    => (string) $post->post_name,
            'title'        => (string) $post->post_title,
            'content_hash' => hash('sha256', (string) $post->post_content),
            'meta_hashes'  => $meta_hashes,
        ];
        $rows[] = ['post' => $post, 'plan' => $plan];
    }

    $fingerprint_data = [
        'term_id'  => (int) $term->term_id,
        'slug'     => (string) $term->slug,
        'old_name' => (string) $term->name,
        'new_name' => (string) $new_name,
        'posts'    => $snapshot,
    ];
    $fingerprint = hash('sha256', (string) wp_json_encode($fingerprint_data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

    return ['rows' => $rows, 'fingerprint' => $fingerprint];
}

function bmr_apply_post_change_plan($post, array $plan) {
    $changed = [];
    $errors = [];
    $post_fields = ['ID' => (int) $post->ID];
    $post_labels = [];

    if ($plan['title_after'] !== (string) $post->post_title) {
        $post_fields['post_title'] = $plan['title_after'];
        $post_labels[] = 'عنوان';
    }
    if ($plan['content_after'] !== (string) $post->post_content) {
        $post_fields['post_content'] = $plan['content_after'];
        $post_labels[] = 'متن';
    }
    if (count($post_fields) > 1) {
        // Keep the post URL unchanged when updating its title/content.
        $post_fields['post_name'] = (string) $post->post_name;
        $updated = wp_update_post($post_fields, true);
        if (is_wp_error($updated) || !$updated) {
            $errors[] = 'عنوان/متن: ' . (is_wp_error($updated) ? $updated->get_error_message() : 'ذخیره نشد');
        } else {
            $changed = array_merge($changed, $post_labels);
        }
    }

    foreach ($plan['meta_after'] as $key => $value) {
        $result = update_post_meta((int) $post->ID, $key, $value);
        if ($result === false && get_post_meta((int) $post->ID, $key, true) !== $value) {
            $errors[] = $key . ': ذخیره نشد';
        } else {
            $changed[] = $key;
        }
    }

    return ['changed' => $changed, 'errors' => $errors];
}

function bmr_other_term_with_name($name, $taxonomy, $current_term_id) {
    $found = term_exists($name, $taxonomy);
    if (!$found) {
        return 0;
    }
    $found_id = is_array($found) ? (int) $found['term_id'] : (int) $found;
    return $found_id !== (int) $current_term_id ? $found_id : 0;
}

$configured_taxonomy = isset($bot_artist_taxonomy) ? $bot_artist_taxonomy : '';
$taxonomy = bmr_taxonomy($configured_taxonomy);
$is_post = (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST');
$input = $is_post ? $_POST : $_GET;
$slug = isset($input['slug']) ? trim((string) wp_unslash($input['slug'])) : '';
$new_name = isset($input['name']) ? sanitize_text_field((string) wp_unslash($input['name'])) : '';

// Load by ID on confirmation, then verify that its slug still matches the preview.
$term = false;
$requested_term_id = $is_post && isset($_POST['term_id']) ? (int) $_POST['term_id'] : 0;
if ($taxonomy !== '' && $slug !== '') {
    if ($requested_term_id > 0) {
        $candidate = get_term($requested_term_id, $taxonomy);
        if ($candidate && !is_wp_error($candidate) && (string) $candidate->slug === $slug) {
            $term = $candidate;
        }
    } else {
        $candidate = get_term_by('slug', $slug, $taxonomy);
        if ($candidate && !is_wp_error($candidate)) {
            $term = $candidate;
        }
    }
}

$did_update = false;
$operation_error = '';
$operation_result = [];
$preview_data = null;
$post_list = ['ids' => [], 'error' => ''];

if ($taxonomy === '') {
    // Render the page shell below, then stop before any term lookup or write.
} elseif ($slug !== '' && !$term) {
    $operation_error = 'ترمی با این نامک پیدا نشد؛ نامک را دقیقاً بررسی کنید.';
} elseif ($term) {
    $post_list = bmr_term_post_ids($term->term_id, $taxonomy);
    if ($post_list['error'] === '') {
        $preview_data = bmr_build_preview($term, $new_name, $post_list['ids']);
    }

    if ($is_post && !empty($_POST['confirm'])) {
        $expected_name = isset($_POST['old_name']) ? (string) wp_unslash($_POST['old_name']) : '';
        $submitted_fingerprint = isset($_POST['preview_hash']) ? (string) wp_unslash($_POST['preview_hash']) : '';
        $nonce = isset($_POST['bmr_nonce']) ? (string) wp_unslash($_POST['bmr_nonce']) : '';
        $nonce_action = 'bmr_rename_' . (int) $term->term_id . '_' . $submitted_fingerprint;

        if (!bmr_same_origin() || $nonce === '' || !wp_verify_nonce($nonce, $nonce_action)) {
            $operation_error = 'اعتبار فرم تأیید نشد؛ پیش‌نمایش را دوباره باز کنید.';
        } elseif ($expected_name !== (string) $term->name) {
            $operation_error = 'نام ترم از زمان پیش‌نمایش تغییر کرده است؛ پیش‌نمایش تازه بگیرید.';
        } elseif ($new_name === '') {
            $operation_error = 'نام جدید خالی است.';
        } elseif ($new_name === (string) $term->name) {
            $operation_error = 'نام ترم از قبل همین مقدار است؛ تغییری انجام نشد.';
        } elseif ($post_list['error'] !== '' || !$preview_data || $submitted_fingerprint !== $preview_data['fingerprint']) {
            $operation_error = 'اطلاعات ترم یا پست‌ها از زمان پیش‌نمایش تغییر کرده‌اند؛ صفحه را دوباره بارگذاری و بررسی کنید.';
        } else {
            $duplicate_id = bmr_other_term_with_name($new_name, $taxonomy, $term->term_id);
            if ($duplicate_id) {
                $operation_error = 'ترم دیگری با این نام وجود دارد (شناسه ' . $duplicate_id . '). برای جلوگیری از ترم تکراری، آن را ادغام کنید؛ این ابزار پست‌ها را جابه‌جا نمی‌کند.';
            } else {
                // Explicitly retain the exact existing slug; post-term relations are untouched.
                $updated_term = wp_update_term((int) $term->term_id, $taxonomy, [
                    'name' => $new_name,
                    'slug' => (string) $term->slug,
                ]);
                if (is_wp_error($updated_term)) {
                    $operation_error = 'نام ترم ذخیره نشد: ' . $updated_term->get_error_message();
                } else {
                    clean_term_cache((int) $term->term_id, $taxonomy);
                    $term_after = get_term((int) $term->term_id, $taxonomy);
                    if (!$term_after || is_wp_error($term_after)) {
                        $operation_error = 'نام ترم ذخیره شد، اما بازخوانی آن ناموفق بود؛ پست‌ها به‌روزرسانی نشدند.';
                    } elseif ((string) $term_after->slug !== (string) $term->slug) {
                        $operation_error = 'نام ذخیره شد، اما نامک برخلاف انتظار تغییر کرده است. پست‌ها دست‌نخورده ماندند؛ نامک را فوراً بررسی کنید.';
                    } else {
                        $did_update = true;
                        $term = $term_after;
                        $operation_result = [
                            'term_id' => (int) $term->term_id,
                            'old_name' => $expected_name,
                            'new_name' => (string) $term->name,
                            'slug' => (string) $term->slug,
                            'fix_text' => !empty($_POST['fix_text']),
                            'posts' => [],
                        ];

                        if ($operation_result['fix_text']) {
                            foreach ($post_list['ids'] as $post_id) {
                                $post = get_post($post_id);
                                if (!$post) {
                                    $operation_result['posts'][] = ['id' => (int) $post_id, 'title' => '', 'changed' => [], 'errors' => ['پست پیدا نشد']];
                                    continue;
                                }
                                $plan = bmr_post_change_plan($post, $expected_name, $new_name);
                                $result = bmr_apply_post_change_plan($post, $plan);
                                $operation_result['posts'][] = [
                                    'id' => (int) $post_id,
                                    'title' => (string) get_the_title($post_id),
                                    'changed' => $result['changed'],
                                    'errors' => $result['errors'],
                                ];
                            }
                        }
                    }
                }
            }
        }
    }
}

echo '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>اصلاح نام ترم هنرمند</title>';
echo '<style>body{font-family:tahoma,sans-serif;font-size:13px;line-height:1.9;background:#f4f5f9;color:#1f2937;margin:0;padding:24px}.box{max-width:1000px;margin:0 auto;background:#fff;border:1px solid #e5e7eb;border-radius:14px;padding:20px 24px}h1{font-size:18px;margin:0 0 12px}h2{font-size:14px;margin:18px 0 8px}table{border-collapse:collapse;width:100%;margin:10px 0}td,th{border:1px solid #e5e7eb;padding:7px 9px;text-align:right;vertical-align:top;font-size:12px}th{background:#f9fafb}.ok{color:#047857}.err{color:#b91c1c}.warn{color:#b45309}.btn{display:inline-block;background:#635bff;color:#fff;border:0;border-radius:10px;padding:10px 18px;font-size:13px;cursor:pointer}label{display:block;margin:8px 0}input[type=text]{padding:8px;border:1px solid #d1d5db;border-radius:7px;min-width:260px}code{background:#f3f4f6;padding:1px 5px;border-radius:5px}small{color:#6b7280}.field-change{margin:3px 0 7px}details{margin:4px 0}summary{cursor:pointer;color:#374151}.muted{color:#6b7280}</style></head><body><div class="box">';
echo '<h1>اصلاح نام یک ترم هنرمند</h1>';

if ($taxonomy === '') {
    echo '<p class="err">taxonomy هنرمند (artist/singer) در سایت پیدا نشد.</p></div></body></html>';
    exit;
}
if ($operation_error !== '') {
    echo '<p class="err">' . bmr_h($operation_error) . '</p>';
}

if ($did_update) {
    echo '<h2>نتیجه</h2>';
    echo '<p class="ok">نام ترم ' . (int) $operation_result['term_id'] . ' از «' . bmr_h($operation_result['old_name']) . '» به «' . bmr_h($operation_result['new_name']) . '» تغییر کرد. نامک <code>' . bmr_h($operation_result['slug']) . '</code> و اتصال پست‌ها به همین ترم حفظ شد.</p>';
    if (!$operation_result['fix_text']) {
        echo '<p>اصلاح عنوان/متن/متاهای پست‌ها انتخاب نشده بود؛ پست‌ها دست‌نخورده ماندند.</p>';
    } else {
        $updated_count = 0;
        $error_count = 0;
        foreach ($operation_result['posts'] as $row) {
            if (!empty($row['changed'])) {
                $updated_count++;
            }
            if (!empty($row['errors'])) {
                $error_count++;
            }
        }
        echo '<p>' . $updated_count . ' پست دارای تغییر متنی/متا بود؛ خطا در ' . $error_count . ' پست.</p>';
        echo '<table><tr><th>شناسه</th><th>پست</th><th>فیلدهای اصلاح‌شده</th><th>خطاها</th></tr>';
        foreach ($operation_result['posts'] as $row) {
            echo '<tr><td>' . (int) $row['id'] . '</td><td>' . bmr_h($row['title']) . '</td><td>' . bmr_h($row['changed'] ? implode('، ', $row['changed']) : 'بدون تغییر') . '</td><td class="' . (!empty($row['errors']) ? 'err' : 'ok') . '">' . bmr_h($row['errors'] ? implode('، ', $row['errors']) : '—') . '</td></tr>';
        }
        echo '</table>';
    }
    $review_url = 'rename-artist.php?slug=' . rawurlencode((string) $operation_result['slug']) . '&name=' . rawurlencode((string) $operation_result['new_name']);
    echo '<p><a class="btn" href="' . bmr_h($review_url) . '">بررسی دوباره</a></p>';
    echo '</div></body></html>';
    exit;
}

if ($slug === '') {
    echo '<p>نامک و نام فارسی درست را وارد کنید. این ابزار فقط نام یک ترم را عوض می‌کند؛ نامک و اتصال پست‌ها را حفظ می‌کند و قبل از ذخیره پیش‌نمایش می‌دهد.</p>';
    echo '<form method="get" action="rename-artist.php">';
    echo '<label>نامک فعلی <input type="text" name="slug" value="amir-tataloo" required></label>';
    echo '<label>نام فارسی جدید <input type="text" name="name" value="امیر تتلو" required></label>';
    echo '<p><button class="btn" type="submit">نمایش پیش‌نمایش</button></p></form>';
    echo '<p class="muted"><small>نمونهٔ فعلی از پیش پر شده است؛ پیش از تأیید، شناسه، نام، نامک و پست‌های متصل را بررسی کنید.</small></p>';
    echo '</div></body></html>';
    exit;
}

if (!$term) {
    echo '<p>نامک واردشده: <code>' . bmr_h($slug) . '</code></p>';
    echo '<p><a href="rename-artist.php">بازگشت</a></p></div></body></html>';
    exit;
}

if ($new_name === '') {
    echo '<p class="warn">نام جدید را وارد کنید تا پیش‌نمایش ساخته شود.</p>';
    echo '<form method="get" action="rename-artist.php"><input type="hidden" name="slug" value="' . bmr_h($slug) . '">';
    echo '<label>نام فارسی جدید <input type="text" name="name" required></label><p><button class="btn" type="submit">نمایش پیش‌نمایش</button></p></form>';
    echo '</div></body></html>';
    exit;
}

$duplicate_id = bmr_other_term_with_name($new_name, $taxonomy, $term->term_id);
echo '<table><tr><th>شناسه</th><th>نام فعلی</th><th>نام جدید</th><th>نامک (بدون تغییر)</th><th>تعداد</th><th>آرشیو</th></tr>';
$term_link = get_term_link($term, $taxonomy);
$term_link = is_wp_error($term_link) ? '' : $term_link;
echo '<tr><td>' . (int) $term->term_id . '</td><td>' . bmr_h($term->name) . '</td><td>' . bmr_h($new_name) . '</td><td><code>' . bmr_h($term->slug) . '</code></td><td>' . (int) $term->count . '</td><td>' . ($term_link !== '' ? '<a href="' . bmr_h($term_link) . '" target="_blank" rel="noopener">' . bmr_h($term_link) . '</a>' : '—') . '</td></tr></table>';

echo '<p>هیچ پستی جابه‌جا یا حذف نمی‌شود. نامک آرشیو صریحاً حفظ می‌شود؛ متن پست فقط با جایگزینی دقیق نام فعلی انجام خواهد شد.</p>';
if ($new_name === (string) $term->name) {
    echo '<p class="warn">نام جدید با نام فعلی یکسان است؛ تغییری برای تأیید وجود ندارد.</p>';
    echo '</div></body></html>';
    exit;
}
if ($duplicate_id) {
    echo '<p class="err">ترم دیگری با نام «' . bmr_h($new_name) . '» وجود دارد (شناسه ' . $duplicate_id . '). اگر این دو ترم باید یکی شوند، از ابزار ادغام استفاده کنید؛ این ابزار ترم‌ها را ادغام نمی‌کند.</p>';
    echo '</div></body></html>';
    exit;
}
if ($post_list['error'] !== '') {
    echo '<p class="err">فهرست پست‌ها خوانده نشد: ' . bmr_h($post_list['error']) . '</p></div></body></html>';
    exit;
}

$total = count($preview_data['rows']);
$title_changes = 0;
$content_changes = 0;
$meta_changes = 0;
foreach ($preview_data['rows'] as $row) {
    if ($row['plan']['title_after'] !== (string) $row['post']->post_title) {
        $title_changes++;
    }
    if ($row['plan']['content_after'] !== (string) $row['post']->post_content) {
        $content_changes++;
    }
    if (!empty($row['plan']['meta_after'])) {
        $meta_changes++;
    }
}
echo '<h2>پیش‌نمایش پست‌های متصل (' . $total . ')</h2>';
echo '<p>تغییرهای قابل اعمال: عنوان در ' . $title_changes . ' پست، متن در ' . $content_changes . ' پست و متاهای هنرمند/سئو در ' . $meta_changes . ' پست.</p>';
if (empty($preview_data['rows'])) {
    echo '<p class="warn">این ترم پست متصلی ندارد؛ فقط نام ترم تغییر می‌کند.</p>';
} else {
    echo '<table><tr><th>شناسه</th><th>عنوان فعلی</th><th>عنوان پس از اصلاح</th><th>متن و متاهای قابل اصلاح</th><th>وضعیت</th></tr>';
    foreach ($preview_data['rows'] as $row) {
        $post = $row['post'];
        $plan = $row['plan'];
        $details = [];
        if ($plan['content_after'] !== (string) $post->post_content) {
            $count = substr_count((string) $post->post_content, (string) $term->name);
            $details[] = '<div class="field-change">متن: ' . (int) $count . ' جایگزینی «' . bmr_h($term->name) . '» ← «' . bmr_h($new_name) . '»</div>';
        }
        foreach ($plan['meta_after'] as $key => $value) {
            $details[] = '<details><summary>' . bmr_h($key) . '</summary><div><small>قبل: ' . bmr_h($plan['meta_before'][$key]) . '<br>بعد: ' . bmr_h($value) . '</small></div></details>';
        }
        if (!$details) {
            $details[] = '<small>در متن و متاها نام فعلی پیدا نشد</small>';
        }
        echo '<tr><td>' . (int) $post->ID . '</td><td>' . bmr_h($post->post_title) . '</td><td>' . bmr_h($plan['title_after']) . '</td><td>' . implode('', $details) . '</td><td>' . bmr_h($post->post_status) . '</td></tr>';
    }
    echo '</table>';
}

echo '<form method="post" action="rename-artist.php" style="margin-top:16px">';
echo '<input type="hidden" name="slug" value="' . bmr_h($slug) . '"><input type="hidden" name="term_id" value="' . (int) $term->term_id . '">';
echo '<input type="hidden" name="old_name" value="' . bmr_h($term->name) . '"><input type="hidden" name="name" value="' . bmr_h($new_name) . '">';
echo '<input type="hidden" name="preview_hash" value="' . bmr_h($preview_data['fingerprint']) . '">';
echo '<input type="hidden" name="bmr_nonce" value="' . bmr_h(wp_create_nonce('bmr_rename_' . (int) $term->term_id . '_' . $preview_data['fingerprint'])) . '">';
echo '<label><input type="checkbox" name="fix_text" value="1" checked> علاوه بر نام ترم، عنوان/متن پست‌ها و متای artist/SEO که دقیقاً شامل نام فعلی‌اند نیز اصلاح شوند</label>';
echo '<p><button class="btn" type="submit" name="confirm" value="1" onclick="return confirm(\'نام ترم و موارد پیش‌نمایش‌شده اصلاح شوند؟ پست‌ها جابه‌جا یا حذف نمی‌شوند.\')">تأیید اصلاح</button></p>';
echo '</form>';
echo '<p><small>اگر پست‌ها یا متادیتا از زمان پیش‌نمایش تغییر کنند، تأیید متوقف می‌شود و باید پیش‌نمایش تازه گرفته شود.</small></p>';
echo '</div></body></html>';
