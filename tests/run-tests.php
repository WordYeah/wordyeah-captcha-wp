<?php
/**
 * Standalone PHP test suite for WordYeah Captcha (zero WP DB or Composer dependencies).
 */

declare(strict_types=1);

// ---------------------------------------------------------------------------
// Minimal WordPress runtime stubs
// ---------------------------------------------------------------------------

final class WP_Error
{
    /** @var array<string, array<int, string>> */
    public $errors = [];

    /** @var array<string, mixed> */
    public $error_data = [];

    /**
     * @param mixed $data
     */
    public function __construct(string $code = '', string $message = '', $data = '')
    {
        if ($code !== '') {
            $this->add($code, $message, $data);
        }
    }

    /**
     * @param mixed $data
     */
    public function add(string $code, string $message, $data = ''): void
    {
        $this->errors[$code][] = $message;
        if ($data !== '') {
            $this->error_data[$code] = $data;
        }
    }

    public function has_errors(): bool
    {
        return !empty($this->errors);
    }

    public function get_error_code(): string
    {
        foreach ($this->errors as $code => $_messages) {
            return (string) $code;
        }
        return '';
    }

    public function get_error_message(string $code = ''): string
    {
        if ($code !== '') {
            return isset($this->errors[$code][0]) ? (string) $this->errors[$code][0] : '';
        }
        foreach ($this->errors as $messages) {
            if (!empty($messages)) {
                return $messages[0];
            }
        }
        return '';
    }
}

$GLOBALS['wy_test_options']    = [];
$GLOBALS['wy_test_transients'] = [];
$GLOBALS['wy_test_filters']    = [];
$GLOBALS['wy_test_actions']    = [];
$GLOBALS['wy_test_http']       = null;
$GLOBALS['wy_test_admin']      = false;
$GLOBALS['wy_test_die']        = null;
$GLOBALS['wy_test_wc_notices'] = [];
$GLOBALS['wy_test_wpforms']    = (object) ['process' => (object) ['errors' => []]];

function is_wp_error($thing): bool { return $thing instanceof WP_Error; }
function get_option(string $k, $default = false) { return array_key_exists($k, $GLOBALS['wy_test_options']) ? $GLOBALS['wy_test_options'][$k] : $default; }
function update_option(string $k, $v, $autoload = null): bool { $GLOBALS['wy_test_options'][$k] = $v; return true; }
function delete_option(string $k): bool { unset($GLOBALS['wy_test_options'][$k]); return true; }
function get_transient(string $k) { return array_key_exists($k, $GLOBALS['wy_test_transients']) ? $GLOBALS['wy_test_transients'][$k] : false; }
function set_transient(string $k, $v, int $ttl = 0): bool { $GLOBALS['wy_test_transients'][$k] = $v; $GLOBALS['wy_test_transient_ttls'][$k] = $ttl; return true; }
function delete_transient(string $k): bool { unset($GLOBALS['wy_test_transients'][$k], $GLOBALS['wy_test_transient_ttls'][$k]); return true; }
function wp_salt(string $scheme = 'auth'): string { return 'unit-test-salt-' . $scheme; }
function wp_json_encode($data) { return json_encode($data); }
function esc_attr(string $v): string { return htmlspecialchars($v, ENT_QUOTES, 'UTF-8'); }
function esc_url_raw(string $v): string { return filter_var($v, FILTER_SANITIZE_URL) ?: ''; }
function home_url(string $path = ''): string { return 'https://site.example' . $path; }
function current_user_can(string $cap): bool { return $cap === 'manage_options' && !empty($GLOBALS['wy_test_admin']); }
function is_admin(): bool { return false; }
function wp_doing_ajax(): bool { return false; }
function add_action(string $tag, $cb, int $p = 10, int $a = 1): void
{
    $GLOBALS['wy_test_actions'][$tag][] = ['cb' => $cb, 'accepted_args' => $a];
}
function do_action(string $tag, ...$args): void
{
    foreach ($GLOBALS['wy_test_actions'][$tag] ?? [] as $entry) {
        $cb = $entry['cb'];
        $cb(...$args);
    }
}
function add_filter(string $tag, $cb, int $p = 10, int $a = 1): void
{
    $GLOBALS['wy_test_filters'][$tag][] = ['cb' => $cb, 'accepted_args' => $a];
}
function apply_filters(string $tag, $value, ...$args)
{
    foreach ($GLOBALS['wy_test_filters'][$tag] ?? [] as $entry) {
        $cb    = is_array($entry) ? $entry['cb'] : $entry;
        $value = $cb($value, ...$args);
    }
    return $value;
}
function wp_die(string $msg, string $title = '', array $args = []): void { $GLOBALS['wy_test_die'] = ['msg' => $msg, 'args' => $args]; }
function wc_add_notice(string $msg, string $type = 'error'): void { $GLOBALS['wy_test_wc_notices'][] = [$type, $msg]; }
function wpforms() { return $GLOBALS['wy_test_wpforms']; }
function wp_remote_post(string $url, array $args = []) { return ($GLOBALS['wy_test_http'])('POST', $url, $args); }
function wp_remote_get(string $url, array $args = []) { return ($GLOBALS['wy_test_http'])('GET', $url, $args); }
function wp_remote_retrieve_response_code($res): int { return is_array($res) ? (int) ($res['code'] ?? 0) : 0; }
function wp_remote_retrieve_body($res): string { return is_array($res) ? (string) ($res['body'] ?? '') : ''; }

// Autoload plugin src/
spl_autoload_register(static function (string $class): void {
    $prefix = 'WordYeah\\Captcha\\';
    if (strncmp($prefix, $class, strlen($prefix)) === 0) {
        $file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_readable($file)) {
            require_once $file;
        }
    }
});

