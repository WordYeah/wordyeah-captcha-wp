<?php
/**
 * Standalone unit test suite for P0/P1 security & UX remediations:
 * - Zero-key & partial-key anti-lockout fail-open + admin-only notice
 * - WORDYEAH_CAPTCHA_BYPASS emergency escape hatch
 * - DEFAULT_VERIFY_URL alignment (/v1/siteverify)
 * - Zero-dependency Updater (wenpai_updater_override yield, HTTPS, negative cache, 404 fallback)
 * - HealthCheck humanized Chinese errors + Anti-Spam probe
 * - WP Comments Anti-Spam badge, CSP hygiene, constant lock badges, uninstall retention, coexistence
 */

declare(strict_types=1);

if (!class_exists('WP_Error')) {
    final class WP_Error
    {
        /** @var array<string, array<int, string>> */
        public $errors = [];
        public function __construct(string $code = '', string $msg = '')
        {
            if ($code !== '') {
                $this->add($code, $msg);
            }
        }
        public function add(string $code, string $msg): void { $this->errors[$code][] = $msg; }
        public function has_errors(): bool { return !empty($this->errors); }
        public function get_error_code(): string { return (string) (array_key_first($this->errors) ?? ''); }
        public function get_error_message(): string
        {
            foreach ($this->errors as $msgs) {
                if (!empty($msgs)) {
                    return $msgs[0];
                }
            }
            return '';
        }
    }
}

$GLOBALS['wy_r_options']         = [];
$GLOBALS['wy_r_transients']      = [];
$GLOBALS['wy_r_site_transients'] = [];
$GLOBALS['wy_r_filters']         = [];
$GLOBALS['wy_r_actions']         = [];
$GLOBALS['wy_r_meta']            = [];
$GLOBALS['wy_r_caps']            = [];
$GLOBALS['wy_r_is_admin']        = false;
$GLOBALS['wy_r_http']            = null;
$GLOBALS['wy_r_die']             = null;
$GLOBALS['wy_r_wc_notices']      = [];
$GLOBALS['wy_r_wpforms']         = (object) ['process' => (object) ['errors' => []]];

