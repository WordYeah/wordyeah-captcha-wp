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

delete_option('wordyeah_captcha_settings');
delete_option('wordyeah_captcha_stats_7d');

if (function_exists('is_multisite') && is_multisite()) {
    delete_site_option('wordyeah_captcha_settings');
    delete_site_option('wordyeah_captcha_stats_7d');
}