use WordYeah\Captcha\Integrations\Comments;
use WordYeah\Captcha\Integrations\ContactForm7;
use WordYeah\Captcha\Integrations\CoreAuth;
use WordYeah\Captcha\Integrations\WooCommerce;
use WordYeah\Captcha\Integrations\WPForms;
use WordYeah\Captcha\L1Guard;
use WordYeah\Captcha\Options;
use WordYeah\Captcha\Verifier;
use WordYeah\Captcha\WidgetRenderer;

$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $label): void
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

function resetEnv(array $settings = []): void
{
    $GLOBALS['wy_test_options']    = [Options::OPTION_KEY => array_merge(Options::defaults(), $settings)];
    $GLOBALS['wy_test_transients'] = [];
    $GLOBALS['wy_test_filters']    = [];
    $GLOBALS['wy_test_actions']    = [];
    $GLOBALS['wy_test_admin']      = false;
    $GLOBALS['wy_test_die']        = null;
    $GLOBALS['wy_test_wc_notices'] = [];
    $GLOBALS['wy_test_wpforms']    = (object) ['process' => (object) ['errors' => []]];

    unset(
        $_SERVER['HTTP_X_WORDYEAH_AGENT_PASS'],
        $_SERVER['HTTP_SIGNATURE'],
        $_SERVER['HTTP_SIGNATURE_INPUT'],
        $_SERVER['HTTP_SIGNATURE_AGENT']
    );
}

function validL1Post(L1Guard $l1, string $ctx = 'test', int $ageMs = 1500): array
{
    $ts = (int) round(microtime(true) * 1000) - $ageMs;
    return [
        L1Guard::HONEYPOT_FIELD  => '',
        L1Guard::TIMESTAMP_FIELD => (string) $ts,
        L1Guard::CONTEXT_FIELD   => $ctx,
        L1Guard::SIGNATURE_FIELD => $l1->sign($ts, $ctx),
    ];
}

// ---------------------------------------------------------------------------
// 1. Options sanitization & 7-day rolling stats
// ---------------------------------------------------------------------------
echo "1. Options & 7-Day Stats\n";
resetEnv();
$opts = new Options();
$sanitized = $opts->sanitize([
    'mode'              => 'INVALID_MODE',
    'wordyeah_secret'   => 'sec_live_123',
    'turnstile_secret'  => 'ts_sec_456',
    'accent_color'      => '#2563EB',
    'border_radius'     => '99',
    'dual_timeout_ms'   => '100',
    'l1_min_submit_ms'  => '50',
    'brand_label'       => '',
    'enable_comments'   => '0',
], Options::defaults());

assertTrue($sanitized['mode'] === Options::MODE_WORDYEAH, 'Invalid mode falls back to wordyeah');
assertTrue($sanitized['wordyeah_secret'] === 'sec_live_123', 'WordYeah secret saved');
assertTrue($sanitized['accent_color'] === '#2563eb', 'Hex accent color normalized');
assertTrue($sanitized['border_radius'] === '32', 'Border radius clamped to max 32');
assertTrue($sanitized['dual_timeout_ms'] === 1000, 'Dual timeout clamped to min 1000');
assertTrue($sanitized['l1_min_submit_ms'] === 200, 'L1 min submit clamped to min 200');
assertTrue($sanitized['brand_label'] === '', 'Empty brand_label preserved for white-label');
assertTrue($sanitized['enable_comments'] === false, 'Boolean checkbox 0 coerced to false');

$preserved = $opts->sanitize(['wordyeah_secret' => '', 'clear_turnstile_secret' => '1'], $sanitized);
assertTrue($preserved['wordyeah_secret'] === 'sec_live_123', 'Blank secret preserves existing secret');
assertTrue($preserved['turnstile_secret'] === '', 'Clear flag clears Turnstile secret');

$emptyStats = $opts->getStats7d('2026-12-03');
assertTrue($emptyStats['has_data'] === false && $emptyStats['totals']['verified'] === 0, 'Fresh 7d stats show honest 0');
$opts->recordStat('verified', '2026-11-20'); // older than 7 days -> pruned
$opts->recordStat('verified', '2026-12-01');
$opts->recordStat('verified', '2026-12-03');
$opts->recordStat('rejected', '2026-12-03');
$stats = $opts->getStats7d('2026-12-03');
assertTrue($stats['has_data'] === true && $stats['totals']['verified'] === 2 && $stats['totals']['rejected'] === 1, '7d ring buffer aggregates and prunes >7d entries');

// ---------------------------------------------------------------------------
// 2. Verifier (WordYeah / Turnstile / Dual / Replay / Timeout)
// ---------------------------------------------------------------------------
echo "2. Verifier\n";
resetEnv([
    'mode'                => Options::MODE_WORDYEAH,
    'wordyeah_secret'     => 'wy_secret_abc',
    'wordyeah_verify_url' => 'https://verify.example/_challenge/verify',
    'turnstile_secret'    => 'ts_secret_xyz',
]);
$verifier = new Verifier($opts);

$GLOBALS['wy_test_http'] = static function (string $m, string $url, array $args) {
    return ['code' => 200, 'body' => json_encode(['success' => true])];
};
$resPass = $verifier->verifyRequest(['wordyeah_token' => 'tok-1'], '198.51.100.1', false);
assertTrue($resPass['allowed'] === true && $resPass['result'] === Verifier::RESULT_PASS, 'WordYeah valid token passes');

$resReplay = $verifier->verifyRequest(['wordyeah_token' => 'tok-1'], '198.51.100.1', false);
assertTrue($resReplay['allowed'] === false && $resReplay['result'] === Verifier::RESULT_REPLAY, 'Replayed token rejected');

