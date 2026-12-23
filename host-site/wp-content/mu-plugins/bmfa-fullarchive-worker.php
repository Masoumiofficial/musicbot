<?php
/**
 * BMFA durable queue recovery — must-use plugin
 *
 * Registers a lightweight WP-Cron fallback while a Full Archive queue is active.
 * The normal runner is the authenticated, non-blocking loopback worker from core/api.php;
 * this fallback can recover a worker process/request that died between checkpoints.
 */
if (!defined('ABSPATH')) {
    exit;
}

function bmfa_mu_queue_paths() {
    $roots = [];
    if (defined('ABSPATH')) {
        $roots[] = rtrim((string) ABSPATH, '/\\');
    }
    if (defined('WP_CONTENT_DIR')) {
        $roots[] = dirname((string) WP_CONTENT_DIR);
    }
    if (!empty($_SERVER['DOCUMENT_ROOT'])) {
        $roots[] = rtrim((string) $_SERVER['DOCUMENT_ROOT'], '/\\');
    }
    foreach (array_unique($roots) as $root) {
        $bot = $root . '/bot';
        $postsaz = $root . '/postsaz';
        $fullarchive = $root . '/full-archive';
        if (is_file($bot . '/config.php') && is_file($fullarchive . '/core/jobs.php')) {
            return [
                'bot' => $bot,
                'postsaz' => $postsaz,
                'fullarchive' => $fullarchive,
            ];
        }
    }
    return [];
}

/** Load config files inside this function and publish their assigned settings globally. */
function bmfa_mu_require_config_globals($path) {
    $before = array_fill_keys(array_keys(get_defined_vars()), true);
    require_once $path;
    foreach (get_defined_vars() as $name => $value) {
        if (!isset($before[$name]) && $name !== 'GLOBALS') {
            $GLOBALS[$name] = $value;
        }
    }
}

/** Load publishing engines only when a queue is actually being recovered or processed. */
function bmfa_mu_queue_load_runtime() {
    static $loaded = false;
    if ($loaded) {
        return true;
    }
    $paths = bmfa_mu_queue_paths();
    if (!$paths) {
        return false;
    }
    $bot = $paths['bot'];
    $postsaz = $paths['postsaz'];
    $fullarchive = $paths['fullarchive'];
    $required = [
        $bot . '/config.php',
        $bot . '/auth.php',
        $bot . '/source.php',
        $bot . '/send.php',
        $fullarchive . '/core/fullarchive.php',
        $fullarchive . '/core/jobs.php',
    ];
    foreach ($required as $file) {
        if (!is_file($file)) {
            return false;
        }
    }

    bmfa_mu_require_config_globals($bot . '/config.php');
    require_once $bot . '/auth.php';
    require_once $bot . '/source.php';

    // Media types keep using the existing postsaz engine when that engine is installed.
    if (is_file($postsaz . '/config.php') && is_file($postsaz . '/engine.php') && is_file($bot . '/media.php')) {
        bmfa_mu_require_config_globals($postsaz . '/config.php');
        require_once $postsaz . '/engine.php';
        require_once $bot . '/media.php';
    }
    require_once $bot . '/send.php';
    require_once $fullarchive . '/core/fullarchive.php';
    require_once $fullarchive . '/core/jobs.php';
    $loaded = function_exists('bmfa_jobs_cron_tick') && function_exists('bmfa_send');
    return $loaded;
}

function bmfa_mu_queue_tick() {
    if (!bmfa_mu_queue_load_runtime()) {
        return;
    }
    set_time_limit(0);
    ignore_user_abort(true);
    bmfa_jobs_cron_tick();
}
add_action('bmfa_fullarchive_queue_tick', 'bmfa_mu_queue_tick');

/**
 * Repair the active flag from persisted job rows. This also covers a PHP exit immediately
 * after the job transaction committed but before the API updated the option/scheduled cron.
 */
function bmfa_mu_queue_reconcile() {
    global $wpdb;
    if (!is_object($wpdb) || empty($wpdb->prefix) || !method_exists($wpdb, 'prepare')) {
        return;
    }
    $paths = bmfa_mu_queue_paths();
    if (!$paths) {
        return;
    }
    $table = $wpdb->prefix . 'bm_fullarchive_jobs';
    $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
    if ($exists !== $table) {
        return;
    }
    $active = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE status IN ('queued', 'running')");
    if ($active < 1) {
        if (function_exists('get_option') && get_option('bmfa_fullarchive_jobs_active')) {
            update_option('bmfa_fullarchive_jobs_active', 0, false);
        }
        return;
    }

    update_option('bmfa_fullarchive_jobs_active', 1, false);
    if (function_exists('wp_schedule_single_event') && function_exists('wp_next_scheduled') && !wp_next_scheduled('bmfa_fullarchive_queue_tick')) {
        wp_schedule_single_event(time() + 5, 'bmfa_fullarchive_queue_tick');
    }
}
add_action('init', 'bmfa_mu_queue_reconcile', 1);

// On active-queue requests, make the cron callback ready immediately; otherwise keep page loads light.
if (function_exists('get_option') && get_option('bmfa_fullarchive_jobs_active')) {
    bmfa_mu_queue_load_runtime();
}
