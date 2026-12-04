<?php
include('config.php');
require_once __DIR__ . '/auth.php';
bm_require_auth();

require('../wp-load.php');

set_time_limit(0);

if (!empty($_POST['link'])) {
    $postUrl = filter_var($_POST['link'], FILTER_SANITIZE_URL);


    if (filter_var($postUrl, FILTER_VALIDATE_URL)) {
        $bot_source = 'manual'; // ارسال دستی (robo.php و آرشیو هنرمندان)؛ دسته‌ی منتخب با $cat_featured کنترل می‌شود

        // same_title=1 → اگر پستی با همین عنوان (ولی لینک مبدأ دیگر) وجود داشت، به جای رد شدن با شماره ثبت شود
        // («ساز و آواز (2)»). همان لینک مبدأ در هر حالت رد می‌شود.
        $bm_same_title = !empty($_POST['same_title']) && $_POST['same_title'] !== '0' ? 'number' : 'skip';

        include('script.php');

        $permalink = rawurlencode(get_permalink($post_id));
        $my_title = rawurlencode(get_the_title($post_id));
        // بدون دامنه (همین پوشه): با تغییر دامنه‌ی سایت چیزی عوض نمی‌شود
        $bot_base     = rtrim(str_replace('\\', '/', dirname((string) $_SERVER['SCRIPT_NAME'])), '/');
        $redirect_url = "{$bot_base}/robo.php?q={$permalink}&t={$my_title}";
        
        exit("<script>document.title = 'Redirecting...'; window.location.replace('{$redirect_url}');</script>");
    } else {

        exit('<script>alert("لینک وارد شده معتبر نیست."); window.history.back();</script>');
    }
} else {

    exit('<script>alert("لطفاً یک لینک وارد کنید."); window.history.back();</script>');
}
?>