$GLOBALS['wy_test_http'] = static function () {
    return ['code' => 200, 'body' => json_encode(['success' => false])];
};
$resFail = $verifier->verifyRequest(['wordyeah_token' => 'tok-bad'], '198.51.100.1', true);
assertTrue($resFail['allowed'] === false && $resFail['result'] === Verifier::RESULT_FAIL, 'Explicit fail rejected even when failOpen=true');

$GLOBALS['wy_test_http'] = static function () {
    return new WP_Error('http_request_failed', 'cURL timeout');
};
$resDegrade = $verifier->verifyRequest(['wordyeah_token' => 'tok-timeout'], '198.51.100.1', true);
assertTrue($resDegrade['allowed'] === true && $resDegrade['degraded'] === true, 'Timeout degrades when failOpen=true');
$resClosed = $verifier->verifyRequest(['wordyeah_token' => 'tok-timeout'], '198.51.100.1', false);
assertTrue($resClosed['allowed'] === false && $resClosed['result'] === Verifier::RESULT_UNAVAILABLE, 'Timeout blocks when failOpen=false');

// Turnstile & Dual modes
resetEnv([
    'mode'                => Options::MODE_TURNSTILE,
    'turnstile_secret'    => 'ts_secret_xyz',
]);
$GLOBALS['wy_test_http'] = static function (string $m, string $url) {
    return $url === Verifier::TURNSTILE_VERIFY_URL
        ? ['code' => 200, 'body' => json_encode(['success' => true])]
        : ['code' => 500, 'body' => ''];
};
$tsRes = $verifier->verifyRequest(['cf-turnstile-response' => 'ts-tok-1'], '198.51.100.2', false);
assertTrue($tsRes['allowed'] === true && $tsRes['provider'] === Options::MODE_TURNSTILE, 'Turnstile mode verifies via CF endpoint');

resetEnv([
    'mode'                => Options::MODE_DUAL,
    'wordyeah_secret'     => 'wy_secret_abc',
    'wordyeah_verify_url' => 'https://verify.example/_challenge/verify',
    'turnstile_secret'    => 'ts_secret_xyz',
]);
$GLOBALS['wy_test_http'] = static function () {
    return ['code' => 200, 'body' => json_encode(['success' => true])];
};
$dualWy = $verifier->verifyRequest(['wordyeah_token' => 'dual-wy-1'], '198.51.100.3', false);
$dualTs = $verifier->verifyRequest(['cf-turnstile-response' => 'dual-ts-1'], '198.51.100.3', false);
assertTrue($dualWy['allowed'] === true && $dualWy['provider'] === Options::MODE_WORDYEAH, 'Dual mode routes WordYeah token');
assertTrue($dualTs['allowed'] === true && $dualTs['provider'] === Options::MODE_TURNSTILE, 'Dual mode routes Turnstile token');

// ---------------------------------------------------------------------------
// 3. L1Guard (Honeypot + <800ms timing + valid)
// ---------------------------------------------------------------------------
echo "3. L1Guard\n";
resetEnv();
$l1 = new L1Guard($opts);
$hp = $l1->evaluate(array_merge(validL1Post($l1), [L1Guard::HONEYPOT_FIELD => 'https://spam.example']));
assertTrue($hp['passed'] === false && $hp['reason'] === 'honeypot', 'Honeypot blocks bot submission');

$fast = $l1->evaluate(validL1Post($l1, 'test', 300));
assertTrue($fast['passed'] === false && $fast['reason'] === 'timing_too_fast', 'Sub-800ms submission blocked');

$tampered = validL1Post($l1, 'test', 2000);
$tampered[L1Guard::SIGNATURE_FIELD] = 'forged-sig';
$badSig = $l1->evaluate($tampered);
assertTrue($badSig['passed'] === false && $badSig['reason'] === 'timing_invalid', 'Tampered HMAC rejected');

$goodL1 = $l1->evaluate(validL1Post($l1, 'test', 1500));
assertTrue($goodL1['passed'] === true && $goodL1['reason'] === 'ok', 'Valid L1 payload passes');

$cachedL1 = $l1->evaluate(validL1Post($l1, 'test', 90000000));
assertTrue($cachedL1['passed'] === true && $cachedL1['reason'] === 'ok_cached_page', 'Stale >24h valid-HMAC cached page degrades to L2 instead of false block');

$defaults = Options::defaults();
assertTrue(
    strpos((string) $defaults['wordyeah_widget_url'], 'https://captcha.wenpai.net/v1/public/widget.js') === 0
    && strpos((string) $defaults['wordyeah_issue_url'], 'https://captcha.wenpai.net/v1/public/challenge/issue') === 0
    && strpos((string) $defaults['wordyeah_verify_url'], 'https://captcha.wenpai.net/v1/public/challenge/verify') === 0,
    'Default WordYeah endpoints point to live ICP-filed captcha.wenpai.net node'
);

// ---------------------------------------------------------------------------
// 4. WidgetRenderer (Dual fallback, data-brand="", CSS vars, CSP nonce, zero secret leak)
// ---------------------------------------------------------------------------
echo "4. WidgetRenderer\n";
resetEnv([
    'mode'                => Options::MODE_DUAL,
    'wordyeah_sitekey'    => 'wy_pub_1',
    'wordyeah_secret'     => 'SUPER_SECRET_WY_999',
    'turnstile_sitekey'   => 'ts_pub_1',
    'turnstile_secret'    => 'SUPER_SECRET_TS_888',
    'brand_label'         => '',
    'accent_color'        => '#0ea5e9',
    'border_radius'       => '10',
]);
add_filter('wordyeah_captcha_script_nonce', static function (): string { return 'csp-nonce-xyz'; });
$renderer = new WidgetRenderer($opts, $l1);
$html     = $renderer->render('login');

