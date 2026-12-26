<?php
/**
 * Standalone PHP unit and smoke test suite for WordYeah Anti-Spam Phase 2-C.
 * Verifies L0/L1 privacy outbound whitelist, joint Captcha signals, 3-state verdicts,
 * 1.5s Fail-Open + 3-failure circuit breaker, and spam/ham bidirectional feedback.
 */

declare(strict_types=1);

if (!class_exists('WP_Error')) {
    final class WP_Error
    {
        /** @var string */
        private $code;
        /** @var string */
        private $msg;
        public function __construct(string $code = '', string $msg = '') { $this->code = $code; $this->msg = $msg; }
        public function get_error_code(): string { return $this->code; }
        public function get_error_message(): string { return $this->msg; }
    }
}

$GLOBALS['wy_as_options'] = $GLOBALS['wy_as_transients'] = $GLOBALS['wy_as_ttls'] = [];
$GLOBALS['wy_as_meta']    = $GLOBALS['wy_as_comments']   = $GLOBALS['wy_as_caps'] = [];
$GLOBALS['wy_as_filters'] = $GLOBALS['wy_as_actions']    = [];
$GLOBALS['wy_as_approved_cnt'] = 0;
$GLOBALS['wy_as_http']  = null;
$GLOBALS['wy_as_admin'] = false;