function is_wp_error($x): bool { return $x instanceof WP_Error; }
function get_option(string $k, $d = false) { return array_key_exists($k, $GLOBALS['wy_r_options']) ? $GLOBALS['wy_r_options'][$k] : $d; }
function update_option(string $k, $v, $a = null): bool { $GLOBALS['wy_r_options'][$k] = $v; return true; }
function delete_option(string $k): bool { unset($GLOBALS['wy_r_options'][$k]); return true; }
function get_transient(string $k) { return array_key_exists($k, $GLOBALS['wy_r_transients']) ? $GLOBALS['wy_r_transients'][$k] : false; }
function set_transient(string $k, $v, int $ttl = 0): bool { $GLOBALS['wy_r_transients'][$k] = $v; return true; }
function delete_transient(string $k): bool { unset($GLOBALS['wy_r_transients'][$k]); return true; }
function get_site_transient(string $k) { return array_key_exists($k, $GLOBALS['wy_r_site_transients']) ? $GLOBALS['wy_r_site_transients'][$k] : false; }
function set_site_transient(string $k, $v, int $ttl = 0): bool { $GLOBALS['wy_r_site_transients'][$k] = $v; return true; }
function delete_site_transient(string $k): bool { unset($GLOBALS['wy_r_site_transients'][$k]); return true; }
function get_comment_meta(int $id, string $k, bool $single = true) { return $GLOBALS['wy_r_meta'][$id][$k] ?? ($single ? '' : []); }
function update_comment_meta(int $id, string $k, $v): bool { $GLOBALS['wy_r_meta'][$id][$k] = $v; return true; }
function wp_salt(string $s = 'auth'): string { return 'rem-salt-' . $s; }
function wp_json_encode($d) { return json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
function esc_attr(string $v): string { return htmlspecialchars($v, ENT_QUOTES, 'UTF-8'); }
function esc_html(string $v): string { return htmlspecialchars($v, ENT_QUOTES, 'UTF-8'); }
function esc_url(string $v): string { return htmlspecialchars($v, ENT_QUOTES, 'UTF-8'); }
function esc_url_raw(string $v): string { return filter_var($v, FILTER_SANITIZE_URL) ?: ''; }
function sanitize_key(string $k): string { return preg_replace('/[^a-z0-9_\-]/', '', strtolower($k)) ?? ''; }
function __(string $t, string $d = 'default'): string { return $t; }
function esc_html__(string $t, string $d = 'default'): string { return esc_html($t); }
function esc_attr__(string $t, string $d = 'default'): string { return esc_attr($t); }
function home_url(string $p = ''): string { return 'https://site.example' . $p; }
function admin_url(string $p = ''): string { return 'https://site.example/wp-admin/' . ltrim($p, '/'); }
function add_query_arg($k, $v = '', $u = ''): string { return (string) $u . '&' . $k . '=' . $v; }
function settings_fields(string $g): void {}
function wp_create_nonce(string $a = ''): string { return 'rem-nonce-' . $a; }
function checked($c, $cur = true, bool $disp = true): string { return $c == $cur ? ' checked="checked"' : ''; }
function current_user_can(string $cap): bool { return !empty($GLOBALS['wy_r_caps'][$cap]); }
function is_admin(): bool { return !empty($GLOBALS['wy_r_is_admin']); }
function wp_doing_ajax(): bool { return false; }
function is_multisite(): bool { return false; }
function wp_die(string $msg, string $t = '', array $a = []): void { $GLOBALS['wy_r_die'] = $msg; }
function wc_add_notice(string $msg, string $t = 'error'): void { $GLOBALS['wy_r_wc_notices'][] = $msg; }
function wpforms() { return $GLOBALS['wy_r_wpforms']; }
function add_filter(string $t, $cb, int $p = 10, int $a = 1): void { $GLOBALS['wy_r_filters'][$t][] = $cb; }
function add_action(string $t, $cb, int $p = 10, int $a = 1): void { $GLOBALS['wy_r_actions'][$t][] = $cb; }
function apply_filters(string $t, $v, ...$args)
{
    foreach ($GLOBALS['wy_r_filters'][$t] ?? [] as $cb) {
        $v = $cb($v, ...$args);
    }
    return $v;
}
function wp_remote_post(string $u, array $a = []) { return ($GLOBALS['wy_r_http'])('POST', $u, $a); }
function wp_remote_get(string $u, array $a = []) { return ($GLOBALS['wy_r_http'])('GET', $u, $a); }
function wp_remote_retrieve_response_code($r): int { return is_array($r) ? (int) ($r['code'] ?? 0) : 0; }
function wp_remote_retrieve_body($r): string { return is_array($r) ? (string) ($r['body'] ?? '') : ''; }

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
use WordYeah\Captcha\AntiSpamClient;
use WordYeah\Captcha\HealthCheck;
use WordYeah\Captcha\Integrations\AntiSpam;
use WordYeah\Captcha\Integrations\Comments;
use WordYeah\Captcha\Integrations\ContactForm7;
use WordYeah\Captcha\Integrations\CoreAuth;
use WordYeah\Captcha\Integrations\WooCommerce;
use WordYeah\Captcha\Integrations\WPForms;
use WordYeah\Captcha\L1Guard;
use WordYeah\Captcha\Options;
use WordYeah\Captcha\Plugin;
use WordYeah\Captcha\Updater;
use WordYeah\Captcha\Verifier;
use WordYeah\Captcha\WidgetRenderer;

$passed = 0;
$failed = 0;

function ok(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  [PASS] {$label}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$label}\n";
    }
}

function resetRem(array $settings = []): void
{
    $GLOBALS['wy_r_options']         = [Options::OPTION_KEY => array_merge(Options::defaults(), $settings)];
    $GLOBALS['wy_r_transients']      = [];
    $GLOBALS['wy_r_site_transients'] = [];
    $GLOBALS['wy_r_filters']         = [];
    $GLOBALS['wy_r_actions']         = [];
    $GLOBALS['wy_r_meta']            = [];
    $GLOBALS['wy_r_caps']            = [];
    $GLOBALS['wy_r_is_admin']        = false;
    $GLOBALS['wy_r_die']             = null;
    $GLOBALS['wy_r_wc_notices']      = [];
    $GLOBALS['wy_r_wpforms']         = (object) ['process' => (object) ['errors' => []]];
    CoreAuth::resetRequestState();
}