assertTrue(strpos($html, 'data-mode="dual"') !== false, 'Dual mode container rendered');
assertTrue(strpos($html, 'timeoutMs":3500') !== false, 'Dual 3.5s fallback timer embedded');
assertTrue(strpos($html, 'data-brand=""') !== false, 'White-label data-brand="" rendered');
assertTrue(strpos($html, '--wy-accent:#0ea5e9;--wy-radius:10px') !== false, 'CSS custom properties rendered');
assertTrue(strpos($html, 'nonce="csp-nonce-xyz"') !== false, 'CSP nonce filter applied');
assertTrue(strpos($html, 'SUPER_SECRET_WY_999') === false && strpos($html, 'SUPER_SECRET_TS_888') === false, 'Zero secret leak in rendered DOM/JS');

// ---------------------------------------------------------------------------
// 5. All 5 Integration Classes
// ---------------------------------------------------------------------------
echo "5. Integrations (CoreAuth, Comments, WooCommerce, CF7, WPForms)\n";
resetEnv([
    'mode'                => Options::MODE_WORDYEAH,
    'wordyeah_secret'     => 'wy_secret_abc',
    'wordyeah_verify_url' => 'https://verify.example/_challenge/verify',
]);
$GLOBALS['wy_test_http'] = static function () {
    return ['code' => 200, 'body' => json_encode(['success' => true])];
};

// CoreAuth
$coreAuth = new CoreAuth($opts, $verifier, $l1, $renderer);
$okPost   = array_merge(validL1Post($l1), ['wordyeah_token' => 'auth-ok-1']);
$userObj  = (object) ['ID' => 7];
assertTrue($coreAuth->verifyLogin($userObj, 'alice', 'pw', $okPost, '198.51.100.4') === $userObj, 'CoreAuth login passes valid request');

$GLOBALS['wy_test_http'] = static function () { return new WP_Error('timeout', 'down'); };
assertTrue($coreAuth->verifyLogin($userObj, 'alice', 'pw', array_merge(validL1Post($l1), ['wordyeah_token' => 'auth-to']), '198.51.100.4') === $userObj, 'CoreAuth login fail-open on timeout');
$regErr = $coreAuth->verifyRegistration(new WP_Error(), 'bob', 'bob@example.com', array_merge(validL1Post($l1), ['wordyeah_token' => 'reg-to']), '198.51.100.4');
assertTrue($regErr->has_errors(), 'CoreAuth registration fail-closed on timeout');
$lpErr = new WP_Error();
$coreAuth->verifyLostPassword($lpErr, array_merge(validL1Post($l1), ['wordyeah_token' => 'lp-to']), '198.51.100.4');
assertTrue($lpErr->has_errors(), 'CoreAuth lost password fail-closed on timeout');

// Comments (degrade to hold preserves comment text, admin skipped)
$comments = new Comments($opts, $verifier, $l1, $renderer);
$cData    = ['comment_content' => 'Great post!', 'comment_type' => 'comment'];
$resC     = $comments->verifyComment($cData, array_merge(validL1Post($l1), ['wordyeah_token' => 'c-to']), '198.51.100.5');
assertTrue($GLOBALS['wy_test_die'] === null && $resC['comment_content'] === 'Great post!' && $comments->filterApprovedStatus(1, $cData) === 0, 'Comments degrade to hold (0) on timeout without losing text');

$GLOBALS['wy_test_admin'] = true;
$comments->verifyComment($cData, [], '198.51.100.5');
assertTrue($GLOBALS['wy_test_die'] === null, 'Comments skip logged-in manage_options admin');
$GLOBALS['wy_test_admin'] = false;

// WooCommerce
$GLOBALS['wy_test_transients'] = [];
$wc = new WooCommerce($opts, $verifier, $l1, $renderer);
$wcCheckoutFail = $wc->verifyCheckout(array_merge(validL1Post($l1), ['wordyeah_token' => 'wc-to']), '198.51.100.6');
assertTrue($wcCheckoutFail === false && !empty($GLOBALS['wy_test_wc_notices']), 'WooCommerce checkout fail-closed adds error notice');

// ContactForm7
$GLOBALS['wy_test_transients'] = [];
$cf7 = new ContactForm7($opts, $verifier, $l1, $renderer);
$injected = $cf7->injectIntoForm('<p><input type="submit" value="Send" /></p>');
assertTrue(strpos($injected, 'wy-captcha-root') !== false, 'CF7 auto-injects widget before submit');
$cf7Mock = new class {
    public $invalidated = false;
    public function invalidate($tag, string $msg): void { $this->invalidated = true; }
};
$cf7->validateSubmission($cf7Mock, [], array_merge(validL1Post($l1), ['wordyeah_token' => 'cf7-to']), '198.51.100.7');
assertTrue($cf7Mock->invalidated === true, 'CF7 validation invalidates failed submission');

// WPForms
$GLOBALS['wy_test_transients'] = [];
$wpf = new WPForms($opts, $verifier, $l1, $renderer);
$wpfRes = $wpf->validateSubmission([], [], ['id' => 42], array_merge(validL1Post($l1), ['wordyeah_token' => 'wpf-to']), '198.51.100.8');
assertTrue($wpfRes === false && !empty($GLOBALS['wy_test_wpforms']->process->errors[42]['header']), 'WPForms validation attaches header error on fail');

// ---------------------------------------------------------------------------
// 6. v0.2.0 Dual-Node Failover Widget, Server Failover, Circuit Breaker, Size
// ---------------------------------------------------------------------------
echo "6. v0.2.0 Dual-Node Failover, Circuit Breaker & Widget Asset\n";

// 6a. data-fallback-endpoint + data-timeout-ms="3500" rendering
resetEnv([
    'mode'             => Options::MODE_WORDYEAH,
    'wordyeah_sitekey' => 'wy_pub_v02',
]);
$htmlDefault = $renderer->render('v02-default');
assertTrue(
    strpos($htmlDefault, 'data-fallback-endpoint="https://captcha.wuyan.org/v1/public/challenge/issue"') !== false
    && strpos($htmlDefault, 'data-timeout-ms="3500"') !== false,
    'Default wenpai.net widget renders wuyan.org data-fallback-endpoint and data-timeout-ms=3500'
);

