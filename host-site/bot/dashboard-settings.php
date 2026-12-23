<?php
/**
 * Private, allow-listed dashboard overrides for the existing bot configuration.
 * The main config remains the source of defaults; no code is evaluated from JSON.
 */

if (!function_exists('bm_panel_settings_schema')) {
    function bm_panel_settings_schema() {
        return [
            'bot_auto_video' => ['type' => 'bool'],
            'bot_auto_album' => ['type' => 'bool'],
            'bot_auto_media_items' => ['type' => 'int', 'min' => 1, 'max' => 50],
            'bot_auto_media_first' => ['type' => 'int', 'min' => 0, 'max' => 50],
            'bot_title_template' => ['type' => 'text', 'min_length' => 8, 'max_length' => 220],
            'bot_same_title' => ['type' => 'choice', 'values' => ['skip', 'number']],
            'bot_publish_without_files' => ['type' => 'bool'],
            'bot_dl_transport' => ['type' => 'choice', 'values' => ['auto', 'form', 'wrapped', 'multipart']],
            'bot_cover_size' => ['type' => 'int', 'min' => 0, 'max' => 3000],
            'bot_webp' => ['type' => 'bool'],
            'bot_webp_quality' => ['type' => 'int', 'min' => 1, 'max' => 100],
            'bot_watermark' => ['type' => 'bool'],
            'bot_watermark_position' => ['type' => 'choice', 'values' => ['bottom-right', 'bottom-left', 'top-right', 'top-left']],
            'bot_watermark_width' => ['type' => 'int', 'min' => 5, 'max' => 40],
            'bot_watermark_opacity' => ['type' => 'int', 'min' => 10, 'max' => 100],
            'bot_watermark_shadow' => ['type' => 'bool'],
            'bot_watermark_plate' => ['type' => 'choice', 'values' => ['auto', 'square', 'rect', 'none']],
            'bot_watermark_plate_style' => ['type' => 'choice', 'values' => ['glass', 'solid']],
            'bot_watermark_plate_opacity' => ['type' => 'int', 'min' => 10, 'max' => 100],
        ];
    }

    function bm_panel_settings_path() {
        return __DIR__ . '/panel-data/settings.json';
    }

    function bm_panel_clean_setting($key, $value, &$error = null) {
        $schema = bm_panel_settings_schema();
        if (!isset($schema[$key])) {
            $error = 'تنظیم ناشناخته است.';
            return null;
        }

        $rule = $schema[$key];
        switch ($rule['type']) {
            case 'bool':
                if (is_bool($value)) {
                    return $value;
                }
                if ($value === 1 || $value === '1' || $value === 'on' || $value === 'true') {
                    return true;
                }
                if ($value === 0 || $value === '0' || $value === '' || $value === 'off' || $value === 'false' || $value === null) {
                    return false;
                }
                $error = 'مقدار روشن/خاموش معتبر نیست.';
                return null;

            case 'int':
                if (is_int($value)) {
                    $number = $value;
                } elseif (is_string($value) && preg_match('/^-?\d+$/', trim($value))) {
                    $number = (int) trim($value);
                } else {
                    $error = 'باید یک عدد صحیح وارد شود.';
                    return null;
                }
                if ($number < $rule['min'] || $number > $rule['max']) {
                    $error = 'عدد باید بین ' . $rule['min'] . ' و ' . $rule['max'] . ' باشد.';
                    return null;
                }
                return $number;

            case 'choice':
                if (!is_string($value) || !in_array($value, $rule['values'], true)) {
                    $error = 'یکی از گزینه‌های فهرست را انتخاب کنید.';
                    return null;
                }
                return $value;

            case 'text':
                if (!is_string($value)) {
                    $error = 'متن واردشده معتبر نیست.';
                    return null;
                }
                $text = trim(strip_tags($value));
                if (preg_match('/[\x00-\x1F\x7F]/', $text)) {
                    $error = 'متن نباید دارای نویسه‌ی کنترلی باشد.';
                    return null;
                }
                if (strlen($text) < $rule['min_length'] || strlen($text) > $rule['max_length']) {
                    $error = 'طول متن عنوان باید بین ' . $rule['min_length'] . ' تا ' . $rule['max_length'] . ' نویسه باشد.';
                    return null;
                }
                if (strpos($text, '{song}') === false || strpos($text, '{artist}') === false) {
                    $error = 'الگو باید هر دو جای‌نگهدار {song} و {artist} را داشته باشد.';
                    return null;
                }
                return $text;
        }

        $error = 'نوع تنظیم پشتیبانی نمی‌شود.';
        return null;
    }

    function bm_panel_read_settings() {
        static $loaded = false;
        static $settings = [];
        if ($loaded) {
            return $settings;
        }
        $loaded = true;

        $path = bm_panel_settings_path();
        if (is_link($path) || !is_file($path) || !is_readable($path)) {
            return $settings;
        }
        $json = @file_get_contents($path);
        if (!is_string($json) || $json === '') {
            return $settings;
        }
        $raw = json_decode($json, true);
        if (!is_array($raw)) {
            return $settings;
        }

        foreach (bm_panel_settings_schema() as $key => $rule) {
            if (!array_key_exists($key, $raw)) {
                continue;
            }
            $error = null;
            $value = bm_panel_clean_setting($key, $raw[$key], $error);
            if ($error === null) {
                $settings[$key] = $value;
            }
        }
        return $settings;
    }

    function bm_panel_apply_settings() {
        foreach (bm_panel_read_settings() as $key => $value) {
            $GLOBALS[$key] = $value;
        }
    }

    function bm_panel_current_settings() {
        $values = [];
        foreach (bm_panel_settings_schema() as $key => $rule) {
            if (array_key_exists($key, $GLOBALS)) {
                $values[$key] = $GLOBALS[$key];
            }
        }
        return $values;
    }

    function bm_panel_validate_settings($posted) {
        $current = bm_panel_current_settings();
        $values = [];
        $errors = [];
        if (!is_array($posted)) {
            return [$current, ['فرم تنظیمات معتبر نیست.']];
        }

        foreach (bm_panel_settings_schema() as $key => $rule) {
            if ($rule['type'] === 'bool' && !array_key_exists($key, $posted)) {
                $values[$key] = false;
                continue;
            }
            if (!array_key_exists($key, $posted)) {
                if (array_key_exists($key, $current)) {
                    $values[$key] = $current[$key];
                }
                continue;
            }
            $error = null;
            $value = bm_panel_clean_setting($key, $posted[$key], $error);
            if ($error !== null) {
                $errors[] = $key . ': ' . $error;
                if (array_key_exists($key, $current)) {
                    $values[$key] = $current[$key];
                }
                continue;
            }
            $values[$key] = $value;
        }

        if (isset($values['bot_auto_media_items'], $values['bot_auto_media_first'])
            && $values['bot_auto_media_first'] > $values['bot_auto_media_items']) {
            $errors[] = 'تعداد آیتم‌های شروع اولیه نمی‌تواند از تعداد آیتم‌های قابل بررسی بیشتر باشد.';
        }
        return [$values, $errors];
    }

    function bm_panel_write_settings($values, &$error = null) {
        $schema = bm_panel_settings_schema();
        $clean = [];
        foreach ($schema as $key => $rule) {
            if (!array_key_exists($key, $values)) {
                $error = 'یکی از تنظیمات مجاز ارسال نشده است.';
                return false;
            }
            $field_error = null;
            $value = bm_panel_clean_setting($key, $values[$key], $field_error);
            if ($field_error !== null) {
                $error = $key . ': ' . $field_error;
                return false;
            }
            $clean[$key] = $value;
        }
        if ($clean['bot_auto_media_first'] > $clean['bot_auto_media_items']) {
            $error = 'تعداد آیتم‌های شروع اولیه نمی‌تواند از تعداد آیتم‌های قابل بررسی بیشتر باشد.';
            return false;
        }

        $path = bm_panel_settings_path();
        $dir = dirname($path);
        if (is_link($dir) || is_link($path)) {
            $error = 'مسیر ذخیره‌ی تنظیمات ایمن نیست؛ پیوند نمادین شناسایی شد.';
            return false;
        }
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            $error = 'پوشه‌ی خصوصی تنظیمات ساخته نشد؛ دسترسی نوشتن هاست را بررسی کنید.';
            return false;
        }
        @chmod($dir, 0750);
        if (!is_writable($dir)) {
            $error = 'پوشه‌ی تنظیمات اجازه‌ی نوشتن ندارد.';
            return false;
        }

        $json = json_encode($clean, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            $error = 'تنظیمات به قالب JSON تبدیل نشد.';
            return false;
        }
        $temporary = @tempnam($dir, '.panel-settings-');
        if (!is_string($temporary) || $temporary === '') {
            $error = 'فایل موقت برای ذخیره‌ی امن ساخته نشد.';
            return false;
        }
        @chmod($temporary, 0640);
        $written = @file_put_contents($temporary, $json . "\n", LOCK_EX);
        if ($written !== strlen($json . "\n")) {
            @unlink($temporary);
            $error = 'نوشتن فایل تنظیمات کامل نشد.';
            return false;
        }
        if (!@rename($temporary, $path)) {
            @unlink($temporary);
            $error = 'جایگزینی اتمی فایل تنظیمات ناموفق بود؛ فایل قبلی دست‌نخورده ماند.';
            return false;
        }
        @chmod($path, 0640);
        return true;
    }
}

// The normal config is loaded first; these optional values only override explicitly saved,
// validated keys. If the JSON file does not exist, the established config remains unchanged.
bm_panel_apply_settings();
