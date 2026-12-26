<?php
/**
 * Uninstall handler for WordYeah Captcha.
 *
 * Removes transients unconditionally and removes plugin settings, 7-day statistics,
 * and Anti-Spam comment_meta unless keep_data_on_uninstall is enabled.
 */

declare(strict_types=1);

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

$cleanupSite = static function (): bool {
    $saved    = function_exists('get_option') ? get_option('wordyeah_captcha_settings', []) : [];
    $keepData = is_array($saved) && !empty($saved['keep_data_on_uninstall']);

    if (function_exists('delete_transient')) {
        delete_transient('wy_cb_fails');
        delete_transient('wy_cb_open');
        delete_transient('wy_as_cb_fails');
        delete_transient('wy_as_cb_open');
    }

    global $wpdb;
    $hasDb = isset($wpdb)
        && is_object($wpdb)
        && method_exists($wpdb, 'query')
        && method_exists($wpdb, 'prepare');

    if ($hasDb && !empty($wpdb->options)) {
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
                '_transient_wy_tok_%',
                '_transient_timeout_wy_tok_%',
                '_site_transient_wy_upd_%',
                '_site_transient_timeout_wy_upd_%'
            )
        );
    }

    if ($keepData) {
        return true;
    }

    delete_option('wordyeah_captcha_settings');
    delete_option('wordyeah_captcha_stats_7d');

    if ($hasDb && !empty($wpdb->commentmeta)) {
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->commentmeta} WHERE meta_key IN (%s, %s, %s)",
                '_wy_antispam_decision',
                '_wy_antispam_reasons',
                '_wy_antispam_request_id'
            )
        );
    }

    return false;
};

if (function_exists('is_multisite') && is_multisite()) {
    $anyKept = false;
    if (function_exists('get_sites') && function_exists('switch_to_blog') && function_exists('restore_current_blog')) {
        $siteIds = get_sites([
            'fields' => 'ids',
            'number' => 0,
        ]);
        if (is_array($siteIds)) {
            foreach ($siteIds as $siteId) {
                switch_to_blog((int) $siteId);
                if ($cleanupSite()) {
                    $anyKept = true;
                }
                restore_current_blog();
            }
        }
    } else {
        $anyKept = $cleanupSite();
    }

    if (!$anyKept && function_exists('delete_site_option')) {
        delete_site_option('wordyeah_captcha_settings');
        delete_site_option('wordyeah_captcha_stats_7d');
    }
    if (function_exists('delete_site_transient')) {
        delete_site_transient('wy_cb_fails');
        delete_site_transient('wy_cb_open');
        delete_site_transient('wy_as_cb_fails');
        delete_site_transient('wy_as_cb_open');
    }
} else {
    $cleanupSite();
}