resetEnv([
    'mode'               => Options::MODE_WORDYEAH,
    'wordyeah_issue_url' => 'https://captcha.wuyan.org/v1/public/challenge/issue',
    'wordyeah_sitekey'   => 'wy_pub_v02',
]);
$htmlWuyan = $renderer->render('v02-wuyan');
assertTrue(
    strpos($htmlWuyan, 'data-fallback-endpoint="https://captcha.wenpai.net/v1/public/challenge/issue"') !== false,
    'wuyan.org widget auto-pairs wenpai.net data-fallback-endpoint'
);

resetEnv([
    'mode'              => Options::MODE_WORDYEAH,
    'fallback_endpoint' => 'https://backup.example.org/v1/public/challenge/issue',
    'wordyeah_sitekey'  => 'wy_pub_v02',
]);
$htmlCustomFb = $renderer->render('v02-custom');
assertTrue(
    strpos($htmlCustomFb, 'data-fallback-endpoint="https://backup.example.org/v1/public/challenge/issue"') !== false,
    'Custom fallback_endpoint overrides auto-paired fallback in rendered widget'
);

$sanitizedFb = $opts->sanitize(['fallback_endpoint' => 'https://custom-fb.example/v1/issue'], Options::defaults());
assertTrue(
    $sanitizedFb['fallback_endpoint'] === 'https://custom-fb.example/v1/issue',
    'Options sanitize preserves valid custom fallback_endpoint'
);

// 6b. Server-side 3s timeout + dual-node verify failover (transport error & 5xx)
resetEnv([
    'mode'                => Options::MODE_WORDYEAH,
    'wordyeah_secret'     => 'wy_secret_v02',
    'wordyeah_verify_url' => 'https://captcha.wenpai.net/v1/siteverify',
]);
$calledUrls = [];
$observedTimeouts = [];
$GLOBALS['wy_test_http'] = static function (string $m, string $url, array $args) use (&$calledUrls, &$observedTimeouts) {
    $calledUrls[] = $url;
    $observedTimeouts[] = (int) ($args['timeout'] ?? 0);
    if ($url === 'https://captcha.wenpai.net/v1/siteverify') {
        return new WP_Error('http_request_failed', 'cURL timeout');
    }
    return ['code' => 200, 'body' => json_encode(['success' => true])];
};
$resFailover1 = $verifier->verifyRequest(['wordyeah_token' => 'tok-fo-1'], '198.51.100.20', false);
assertTrue(
    $resFailover1['allowed'] === true
    && $resFailover1['result'] === Verifier::RESULT_PASS
    && $calledUrls === ['https://captcha.wenpai.net/v1/siteverify', 'https://captcha.wuyan.org/v1/siteverify']
    && $observedTimeouts === [3, 3],
    'Server verifier enforces 3s timeout and retries ONCE against wuyan.org/v1/siteverify on transport error'
);

resetEnv([
    'mode'                => Options::MODE_WORDYEAH,
    'wordyeah_secret'     => 'wy_secret_v02',
    'wordyeah_verify_url' => 'https://captcha.wuyan.org/v1/siteverify',
]);
$calledUrls5xx = [];
$GLOBALS['wy_test_http'] = static function (string $m, string $url) use (&$calledUrls5xx) {
    $calledUrls5xx[] = $url;
    if ($url === 'https://captcha.wuyan.org/v1/siteverify') {
        return ['code' => 502, 'body' => 'Bad Gateway'];
    }
    return ['code' => 200, 'body' => json_encode(['success' => true])];
};
$resFailover5xx = $verifier->verifyRequest(['wordyeah_token' => 'tok-fo-2'], '198.51.100.21', false);
assertTrue(
    $resFailover5xx['allowed'] === true
    && $calledUrls5xx === ['https://captcha.wuyan.org/v1/siteverify', 'https://captcha.wenpai.net/v1/siteverify'],
    'Server verifier retries ONCE against wenpai.net/v1/siteverify on 5xx error'
);

// 6c. Transient circuit breaker: 3 consecutive failures -> 60s open circuit -> Fail-Open L1
resetEnv([
    'mode'                => Options::MODE_WORDYEAH,
    'wordyeah_secret'     => 'wy_secret_v02',
    'wordyeah_verify_url' => 'https://captcha.wenpai.net/v1/siteverify',
]);
$httpCallCount = 0;
$GLOBALS['wy_test_http'] = static function () use (&$httpCallCount) {
    $httpCallCount++;
    return ['code' => 503, 'body' => 'Service Unavailable'];
};
$cb1 = $verifier->verifyRequest(['wordyeah_token' => 'cb-1'], '198.51.100.30', false);
$cb2 = $verifier->verifyRequest(['wordyeah_token' => 'cb-2'], '198.51.100.30', false);
$cb3 = $verifier->verifyRequest(['wordyeah_token' => 'cb-3'], '198.51.100.30', false);
$callsBeforeOpen = $httpCallCount;
assertTrue(
    $cb1['allowed'] === false
    && $cb2['allowed'] === false
    && $cb3['allowed'] === false
    && $verifier->isCircuitOpen() === true
    && ($GLOBALS['wy_test_transient_ttls']['wy_cb_open'] ?? 0) === 60,
    '3 consecutive upstream failures open circuit breaker with 60s TTL'
);

$cb4 = $verifier->verifyRequest(['wordyeah_token' => 'cb-4'], '198.51.100.30', false);
assertTrue(
    $cb4['allowed'] === true
    && $cb4['degraded'] === true
    && $cb4['result'] === Verifier::RESULT_CIRCUIT_OPEN
    && $httpCallCount === $callsBeforeOpen,
    'Open circuit breaker skips upstream HTTP and gracefully degrades to Fail-Open L1'
);