$opts     = new Options();
$l1       = new L1Guard($opts);
$verifier = new Verifier($opts);
$renderer = new WidgetRenderer($opts, $l1);
$coreAuth = new CoreAuth($opts, $verifier, $l1, $renderer);
$comments = new Comments($opts, $verifier, $l1, $renderer);
$wc       = new WooCommerce($opts, $verifier, $l1, $renderer);
$cf7      = new ContactForm7($opts, $verifier, $l1, $renderer);
$wpf      = new WPForms($opts, $verifier, $l1, $renderer);
$page     = new SettingsPage($opts, $verifier);

echo "1. P0-WY-01 Zero-Key & Partial-Key Anti-Lockout Fail-Open\n";
resetRem(); // Fresh activation: empty wordyeah_sitekey & wordyeah_secret
$userObj = (object) ['ID' => 1];
ok($opts->isConfigured() === false, 'Fresh zero-key installation reports isConfigured() === false');

$loginRes = $coreAuth->verifyLogin($userObj, 'admin', 'pw', ['log' => 'admin'], '198.51.100.1');
$regErr   = $coreAuth->verifyRegistration(new WP_Error(), 'u', 'u@site.example', [], '198.51.100.1');
$lpErr    = new WP_Error();
$coreAuth->verifyLostPassword($lpErr, [], '198.51.100.1');
$comments->verifyComment(['comment_content' => 'Hello', 'comment_type' => 'comment'], [], '198.51.100.1');
$wcLoginErr = $wc->verifyLogin(new WP_Error(), 'u', 'p', [], '198.51.100.1');
$wcRegErr   = $wc->verifyRegistration(new WP_Error(), 'u', 'p', 'u@site.example', [], '198.51.100.1');
$wcChkOk    = $wc->verifyCheckout([], '198.51.100.1');
$cf7Mock    = new class {
    public $invalidated = false;
    public function invalidate($tag, string $msg): void { $this->invalidated = true; }
};
$cf7->validateSubmission($cf7Mock, [], [], '198.51.100.1');
$wpfOk = $wpf->validateSubmission([], [], ['id' => 7], [], '198.51.100.1');
$verRes = $verifier->verifyRequest([], '198.51.100.1', false, ['action' => 'wp_login']);

ok(
    $loginRes === $userObj
    && !$regErr->has_errors()
    && !$lpErr->has_errors()
    && $GLOBALS['wy_r_die'] === null
    && !$wcLoginErr->has_errors()
    && !$wcRegErr->has_errors()
    && $wcChkOk === true
    && $cf7Mock->invalidated === false
    && $wpfOk === true
    && $verRes['allowed'] === true
    && $verRes['result'] === Verifier::RESULT_UNCONFIGURED
    && $opts->getStats7d()['has_data'] === false,
    'Zero-key activation fails open safely across CoreAuth, Comments, WooCommerce, CF7, WPForms, and Verifier without polluting stats'
);

// Partial keys must also fail open safely
resetRem(['mode' => Options::MODE_WORDYEAH, 'wordyeah_sitekey' => 'wy_only_sitekey', 'wordyeah_secret' => '']);
ok($opts->isConfigured() === false && $coreAuth->verifyLogin($userObj, 'admin', 'pw', ['log' => 'admin'], '198.51.100.2') === $userObj, 'Partial WordYeah config (empty secret) fails open on wp-login.php');
resetRem(['mode' => Options::MODE_WORDYEAH, 'wordyeah_sitekey' => '', 'wordyeah_secret' => 'wy_only_secret']);
ok($opts->isConfigured() === false && $coreAuth->verifyLogin($userObj, 'admin', 'pw', ['log' => 'admin'], '198.51.100.2') === $userObj, 'Partial WordYeah config (empty sitekey) fails open on wp-login.php');
resetRem(['mode' => Options::MODE_TURNSTILE, 'turnstile_sitekey' => '0x4AAA', 'turnstile_secret' => '']);
ok($opts->isConfigured() === false, 'Partial Turnstile config (empty secret) reports unconfigured');
resetRem(['mode' => Options::MODE_DUAL, 'wordyeah_sitekey' => 'wy_only', 'turnstile_secret' => 'ts_only']);
ok($opts->isConfigured() === false, 'Dual mode with neither complete pair reports unconfigured');

