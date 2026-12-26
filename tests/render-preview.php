<?php
/**
 * Standalone CLI offline preview generator for WordYeah Captcha WP Admin tabs.
 * Renders all 4 tabs to /tmp/wp-admin-preview-<tab>.html for visual & automated QA.
 */

declare(strict_types=1);

define('WORDYEAH_CAPTCHA_VERSION', '0.3.0');

$GLOBALS['wy_preview_options'] = [];

function get_option(string $k, $default = false)
{
    return array_key_exists($k, $GLOBALS['wy_preview_options']) ? $GLOBALS['wy_preview_options'][$k] : $default;
}

function update_option(string $k, $v, $autoload = null): bool
{
    $GLOBALS['wy_preview_options'][$k] = $v;
    return true;
}

function current_user_can(string $cap): bool
{
    return $cap === 'manage_options';
}

function sanitize_key(string $key): string
{
    return preg_replace('/[^a-z0-9_\-]/', '', strtolower($key)) ?? '';
}

function esc_html(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
}

function esc_attr(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
}

function esc_url(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
}

function esc_url_raw(string $v): string
{
    return filter_var($v, FILTER_SANITIZE_URL) ?: '';
}

function __(string $text, string $domain = 'default'): string
{
    return $text;
}

function esc_html__(string $text, string $domain = 'default'): string
{
    return esc_html($text);
}

function esc_attr__(string $text, string $domain = 'default'): string
{
    return esc_attr($text);
}

function selected($selected, $current = true, bool $display = true): string
{
    $out = (string) $selected === (string) $current ? ' selected="selected"' : '';
    if ($display) {
        echo $out;
    }
    return $out;
}

function checked($checked, $current = true, bool $display = true): string
{
    $out = (string) $checked === (string) $current ? ' checked="checked"' : '';
    if ($display) {
        echo $out;
    }
    return $out;
}

function settings_fields(string $group): void
{
    echo '<input type="hidden" name="option_page" value="' . esc_attr($group) . '" />';
}

function admin_url(string $path = ''): string
{
    return $path;
}

function add_query_arg($key, $value = '', $url = ''): string
{
    if ($key === 'tab' && is_string($value)) {
        return 'wp-admin-preview-' . sanitize_key($value) . '.html';
    }
    return (string) $url;
}

function wp_create_nonce(string $action = ''): string
{
    return 'preview-nonce-' . substr(md5($action), 0, 8);
}

function wp_json_encode($data)
{
    return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'WordYeah\\Captcha\\';
    if (strncmp($prefix, $class, strlen($prefix)) === 0) {
        $file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_readable($file)) {
            require_once $file;
        }
    }
});

use WordYeah\Captcha\Admin\SettingsPage;
use WordYeah\Captcha\Options;
use WordYeah\Captcha\Verifier;

$rootDir = dirname(__DIR__);
$cssPath = $rootDir . '/assets/admin.css';
$css     = is_readable($cssPath) ? (string) file_get_contents($cssPath) : '';
$jsPath  = $rootDir . '/assets/admin.js';
$js      = is_readable($jsPath) ? (string) file_get_contents($jsPath) : '';

$GLOBALS['wy_preview_options'][Options::OPTION_KEY] = array_merge(
    Options::defaults(),
    [
        'mode'                => Options::MODE_WORDYEAH,
        'wordyeah_sitekey'    => 'wy_site_wenpai_demo',
        'wordyeah_verify_url' => 'https://captcha.wuyan.org/v1/siteverify',
    ]
);

$options  = new Options();
$verifier = new Verifier($options);
$page     = new SettingsPage($options, $verifier);

$tabs = [
    'general'      => '基础设置',
    'integrations' => '防护范围',
    'appearance'   => '外观定制',
    'diagnostics'  => '连通与统计',
];

foreach ($tabs as $slug => $label) {
    $_GET['tab'] = $slug;
    ob_start();
    $page->renderPage();
    $body = (string) ob_get_clean();

    $html = "<!DOCTYPE html>\n"
        . "<html lang=\"zh-CN\">\n"
        . "<head>\n"
        . "  <meta charset=\"UTF-8\" />\n"
        . "  <meta name=\"viewport\" content=\"width=device-width, initial-scale=1.0\" />\n"
        . "  <title>无言验证 · " . esc_html($label) . "</title>\n"
        . "  <style>\n" . $css . "\n  </style>\n"
        . "</head>\n"
        . "<body class=\"wy-preview-body settings_page_wordyeah-captcha\">\n"
        . $body . "\n"
        . "  <script>\n" . $js . "\n  </script>\n"
        . "</body>\n"
        . "</html>\n";

    $outPath = '/tmp/wp-admin-preview-' . $slug . '.html';
    file_put_contents($outPath, $html);
    echo "Rendered {$outPath}\n";
}