// 6d. Bundled widget size <= 8.5 KB (8,704 B)
$widgetPath = dirname(__DIR__) . '/assets/js/wordyeah-challenge.js';
$widgetSize = is_readable($widgetPath) ? (int) filesize($widgetPath) : 0;
$widgetCode = is_readable($widgetPath) ? (string) file_get_contents($widgetPath) : '';
assertTrue(
    $widgetSize > 0 && $widgetSize <= 8704
    && strpos($widgetCode, 'captcha.wenpai.net') !== false
    && strpos($widgetCode, 'captcha.wuyan.org') !== false,
    "Bundled widget assets/js/wordyeah-challenge.js ({$widgetSize} B) <= 8.5 KB with dual-node failover"
);

// ---------------------------------------------------------------------------
// 7. v0.2.1 Action Binding, Agent Auth Passthrough, CRLF Guard & WP Hooks
// ---------------------------------------------------------------------------
echo "7. v0.2.1 Action Binding, Agent Auth Passthrough, CRLF Guard & WP Hooks\n";

// 7a. Widget data-action rendering & XSS/length sanitization across modes
resetEnv([
    'mode'             => Options::MODE_WORDYEAH,
    'wordyeah_sitekey' => 'wy_pub_v021',
]);
$htmlWyAction = $renderer->render('wp_login', 'wp_login');
assertTrue(
    substr_count($htmlWyAction, 'data-action="wp_login"') >= 2,
    'WordYeah mode renders data-action="wp_login" on root and .wordyeah-widget containers'
);

$dirtyAction = 'woo:checkout"/><script>alert(1)</script>_' . str_repeat('z', 80);
$htmlDirty   = $renderer->render('checkout', $dirtyAction);
$expectedSanitizedAction = Verifier::sanitizeAction($dirtyAction);
assertTrue(
    strlen($expectedSanitizedAction) === 64
    && preg_match('/^[a-zA-Z0-9._:-]{1,64}$/', $expectedSanitizedAction) === 1
    && strpos($htmlDirty, 'data-action="' . $expectedSanitizedAction . '"') !== false
    && strpos($htmlDirty, '<script>alert(1)</script>') === false,
    'data-action sanitizes unsafe chars to [a-zA-Z0-9._:-] and caps at 64 chars'
);

resetEnv([
    'mode'              => Options::MODE_TURNSTILE,
    'turnstile_sitekey' => 'ts_pub_v021',
]);
$htmlTsAction = $renderer->render('cf7_submit', 'cf7_submit');
assertTrue(
    strpos($htmlTsAction, 'data-action="cf7_submit"') !== false,
    'Turnstile mode renders safe data-action="cf7_submit"'
);

// 7b. Consistent render data-action & verify expected_action across all 5 integrations
resetEnv([
    'mode'                => Options::MODE_WORDYEAH,
    'wordyeah_sitekey'    => 'wy_pub_v021',
    'wordyeah_secret'     => 'wy_secret_v021',
    'wordyeah_verify_url' => 'https://captcha.wenpai.net/v1/siteverify',
]);

$capturedPayloads = [];
$tokSeq = 0;
$GLOBALS['wy_test_http'] = static function (string $m, string $url, array $args) use (&$capturedPayloads) {
    $capturedPayloads[] = json_decode((string) ($args['body'] ?? '{}'), true);
    return ['code' => 200, 'body' => json_encode(['success' => true, 'principal_type' => 'human'])];
};

$nextPost = static function (string $ctx = 'test') use ($l1, &$tokSeq): array {
    $tokSeq++;
    return array_merge(validL1Post($l1, $ctx), ['wordyeah_token' => 'v021-tok-' . $tokSeq]);
};

// CoreAuth: wp_login, wp_register, wp_lostpassword
ob_start();
$coreAuth->renderLoginWidget();
$loginHtml = (string) ob_get_clean();
$coreAuth->verifyLogin($userObj, 'alice', 'pw', $nextPost('wp_login'), '198.51.100.40');

ob_start();
$coreAuth->renderRegisterWidget();
$regHtml = (string) ob_get_clean();
$coreAuth->verifyRegistration(new WP_Error(), 'bob', 'b@example.com', $nextPost('wp_register'), '198.51.100.40');

ob_start();
$coreAuth->renderLostPasswordWidget();
$lostHtml = (string) ob_get_clean();
$coreAuth->verifyLostPassword(new WP_Error(), $nextPost('wp_lostpassword'), '198.51.100.40');

assertTrue(
    strpos($loginHtml, 'data-action="wp_login"') !== false
    && ($capturedPayloads[0]['expected_action'] ?? '') === 'wp_login'
    && strpos($regHtml, 'data-action="wp_register"') !== false
    && ($capturedPayloads[1]['expected_action'] ?? '') === 'wp_register'
    && strpos($lostHtml, 'data-action="wp_lostpassword"') !== false
    && ($capturedPayloads[2]['expected_action'] ?? '') === 'wp_lostpassword',
    'CoreAuth renders and verifies matching wp_login, wp_register, and wp_lostpassword actions'
);

// Comments: wp_comment
ob_start();
$comments->renderWidget();
$commentHtml = (string) ob_get_clean();
$comments->verifyComment(['comment_content' => 'Hi', 'comment_type' => 'comment'], $nextPost('wp_comment'), '198.51.100.41');
assertTrue(
    strpos($commentHtml, 'data-action="wp_comment"') !== false
    && ($capturedPayloads[3]['expected_action'] ?? '') === 'wp_comment',
    'Comments renders and verifies matching wp_comment action'
);

