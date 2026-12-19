<?php
/**
 * Uninstall handler for WordYeah Captcha.
 *
 * Removes plugin settings and 7-day rolling statistics options cleanly.
 */

declare(strict_types=1);

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

$cleanupSite = static function (): void {
    delete_option('wordyeah_captcha_settings');
    delete_option('wordyeah_captcha_stats_7d');

    if (function_exists('delete_transient')) {
        delete_transient('wy_cb_fails');
        delete_transient('wy_cb_open');
        delete_transient('wy_as_cb_fails');
        delete_transient('wy_as_cb_open');
    }

    global $wpdb;
    if (
        isset($wpdb)
        && is_object($wpdb)
        && !empty($wpdb->options)
        && method_exists($wpdb, 'query')
        && method_exists($wpdb, 'prepare')
    ) {
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
                '_transient_wy_tok_%',
                '_transient_timeout_wy_tok_%'
            )
        );
    }
};

if (function_exists('is_multisite') && is_multisite()) {
    if (function_exists('get_sites') && function_exists('switch_to_blog') && function_exists('restore_current_blog')) {
        $siteIds = get_sites([
            'fields' => 'ids',
            'number' => 0,
        ]);
        if (is_array($siteIds)) {
            foreach ($siteIds as $siteId) {
                switch_to_blog((int) $siteId);
                $cleanupSite();
                restore_current_blog();
            }
        }
    } else {
        $cleanupSite();
    }

    if (function_exists('delete_site_option')) {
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
