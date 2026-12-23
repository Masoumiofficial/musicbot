<?php
/**
 * فول آرشیو — صف پایدار ارسال دسته‌ای
 *
 * خودِ موتورهای فعلی ارسال را عوض نمی‌کند؛ هر آیتم سرور-به-سرور با bmfa_send پردازش می‌شود.
 * وضعیت job و item پیش از شروع و بعد از هر آهنگ در دیتابیس checkpoint می‌شود؛ اگر worker قطع شود
 * آیتم processing پس از گرفتن قفل انحصاری، با بررسی نتیجه‌ی واقعی پست دوباره‌صف‌بندی یا تکمیل می‌شود.
 */
if (!defined('ABSPATH')) {
    exit;
}

if (!function_exists('bmfa_jobs_table')) {
    function bmfa_jobs_version() {
        return 9;
    }

    function bmfa_jobs_table() {
        global $wpdb;
        return $wpdb->prefix . 'bm_fullarchive_jobs';
    }

    function bmfa_job_items_table() {
        global $wpdb;
        return $wpdb->prefix . 'bm_fullarchive_job_items';
    }

    function bmfa_jobs_now() {
        return function_exists('current_time') ? current_time('mysql', true) : gmdate('Y-m-d H:i:s');
    }

    /** ساخت جدول‌های job/item؛ جدول آیتم مستقل است تا هر نتیجه جداگانه قابل بازیابی باشد. */
    function bmfa_jobs_install() {
        global $wpdb;
        $jobs  = bmfa_jobs_table();
        $items = bmfa_job_items_table();
        $charset = $wpdb->get_charset_collate();

        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($jobs))) !== $jobs) {
            $wpdb->query("CREATE TABLE {$jobs} (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                status VARCHAR(16) NOT NULL DEFAULT 'queued',
                total INT UNSIGNED NOT NULL DEFAULT 0,
                done_count INT UNSIGNED NOT NULL DEFAULT 0,
                ok_count INT UNSIGNED NOT NULL DEFAULT 0,
                exists_count INT UNSIGNED NOT NULL DEFAULT 0,
                skipped_count INT UNSIGNED NOT NULL DEFAULT 0,
                failed_count INT UNSIGNED NOT NULL DEFAULT 0,
                same_title TINYINT UNSIGNED NOT NULL DEFAULT 0,
                current_source BIGINT UNSIGNED NOT NULL DEFAULT 0,
                token_hash CHAR(64) NOT NULL DEFAULT '',
                last_error VARCHAR(600) NOT NULL DEFAULT '',
                created_at DATETIME NOT NULL,
                updated_at DATETIME NOT NULL,
                finished_at DATETIME NULL DEFAULT NULL,
                PRIMARY KEY (id),
                KEY status_updated (status, updated_at)
            ) ENGINE=InnoDB {$charset}");
        }
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($items))) !== $items) {
            $wpdb->query("CREATE TABLE {$items} (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                job_id BIGINT UNSIGNED NOT NULL,
                seq INT UNSIGNED NOT NULL,
                source_id BIGINT UNSIGNED NOT NULL,
                status VARCHAR(16) NOT NULL DEFAULT 'queued',
                attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                post_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                prior_status VARCHAR(12) NOT NULL DEFAULT '',
                prior_sent_at DATETIME NULL DEFAULT NULL,
                claimed_at DATETIME NULL DEFAULT NULL,
                updated_at DATETIME NOT NULL,
                message VARCHAR(600) NOT NULL DEFAULT '',
                warning VARCHAR(600) NOT NULL DEFAULT '',
                PRIMARY KEY (id),
                UNIQUE KEY job_source (job_id, source_id),
                KEY job_status_seq (job_id, status, seq)
            ) ENGINE=InnoDB {$charset}");
        }

        $tables_ready = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($jobs))) === $jobs
            && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($items))) === $items;
        if (!$tables_ready) {
            return false;
        }
        // Queue creation/checkpoints depend on transactions; upgrade any older default-engine tables safely.
        foreach ([$jobs, $items] as $table) {
            $table_status = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS LIKE %s', $wpdb->esc_like($table)));
            if (!$table_status || empty($table_status->Engine)) {
                return false;
            }
            if (strtolower((string) $table_status->Engine) !== 'innodb'
                && $wpdb->query("ALTER TABLE {$table} ENGINE=InnoDB") === false) {
                return false;
            }
        }
        // Safe in-place upgrade if an earlier queue build created the item table without warning details.
        if ($wpdb->get_var("SHOW COLUMNS FROM {$items} LIKE 'warning'") !== 'warning') {
            if ($wpdb->query("ALTER TABLE {$items} ADD COLUMN warning VARCHAR(600) NOT NULL DEFAULT ''") === false) {
                return false;
            }
        }
        return true;
    }

    function bmfa_job_lock_name($job_id) {
        global $wpdb;
        $scope = (string) (isset($wpdb->dbname) ? $wpdb->dbname : '') . '|'
            . (string) (isset($wpdb->prefix) ? $wpdb->prefix : '') . '|' . (int) $job_id;
        return 'bmfa_job_' . substr(hash('sha256', $scope), 0, 54); // <= 64 بایت در MySQL/MariaDB
    }

    /** قفل job مانع اجرای هم‌زمان دو worker برای یک صف می‌شود. */
    function bmfa_job_lock_acquire($job_id) {
        global $wpdb;
        $job_id = (int) $job_id;
        if ($job_id < 1) {
            return '';
        }
        $name = bmfa_job_lock_name($job_id);
        $got = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $name));
        return (string) $got === '1' ? $name : '';
    }

    function bmfa_job_lock_release($lock_name) {
        global $wpdb;
        if ($lock_name !== '') {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', (string) $lock_name));
        }
    }

    /** اگر قفل DB قابل بررسی نباشد، به‌نفع جلوگیری از ارسال موازی، job را فعال فرض می‌کنیم. */
    function bmfa_job_worker_active($job_id) {
        $lock = bmfa_job_lock_acquire($job_id);
        if ($lock !== '') {
            bmfa_job_lock_release($lock);
            return false;
        }
        return true;
    }

    function bmfa_jobs_make_token() {
        try {
            return bin2hex(random_bytes(32));
        } catch (Throwable $e) {
            if (function_exists('wp_generate_password')) {
                return wp_generate_password(64, false, false);
            }
            return hash('sha256', uniqid((string) mt_rand(), true) . microtime(true));
        }
    }

    /** WP-Cron راه پشتیبان است؛ worker غیرمسدودکننده مسیر اصلی و فوری صف است. */
    function bmfa_jobs_schedule_tick($delay = 60) {
        if (!function_exists('wp_schedule_single_event') || !function_exists('wp_next_scheduled')) {
            return false;
        }
        $when = time() + max(1, (int) $delay);
        $next = wp_next_scheduled('bmfa_fullarchive_queue_tick');
        if (!$next) {
            return (bool) wp_schedule_single_event($when, 'bmfa_fullarchive_queue_tick');
        }
        if ((int) $next > $when + 5 && function_exists('wp_unschedule_event')) {
            wp_unschedule_event((int) $next, 'bmfa_fullarchive_queue_tick');
            return (bool) wp_schedule_single_event($when, 'bmfa_fullarchive_queue_tick');
        }
        return true;
    }

    function bmfa_jobs_sync_active_flag($schedule = true) {
        global $wpdb;
        $active = (int) $wpdb->get_var("SELECT COUNT(*) FROM " . bmfa_jobs_table() . " WHERE status IN ('queued', 'running')");
        if (function_exists('update_option')) {
            update_option('bmfa_fullarchive_jobs_active', $active > 0 ? 1 : 0, false);
        }
        if ($active > 0 && $schedule) {
            bmfa_jobs_schedule_tick(60);
        }
        return $active > 0;
    }

    /**
     * فقط یک صف می‌تواند queued/running باشد. صف‌های paused حفظ می‌شوند و مانع ساخت/ادامه‌ی صف دیگر نیستند؛
     * مگر این‌که worker هنوز قفل صف paused را نگه داشته باشد (توقف امن هنوز در حال پایان آیتم جاری است).
     * فراخواننده باید قفل سراسری ساخت/ادامه را گرفته باشد.
     */
    function bmfa_jobs_exclusive_blocker($except_job_id = 0) {
        global $wpdb;
        $table = bmfa_jobs_table();
        $except_job_id = (int) $except_job_id;
        $exclude_sql = $except_job_id > 0 ? $wpdb->prepare(' AND id <> %d', $except_job_id) : '';

        $active = $wpdb->get_row("SELECT id, status FROM {$table} WHERE status IN ('queued', 'running'){$exclude_sql} ORDER BY id DESC LIMIT 1");
        if (!empty($wpdb->last_error)) {
            return ['id' => 0, 'status' => 'unknown'];
        }
        if ($active) {
            return ['id' => (int) $active->id, 'status' => (string) $active->status];
        }

        $paused_ids = $wpdb->get_col("SELECT id FROM {$table} WHERE status = 'paused'{$exclude_sql} ORDER BY id DESC");
        if (!empty($wpdb->last_error)) {
            return ['id' => 0, 'status' => 'unknown'];
        }
        foreach ((array) $paused_ids as $paused_id) {
            if (bmfa_job_worker_active((int) $paused_id)) {
                return ['id' => (int) $paused_id, 'status' => 'paused'];
            }
        }
        return null;
    }

    function bmfa_job_row($job_id) {
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . bmfa_jobs_table() . ' WHERE id = %d', (int) $job_id));
    }

    function bmfa_job_counts($job_id) {
        global $wpdb;
        $counts = ['queued' => 0, 'processing' => 0, 'ok' => 0, 'exists' => 0, 'skipped' => 0, 'failed' => 0];
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT status, COUNT(*) AS n FROM ' . bmfa_job_items_table() . ' WHERE job_id = %d GROUP BY status',
            (int) $job_id
        ));
        foreach ((array) $rows as $row) {
            $status = (string) $row->status;
            if (isset($counts[$status])) {
                $counts[$status] = (int) $row->n;
            }
        }
        $counts['done'] = $counts['ok'] + $counts['exists'] + $counts['skipped'] + $counts['failed'];
        $counts['warnings'] = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM " . bmfa_job_items_table() . " WHERE job_id = %d AND warning <> ''",
            (int) $job_id
        ));
        return $counts;
    }

    /** همگام‌سازی شمارنده‌ها و پایان job؛ وضعیت صف از جدول آیتم‌ها محاسبه می‌شود، نه از حافظه‌ی مرورگر. */
    function bmfa_job_refresh($job_id) {
        global $wpdb;
        $job = bmfa_job_row($job_id);
        if (!$job) {
            return null;
        }
        $counts = bmfa_job_counts($job_id);
        $status = (string) $job->status;
        $finished = $job->finished_at;
        if (in_array($status, ['queued', 'running', 'paused'], true) && $counts['queued'] === 0 && $counts['processing'] === 0) {
            $status = 'complete';
            $finished = bmfa_jobs_now();
        } elseif ($status !== 'complete') {
            $finished = null;
        }
        $current = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT source_id FROM " . bmfa_job_items_table() . " WHERE job_id = %d AND status = 'processing' ORDER BY seq ASC LIMIT 1",
            (int) $job_id
        ));
        $wpdb->update(bmfa_jobs_table(), [
            'status'         => $status,
            'total'          => $counts['queued'] + $counts['processing'] + $counts['done'],
            'done_count'     => $counts['done'],
            'ok_count'       => $counts['ok'],
            'exists_count'   => $counts['exists'],
            'skipped_count'  => $counts['skipped'],
            'failed_count'   => $counts['failed'],
            'current_source' => $current,
            'updated_at'     => bmfa_jobs_now(),
            'finished_at'    => $finished,
        ], ['id' => (int) $job_id], ['%s', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%s', '%s'], ['%d']);
        return bmfa_job_row($job_id);
    }

    /**
     * Workerی که وسط یک درخواست قطع شده را با نتیجه‌ی واقعی ردیف مقصد تطبیق می‌دهد.
     * اگر پست ساخته/ثبت شده باشد آیتم تمام می‌شود؛ در غیر این صورت دوباره queued می‌شود.
     */
    function bmfa_job_recover_processing($job_id) {
        global $wpdb;
        $items = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM " . bmfa_job_items_table() . " WHERE job_id = %d AND status = 'processing' ORDER BY seq ASC",
            (int) $job_id
        ));
        foreach ($items as $item) {
            $row = function_exists('bmfa_row') ? bmfa_row((int) $item->source_id) : null;
            $state = 'queued';
            $post_id = 0;
            $message = '';
            if ($row) {
                $row_status = (string) $row->status;
                $row_sent = $row->sent_at ? (string) $row->sent_at : '';
                $prior_sent = $item->prior_sent_at ? (string) $item->prior_sent_at : '';
                $has_new_result = $row_sent !== '' && ($prior_sent === '' || strcmp($row_sent, $prior_sent) > 0);
                if (in_array($row_status, ['ok', 'exists'], true) && (int) $row->post_id > 0) {
                    $state = $row_status;
                    $post_id = (int) $row->post_id;
                    $message = (string) $row->note;
                } elseif ($has_new_result && in_array($row_status, ['skipped', 'failed'], true)) {
                    $state = $row_status;
                    $message = (string) $row->note;
                }
            }
            $wpdb->update(bmfa_job_items_table(), [
                'status'      => $state,
                'post_id'     => $post_id,
                'message'     => mb_substr($message, 0, 600),
                'claimed_at'  => null,
                'updated_at'  => bmfa_jobs_now(),
            ], ['id' => (int) $item->id, 'status' => 'processing'], ['%s', '%d', '%s', '%s', '%s'], ['%d', '%s']);
        }
    }

    function bmfa_job_random_token_hash($token) {
        return hash('sha256', (string) $token);
    }

    /**
     * درج یک صف. ورودی فقط شناسه‌ی ردیف‌هاست؛ وضعیت و موجودبودن هر آیتم دوباره سمت سرور اعتبارسنجی می‌شود.
     * سقف ۲۰۰۰ برای جلوگیری از درخواست حجیم؛ پنل فعلی تا ۱۰۰۰ را ارائه می‌دهد.
     */
    function bmfa_job_create_unlocked(array $requested_ids, $same_title = false) {
        global $wpdb;
        $requested = [];
        foreach ($requested_ids as $id) {
            if (is_scalar($id) && (int) $id > 0) {
                $requested[(int) $id] = true;
            }
        }
        $ids = array_slice(array_keys($requested), 0, 2000);
        if (!$ids) {
            return ['ok' => false, 'message' => 'شناسه‌ی قابل ارسالی در صف نیست.'];
        }
        if (count($requested) > 2000) {
            return ['ok' => false, 'message' => 'هر صف حداکثر ۲۰۰۰ آیتم می‌پذیرد.'];
        }

        $blocker = bmfa_jobs_exclusive_blocker();
        if ($blocker) {
            if ($blocker['status'] === 'unknown') {
                return ['ok' => false, 'message' => 'وضعیت صف‌های قبلی از دیتابیس بررسی نشد؛ برای جلوگیری از اجرای هم‌زمان، ساخت صف تازه متوقف شد. چند لحظه بعد دوباره تلاش کنید.'];
            }
            if ($blocker['status'] === 'paused') {
                return ['ok' => false, 'message' => 'توقف امن صف ' . $blocker['id'] . ' هنوز کامل نشده یا آزادشدن worker آن تأیید نشد؛ صف قبلی حفظ شده است. پس از پایان آیتم جاری دوباره صف تازه را ثبت کنید.'];
            }
            return ['ok' => false, 'message' => 'صف ' . $blocker['id'] . ' هنوز در حال اجرا یا راه‌اندازی است؛ هم‌زمان فقط یک صف اجرا می‌شود. پس از توقف امن یا پایان آن می‌توانید صف تازه بسازید.'];
        }

        $holders = implode(', ', array_fill(0, count($ids), '%d'));
        $archive_rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT source_id, status, sent_at FROM " . bmfa_table() . " WHERE source_id IN ({$holders})",
            $ids
        ));
        $eligible = [];
        foreach ($archive_rows as $row) {
            if (in_array((string) $row->status, ['', 'failed', 'skipped'], true)) {
                $eligible[(int) $row->source_id] = ['status' => (string) $row->status, 'sent_at' => $row->sent_at ? (string) $row->sent_at : null];
            }
        }
        if (!$eligible) {
            return ['ok' => false, 'message' => 'هیچ‌کدام از شناسه‌ها در وضعیت ارسال‌پذیر نیستند (جدید، ناموفق یا ردشده).'];
        }

        if ($wpdb->query('START TRANSACTION') === false) {
            return ['ok' => false, 'message' => 'شروع تراکنش دیتابیس برای ساخت صف ناموفق بود: ' . (string) $wpdb->last_error];
        }
        $token = bmfa_jobs_make_token();
        $now = bmfa_jobs_now();
        $job_inserted = $wpdb->insert(bmfa_jobs_table(), [
            'status'       => 'queued',
            'total'        => count($eligible),
            'same_title'   => $same_title ? 1 : 0,
            'token_hash'   => bmfa_job_random_token_hash($token),
            'created_at'   => $now,
            'updated_at'   => $now,
        ], ['%s', '%d', '%d', '%s', '%s', '%s']);
        $job_id = $job_inserted ? (int) $wpdb->insert_id : 0;
        if ($job_id < 1) {
            $wpdb->query('ROLLBACK');
            return ['ok' => false, 'message' => 'ساخت صف در دیتابیس ناموفق بود: ' . (string) $wpdb->last_error];
        }

        foreach (array_chunk(array_values(array_keys($eligible)), 200) as $chunk_number => $chunk) {
            $values = [];
            $args = [];
            foreach ($chunk as $offset => $source_id) {
                $seq = $chunk_number * 200 + $offset;
                $values[] = '(%d, %d, %d, %s, %s)';
                array_push($args, $job_id, $seq, (int) $source_id, 'queued', $now);
            }
            $query = 'INSERT INTO ' . bmfa_job_items_table() . ' (job_id, seq, source_id, status, updated_at) VALUES ' . implode(', ', $values);
            $inserted = $wpdb->query($wpdb->prepare($query, $args));
            if ($inserted === false) {
                $wpdb->query('ROLLBACK');
                return ['ok' => false, 'message' => 'ذخیره‌ی آیتم‌های صف ناموفق بود: ' . (string) $wpdb->last_error];
            }
        }
        if ($wpdb->query('COMMIT') === false) {
            $wpdb->query('ROLLBACK');
            return ['ok' => false, 'message' => 'ثبت کامل صف در دیتابیس ناموفق بود: ' . (string) $wpdb->last_error];
        }

        // اگر بعضی شناسه‌ها نامعتبر/از قبل ثبت‌شده بودند، آن‌ها از صف کنار گذاشته می‌شوند.
        $ignored = max(0, count($requested) - count($eligible));
        bmfa_jobs_sync_active_flag(false);
        bmfa_jobs_schedule_tick(5);
        return ['ok' => true, 'job_id' => $job_id, 'token' => $token, 'total' => count($eligible), 'ignored' => $ignored];
    }

    /** قفل سراسریِ ساخت صف‌ها؛ جلوگیری از این‌که دو درخواست هم‌زمان هر دو «صف فعال نیست» ببینند. */
    function bmfa_jobs_create_lock_name() {
        global $wpdb;
        $scope = (string) (isset($wpdb->dbname) ? $wpdb->dbname : '') . '|'
            . (string) (isset($wpdb->prefix) ? $wpdb->prefix : '');
        return 'bmfa_create_' . substr(hash('sha256', $scope), 0, 52);
    }

    function bmfa_jobs_create_lock_acquire() {
        global $wpdb;
        $name = bmfa_jobs_create_lock_name();
        $got = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $name));
        return (string) $got === '1' ? $name : '';
    }

    /** ساخت سریالی و تراکنشی صف؛ فقط یک صف queued/running مجاز است و صف‌های paused حفظ می‌شوند. */
    function bmfa_job_create(array $requested_ids, $same_title = false) {
        $lock = bmfa_jobs_create_lock_acquire();
        if ($lock === '') {
            return ['ok' => false, 'message' => 'قفل ساخت صف گرفته نشد؛ درخواست هم‌زمان دیگری در حال ثبت صف است یا قفل دیتابیس در دسترس نیست. دوباره تلاش کنید.'];
        }
        try {
            return bmfa_job_create_unlocked($requested_ids, $same_title);
        } finally {
            bmfa_job_lock_release($lock);
        }
    }

    /** آدرس همین endpoint برای worker loopback؛ host از تنظیم سایت و path از درخواست فعلی گرفته می‌شود. */
    function bmfa_job_worker_url() {
        if (!function_exists('home_url')) {
            return '';
        }
        $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
        if ($script === '' || $script[0] !== '/') {
            return '';
        }
        $script = (string) parse_url($script, PHP_URL_PATH);
        if ($script === '' || strpos($script, '..') !== false) {
            return '';
        }
        $home = parse_url(home_url('/'));
        if (!is_array($home) || empty($home['host']) || !empty($home['user']) || !empty($home['pass'])) {
            return '';
        }
        $scheme = !empty($home['scheme']) ? strtolower((string) $home['scheme']) : 'https';
        if (function_exists('is_ssl') && is_ssl()) {
            $scheme = 'https';
        }
        if ($scheme !== 'https') {
            return ''; // worker Basic Auth and token are never sent over plain HTTP
        }
        $port = isset($home['port']) ? (int) $home['port'] : 0;
        if (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)) {
            $port = 0;
        }
        return $scheme . '://' . (string) $home['host'] . ($port ? ':' . $port : '') . $script;
    }

    /** اجرای worker در درخواست HTTP جداگانه؛ با Basic Auth همان ورودی پنل و token اختصاصی صف. */
    function bmfa_job_dispatch($job_id, $token) {
        if (!function_exists('curl_init') || !function_exists('bm_auth_userpwd') || !function_exists('bm_source_pin_curl')) {
            return ['ok' => false, 'message' => 'ارسال امن worker به cURL و DNS pinning نیاز دارد.'];
        }
        $userpwd = bm_auth_userpwd();
        if ($userpwd === '' || strpos($userpwd, ':') === false) {
            return ['ok' => false, 'message' => 'اطلاعات Basic Auth برای راه‌اندازی worker در دسترس نیست.'];
        }
        $url = bmfa_job_worker_url();
        if ($url === '') {
            return ['ok' => false, 'message' => 'آدرس loopback پنل ساخته نشد.'];
        }
        list($user, $pass) = explode(':', $userpwd, 2);
        $body = http_build_query([
            'bmfa'   => 'job_worker',
            'job_id' => (int) $job_id,
            'token'  => (string) $token,
        ], '', '&');
        $ch = curl_init($url);
        $options = [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT        => 2,
            CURLOPT_NOSIGNAL       => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Basic ' . base64_encode($user . ':' . $pass),
                'X-BMFA-Action: job_worker',
                'Content-Type: application/x-www-form-urlencoded; charset=UTF-8',
                'Accept: application/json',
            ],
        ];
        if (defined('CURLOPT_CONNECTTIMEOUT_MS') && defined('CURLOPT_TIMEOUT_MS')) {
            $options[CURLOPT_CONNECTTIMEOUT_MS] = 750;
            $options[CURLOPT_TIMEOUT_MS] = 1500;
            unset($options[CURLOPT_CONNECTTIMEOUT], $options[CURLOPT_TIMEOUT]);
        }
        if (!curl_setopt_array($ch, $options)) {
            if (PHP_VERSION_ID < 80000) {
                curl_close($ch);
            }
            return ['ok' => false, 'message' => 'تنظیمات امن cURL اعمال نشد؛ اعتبارنامه worker ارسال نشد.'];
        }
        if (!bm_source_pin_curl($ch, $url, true)) {
            if (PHP_VERSION_ID < 80000) {
                curl_close($ch);
            }
            return ['ok' => false, 'message' => 'مقصد worker، HTTPS عمومی یا DNS قابل pin نیست؛ اعتبارنامه ارسال نشد.'];
        }
        $response = curl_exec($ch);
        $errno = curl_errno($ch);
        $error = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $request_size = defined('CURLINFO_REQUEST_SIZE') ? (int) curl_getinfo($ch, CURLINFO_REQUEST_SIZE) : 0;
        $upload_size = defined('CURLINFO_SIZE_UPLOAD_T')
            ? (float) curl_getinfo($ch, CURLINFO_SIZE_UPLOAD_T)
            : (defined('CURLINFO_SIZE_UPLOAD') ? (float) curl_getinfo($ch, CURLINFO_SIZE_UPLOAD) : 0.0);
        $primary_ip = defined('CURLINFO_PRIMARY_IP') ? (string) curl_getinfo($ch, CURLINFO_PRIMARY_IP) : '';
        if (PHP_VERSION_ID < 80000) {
            curl_close($ch);
        }
        if ($errno === 0 && $status >= 200 && $status < 300) {
            return ['ok' => true, 'message' => 'worker راه‌اندازی شد'];
        }
        // The worker is deliberately long-running. A short timeout is expected after the pinned HTTPS request is sent;
        // its own endpoint uses ignore_user_abort and the caller can verify progress through job_status.
        if ($errno === 28 && $request_size > 0 && $upload_size >= strlen($body) && $primary_ip !== '') {
            return ['ok' => true, 'message' => 'درخواست امن worker به سرور رسید؛ وضعیت صف را برای تأیید بررسی کنید.'];
        }
        return ['ok' => false, 'message' => 'درخواست امن worker ناموفق بود' . ($status > 0 ? ' (HTTP ' . $status . ')' : '') . ($error !== '' ? ': ' . $error : '')];
    }

    function bmfa_job_set_error($job_id, $message) {
        global $wpdb;
        $wpdb->update(bmfa_jobs_table(), [
            'last_error' => mb_substr((string) $message, 0, 600),
            'updated_at' => bmfa_jobs_now(),
        ], ['id' => (int) $job_id], ['%s', '%s'], ['%d']);
    }

    /**
     * نوبت worker: قفل job → بازیابی item یتیم → claim یک آیتم → اجرای موتور موجود → checkpoint.
     * این تابع برای HTTP (با token) و MU-plugin/WP-Cron (internal=true) مشترک است.
     */
    function bmfa_job_process_one($job_id, $token = '', $internal = false) {
        global $wpdb;
        $job_id = (int) $job_id;
        $out = ['ok' => false, 'busy' => false, 'processed' => false, 'more' => false, 'message' => ''];
        $job = bmfa_job_row($job_id);
        if (!$job) {
            $out['message'] = 'صف پیدا نشد.';
            return $out;
        }
        if (!$internal) {
            $provided = bmfa_job_random_token_hash($token);
            if ($token === '' || !hash_equals((string) $job->token_hash, $provided)) {
                $out['message'] = 'کلید داخلی worker معتبر نیست.';
                return $out;
            }
        } elseif (function_exists('bm_auth_userpwd') && bm_auth_userpwd() === '') {
            // WP-Cron هیچ Basic Auth مرورگری ندارد؛ بدون secret تنظیم‌شده، آیتم را claim نکن تا خطای auth به‌عنوان نتیجه‌ی ارسال ثبت نشود.
            $out['ok'] = true;
            $out['more'] = true;
            $out['message'] = 'WP-Cron برای ارسال تک‌آهنگ به BM_AUTH_PASS در wp-config.php نیاز دارد؛ صفحه‌ی فول آرشیو را با ورود معتبر باز کنید تا worker احراز‌شده ادامه دهد.';
            bmfa_job_set_error($job_id, $out['message']);
            return $out;
        }

        $lock = bmfa_job_lock_acquire($job_id);
        if ($lock === '') {
            $out['ok'] = true;
            $out['busy'] = true;
            $out['message'] = 'همین صف هم‌اکنون توسط worker دیگری پردازش می‌شود.';
            return $out;
        }

        try {
            $job = bmfa_job_row($job_id);
            if (!$job || !in_array((string) $job->status, ['queued', 'running'], true)) {
                $out['ok'] = true;
                $out['message'] = $job && $job->status === 'paused' ? 'صف متوقف است.' : 'صف فعالی برای پردازش نیست.';
            } else {
                bmfa_job_recover_processing($job_id);
                $job = bmfa_job_row($job_id);
                $item = $wpdb->get_row($wpdb->prepare(
                    "SELECT * FROM " . bmfa_job_items_table() . " WHERE job_id = %d AND status = 'queued' ORDER BY seq ASC LIMIT 1",
                    $job_id
                ));
                if (!$item) {
                    bmfa_job_refresh($job_id);
                    $out['ok'] = true;
                    $out['message'] = 'صف به پایان رسید.';
                } else {
                    $archive_row = function_exists('bmfa_row') ? bmfa_row((int) $item->source_id) : null;
                    $now = bmfa_jobs_now();
                    $claimed = $wpdb->update(bmfa_job_items_table(), [
                        'status'        => 'processing',
                        'attempts'      => (int) $item->attempts + 1,
                        'prior_status'  => $archive_row ? (string) $archive_row->status : '',
                        'prior_sent_at' => $archive_row && $archive_row->sent_at ? (string) $archive_row->sent_at : null,
                        'claimed_at'    => $now,
                        'updated_at'    => $now,
                    ], ['id' => (int) $item->id, 'status' => 'queued'], ['%s', '%d', '%s', '%s', '%s', '%s'], ['%d', '%s']);
                    if ($claimed !== 1) {
                        $out['ok'] = true;
                        $out['message'] = 'آیتم هم‌زمان claim شد؛ نوبت بعدی دوباره بررسی می‌کند.';
                    } else {
                        // Preserve a concurrent safe-pause request; otherwise the claim could overwrite
                        // `paused` with `running` and dispatch another item after the current one.
                        $wpdb->query($wpdb->prepare(
                            "UPDATE " . bmfa_jobs_table() . " SET status = CASE WHEN status = 'paused' THEN 'paused' ELSE 'running' END, current_source = %d, updated_at = %s WHERE id = %d",
                            (int) $item->source_id,
                            $now,
                            $job_id
                        ));

                        if (!$archive_row) {
                            $result = bm_send_result('error', 'input', 'آیتم در فهرست پیدا نشد.');
                        } else {
                            try {
                                $result = bmfa_send((int) $item->source_id, !empty($job->same_title));
                            } catch (Throwable $e) {
                                $result = bm_send_result('error', 'fatal', 'خطای اجرا: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
                                bmfa_mark((int) $item->source_id, $result);
                            }
                        }
                        $item_state = (string) $result['status'] === 'ok' ? 'ok'
                            : ((string) $result['status'] === 'exists' ? 'exists'
                            : ((string) $result['status'] === 'skipped' ? 'skipped' : 'failed'));
                        $wpdb->update(bmfa_job_items_table(), [
                            'status'     => $item_state,
                            'post_id'    => (int) $result['post_id'],
                            'message'    => mb_substr((string) $result['message'], 0, 600),
                            'warning'    => mb_substr((string) ($result['warning'] ?? ''), 0, 600),
                            'claimed_at' => null,
                            'updated_at' => bmfa_jobs_now(),
                        ], ['id' => (int) $item->id, 'status' => 'processing'], ['%s', '%d', '%s', '%s', '%s', '%s'], ['%d', '%s']);
                        bmfa_job_refresh($job_id);
                        $out['ok'] = true;
                        $out['processed'] = true;
                        $out['message'] = (string) $result['message'];
                    }
                }
            }
        } catch (Throwable $e) {
            bmfa_job_set_error($job_id, 'Worker: ' . $e->getMessage());
            $out['message'] = 'خطای worker: ' . $e->getMessage();
        } finally {
            bmfa_job_lock_release($lock);
        }

        $job = bmfa_job_row($job_id);
        if ($job && in_array((string) $job->status, ['queued', 'running'], true)) {
            $counts = bmfa_job_counts($job_id);
            $out['more'] = $counts['queued'] > 0 || $counts['processing'] > 0;
        }
        bmfa_jobs_sync_active_flag(false);
        return $out;
    }

    /** worker/token جاافتاده را در صفحه‌ی وضعیت دوباره راه می‌اندازد؛ اگر worker زنده باشد قفل مانع دخالت می‌شود. */
    function bmfa_job_nudge($job_id) {
        global $wpdb;
        $job_id = (int) $job_id;
        $job = bmfa_job_row($job_id);
        if (!$job || !in_array((string) $job->status, ['queued', 'running'], true)) {
            return ['ok' => true, 'active' => false, 'dispatched' => false];
        }
        $lock = bmfa_job_lock_acquire($job_id);
        if ($lock === '') {
            return ['ok' => true, 'active' => true, 'dispatched' => false];
        }
        $token = '';
        try {
            bmfa_job_recover_processing($job_id);
            $job = bmfa_job_refresh($job_id);
            if ($job && in_array((string) $job->status, ['queued', 'running'], true)) {
                $counts = bmfa_job_counts($job_id);
                if ($counts['queued'] > 0) {
                    $token = bmfa_jobs_make_token();
                    $wpdb->update(bmfa_jobs_table(), [
                        'status'       => 'running',
                        'token_hash'   => bmfa_job_random_token_hash($token),
                        'last_error'   => '',
                        'updated_at'   => bmfa_jobs_now(),
                    ], ['id' => $job_id], ['%s', '%s', '%s', '%s'], ['%d']);
                }
            }
        } finally {
            bmfa_job_lock_release($lock);
        }
        if ($token !== '') {
            $dispatch = bmfa_job_dispatch($job_id, $token);
            bmfa_jobs_schedule_tick(10);
            if (empty($dispatch['ok'])) {
                bmfa_job_set_error($job_id, (string) $dispatch['message']);
                bmfa_jobs_sync_active_flag(false);
                return ['ok' => false, 'active' => false, 'dispatched' => false, 'message' => (string) $dispatch['message']];
            }
            bmfa_jobs_sync_active_flag(false);
            return ['ok' => true, 'active' => false, 'dispatched' => true];
        }
        bmfa_jobs_sync_active_flag(false);
        return ['ok' => true, 'active' => false, 'dispatched' => false];
    }

    /** توقف نرم: آیتم جاری تمام می‌شود و worker بعدی دیگر claim نمی‌کند. */
    function bmfa_job_pause($job_id) {
        global $wpdb;
        $job = bmfa_job_row($job_id);
        if (!$job) {
            return ['ok' => false, 'message' => 'صف پیدا نشد.'];
        }
        if (!in_array((string) $job->status, ['queued', 'running'], true)) {
            return ['ok' => false, 'message' => 'این صف در وضعیت فعالی نیست.'];
        }
        $wpdb->update(bmfa_jobs_table(), ['status' => 'paused', 'updated_at' => bmfa_jobs_now()], ['id' => (int) $job_id], ['%s', '%s'], ['%d']);
        bmfa_jobs_sync_active_flag(false);
        return ['ok' => true, 'job' => bmfa_job_json($job_id, bmfa_job_worker_active($job_id))];
    }

    /** ادامه‌ی صف متوقف/قطع‌شده یا تلاش دوباره‌ی خطاها؛ قفل باعث می‌شود worker زنده دوباره صف نشود. */
    function bmfa_job_resume_unlocked($job_id, $retry_failed = false) {
        global $wpdb;
        $job_id = (int) $job_id;
        $job = bmfa_job_row($job_id);
        if (!$job) {
            return ['ok' => false, 'message' => 'صف پیدا نشد.'];
        }
        $lock = bmfa_job_lock_acquire($job_id);
        if ($lock === '') {
            return ['ok' => false, 'message' => 'worker هنوز زنده است یا قفل دیتابیس قابل گرفتن نیست؛ هیچ آیتمی دوباره‌صف نشد.'];
        }
        $token = '';
        try {
            bmfa_job_recover_processing($job_id);
            if ($retry_failed) {
                $wpdb->update(bmfa_job_items_table(), ['status' => 'queued', 'updated_at' => bmfa_jobs_now()], ['job_id' => $job_id, 'status' => 'failed'], ['%s', '%s'], ['%d', '%s']);
            }
            $counts = bmfa_job_counts($job_id);
            if ($counts['queued'] < 1) {
                bmfa_job_refresh($job_id);
            } else {
                $token = bmfa_jobs_make_token();
                $wpdb->update(bmfa_jobs_table(), [
                    'status'       => 'running',
                    'token_hash'   => bmfa_job_random_token_hash($token),
                    'last_error'   => '',
                    'finished_at'  => null,
                    'updated_at'   => bmfa_jobs_now(),
                ], ['id' => $job_id], ['%s', '%s', '%s', '%s', '%s'], ['%d']);
            }
        } finally {
            bmfa_job_lock_release($lock);
        }
        if ($token === '') {
            bmfa_jobs_sync_active_flag(false);
            return ['ok' => false, 'message' => $retry_failed ? 'صف مورد ناموفقی برای تلاش دوباره ندارد.' : 'صف آیتم معلقی ندارد؛ همه‌ی موارد تمام شده‌اند.'];
        }
        bmfa_jobs_sync_active_flag(false);
        bmfa_jobs_schedule_tick(5);
        $dispatch = bmfa_job_dispatch($job_id, $token);
        if (empty($dispatch['ok'])) {
            bmfa_job_set_error($job_id, (string) $dispatch['message']);
        }
        return ['ok' => true, 'job' => bmfa_job_json($job_id, !empty($dispatch['ok'])), 'dispatched' => !empty($dispatch['ok']), 'dispatch_message' => (string) ($dispatch['message'] ?? '')];
    }

    /**
     * Resume and queue creation share a site-wide lock; completed jobs with retryable failures
     * cannot be resumed alongside a newer active batch.
     */
    function bmfa_job_resume($job_id, $retry_failed = false) {
        global $wpdb;
        $job_id = (int) $job_id;
        $start_lock = bmfa_jobs_create_lock_acquire();
        if ($start_lock === '') {
            return ['ok' => false, 'message' => 'قفل صف برای ادامه گرفته نشد؛ چند لحظه بعد دوباره تلاش کنید.'];
        }
        try {
            $blocker = bmfa_jobs_exclusive_blocker($job_id);
            if ($blocker) {
                if ($blocker['status'] === 'unknown') {
                    return ['ok' => false, 'message' => 'وضعیت صف‌های دیگر از دیتابیس بررسی نشد؛ برای جلوگیری از اجرای هم‌زمان، ادامه‌ی صف متوقف شد. چند لحظه بعد دوباره تلاش کنید.'];
                }
                if ($blocker['status'] === 'paused') {
                    return ['ok' => false, 'message' => 'توقف امن صف ' . $blocker['id'] . ' هنوز کامل نشده یا آزادشدن worker آن تأیید نشد؛ پس از پایان آیتم جاری دوباره تلاش کنید.'];
                }
                return ['ok' => false, 'message' => 'صف ' . $blocker['id'] . ' هنوز در حال اجرا یا راه‌اندازی است؛ ابتدا بگذارید کامل شود یا آن را امن متوقف کنید. صف‌های متوقف‌شده‌ی دیگر حفظ می‌شوند و بعداً قابل ادامه‌اند.'];
            }
            return bmfa_job_resume_unlocked($job_id, $retry_failed);
        } finally {
            bmfa_job_lock_release($start_lock);
        }
    }

    /** JSON فشرده برای status/list؛ توکن worker هرگز به مرورگر فرستاده نمی‌شود. */
    function bmfa_job_json($job_id, $worker_active = null) {
        global $wpdb;
        $job = bmfa_job_refresh($job_id);
        if (!$job) {
            return null;
        }
        $counts = bmfa_job_counts($job_id);
        if ($worker_active === null) {
            $worker_active = in_array((string) $job->status, ['queued', 'running', 'paused'], true) ? bmfa_job_worker_active($job_id) : false;
        }
        $current = null;
        if ((int) $job->current_source > 0) {
            $current = $wpdb->get_row($wpdb->prepare(
                'SELECT source_id, artist, song, slug FROM ' . bmfa_table() . ' WHERE source_id = %d',
                (int) $job->current_source
            ));
        }
        $current_title = '';
        if ($current) {
            $current_title = trim((string) $current->artist . ' – ' . (string) $current->song, ' –');
            if ($current_title === '') {
                $current_title = (string) $current->slug;
            }
        }
        $status = (string) $job->status;
        $can_resume = ($status === 'paused' && !$worker_active)
            || $status === 'failed'
            || (($status === 'complete') && $counts['failed'] > 0)
            || (in_array($status, ['queued', 'running'], true) && !$worker_active);
        return [
            'id'            => (int) $job->id,
            'status'        => $status,
            'total'         => (int) $job->total,
            'done'          => (int) $counts['done'],
            'ok'            => (int) $counts['ok'],
            'exists'        => (int) $counts['exists'],
            'skipped'       => (int) $counts['skipped'],
            'failed'        => (int) $counts['failed'],
            'warnings'      => (int) $counts['warnings'],
            'queued'        => (int) $counts['queued'],
            'processing'    => (int) $counts['processing'],
            'current_id'    => $current ? (int) $current->source_id : 0,
            'current_title' => $current_title,
            'created_at'    => (string) $job->created_at,
            'updated_at'    => (string) $job->updated_at,
            'finished_at'   => $job->finished_at ? (string) $job->finished_at : '',
            'last_error'    => (string) $job->last_error,
            'worker_active' => (bool) $worker_active,
            'can_resume'    => (bool) $can_resume,
        ];
    }

    /** فهرست صفحه‌بندی‌شده‌ی آهنگ‌های منتظر/در حال پردازش یک صف. */
    function bmfa_job_queue_items($job_id, $page = 1, $per = 50) {
        global $wpdb;
        $job_id = (int) $job_id;
        if ($job_id < 1 || !bmfa_job_row($job_id)) {
            return ['ok' => false, 'message' => 'صف پیدا نشد.'];
        }
        $page = max(1, (int) $page);
        $per = max(1, min(100, (int) $per));
        $counts = bmfa_job_counts($job_id);
        $total = (int) $counts['queued'] + (int) $counts['processing'];
        $pages = max(1, (int) ceil($total / $per));
        $page = min($page, $pages);
        $offset = ($page - 1) * $per;
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT i.id, i.seq, i.source_id, i.status, a.artist, a.song, a.slug
             FROM " . bmfa_job_items_table() . " i
             LEFT JOIN " . bmfa_table() . " a ON a.source_id = i.source_id
             WHERE i.job_id = %d AND i.status IN ('queued', 'processing')
             ORDER BY i.seq ASC LIMIT %d OFFSET %d",
            $job_id,
            $per,
            $offset
        ));
        if (!empty($wpdb->last_error)) {
            return ['ok' => false, 'message' => 'خواندن آهنگ‌های صف ناموفق بود: ' . (string) $wpdb->last_error];
        }
        $items = [];
        foreach ($rows as $row) {
            $source_id = (int) $row->source_id;
            $title = trim((string) $row->artist . ' – ' . (string) $row->song, ' –');
            if ($title === '') {
                $title = (string) $row->slug;
            }
            if ($title === '') {
                $title = '#' . $source_id;
            }
            $items[] = [
                'id'        => (int) $row->id,
                'seq'       => (int) $row->seq,
                'source_id' => $source_id,
                'status'    => (string) $row->status,
                'title'     => $title,
            ];
        }
        return [
            'ok'         => true,
            'job_id'     => $job_id,
            'items'      => $items,
            'total'      => $total,
            'queued'     => (int) $counts['queued'],
            'processing' => (int) $counts['processing'],
            'page'       => $page,
            'per'        => $per,
            'pages'      => $pages,
        ];
    }

    /** کنار گذاشتن امن یک آهنگ منتظر؛ worker فعال قفل را نگه می‌دارد و آیتم جاری حذف‌پذیر نیست. */
    function bmfa_job_skip_item($job_id, $item_id) {
        global $wpdb;
        $job_id = (int) $job_id;
        $item_id = (int) $item_id;
        if ($job_id < 1 || $item_id < 1) {
            return ['ok' => false, 'message' => 'شناسه‌ی صف یا آیتم معتبر نیست.'];
        }
        $lock = bmfa_job_lock_acquire($job_id);
        if ($lock === '') {
            return ['ok' => false, 'message' => 'worker هنوز فعال است؛ صف را امن متوقف کنید و پس از پایان آهنگ جاری دوباره تلاش کنید.'];
        }
        $result = ['ok' => false, 'message' => 'آیتم از صف برداشته نشد.'];
        try {
            $job = bmfa_job_row($job_id);
            if (!$job) {
                $result['message'] = 'صف پیدا نشد.';
            } elseif (!in_array((string) $job->status, ['queued', 'running', 'paused'], true)) {
                $result['message'] = 'این صف دیگر آهنگ منتظری برای تغییر ندارد.';
            } else {
                $item = $wpdb->get_row($wpdb->prepare(
                    'SELECT id, status FROM ' . bmfa_job_items_table() . ' WHERE id = %d AND job_id = %d LIMIT 1',
                    $item_id,
                    $job_id
                ));
                if (!$item) {
                    $result['message'] = 'آیتم در این صف پیدا نشد.';
                } elseif ((string) $item->status !== 'queued') {
                    $result['message'] = (string) $item->status === 'processing'
                        ? 'این آهنگ در حال پردازش است و قابل برداشتن نیست.'
                        : 'این آهنگ دیگر در صف انتظار نیست.';
                } else {
                    $updated = $wpdb->update(
                        bmfa_job_items_table(),
                        ['status' => 'skipped', 'message' => 'از صف فعلی توسط کاربر کنار گذاشته شد؛ پست یا ردیف آرشیو حذف نشد.', 'updated_at' => bmfa_jobs_now()],
                        ['id' => $item_id, 'job_id' => $job_id, 'status' => 'queued'],
                        ['%s', '%s', '%s'],
                        ['%d', '%d', '%s']
                    );
                    if ($updated !== 1) {
                        $result['message'] = 'آیتم هم‌زمان تغییر کرد؛ فهرست صف را تازه کنید و دوباره بررسی کنید.';
                    } else {
                        bmfa_job_refresh($job_id);
                        $result = ['ok' => true, 'message' => 'آهنگ از صف فعلی کنار گذاشته شد؛ پست و ردیف آرشیو حذف نشد.'];
                    }
                }
            }
        } finally {
            bmfa_job_lock_release($lock);
        }
        if (!empty($result['ok'])) {
            bmfa_jobs_sync_active_flag(false);
            $job = bmfa_job_row($job_id);
            if ($job && in_array((string) $job->status, ['queued', 'running'], true)) {
                bmfa_jobs_schedule_tick(5);
            }
        }
        return $result;
    }

    /** جزئیات محدودِ موارد ناموفق/ردشده برای پنجره‌ی پیشرفت؛ فهرست صف‌ها خلاصه می‌ماند. */
    function bmfa_job_issues($job_id, $limit = 100) {
        global $wpdb;
        $limit = max(1, min(200, (int) $limit));
        $rows = (array) $wpdb->get_results($wpdb->prepare(
            "SELECT i.seq, i.source_id, i.status, i.message, i.warning, a.artist, a.song, a.slug
             FROM " . bmfa_job_items_table() . " i
             LEFT JOIN " . bmfa_table() . " a ON a.source_id = i.source_id
             WHERE i.job_id = %d AND (i.status IN ('failed', 'skipped') OR i.warning <> '')
             ORDER BY i.seq ASC LIMIT %d",
            (int) $job_id,
            $limit
        ));
        $issues = [];
        foreach ($rows as $row) {
            $title = trim((string) $row->artist . ' – ' . (string) $row->song, ' –');
            if ($title === '') {
                $title = (string) $row->slug;
            }
            $issues[] = [
                'seq'       => (int) $row->seq,
                'source_id' => (int) $row->source_id,
                'status'    => (string) $row->status,
                'title'     => $title,
                'message'   => (string) $row->message,
                'warning'   => (string) $row->warning,
            ];
        }
        $total = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM " . bmfa_job_items_table() . " WHERE job_id = %d AND (status IN ('failed', 'skipped') OR warning <> '')",
            (int) $job_id
        ));
        return ['items' => $issues, 'total' => $total, 'truncated' => max(0, $total - count($issues))];
    }

    /**
     * Progress/status. اگر صف جاری بدون worker ماند، وضعیت processing بررسی و worker امن دوباره راه‌اندازی می‌شود.
     */
    function bmfa_job_status($job_id, $nudge = true) {
        $job = bmfa_job_row($job_id);
        if (!$job) {
            return null;
        }
        $worker_hint = null;
        if ($nudge && in_array((string) $job->status, ['queued', 'running'], true)) {
            $nudged = bmfa_job_nudge($job_id);
            if (!empty($nudged['active']) || !empty($nudged['dispatched'])) {
                $worker_hint = true;
            }
        }
        return bmfa_job_json($job_id, $worker_hint);
    }

    function bmfa_jobs_recent($limit = 20, $nudge = true) {
        global $wpdb;
        $limit = max(1, min(50, (int) $limit));
        $recent_ids = (array) $wpdb->get_col($wpdb->prepare('SELECT id FROM ' . bmfa_jobs_table() . ' ORDER BY id DESC LIMIT %d', $limit));
        $open_ids = (array) $wpdb->get_col(
            "SELECT id FROM " . bmfa_jobs_table() . " WHERE status IN ('queued', 'running', 'paused') ORDER BY id DESC"
        );
        // Keep every unfinished/paused queue visible so an older paused queue can still be resumed later.
        $ids = array_values(array_unique(array_map('intval', array_merge($open_ids, $recent_ids))));
        rsort($ids, SORT_NUMERIC);
        $jobs = [];
        foreach ($ids as $id) {
            $row = bmfa_job_row((int) $id);
            if (!$row) {
                continue;
            }
            $worker_hint = null;
            if ($nudge && in_array((string) $row->status, ['queued', 'running'], true)) {
                $nudged = bmfa_job_nudge((int) $id);
                if (!empty($nudged['active']) || !empty($nudged['dispatched'])) {
                    $worker_hint = true;
                }
            }
            $job = bmfa_job_json((int) $id, $worker_hint);
            if ($job) {
                $jobs[] = $job;
            }
        }
        return $jobs;
    }

    /**
     * WP-Cron fallback: اگر loopback worker/پروسه‌ی PHP قطع شد، قفل آزادشده نشان می‌دهد آیتم processing قابل بازیابی است.
     * اجرای cron مستقیم و احراز‌شده از داخل WordPress است و به رمز Basic کاربر وابسته نیست.
     */
    function bmfa_jobs_cron_tick() {
        global $wpdb;
        if (!bmfa_jobs_install()) {
            return false;
        }
        $job_id = (int) $wpdb->get_var("SELECT id FROM " . bmfa_jobs_table() . " WHERE status IN ('queued', 'running') ORDER BY id ASC LIMIT 1");
        if ($job_id < 1) {
            bmfa_jobs_sync_active_flag(false);
            return false;
        }
        $result = bmfa_job_process_one($job_id, '', true);
        bmfa_jobs_sync_active_flag(true);
        return !empty($result['processed']);
    }
}