// WooCommerce: woo_checkout (plus woo_login & woo_register)
ob_start();
$wc->renderCheckoutWidget();
$wcCheckoutHtml = (string) ob_get_clean();
$wc->verifyCheckout($nextPost('woo_checkout'), '198.51.100.42');
assertTrue(
    strpos($wcCheckoutHtml, 'data-action="woo_checkout"') !== false
    && ($capturedPayloads[4]['expected_action'] ?? '') === 'woo_checkout',
    'WooCommerce checkout renders and verifies matching woo_checkout action'
);

// ContactForm7: cf7_submit
$cf7Html = $cf7->renderFormTag();
$cf7Val  = new class {
    public $invalidated = false;
    public function invalidate($tag, string $msg): void { $this->invalidated = true; }
};
$cf7->validateSubmission($cf7Val, [], $nextPost('cf7_submit'), '198.51.100.43');
assertTrue(
    strpos($cf7Html, 'data-action="cf7_submit"') !== false
    && ($capturedPayloads[5]['expected_action'] ?? '') === 'cf7_submit'
    && $cf7Val->invalidated === false,
    'ContactForm7 renders and verifies matching cf7_submit action'
);

// WPForms: wpforms_submit
ob_start();
$wpf->renderWidget(['id' => 99]);
$wpfHtml = (string) ob_get_clean();
$wpfOk   = $wpf->validateSubmission([], [], ['id' => 99], $nextPost('wpforms-99'), '198.51.100.44');
assertTrue(
    strpos($wpfHtml, 'data-action="wpforms_submit"') !== false
    && ($capturedPayloads[6]['expected_action'] ?? '') === 'wpforms_submit'
    && $wpfOk === true,
    'WPForms renders and verifies matching wpforms_submit action'
);

// Scene fallback & sanitization in expected_action payload
$scenePayload = null;
$GLOBALS['wy_test_http'] = static function (string $m, string $url, array $args) use (&$scenePayload) {
    $scenePayload = json_decode((string) ($args['body'] ?? '{}'), true);
    return ['code' => 200, 'body' => json_encode(['success' => true])];
};
$verifier->verifyRequest(['wordyeah_token' => 'scene-tok-1'], '198.51.100.45', false, [
    'scene' => 'api:order.create-v2/unsafe!@#' . str_repeat('a', 60),
]);
assertTrue(
    isset($scenePayload['expected_action'])
    && strlen($scenePayload['expected_action']) === 64
    && strpos($scenePayload['expected_action'], 'api:order.create-v2unsafe') === 0,
    'Verifier resolves $context[scene] into sanitized 64-char expected_action'
);

// 7c. X-WordYeah-Agent-Pass passthrough without form captcha token
resetEnv([
    'mode'                => Options::MODE_WORDYEAH,
    'wordyeah_secret'     => 'wy_secret_v021',
    'wordyeah_verify_url' => 'https://captcha.wenpai.net/v1/siteverify',
]);
$_SERVER['HTTP_X_WORDYEAH_AGENT_PASS'] = 'wy_ap_v1.passport_token_alpha';

$observedHeaders = [];
$observedBody    = [];
$firedActions    = [];
add_action('wordyeah_captcha_verified_agent', static function (array $res, array $ctx) use (&$firedActions): void {
    $firedActions[] = ['result' => $res, 'context' => $ctx];
}, 10, 2);

$GLOBALS['wy_test_http'] = static function (string $m, string $url, array $args) use (&$observedHeaders, &$observedBody) {
    $observedHeaders = $args['headers'] ?? [];
    $observedBody    = json_decode((string) ($args['body'] ?? '{}'), true);
    return [
        'code' => 200,
        'body' => json_encode([
            'success'        => true,
            'principal_type' => 'verified_agent',
            'agent_id'       => 'agent_wenpai_bot',
            'auth_method'    => 'wy_ap_v1',
            'action'         => 'wp_comment',
        ]),
    ];
};

$agentPassRes = $verifier->verifyRequest([], '198.51.100.50', false, ['action' => 'wp_comment']);
$agentPassRes2 = $verifier->verifyRequest([], '198.51.100.50', false, ['action' => 'wp_comment']);
assertTrue(
    $agentPassRes['allowed'] === true
    && $agentPassRes2['allowed'] === true
    && ($observedHeaders['X-WordYeah-Agent-Pass'] ?? '') === 'wy_ap_v1.passport_token_alpha'
    && ($observedBody['token'] ?? null) === ''
    && ($observedBody['expected_action'] ?? '') === 'wp_comment'
    && $agentPassRes['principal_type'] === 'verified_agent'
    && $agentPassRes['agent_id'] === 'agent_wenpai_bot'
    && $agentPassRes['auth_method'] === 'wy_ap_v1',
    'X-WordYeah-Agent-Pass forwards without form token, parses agent metadata, and avoids empty-token replay collision'
);
assertTrue(
    count($firedActions) === 2
    && $firedActions[0]['result']['agent_id'] === 'agent_wenpai_bot'
    && $firedActions[0]['context']['action'] === 'wp_comment',
    'wordyeah_captcha_verified_agent action fires with parsed $result and $context'
);

// 7d. RFC 9421 Signature + Signature-Input + Signature-Agent passthrough & CRLF injection defense
resetEnv([
    'mode'                => Options::MODE_DUAL,
    'wordyeah_secret'     => 'wy_secret_v021',
    'wordyeah_verify_url' => 'https://captcha.wenpai.net/v1/siteverify',
    'turnstile_secret'    => 'ts_secret_v021',
]);

// Partial RFC 9421 (Signature without Signature-Input) must NOT trigger agent passthrough
$_SERVER['HTTP_SIGNATURE']       = 'sig1=:dGVzdA==:';
$_SERVER['HTTP_SIGNATURE_AGENT'] = '"https://agent.example.com"';
$partialRes = $verifier->verifyRequest([], '198.51.100.51', false, ['action' => 'woo_checkout']);
assertTrue(
    $partialRes['allowed'] === false && $partialRes['result'] === Verifier::RESULT_MISSING,
    'Incomplete RFC 9421 headers (missing Signature-Input) are rejected as missing'
);

