<?php
/**
 * Plugin Name:       WordYeah Captcha
 * Plugin URI:        https://feicode.com/wordyeah/wordyeah-captcha-wp
 * Description:       Open-source, self-hosted, privacy-first Proof-of-Work CAPTCHA for WordPress, WooCommerce, Contact Form 7, and WPForms, with optional Cloudflare Turnstile dual fallback.
 * Version:           0.2.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            WordYeah Contributors
 * Author URI:        https://feicode.com/wordyeah
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wordyeah-captcha
 * Domain Path:       /languages
 * Update URI:        https://updates.wenpai.net/plugins/wordyeah-captcha
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

define('WORDYEAH_CAPTCHA_VERSION', '0.2.0');
define('WORDYEAH_CAPTCHA_FILE', __FILE__);
define('WORDYEAH_CAPTCHA_DIR', plugin_dir_path(__FILE__));
define('WORDYEAH_CAPTCHA_URL', plugin_dir_url(__FILE__));

spl_autoload_register(static function (string $class): void {
    $prefix = 'WordYeah\\Captcha\\';
    $len    = strlen($prefix);
    if (strncmp($prefix, $class, $len) !== 0) {
        return;
    }

    $relative = substr($class, $len);
    $file     = WORDYEAH_CAPTCHA_DIR . 'src/' . str_replace('\\', '/', $relative) . '.php';
    if (is_readable($file)) {
        require_once $file;
    }
});

add_action('plugins_loaded', static function (): void {
    \WordYeah\Captcha\Plugin::instance()->boot();
});