function is_wp_error($x): bool { return $x instanceof WP_Error; }
function get_option(string $k, $d = false) { return array_key_exists($k, $GLOBALS['wy_as_options']) ? $GLOBALS['wy_as_options'][$k] : $d; }
function update_option(string $k, $v, $autoload = null): bool { $GLOBALS['wy_as_options'][$k] = $v; return true; }
function get_transient(string $k) { return array_key_exists($k, $GLOBALS['wy_as_transients']) ? $GLOBALS['wy_as_transients'][$k] : false; }
function set_transient(string $k, $v, int $ttl = 0): bool { $GLOBALS['wy_as_transients'][$k] = $v; $GLOBALS['wy_as_ttls'][$k] = $ttl; return true; }
function delete_transient(string $k): bool { unset($GLOBALS['wy_as_transients'][$k], $GLOBALS['wy_as_ttls'][$k]); return true; }
function update_comment_meta(int $id, string $k, $v): bool { $GLOBALS['wy_as_meta'][$id][$k] = $v; return true; }
function get_comment_meta(int $id, string $k, bool $single = true) { return $GLOBALS['wy_as_meta'][$id][$k] ?? ($single ? '' : []); }
function get_comment(int $id) { return $GLOBALS['wy_as_comments'][$id] ?? null; }
function get_comments(array $args = []) { return !empty($args['count']) ? (int) $GLOBALS['wy_as_approved_cnt'] : []; }
function get_permalink(int $id): string { return 'https://site.example'; }
function get_the_title(int $id): string { return 'WordPress 性能优化笔记 #' . $id; }
function wp_salt(string $scheme = 'auth'): string { return 'antispam-test-salt-' . $scheme; }
function wp_json_encode($d) { return json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
function esc_attr(string $v): string { return htmlspecialchars($v, ENT_QUOTES, 'UTF-8'); }
function esc_html(string $v): string { return htmlspecialchars($v, ENT_QUOTES, 'UTF-8'); }
function esc_url(string $v): string { return htmlspecialchars($v, ENT_QUOTES, 'UTF-8'); }
function esc_url_raw(string $v): string { return filter_var($v, FILTER_SANITIZE_URL) ?: ''; }
function __(string $t, string $d = 'default'): string { return $t; }
function esc_html__(string $t, string $d = 'default'): string { return esc_html($t); }
function esc_attr__(string $t, string $d = 'default'): string { return esc_attr($t); }
function sanitize_key(string $k): string { return preg_replace('/[^a-z0-9_\-]/', '', strtolower($k)) ?? ''; }
function home_url(string $path = ''): string { return 'https://site.example' . $path; }
function admin_url(string $path = ''): string { return 'https://site.example/wp-admin/' . ltrim($path, '/'); }
function add_query_arg($k, $v = '', $u = ''): string { return (string) $u . '&' . $k . '=' . $v; }
function settings_fields(string $g): void {}
function wp_create_nonce(string $a = ''): string { return 'nonce-' . $a; }
function checked($c, $cur = true, bool $disp = true): string { return $c == $cur ? ' checked="checked"' : ''; }
function current_user_can(string $cap): bool { return !empty($GLOBALS['wy_as_caps'][$cap]) || ($cap === 'manage_options' && !empty($GLOBALS['wy_as_admin'])); }
function is_admin(): bool { return false; }
function wp_doing_ajax(): bool { return false; }
function add_action(string $t, $cb, int $p = 10, int $a = 1): void { $GLOBALS['wy_as_actions'][$t][] = $cb; }
function add_filter(string $t, $cb, int $p = 10, int $a = 1): void { $GLOBALS['wy_as_filters'][$t][] = $cb; }
function wp_remote_post(string $u, array $a = []) { return ($GLOBALS['wy_as_http'])('POST', $u, $a); }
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
use WordYeah\Captcha\AntiSpamPrivacy;
use WordYeah\Captcha\Integrations\AntiSpam;
use WordYeah\Captcha\Integrations\Comments;
use WordYeah\Captcha\L1Guard;
use WordYeah\Captcha\Options;
use WordYeah\Captcha\Verifier;
use WordYeah\Captcha\WidgetRenderer;

$passed = 0;
$failed = 0;

function check(bool $cond, string $label): void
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

function resetAsEnv(array $overrides = []): void
{
    $GLOBALS['wy_as_options']      = [Options::OPTION_KEY => array_merge(Options::defaults(), $overrides)];
    $GLOBALS['wy_as_transients']   = $GLOBALS['wy_as_ttls'] = $GLOBALS['wy_as_meta'] = $GLOBALS['wy_as_comments'] = [];
    $GLOBALS['wy_as_filters']      = $GLOBALS['wy_as_actions'] = $GLOBALS['wy_as_caps'] = [];
    $GLOBALS['wy_as_approved_cnt'] = 0;
    $GLOBALS['wy_as_admin']        = false;
}

echo "1. AntiSpam Options, Default-Off & Secret Masking\n";
resetAsEnv();
$opts = new Options();
$defs = Options::defaults();
check(
    $defs['antispam_enabled'] === false && $defs['antispam_endpoint'] === ''
    && $defs['antispam_api_key'] === '' && $defs['antispam_privacy_mode'] === 'L0'
    && $defs['antispam_action_on_review'] === 'hold',
    'Anti-spam defaults to disabled, L0 zero-plaintext mode, and hold-on-review'
);

$san = $opts->sanitize([
    'antispam_enabled'          => '1',
    'antispam_endpoint'         => 'https://site.example/',
    'antispam_api_key'          => 'wyk_live_secret_token_999',
    'antispam_privacy_mode'     => 'invalid_mode',
    'antispam_action_on_review' => 'delete',
], $defs);
check(
    $san['antispam_enabled'] === true && $san['antispam_endpoint'] === 'https://site.example'
    && $san['antispam_api_key'] === 'wyk_live_secret_token_999'
    && $san['antispam_privacy_mode'] === 'L0' && $san['antispam_action_on_review'] === 'hold',
    'Options sanitize trims endpoint, clamps invalid privacy to L0, and blocks silent delete action'
);

$kept  = $opts->sanitize(['antispam_api_key' => '••••••••'], $san);
$clear = $opts->sanitize(['clear_antispam_api_key' => '1'], $san);
check($kept['antispam_api_key'] === 'wyk_live_secret_token_999' && $clear['antispam_api_key'] === '', 'Bearer API key preserved on blank/mask and cleared on explicit clear flag');

resetAsEnv($san);
$GLOBALS['wy_as_admin'] = true;
$_GET['tab'] = 'integrations';
$verifier = new Verifier($opts);
$page     = new SettingsPage($opts, $verifier);
ob_start();
$page->renderPage();
$adminHtml = (string) ob_get_clean();
check(
    strpos($adminHtml, '无言评论反垃圾') !== false
    && strpos($adminHtml, '仅本地摘要') !== false
    && strpos($adminHtml, '云端脱敏联防') !== false
    && strpos($adminHtml, 'RedactionVault') === false
    && strpos($adminHtml, 'wyk_live_secret_token_999') === false,
    'Admin UI renders humanized Anti-Spam privacy guidance with zero jargon or secret leak'
);

echo "2. L0 Zero-Plaintext Outbound Whitelist vs L1 Opt-In Payload\n";
resetAsEnv(['antispam_enabled' => true, 'antispam_endpoint' => 'https://site.example', 'antispam_privacy_mode' => 'L0']);
$client    = new AntiSpamClient($opts);
$rawSample = [
    'text'                  => '请联系王明 13800138000 或发信 reader@site.example 查看 https://spam.example',
    'author'                => '王明',
    'author_email'          => 'Reader@Site.Example ',
    'author_url'            => 'https://site.example',
    'user_ip'               => '203.0.113.42',
    'author_approved_count' => 4,
    'submit_elapsed_ms'     => 2150,
    'captcha_verified'      => true,
    'captcha_pow_ms'        => 136,
    'captcha_provider'      => 'wordyeah-pow-v2',
];
$l0Payload = $client->buildCheckPayload($rawSample, 'L0');
$l0Json    = (string) json_encode($l0Payload, JSON_UNESCAPED_UNICODE);
check(
    !array_key_exists('text', $l0Payload) && !array_key_exists('author', $l0Payload)
    && !array_key_exists('author_email', $l0Payload) && !array_key_exists('user_ip', $l0Payload)
    && !array_key_exists('user_agent', $l0Payload)
    && strpos($l0Json, '王明') === false && strpos($l0Json, '13800138000') === false
    && stripos($l0Json, 'reader@site.example') === false && strpos($l0Json, '203.0.113.42') === false
    && $l0Payload['author_url'] === 'https://site.example'
    && $l0Payload['url_domains'] === ['site.example', 'spam.example'],
    'L0 check payload strips raw text, author, email, and IP completely'
);

check(
    AntiSpamPrivacy::hashIpPrefix('203.0.113.42') === AntiSpamPrivacy::hashIpPrefix('203.0.113.250')
    && AntiSpamPrivacy::hashIpPrefix('203.0.113.42') !== AntiSpamPrivacy::hashIpPrefix('203.0.114.42')
    && AntiSpamPrivacy::hashIpPrefix('2001:db8:abcd:0012::1') === AntiSpamPrivacy::hashIpPrefix('2001:DB8:ABCD:12:ffff:ffff:ffff:ffff')
    && $l0Payload['email_sha256'] === hash('sha256', 'reader@site.example')
    && preg_match('/^[0-9a-f]{16}$/', (string) $l0Payload['simhash64']) === 1,
    'IPv4 /24 and IPv6 /64 prefix HMACs, Email SHA-256, and 16-hex SimHash64 match deterministic contract'
);

$l1Payload = $client->buildCheckPayload($rawSample, 'L1');
check(
    $l1Payload['privacy_mode'] === 'L1' && strpos((string) $l1Payload['text'], '请联系王明') !== false
    && $l1Payload['author'] === '王明'
    && !array_key_exists('user_ip', $l1Payload) && !array_key_exists('author_email', $l1Payload),
    'L1 opt-in payload transmits text and author while keeping raw IP and email off wire'
);

echo "3. Joint Captcha Signals & Three-State Verdict Mapping (allow / review / spam)\n";
resetAsEnv([
    'mode'                      => Options::MODE_WORDYEAH,
    'wordyeah_sitekey'          => 'wy_site_joint',
    'wordyeah_secret'           => 'wy_sec_joint',
    'wordyeah_verify_url'       => 'https://captcha.wenpai.net/v1/siteverify',
    'antispam_enabled'          => true,
    'antispam_endpoint'         => 'https://site.example',
    'antispam_api_key'          => "wyk_joint_key\r\nX-Evil: 1",
    'antispam_privacy_mode'     => 'L0',
    'antispam_action_on_review' => 'hold',
]);
$GLOBALS['wy_as_approved_cnt'] = 6;
$l1       = new L1Guard($opts);
$renderer = new WidgetRenderer($opts, $l1);
$comments = new Comments($opts, $verifier, $l1, $renderer);
$antiSpam = new AntiSpam($opts, $client, $verifier, $l1);

$lastCheckReq = [];
$nextDecision = 'review';
$GLOBALS['wy_as_http'] = static function (string $m, string $url, array $args) use (&$lastCheckReq, &$nextDecision) {
    if (strpos($url, '/v1/siteverify') !== false) {
        return ['code' => 200, 'body' => json_encode(['verified' => true, 'provider' => 'wordyeah-pow-v2', 'solve_ms' => 142])];
    }
    $lastCheckReq = ['url' => $url, 'args' => $args, 'json' => json_decode((string) ($args['body'] ?? '{}'), true)];
    return [
        'code' => 200,
        'body' => json_encode([
            'request_id' => 'req_as_88',
            'decision'   => $nextDecision,
            'confidence' => 0.64,
            'reasons'    => [
                ['rule_id' => 'fast_submit', 'message_zh' => '提交速度异常'],
                ['rule_id' => 'rep_domain', 'message_zh' => '命中跨站可疑外链'],
            ],
        ], JSON_UNESCAPED_UNICODE),
    ];
};

$ts   = (int) round(microtime(true) * 1000) - 1800;
$post = [
    L1Guard::HONEYPOT_FIELD  => '',
    L1Guard::TIMESTAMP_FIELD => (string) $ts,
    L1Guard::CONTEXT_FIELD   => 'wp_comment',
    L1Guard::SIGNATURE_FIELD => $l1->sign($ts, 'wp_comment'),
    'wordyeah_token'         => 'tok-joint-1',
];
$cData = [
    'comment_post_ID'      => 12,
    'comment_author'       => '访客甲',
    'comment_author_email' => 'guest@site.example',
    'comment_author_url'   => 'https://site.example',
    'comment_content'      => '很有启发的技术文章，感谢分享。',
    'comment_type'         => 'comment',
];

$antiSpam->beginCommentCycle($cData);
$comments->verifyComment($cData, $post, '198.51.100.18');
$revStatus = $antiSpam->filterPreCommentApproved(1, $cData, $post, '198.51.100.18');
$antiSpam->persistPendingCommentMeta(501, (string) $revStatus);

check(
    $revStatus === 0
    && $lastCheckReq['url'] === AntiSpamClient::resolveCheckUrl('https://site.example')
    && (float) ($lastCheckReq['args']['timeout'] ?? 0) === 1.5
    && ($lastCheckReq['args']['headers']['Authorization'] ?? '') === 'Bearer wyk_joint_keyX-Evil: 1'
    && ($lastCheckReq['json']['captcha_verified'] ?? null) === true
    && ($lastCheckReq['json']['captcha_pow_ms'] ?? null) === 142
    && ($lastCheckReq['json']['captcha_provider'] ?? '') === 'wordyeah-pow-v2'
    && ($lastCheckReq['json']['author_approved_count'] ?? 0) === 6
    && ($lastCheckReq['json']['submit_elapsed_ms'] ?? 0) >= 1700
    && get_comment_meta(501, AntiSpam::META_DECISION) === 'review'
    && get_comment_meta(501, AntiSpam::META_REASONS) === '提交速度异常；命中跨站可疑外链'
    && get_comment_meta(501, AntiSpam::META_REQUEST_ID) === 'req_as_88',
    'Review verdict returns 0 (hold), transmits joint Captcha/timing/history signals, and writes Chinese reasons to comment_meta'
);

$nextDecision = 'allow';
$allowStatus  = $antiSpam->filterPreCommentApproved(1, $cData, $post, '198.51.100.18');
$nextDecision = 'spam';
$spamStatus   = $antiSpam->filterPreCommentApproved(1, array_merge($cData, ['comment_ID' => 502]), $post, '198.51.100.18');
check($allowStatus === 1 && $spamStatus === 'spam' && get_comment_meta(502, AntiSpam::META_DECISION) === 'spam', 'Allow preserves original status and spam returns spam with recorded decision meta');

echo "4. Hard 1.5s Timeout Fail-Open & 3-Failure Circuit Breaker\n";
resetAsEnv(['antispam_enabled' => true, 'antispam_endpoint' => 'https://site.example']);
$httpHits = 0;
$GLOBALS['wy_as_http'] = static function () use (&$httpHits) {
    $httpHits++;
    return new WP_Error('http_request_failed', 'Operation timed out after 1500 milliseconds');
};
$fo1 = $antiSpam->filterPreCommentApproved(1, $cData, [], '198.51.100.25');
$fo2 = $antiSpam->filterPreCommentApproved(0, $cData, [], '198.51.100.25');
$fo3 = $antiSpam->filterPreCommentApproved(1, $cData, [], '198.51.100.25');
$fo4 = $antiSpam->filterPreCommentApproved(1, $cData, [], '198.51.100.25');
check(
    $fo1 === 1 && $fo2 === 0 && $fo3 === 1 && $fo4 === 1
    && $client->isCircuitOpen() === true && $httpHits === 3
    && ($GLOBALS['wy_as_ttls'][AntiSpamClient::CIRCUIT_OPEN_KEY] ?? 0) === 30,
    'Timeouts Fail-Open preserving WP approval status, and 3 failures trip 30s circuit breaker skipping 4th HTTP call'
);

echo "5. Bidirectional Admin Feedback (spam <-> approve) & Deduplication\n";
resetAsEnv(['antispam_enabled' => true, 'antispam_endpoint' => 'https://site.example', 'antispam_api_key' => 'wyk_fb_key', 'antispam_privacy_mode' => 'L0']);
$antiSpam = new AntiSpam($opts, $client, $verifier, $l1);
$fbCalls  = [];
$GLOBALS['wy_as_http'] = static function (string $m, string $url, array $args) use (&$fbCalls) {
    $fbCalls[] = ['url' => $url, 'args' => $args, 'json' => json_decode((string) ($args['body'] ?? '{}'), true)];
    return ['code' => 202, 'body' => '{"accepted":true}'];
};

$commentObj = (object) [
    'comment_ID'           => 777,
    'comment_content'      => '疑似推广评论正文',
    'comment_author'       => '测试者',
    'comment_author_email' => 'tester@site.example',
    'comment_author_url'   => 'https://spam.example',
    'comment_author_IP'    => '198.51.100.88',
];
$GLOBALS['wy_as_comments'][777] = $commentObj;
update_comment_meta(777, AntiSpam::META_REQUEST_ID, 'req_orig_777');

$antiSpam->onTransitionCommentStatus('spam', 'new', $commentObj);
check(count($fbCalls) === 0, 'Initial new->spam insertion does not echo self-prediction into feedback');

$antiSpam->onTransitionCommentStatus('spam', 'approved', $commentObj);
$antiSpam->onSetCommentStatus(777, 'spam');
check(
    count($fbCalls) === 1
    && $fbCalls[0]['url'] === AntiSpamClient::resolveFeedbackUrl('https://site.example')
    && ($fbCalls[0]['args']['blocking'] ?? true) === false
    && (float) ($fbCalls[0]['args']['timeout'] ?? 0) === 1.5
    && ($fbCalls[0]['json']['label'] ?? '') === 'spam'
    && ($fbCalls[0]['json']['request_id'] ?? '') === 'req_orig_777'
    && !array_key_exists('text', $fbCalls[0]['json']) && !array_key_exists('user_ip', $fbCalls[0]['json']),
    'Marking spam dispatches single non-blocking L0 feedback payload with label=spam'
);

$antiSpam->onTransitionCommentStatus('approved', 'spam', $commentObj);
$antiSpam->onSetCommentStatus(777, 'approve');
check(count($fbCalls) === 2 && ($fbCalls[1]['json']['label'] ?? '') === 'ham' && !array_key_exists('text', $fbCalls[1]['json']), 'Restoring spam->approve dispatches single non-blocking L0 feedback payload with label=ham');

$GLOBALS['wy_as_http'] = static function () { throw new RuntimeException('socket closed'); };
$threw = false;
try {
    $antiSpam->onTransitionCommentStatus('spam', 'approved', $commentObj);
} catch (\Throwable $e) {
    $threw = true;
}
check($threw === false, 'Feedback network exception degrades silently without disrupting WP Admin');

echo "\nAntiSpam Suite Summary: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
