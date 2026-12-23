<?php
/**
 * Canonical music identity helpers shared by every publishing source.
 *
 * ISRC is preferred when known. A normalized artist/title key is also stored as a
 * fallback so two providers can resolve to the same track without reusing their
 * provider-specific page URLs or SEO titles.
 */
if (!defined('ABSPATH')) {
    exit;
}

if (!function_exists('bm_song_identity_isrc')) {
    /** Return a normalized 12-character ISRC or an empty string. */
    function bm_song_identity_isrc($value) {
        if (is_array($value)) {
            foreach (['value', '@value', 'isrc', 'isrcCode', 'identifier'] as $key) {
                if (isset($value[$key])) {
                    $found = bm_song_identity_isrc($value[$key]);
                    if ($found !== '') {
                        return $found;
                    }
                }
            }
            foreach ($value as $item) {
                if (is_scalar($item)) {
                    $found = bm_song_identity_isrc((string) $item);
                    if ($found !== '') {
                        return $found;
                    }
                }
            }
            return '';
        }
        if (!is_scalar($value)) {
            return '';
        }
        $candidate = strtoupper((string) preg_replace('/[^A-Z0-9]/i', '', trim((string) $value)));
        return preg_match('/^[A-Z]{2}[A-Z0-9]{3}[0-9]{7}$/D', $candidate) ? $candidate : '';
    }

    /** Normalize Persian/Arabic spelling, diacritics, punctuation and common version labels. */
    function bm_song_identity_normalize_text($value) {
        $text = trim((string) $value);
        if ($text === '') {
            return '';
        }
        if (function_exists('wp_strip_all_tags')) {
            $text = wp_strip_all_tags($text);
        }
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = strtr($text, [
            'ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'ة' => 'ه', 'ۀ' => 'ه', 'ؤ' => 'و',
            'أ' => 'ا', 'إ' => 'ا', 'ٱ' => 'ا',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);

        // Keep the recording/version distinction, but make common Persian and English labels equivalent.
        $version_aliases = [
            '/(?<![\p{L}\p{N}])re[\s-]*mix(?![\p{L}\p{N}])/iu' => ' ریمیکس ',
            '/(?<![\p{L}\p{N}])ریمیکس(?![\p{L}\p{N}])/u' => ' ریمیکس ',
            '/(?<![\p{L}\p{N}])acoustic(?![\p{L}\p{N}])/iu' => ' آکوستیک ',
            '/(?<![\p{L}\p{N}])آکوستیک(?![\p{L}\p{N}])/u' => ' آکوستیک ',
            '/(?<![\p{L}\p{N}])(?:live\s+version|live)(?![\p{L}\p{N}])/iu' => ' لایو ',
            '/(?<![\p{L}\p{N}])(?:لایو|زنده)(?![\p{L}\p{N}])/u' => ' لایو ',
            '/(?<![\p{L}\p{N}])(?:instrumental|karaoke)(?![\p{L}\p{N}])/iu' => ' بی کلام ',
            '/(?<![\p{L}\p{N}])بی[\s\x{200C}]*کلام(?![\p{L}\p{N}])/u' => ' بی کلام ',
            '/(?<![\p{L}\p{N}])sped[\s-]*up(?![\p{L}\p{N}])/iu' => ' اسپد آپ ',
            '/(?<![\p{L}\p{N}])slowed(?:[\s-]*reverb)?(?![\p{L}\p{N}])/iu' => ' اسلو ',
            '/(?<![\p{L}\p{N}])nightcore(?![\p{L}\p{N}])/iu' => ' نایتکور ',
        ];
        foreach ($version_aliases as $pattern => $replacement) {
            $text = (string) preg_replace($pattern, $replacement, $text);
        }

        // Remove Arabic vowel marks, tatweel, joiners and invisible BOM; they are not title distinctions.
        $text = (string) preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}\x{200B}-\x{200D}\x{FEFF}]/u', '', $text);
        if (function_exists('mb_strtolower')) {
            $text = mb_strtolower($text, 'UTF-8');
        } else {
            $text = strtolower($text);
        }
        $text = (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text);
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** Normalize a multi-artist credit without depending on provider-specific separators/order. */
    function bm_song_identity_normalize_artists($value) {
        $value = trim((string) $value);
        if ($value === '') {
            return '';
        }
        $parts = preg_split('/\s*(?:[،,&\/|+]|\s+و\s+|\s+فیت\s+|\s+(?:feat\.?|ft\.?|featuring|and)\s+)\s*/iu', $value);
        if (!is_array($parts) || !$parts) {
            $parts = [$value];
        }
        $artists = [];
        foreach ($parts as $part) {
            $name = bm_song_identity_normalize_text($part);
            if ($name !== '') {
                $artists[$name] = $name;
            }
        }
        $artists = array_values($artists);
        sort($artists, SORT_STRING);
        return implode(' + ', $artists);
    }

    /** Keep a remix's type marker in the identity even when a provider stores it outside the song name. */
    function bm_song_identity_track_title($song, $type = '') {
        $song = trim((string) $song);
        if (sanitize_key((string) $type) === 'remix'
            && !preg_match('/(?:ریمیکس|re[\s-]*mix)/iu', $song)) {
            $song .= ' ریمیکس';
        }
        return $song;
    }

    /**
     * Candidate identity keys: ISRC plus Persian/English and mixed artist/title pairs.
     * The fallback includes version words, so a labeled remix/live version remains distinct.
     */
    function bm_song_identity_keys($artist, $song, $isrc = '', $artist_en = '', $song_en = '') {
        $keys = [];
        $isrc = bm_song_identity_isrc($isrc);
        if ($isrc !== '') {
            $keys[] = 'isrc:' . $isrc;
        }

        $pairs = [
            [(string) $artist, (string) $song],
            [(string) $artist_en, (string) $song_en],
            [(string) $artist, (string) $song_en],
            [(string) $artist_en, (string) $song],
        ];
        foreach ($pairs as $pair) {
            $artist_key = bm_song_identity_normalize_artists($pair[0]);
            $song_key = bm_song_identity_normalize_text($pair[1]);
            if ($artist_key === '' || $song_key === '') {
                continue;
            }
            $keys[] = 'name:' . hash('sha256', $artist_key . "\0" . $song_key);
        }
        return array_values(array_unique($keys));
    }

    /** Return the oldest matching post with one of the stored keys, or zero. */
    function bm_song_identity_find_post(array $keys, $candidate_isrc = '') {
        global $wpdb;
        $keys = array_values(array_unique(array_filter(array_map('strval', $keys), 'strlen')));
        if (!$keys || !isset($wpdb->posts, $wpdb->postmeta) || !method_exists($wpdb, 'prepare')) {
            return 0;
        }
        $placeholders = implode(', ', array_fill(0, count($keys), '%s'));
        $args = array_merge(['_bm_song_identity'], $keys);
        $sql = "SELECT DISTINCT p.ID
                FROM {$wpdb->posts} p
                INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
                WHERE p.post_type = 'post'
                  AND p.post_status IN ('publish', 'draft', 'pending', 'future', 'private')
                  AND pm.meta_key = %s
                  AND pm.meta_value IN ({$placeholders})
                ORDER BY p.ID ASC";
        $found = $wpdb->get_col($wpdb->prepare($sql, $args));
        $candidate_isrc = bm_song_identity_isrc($candidate_isrc);
        foreach ((array) $found as $post_id) {
            $post_id = (int) $post_id;
            if ($post_id <= 0) {
                continue;
            }
            $stored_isrc = bm_song_identity_isrc(get_post_meta($post_id, '_bm_isrc', true));
            // If both providers identify different recordings, the matching title alone must not merge them.
            if ($candidate_isrc !== '' && $stored_isrc !== '' && !hash_equals($candidate_isrc, $stored_isrc)) {
                continue;
            }
            return $post_id;
        }
        return 0;
    }

    /** Serialize simultaneous imports from different providers for the same canonical track. */
    function bm_song_identity_lock_hold(array $keys, $timeout = 5) {
        global $wpdb;
        $keys = array_values(array_unique(array_filter(array_map('strval', $keys), 'strlen')));
        if (!$keys || !is_object($wpdb) || !method_exists($wpdb, 'get_var') || !method_exists($wpdb, 'prepare')) {
            return false;
        }
        $identity = $keys[0];
        foreach ($keys as $key) {
            if (strpos($key, 'name:') === 0) {
                $identity = $key; // ISRC-present and ISRC-missing providers still serialize on the shared name key.
                break;
            }
        }
        $scope = (string) ($wpdb->dbname ?? '') . '|' . (string) ($wpdb->prefix ?? '') . '|' . $identity;
        $lock = 'bm_song_' . substr(hash('sha256', $scope), 0, 56); // MySQL/MariaDB limit: 64 bytes.
        if (!empty($GLOBALS['bm_song_identity_locks'][$lock])) {
            return true;
        }
        $timeout = max(0, min(15, (int) $timeout));
        $got = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock, $timeout));
        if ((string) $got !== '1') {
            return false;
        }
        if (!isset($GLOBALS['bm_song_identity_locks']) || !is_array($GLOBALS['bm_song_identity_locks'])) {
            $GLOBALS['bm_song_identity_locks'] = [];
        }
        $GLOBALS['bm_song_identity_locks'][$lock] = true;
        if (empty($GLOBALS['bm_song_identity_shutdown_registered'])) {
            $GLOBALS['bm_song_identity_shutdown_registered'] = true;
            register_shutdown_function('bm_song_identity_release_all');
        }
        return true;
    }

    /** Release the cross-source lock even if a later importer step exits early. */
    function bm_song_identity_release_all() {
        global $wpdb;
        foreach ((array) ($GLOBALS['bm_song_identity_locks'] ?? []) as $lock => $held) {
            if ($held && is_object($wpdb) && method_exists($wpdb, 'get_var') && method_exists($wpdb, 'prepare')) {
                $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', (string) $lock));
            }
        }
        $GLOBALS['bm_song_identity_locks'] = [];
    }

    /** Store all aliases and the verified ISRC on a newly-created post. */
    function bm_song_identity_store($post_id, array $keys, $isrc = '') {
        $post_id = (int) $post_id;
        if ($post_id <= 0) {
            return;
        }
        $stored_keys = array_map('strval', (array) get_post_meta($post_id, '_bm_song_identity', false));
        foreach (array_values(array_unique(array_filter(array_map('strval', $keys), 'strlen'))) as $key) {
            if (!in_array($key, $stored_keys, true)) {
                add_post_meta($post_id, '_bm_song_identity', $key, false);
                $stored_keys[] = $key;
            }
        }
        $isrc = bm_song_identity_isrc($isrc);
        if ($isrc !== '') {
            update_post_meta($post_id, '_bm_isrc', $isrc);
        }
    }
}