// Unauthenticated visitor sees zero widget & zero notice; admin sees gentle setup notice
resetRem();
ob_start();
$coreAuth->renderLoginWidget();
$visitorLoginHtml = (string) ob_get_clean();
$cf7VisitorHtml   = $cf7->injectIntoForm('<p><input type="submit" value="Send" /></p>');
ok($visitorLoginHtml === '' && strpos($cf7VisitorHtml, 'wy-captcha-root') === false && strpos($cf7VisitorHtml, 'wy-admin-setup-hint') === false, 'Zero-key render skips widget and hides setup notice from non-admin visitors');

$GLOBALS['wy_r_caps'] = ['manage_options' => true];
ob_start();
$coreAuth->renderLoginWidget();
$adminLoginHint = (string) ob_get_clean();
ob_start();
unset($_GET['page']);
$page->renderAdminNotices();
$wpAdminNotice = (string) ob_get_clean();
ok(
    strpos($adminLoginHint, 'wy-admin-setup-hint') !== false
    && strpos($wpAdminNotice, 'notice-info') !== false
    && strpos($wpAdminNotice, '前往配置无言验证') !== false,
    'Zero-key state displays gentle admin-only setup notice to manage_options administrators'
);

echo "2. P0-WY-01 Emergency Escape Constant WORDYEAH_CAPTCHA_BYPASS\n";
$bypassCmd = escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg(
    'define("WORDYEAH_CAPTCHA_BYPASS", true);'
    . 'define("WORDYEAH_CAPTCHA_SITEKEY", "wy_site_locked");'
    . 'define("WORDYEAH_CAPTCHA_SECRET", "wy_sec_locked");'
    . 'final class WP_Error { public $errors = []; public function add($c,$m){$this->errors[$c][]=$m;} public function has_errors(){return !empty($this->errors);} }'
    . 'function is_wp_error($x){return $x instanceof WP_Error;}'
    . 'function __($t,$d=""){return $t;}'
    . 'function esc_html__($t,$d=""){return $t;}'
    . 'function esc_attr__($t,$d=""){return $t;}'
    . 'function esc_html($t){return $t;}'
    . 'function esc_attr($t){return $t;}'
    . 'function esc_url($t){return $t;}'
    . 'function admin_url($p=""){return $p;}'
    . 'function current_user_can($c){return true;}'
    . 'function sanitize_key($k){return $k;}'
    . 'function add_query_arg($k,$v,$u){return $u;}'
    . 'function settings_fields($g){}'
    . 'function checked($a,$b,$d=true){return $a==$b ? " checked" : "";}'
    . 'require ' . var_export(dirname(__DIR__) . '/src/Stats.php', true) . ';'
    . 'require ' . var_export(dirname(__DIR__) . '/src/Options.php', true) . ';'
    . 'require ' . var_export(dirname(__DIR__) . '/src/L1Guard.php', true) . ';'
    . 'require ' . var_export(dirname(__DIR__) . '/src/Verifier.php', true) . ';'
    . 'require ' . var_export(dirname(__DIR__) . '/src/WidgetRenderer.php', true) . ';'
    . 'require ' . var_export(dirname(__DIR__) . '/src/Integrations/CoreAuth.php', true) . ';'
    . 'require ' . var_export(dirname(__DIR__) . '/src/Integrations/WooCommerce.php', true) . ';'
    . 'require ' . var_export(dirname(__DIR__) . '/src/Admin/SettingsPage.php', true) . ';'
    . '$o = new WordYeah\Captcha\Options(); $l = new WordYeah\Captcha\L1Guard($o);'
    . '$v = new WordYeah\Captcha\Verifier($o); $r = new WordYeah\Captcha\WidgetRenderer($o, $l);'
    . '$c = new WordYeah\Captcha\Integrations\CoreAuth($o, $v, $l, $r);'
    . '$w = new WordYeah\Captcha\Integrations\WooCommerce($o, $v, $l, $r);'
    . '$u = (object)["ID" => 1];'
    . '$ok1 = $o->isConfigured() === true && WordYeah\Captcha\Options::isBypassed() === true;'
    . '$ok2 = $c->verifyLogin($u, "admin", "pw", ["log" => "admin"], "198.51.100.5") === $u;'
    . '$re = $c->verifyRegistration(new WP_Error(), "u", "u@site.example", [], "198.51.100.5");'
    . '$we = $w->verifyLogin(new WP_Error(), "u", "p", [], "198.51.100.5");'
    . '$vr = $v->verifyRequest([], "198.51.100.5", false, ["action" => "wp_login"]);'
    . '$sp = new WordYeah\Captcha\Admin\SettingsPage($o, $v);'
    . '$_GET["tab"] = "general"; ob_start(); $sp->renderPage(); $genHtml = ob_get_clean();'
    . '$_GET["tab"] = "diagnostics"; ob_start(); $sp->renderPage(); $diagHtml = ob_get_clean();'
    . '$ok3 = !$re->has_errors() && !$we->has_errors() && $vr["allowed"] === true && $vr["result"] === WordYeah\Captcha\Verifier::RESULT_BYPASSED;'
    . '$ok4 = strpos($genHtml, "由 wp-config.php 常量锁定") !== false && strpos($genHtml, "disabled=\"disabled\"") !== false;'
    . '$ok5 = strpos($diagHtml, "WORDYEAH_CAPTCHA_BYPASS") !== false;'
    . 'echo ($ok1 && $ok2 && $ok3 && $ok4 && $ok5) ? "BYPASS_AND_LOCK_OK" : "FAIL";'
);
ok(trim((string) shell_exec($bypassCmd)) === 'BYPASS_AND_LOCK_OK', 'WORDYEAH_CAPTCHA_BYPASS bypasses login/auth when configured, wp-config lock badges disable fields, and Diagnostics documents escape hatch');