// Complete RFC 9421 + Signature-Agent with CRLF injection attempt
$_SERVER['HTTP_SIGNATURE']          = "sig1=:YWJjZGVm:\r\nX-Injected-Sig: evil";
$_SERVER['HTTP_SIGNATURE_INPUT']    = "sig1=(\"@method\" \"@target-uri\");created=1796523000;keyid=\"k1\"\r\nBcc: attacker@example.com";
$_SERVER['HTTP_SIGNATURE_AGENT']    = "\"https://directory.agent.example\"\r\n\0Set-Cookie: pwn=1";
$_SERVER['HTTP_X_WORDYEAH_AGENT_PASS'] = "wy_ap_v1.clean\r\nX-Header: injected";

$rfcHeaders = [];
$GLOBALS['wy_test_http'] = static function (string $m, string $url, array $args) use (&$rfcHeaders) {
    $rfcHeaders = $args['headers'] ?? [];
    return [
        'code' => 200,
        'body' => json_encode([
            'success'        => true,
            'principal_type' => 'verified_agent',
            'agent_id'       => 'agent_rfc9421_fed',
            'auth_method'    => 'rfc9421',
        ]),
    ];
};

$rfcRes = $verifier->verifyRequest([], '198.51.100.52', false, ['action' => 'woo_checkout']);
$allSafe = true;
foreach (['X-WordYeah-Agent-Pass', 'Signature', 'Signature-Input', 'Signature-Agent'] as $hKey) {
    $hVal = (string) ($rfcHeaders[$hKey] ?? '');
    if ($hVal === '' || strpos($hVal, "\r") !== false || strpos($hVal, "\n") !== false || strpos($hVal, "\0") !== false) {
        $allSafe = false;
    }
}
assertTrue(
    $rfcRes['allowed'] === true
    && $rfcRes['provider'] === Options::MODE_WORDYEAH
    && $rfcRes['auth_method'] === 'rfc9421'
    && $allSafe === true,
    'Signature + Signature-Input + Signature-Agent forward in Dual mode with strict CRLF/NUL stripping'
);

// 7e. wordyeah_captcha_allow_verified_agent filter blocks verified_agent and returns explicit WP_Error
resetEnv([
    'mode'                => Options::MODE_WORDYEAH,
    'wordyeah_secret'     => 'wy_secret_v021',
    'wordyeah_verify_url' => 'https://captcha.wenpai.net/v1/siteverify',
]);
$_SERVER['HTTP_X_WORDYEAH_AGENT_PASS'] = 'wy_ap_v1.blocked_agent_tok';

$blockedActionCount = 0;
$filterObserved     = null;
add_action('wordyeah_captcha_verified_agent', static function () use (&$blockedActionCount): void {
    $blockedActionCount++;
}, 10, 2);
add_filter('wordyeah_captcha_allow_verified_agent', static function (bool $allow, array $result, array $context) use (&$filterObserved): bool {
    $filterObserved = ['allow' => $allow, 'result' => $result, 'context' => $context];
    return false;
}, 10, 3);

$GLOBALS['wy_test_http'] = static function () {
    return [
        'code' => 200,
        'body' => json_encode([
            'success'        => true,
            'principal_type' => 'verified_agent',
            'agent_id'       => 'agent_restricted',
            'auth_method'    => 'wy_ap_v1',
        ]),
    ];
};

// Even with failOpen=true (e.g. CoreAuth login), policy filter rejection MUST fail-closed with WP_Error
$deniedOutcome = $verifier->verifyRequest([], '198.51.100.53', true, ['action' => 'wp_login']);
$deniedOrErr   = $verifier->verifyOrError([], '198.51.100.53', true, ['action' => 'wp_login']);
$loginDenied   = $coreAuth->verifyLogin($userObj, 'agent_user', 'agent_pw', ['log' => 'agent_user'], '198.51.100.53');

assertTrue(
    $deniedOutcome['allowed'] === false
    && $deniedOutcome['result'] === Verifier::RESULT_AGENT_DENIED
    && is_wp_error($deniedOutcome['error'])
    && $deniedOutcome['error']->get_error_code() === 'wordyeah_captcha_agent_denied'
    && is_wp_error($deniedOrErr)
    && $deniedOrErr->get_error_code() === 'wordyeah_captcha_agent_denied'
    && is_wp_error($loginDenied)
    && $loginDenied->get_error_code() === 'wordyeah_captcha_agent_denied'
    && $blockedActionCount === 0
    && is_array($filterObserved)
    && $filterObserved['result']['agent_id'] === 'agent_restricted'
    && $filterObserved['context']['action'] === 'wp_login',
    'wordyeah_captcha_allow_verified_agent=false blocks agent, suppresses verified_agent action, and returns explicit WP_Error'
);

// 7f. Version sync check (0.2.1)
$pluginMain = (string) file_get_contents(dirname(__DIR__) . '/wordyeah-captcha.php');
$readmeTxt  = (string) file_get_contents(dirname(__DIR__) . '/readme.txt');
assertTrue(
    strpos($pluginMain, "Version:           0.2.1") !== false
    && strpos($pluginMain, "define('WORDYEAH_CAPTCHA_VERSION', '0.2.1');") !== false
    && strpos($readmeTxt, 'Stable tag: 0.2.1') !== false
    && strpos($readmeTxt, '= 0.2.1 =') !== false,
    'Plugin header, WORDYEAH_CAPTCHA_VERSION constant, and readme.txt synced to 0.2.1'
);

resetEnv();

echo "\nSummary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