echo "3. P0-WY-02 DEFAULT_VERIFY_URL Alignment\n";
ok(
    Options::DEFAULT_VERIFY_URL === 'https://captcha.wenpai.net/v1/siteverify'
    && Options::defaults()['wordyeah_verify_url'] === 'https://captcha.wenpai.net/v1/siteverify',
    'Options::DEFAULT_VERIFY_URL strictly equals https://captcha.wenpai.net/v1/siteverify'
);

echo "4. P0-WY-05 Zero-Dependency Updater & wenpai_updater_override Yield\n";
resetRem();
add_filter('wenpai_updater_override', static function (): bool { return true; });
$updYield = new Updater('wordyeah-captcha/wordyeah-captcha.php', '0.3.0');
$regYield = $updYield->register();
ok(
    $regYield === false
    && $updYield->isRegistered() === false
    && empty($GLOBALS['wy_r_filters']['update_plugins_updates.wenpai.net'])
    && empty($GLOBALS['wy_r_filters']['plugins_api']),
    'Updater yields cleanly on wenpai_updater_override=true without registering any WP update hooks'
);

resetRem();
$upd = new Updater('wordyeah-captcha/wordyeah-captcha.php', '0.3.0', ['plugin_dir' => dirname(__DIR__)]);
ok($upd->register() === true && !empty($GLOBALS['wy_r_filters']['update_plugins_updates.wenpai.net']), 'Updater registers update_plugins_updates.wenpai.net when not overridden');

$updCalls = 0;
$GLOBALS['wy_r_http'] = static function (string $m, string $u) use (&$updCalls) {
    $updCalls++;
    return [
        'code' => 200,
        'body' => json_encode([
            'plugins' => [
                'wordyeah-captcha/wordyeah-captcha.php' => [
                    'version' => '0.4.0',
                    'package' => 'https://downloads.feicode.com/wordyeah/wordyeah-captcha-0.4.0.zip',
                    'url'     => 'https://wordyeah.com',
                ],
            ],
        ]),
    ];
};
$updResult = $upd->checkUpdate(false, ['Version' => '0.3.0'], 'wordyeah-captcha/wordyeah-captcha.php', []);
ok(is_object($updResult) && $updResult->new_version === '0.4.0' && strpos($updResult->package, 'https://') === 0, 'Updater returns valid HTTPS update payload for newer version');

// Reject non-HTTPS package URL
$GLOBALS['wy_r_http'] = static function () {
    return [
        'code' => 200,
        'body' => json_encode([
            'plugins' => [
                'wordyeah-captcha/wordyeah-captcha.php' => [
                    'version' => '0.4.1',
                    'package' => 'http://insecure.example/wordyeah.zip',
                ],
            ],
        ]),
    ];
};
ok($upd->checkUpdate(false, ['Version' => '0.3.0'], 'wordyeah-captcha/wordyeah-captcha.php', []) === false, 'Updater rejects non-HTTPS package URL');

// 404 triggers negative cache and local plugin_info fallback
$updCalls = 0;
$GLOBALS['wy_r_http'] = static function () use (&$updCalls) {
    $updCalls++;
    return ['code' => 404, 'body' => 'Not Found'];
};
$fail1 = $upd->checkUpdate(false, ['Version' => '0.3.0'], 'wordyeah-captcha/wordyeah-captcha.php', []);
$fail2 = $upd->checkUpdate(false, ['Version' => '0.3.0'], 'wordyeah-captcha/wordyeah-captcha.php', []);
$info  = $upd->pluginInfo(false, 'plugin_information', (object) ['slug' => 'wordyeah-captcha']);
ok(
    $fail1 === false && $fail2 === false && $updCalls === 1
    && is_object($info) && $info->slug === 'wordyeah-captcha' && $info->version === '0.3.0' && $info->requires === '6.0',
    'Updater writes negative cache on 404 (preventing repeated HTTP hits) and builds local readme fallback for plugin_information'
);

echo "5. P1-WY-06..12 HealthCheck Anti-Spam, Comments Badge, CSP, Uninstall & Coexistence\n";
resetRem([
    'mode'              => Options::MODE_WORDYEAH,
    'wordyeah_sitekey'  => 'wy_site_hc',
    'wordyeah_secret'   => 'wy_sec_hc',
    'antispam_enabled'  => true,
    'antispam_endpoint' => 'https://as.example',
    'antispam_api_key'  => 'as_key_1',
]);
$GLOBALS['wy_r_http'] = static function (string $m, string $url) {
    if (strpos($url, '/v1/antispam/check') !== false) {
        return ['code' => 200, 'body' => json_encode(['decision' => 'allow'])];
    }
    if (strpos($url, '/issue') !== false) {
        return new WP_Error('http_request_failed', 'cURL error 28: Operation timed out after 3000 milliseconds');
    }
    return ['code' => 200, 'body' => json_encode(['success' => false, 'reason' => 'invalid_token'])];
};
$hc = HealthCheck::run($opts);
ok(
    count($hc['checks']) === 3
    && strpos($hc['checks'][0]['message'], '连接超时') !== false
    && strpos($hc['checks'][0]['message'], 'cURL') === false
    && $hc['checks'][2]['ok'] === true
    && strpos($hc['checks'][2]['name'], '反垃圾') !== false,
    'HealthCheck maps raw cURL errors to Chinese and includes Anti-Spam endpoint probe when enabled'
);

// Anti-Spam admin comment reason badge
$GLOBALS['wy_r_is_admin'] = true;
$GLOBALS['wy_r_caps']     = ['moderate_comments' => true, 'manage_options' => true];
update_comment_meta(88, AntiSpam::META_DECISION, 'review');
update_comment_meta(88, AntiSpam::META_REASONS, '命中可疑推广短链');
$asIntegration = new AntiSpam($opts, new AntiSpamClient($opts), $verifier, $l1);
$decorated     = $asIntegration->appendAdminReasonBadge('<p>测试评论</p>', (object) ['comment_ID' => 88]);
ok(
    strpos($decorated, 'wy-antispam-badge is-review') !== false
    && strpos($decorated, '命中可疑推广短链') !== false,
    'AntiSpam appends concise decision badge and reason in wp-admin Comments list'
);

// Strict CSP across all 4 admin tabs + plugin_action_links + collapsible custom nodes + inline confirmations
$allClean = true;
$tabsHtml = [];
foreach (['general', 'integrations', 'appearance', 'diagnostics'] as $tab) {
    $_GET['tab'] = $tab;
    ob_start();
    $page->renderPage();
    $html = (string) ob_get_clean();
    $tabsHtml[$tab] = $html;
    if (strpos($html, '<script') !== false || strpos($html, 'style="background:') !== false) {
        $allClean = false;
    }
}
$actionLinks = $page->addPluginActionLinks(['deactivate' => '<a>停用</a>']);
ok(
    $allClean
    && strpos($tabsHtml['general'], '<details class="wy-fold">') !== false
    && strpos($tabsHtml['general'], 'id="wy-dirty-bar"') !== false
    && strpos($tabsHtml['diagnostics'], 'id="wy-reset-confirm"') !== false
    && strpos($tabsHtml['diagnostics'], 'WORDYEAH_CAPTCHA_BYPASS') !== false
    && strpos($actionLinks[0], 'options-general.php?page=wordyeah-captcha') !== false,
    'All 4 admin tabs have zero inline scripts/styles, fold custom node URLs, include inline reset/dirty confirmations, and expose plugin_action_links'
);

// Coexistence active_forms filter
resetRem();
$plugin = Plugin::instance();
add_filter('wordyeah_captcha_active_forms', [$plugin, 'filterActiveForms'], 10, 1);
ok($plugin->activeForms() === [], 'wordyeah_captcha_active_forms returns empty list when unconfigured');
resetRem(['wordyeah_sitekey' => 'wy_s', 'wordyeah_secret' => 'wy_k']);
add_filter('wordyeah_captcha_active_forms', [$plugin, 'filterActiveForms'], 10, 1);
$activeForms = $plugin->activeForms();
ok(in_array('login', $activeForms, true) && in_array('comment', $activeForms, true), 'wordyeah_captcha_active_forms exposes enforced form slugs when configured');

// Uninstall retention toggle + commentmeta cleanup
$wpdbQueries = [];
$wpdb = new class ($wpdbQueries) {
    public $options     = 'wp_options';
    public $commentmeta = 'wp_commentmeta';
    /** @var array<int, string> */
    public $queries;
    public function __construct(array &$q) { $this->queries = &$q; }
    public function prepare(string $sql, ...$args): string { return vsprintf(str_replace('%s', "'%s'", $sql), $args); }
    public function query(string $sql): int { $this->queries[] = $sql; return 1; }
};
if (!defined('WP_UNINSTALL_PLUGIN')) {
    define('WP_UNINSTALL_PLUGIN', true);
}

// Case A: keep_data_on_uninstall = true preserves options & commentmeta
resetRem(['keep_data_on_uninstall' => true, 'wordyeah_sitekey' => 'keep_me']);
$wpdbQueries = [];
require dirname(__DIR__) . '/uninstall.php';
$keptOptions = get_option(Options::OPTION_KEY);
$ranMetaDel  = false;
foreach ($wpdbQueries as $q) {
    if (strpos($q, 'wp_commentmeta') !== false) {
        $ranMetaDel = true;
    }
}
ok(is_array($keptOptions) && ($keptOptions['wordyeah_sitekey'] ?? '') === 'keep_me' && $ranMetaDel === false, 'uninstall.php preserves settings and commentmeta when keep_data_on_uninstall=true');

// Case B: keep_data_on_uninstall = false deletes options and _wy_antispam_* commentmeta
resetRem(['keep_data_on_uninstall' => false, 'wordyeah_sitekey' => 'delete_me']);
$wpdbQueries = [];
require dirname(__DIR__) . '/uninstall.php';
$ranMetaDel = false;
foreach ($wpdbQueries as $q) {
    if (strpos($q, 'wp_commentmeta') !== false && strpos($q, '_wy_antispam_decision') !== false) {
        $ranMetaDel = true;
    }
}
ok(get_option(Options::OPTION_KEY, null) === null && $ranMetaDel === true, 'uninstall.php removes settings and _wy_antispam_* commentmeta when keep_data_on_uninstall=false');

// Header Update URI & clean POT file check
$mainSrc = (string) file_get_contents(dirname(__DIR__) . '/wordyeah-captcha.php');
$potPath = dirname(__DIR__) . '/languages/wordyeah-captcha.pot';
$potSrc  = is_readable($potPath) ? (string) file_get_contents($potPath) : '';
ok(
    strpos($mainSrc, 'Update URI:        https://updates.wenpai.net') !== false
    && strpos($mainSrc, 'updates.wenpai.net/plugins/') === false
    && $potSrc !== ''
    && strpos($potSrc, '/Users/') === false
    && strpos($potSrc, 'worktree') === false,
    'Plugin header Update URI aligned to https://updates.wenpai.net and languages/wordyeah-captcha.pot is clean'
);

echo "\nRemediation Suite Summary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
