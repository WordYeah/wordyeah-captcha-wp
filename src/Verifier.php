<?php

declare(strict_types=1);

namespace WordYeah\Captcha;

/**
 * Server-to-server verifier for WordYeah, Cloudflare Turnstile, and Dual modes.
 *
 * Enforces strict 3s HTTP timeout, single-retry dual-node verify failover
 * (captcha.wuyan.org/v1/siteverify <-> captcha.wenpai.net/v1/siteverify),
 * lightweight transient circuit breaker (3 consecutive upstream failures
 * open a 60s circuit for graceful Fail-Open L1), expected_action binding,
 * and AI Agent authentication passthrough (X-WordYeah-Agent-Pass & RFC 9421).
 */
final class Verifier
{
    public const RESULT_PASS         = 'pass';
    public const RESULT_FAIL         = 'fail';
    public const RESULT_UNAVAILABLE  = 'unavailable';
    public const RESULT_MISSING      = 'missing';
    public const RESULT_REPLAY       = 'replay';
    public const RESULT_CIRCUIT_OPEN = 'circuit_open';
    public const RESULT_AGENT_DENIED = 'agent_denied';

    public const PRINCIPAL_VERIFIED_AGENT = 'verified_agent';

    public const HEADER_AGENT_PASS      = 'X-WordYeah-Agent-Pass';
    public const HEADER_SIGNATURE       = 'Signature';
    public const HEADER_SIGNATURE_INPUT = 'Signature-Input';
    public const HEADER_SIGNATURE_AGENT = 'Signature-Agent';

    public const TURNSTILE_VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    private const HTTP_TIMEOUT      = 3;
    private const REPLAY_TTL        = 300;
    private const REPLAY_PREFIX     = 'wy_tok_';
    private const CIRCUIT_FAIL_KEY  = 'wy_cb_fails';
    private const CIRCUIT_OPEN_KEY  = 'wy_cb_open';
    private const CIRCUIT_THRESHOLD = 3;
    private const CIRCUIT_OPEN_TTL  = 60;
    private const CIRCUIT_FAIL_TTL  = 300;
    private const MAX_HEADER_BYTES  = 16384;
    private const MAX_ACTION_LENGTH = 64;

    /** @var Options */
    private $options;

    /** @var \WP_Error|null */
    private $lastError = null;

    /** @var array<string, mixed>|null */
    private $lastVerification = null;

    public function __construct(Options $options)
    {
        $this->options = $options;
    }

    /**
     * Verify a WordYeah challenge token (or AI Agent request headers) against the
     * configured verify_url, with single-retry dual-node failover and circuit breaker.
     *
     * @param array<string, mixed> $context
     */
    public function verifyWordYeah(string $token, string $remoteIp, array $context = []): string
    {
        $detail                 = $this->verifyWordYeahDetailed($token, $remoteIp, $context);
        $this->lastVerification = $detail;

        return (string) $detail['result'];
    }

    /**
     * Verify a Cloudflare Turnstile token.
     */
    public function verifyTurnstile(string $token, string $remoteIp): string
    {
        $cleanToken = trim($token);
        if ($cleanToken === '') {
            return self::RESULT_MISSING;
        }

        $settings = $this->options->all();
        $secret   = trim((string) ($settings['turnstile_secret'] ?? ''));
        if ($secret === '') {
            return self::RESULT_UNAVAILABLE;
        }

        if ($this->isReplayed('ts', $cleanToken)) {
            return self::RESULT_REPLAY;
        }

        $response = wp_remote_post(self::TURNSTILE_VERIFY_URL, [
            'timeout' => self::HTTP_TIMEOUT,
            'body'    => [
                'secret'   => $secret,
                'response' => $cleanToken,
                'remoteip' => $remoteIp,
            ],
        ]);

        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            return self::RESULT_UNAVAILABLE;
        }

        $body = json_decode((string) wp_remote_retrieve_body($response), true);
        if (!is_array($body) || !array_key_exists('success', $body)) {
            return self::RESULT_UNAVAILABLE;
        }

        if ($body['success'] === true) {
            $this->markUsed('ts', $cleanToken);
            return self::RESULT_PASS;
        }

        $errorCodes = isset($body['error-codes']) && is_array($body['error-codes']) ? $body['error-codes'] : [];
        if (in_array('timeout-or-duplicate', $errorCodes, true)) {
            return self::RESULT_REPLAY;
        }

        return self::RESULT_FAIL;
    }

    /**
     * Unified request verification entry point across all three modes.
     *
     * @param array<string, mixed> $postData
     * @param array<string, mixed> $context
     * @return array{
     *     allowed: bool,
     *     result: string,
     *     provider: string,
     *     degraded: bool,
     *     principal_type: string,
     *     agent_id: string,
     *     auth_method: string,
     *     action: string,
     *     error: \WP_Error|null
     * }
     */
    public function verifyRequest(array $postData, string $remoteIp, bool $failOpen = false, array $context = []): array
    {
        $this->lastError = null;

        $mode           = (string) $this->options->get('mode', Options::MODE_WORDYEAH);
        $wyToken        = self::extractWordYeahToken($postData);
        $tsToken        = self::extractTurnstileToken($postData);
        $agentHeaders   = self::extractAgentHeaders($context);
        $expectedAction = self::resolveExpectedAction($context);
        $bypassCircuit  = !empty($context['bypass_circuit_open']);

        $provider        = $mode;
        $captchaProvider = $mode;
        $solveMs         = null;
        $principalType   = '';
        $agentId         = '';
        $authMethod      = '';
        $resolvedAct     = $expectedAction;
        $wpError         = null;

        if ($mode === Options::MODE_WORDYEAH) {
            $detail          = $this->verifyWordYeahDetailed($wyToken, $remoteIp, $context);
            $result          = (string) $detail['result'];
            $captchaProvider = (string) ($detail['captcha_provider'] ?? $provider);
            $solveMs         = $detail['solve_ms'] ?? null;
            $principalType   = (string) $detail['principal_type'];
            $agentId         = (string) $detail['agent_id'];
            $authMethod      = (string) $detail['auth_method'];
            $resolvedAct     = (string) $detail['action'];
            $wpError         = $detail['error'];
        } elseif ($mode === Options::MODE_DUAL) {
            if ($wyToken !== '') {
                $provider        = Options::MODE_WORDYEAH;
                $detail          = $this->verifyWordYeahDetailed($wyToken, $remoteIp, $context);
                $result          = (string) $detail['result'];
                $captchaProvider = (string) ($detail['captcha_provider'] ?? $provider);
                $solveMs         = $detail['solve_ms'] ?? null;
                $principalType   = (string) $detail['principal_type'];
                $agentId         = (string) $detail['agent_id'];
                $authMethod      = (string) $detail['auth_method'];
                $resolvedAct     = (string) $detail['action'];
                $wpError         = $detail['error'];
            } elseif ($tsToken !== '') {
                $provider        = Options::MODE_TURNSTILE;
                $captchaProvider = Options::MODE_TURNSTILE;
                $result          = $this->verifyTurnstile($tsToken, $remoteIp);
            } elseif ($agentHeaders['has_agent_auth']) {
                $provider        = Options::MODE_WORDYEAH;
                $detail          = $this->verifyWordYeahDetailed('', $remoteIp, $context);
                $result          = (string) $detail['result'];
                $captchaProvider = (string) ($detail['captcha_provider'] ?? $provider);
                $solveMs         = $detail['solve_ms'] ?? null;
                $principalType   = (string) $detail['principal_type'];
                $agentId         = (string) $detail['agent_id'];
                $authMethod      = (string) $detail['auth_method'];
                $resolvedAct     = (string) $detail['action'];
                $wpError         = $detail['error'];
            } elseif (!$bypassCircuit && $this->isCircuitOpen()) {
                $provider        = Options::MODE_WORDYEAH;
                $captchaProvider = Options::MODE_WORDYEAH;
                $result          = self::RESULT_CIRCUIT_OPEN;
            } else {
                $provider        = Options::MODE_DUAL;
                $captchaProvider = Options::MODE_DUAL;
                $result          = self::RESULT_MISSING;
            }
        } else {
            $provider        = Options::MODE_TURNSTILE;
            $captchaProvider = Options::MODE_TURNSTILE;
            $result          = $this->verifyTurnstile($tsToken, $remoteIp);
        }

        $allowMissingDegrade = (!$bypassCircuit && $this->isCircuitOpen()) || !empty($context['degraded_mode']);
        $allowed  = self::allows($result, $failOpen, $allowMissingDegrade);
        $degraded = $allowed && (
            $result === self::RESULT_UNAVAILABLE
            || $result === self::RESULT_MISSING
            || $result === self::RESULT_CIRCUIT_OPEN
        );

        if ($result === self::RESULT_PASS) {
            $this->options->recordStat('verified');
        } elseif ($degraded) {
            $this->options->recordStat('degraded');
        } else {
            $this->options->recordStat('rejected');
        }

        $outcome = [
            'allowed'          => $allowed,
            'result'           => $result,
            'provider'         => $provider,
            'captcha_provider' => $captchaProvider,
            'solve_ms'         => $solveMs,
            'degraded'         => $degraded,
            'principal_type'   => $principalType,
            'agent_id'         => $agentId,
            'auth_method'      => $authMethod,
            'action'           => $resolvedAct,
            'error'            => $wpError,
        ];

        $this->lastVerification = $outcome;

        return $outcome;
    }

    /**
     * Verify a request and return a WP_Error directly when rejected.
     *
     * @param array<string, mixed> $postData
     * @param array<string, mixed> $context
     * @return array<string, mixed>|\WP_Error
     */
    public function verifyOrError(array $postData, string $remoteIp, bool $failOpen = false, array $context = [])
    {
        $outcome = $this->verifyRequest($postData, $remoteIp, $failOpen, $context);
        if ($outcome['allowed']) {
            return $outcome;
        }

        if ($outcome['error'] instanceof \WP_Error) {
            return $outcome['error'];
        }

        return new \WP_Error(
            'wordyeah_captcha_' . $outcome['result'],
            '人机验证未通过，请重试。'
        );
    }

    /**
     * Evaluate L1 silent guard while allowing authenticated AI Agent requests
     * (without honeypot trip) to proceed to live cryptographic siteverify.
     *
     * @param array<string, mixed> $postData
     * @param array<string, mixed> $context
     * @return array{passed: bool, force_live_verify: bool}
     */
    public function evaluateL1Gate(L1Guard $l1Guard, array $postData, array $context = []): array
    {
        if (!$this->canVerifyAgentRequest($context)) {
            $l1 = $l1Guard->evaluate($postData);
            return [
                'passed'            => $l1['passed'],
                'force_live_verify' => false,
            ];
        }

        if (!empty($this->options->get('enable_l1_honeypot', true))) {
            $hpValue = isset($postData[L1Guard::HONEYPOT_FIELD]) ? trim((string) $postData[L1Guard::HONEYPOT_FIELD]) : '';
            if ($hpValue !== '') {
                $this->options->recordStat('honeypot_blocked');
                return [
                    'passed'            => false,
                    'force_live_verify' => false,
                ];
            }
        }

        $hasSignedTiming = isset($postData[L1Guard::TIMESTAMP_FIELD], $postData[L1Guard::SIGNATURE_FIELD])
            && trim((string) $postData[L1Guard::TIMESTAMP_FIELD]) !== ''
            && trim((string) $postData[L1Guard::SIGNATURE_FIELD]) !== '';

        if ($hasSignedTiming) {
            $l1 = $l1Guard->evaluate($postData);
            return [
                'passed'            => true,
                'force_live_verify' => !$l1['passed'],
            ];
        }

        return [
            'passed'            => true,
            'force_live_verify' => true,
        ];
    }

    /**
     * Return true when current mode supports WordYeah verification and valid
     * AI Agent authentication headers are present on the incoming request.
     *
     * @param array<string, mixed>      $context
     * @param array<string, mixed>|null $server
     */
    public function canVerifyAgentRequest(array $context = [], ?array $server = null): bool
    {
        $mode = (string) $this->options->get('mode', Options::MODE_WORDYEAH);
        if ($mode !== Options::MODE_WORDYEAH && $mode !== Options::MODE_DUAL) {
            return false;
        }

        $extracted = self::extractAgentHeaders($context, $server);
        return $extracted['has_agent_auth'];
    }

    public function getLastError(): ?\WP_Error
    {
        return $this->lastError;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getLastVerification(): ?array
    {
        return $this->lastVerification;
    }

    public function clearLastVerification(): void
    {
        $this->lastVerification = null;
    }

    public static function allows(string $result, bool $failOpen, bool $circuitOpen = false): bool
    {
        switch ($result) {
            case self::RESULT_PASS:
            case self::RESULT_CIRCUIT_OPEN:
                return true;
            case self::RESULT_FAIL:
            case self::RESULT_REPLAY:
            case self::RESULT_AGENT_DENIED:
                return false;
            case self::RESULT_UNAVAILABLE:
                return $failOpen;
            case self::RESULT_MISSING:
                return $failOpen && $circuitOpen;
            default:
                return false;
        }
    }

    /**
     * Sanitize an action / scene identifier: keep [a-zA-Z0-9._:-], max 64 chars.
     */
    public static function sanitizeAction(string $raw): string
    {
        $cleaned = preg_replace('/[^a-zA-Z0-9._:-]/', '', trim($raw));
        if (!is_string($cleaned) || $cleaned === '') {
            return '';
        }

        return substr($cleaned, 0, self::MAX_ACTION_LENGTH);
    }

    /**
     * Resolve sanitized expected_action from $context['action'] or $context['scene'].
     *
     * @param array<string, mixed> $context
     */
    public static function resolveExpectedAction(array $context): string
    {
        foreach (['action', 'scene'] as $key) {
            if (isset($context[$key]) && is_scalar($context[$key])) {
                $sanitized = self::sanitizeAction((string) $context[$key]);
                if ($sanitized !== '') {
                    return $sanitized;
                }
            }
        }

        return '';
    }

    /**
     * Strip CR/LF and ASCII control characters from a header value to prevent header injection.
     */
    public static function sanitizeHeaderValue(string $value): string
    {
        if ($value === '' || strlen($value) > self::MAX_HEADER_BYTES) {
            return '';
        }

        $cleaned = str_replace(["\r", "\n", "\0"], '', $value);
        $cleaned = preg_replace('/[\x00-\x1F\x7F]+/', '', $cleaned);
        if (!is_string($cleaned)) {
            return '';
        }

        return trim($cleaned);
    }

    /**
     * Extract and sanitize AI Agent authentication headers from $context or $_SERVER.
     *
     * @param array<string, mixed>      $context
     * @param array<string, mixed>|null $server
     * @return array{
     *     has_agent_auth: bool,
     *     has_agent_pass: bool,
     *     has_rfc9421: bool,
     *     agent_pass: string,
     *     signature: string,
     *     signature_input: string,
     *     signature_agent: string,
     *     headers: array<string, string>
     * }
     */
    public static function extractAgentHeaders(array $context = [], ?array $server = null): array
    {
        $rawPass     = null;
        $rawSig      = null;
        $rawSigInput = null;
        $rawSigAgent = null;

        if (isset($context['headers']) && is_array($context['headers'])) {
            foreach ($context['headers'] as $name => $val) {
                if (!is_scalar($val)) {
                    continue;
                }
                $norm = strtolower(str_replace('_', '-', trim((string) $name)));
                if (strpos($norm, 'http-') === 0) {
                    $norm = substr($norm, 5);
                }
                if ($norm === 'x-wordyeah-agent-pass') {
                    $rawPass = (string) $val;
                } elseif ($norm === 'signature') {
                    $rawSig = (string) $val;
                } elseif ($norm === 'signature-input') {
                    $rawSigInput = (string) $val;
                } elseif ($norm === 'signature-agent') {
                    $rawSigAgent = (string) $val;
                }
            }
        }

        $srv = $server !== null
            ? $server
            : (isset($context['server']) && is_array($context['server']) ? $context['server'] : $_SERVER);

        if ($rawPass === null && isset($srv['HTTP_X_WORDYEAH_AGENT_PASS']) && is_scalar($srv['HTTP_X_WORDYEAH_AGENT_PASS'])) {
            $rawPass = (string) $srv['HTTP_X_WORDYEAH_AGENT_PASS'];
        }
        if ($rawSig === null && isset($srv['HTTP_SIGNATURE']) && is_scalar($srv['HTTP_SIGNATURE'])) {
            $rawSig = (string) $srv['HTTP_SIGNATURE'];
        }
        if ($rawSigInput === null && isset($srv['HTTP_SIGNATURE_INPUT']) && is_scalar($srv['HTTP_SIGNATURE_INPUT'])) {
            $rawSigInput = (string) $srv['HTTP_SIGNATURE_INPUT'];
        }
        if ($rawSigAgent === null && isset($srv['HTTP_SIGNATURE_AGENT']) && is_scalar($srv['HTTP_SIGNATURE_AGENT'])) {
            $rawSigAgent = (string) $srv['HTTP_SIGNATURE_AGENT'];
        }

        $agentPass      = $rawPass !== null ? self::sanitizeHeaderValue($rawPass) : '';
        $signature      = $rawSig !== null ? self::sanitizeHeaderValue($rawSig) : '';
        $signatureInput = $rawSigInput !== null ? self::sanitizeHeaderValue($rawSigInput) : '';
        $signatureAgent = $rawSigAgent !== null ? self::sanitizeHeaderValue($rawSigAgent) : '';

        $hasAgentPass = $agentPass !== '';
        $hasRfc9421   = $signature !== '' && $signatureInput !== '';
        $hasAgentAuth = $hasAgentPass || $hasRfc9421;

        $forwardHeaders = [];
        if ($hasAgentPass) {
            $forwardHeaders[self::HEADER_AGENT_PASS] = $agentPass;
        }
        if ($hasRfc9421) {
            $forwardHeaders[self::HEADER_SIGNATURE]       = $signature;
            $forwardHeaders[self::HEADER_SIGNATURE_INPUT] = $signatureInput;
        }
        if ($hasAgentAuth && $signatureAgent !== '') {
            $forwardHeaders[self::HEADER_SIGNATURE_AGENT] = $signatureAgent;
        }

        return [
            'has_agent_auth'  => $hasAgentAuth,
            'has_agent_pass'  => $hasAgentPass,
            'has_rfc9421'     => $hasRfc9421,
            'agent_pass'      => $agentPass,
            'signature'       => $signature,
            'signature_input' => $signatureInput,
            'signature_agent' => $signatureAgent,
            'headers'         => $forwardHeaders,
        ];
    }

    /**
     * Resolve paired dual-node fallback verify URL for retry on transport/5xx errors.
     */
    public static function resolveFallbackVerifyUrl(string $verifyUrl): string
    {
        $url = trim($verifyUrl);
        if (strpos($url, Options::PRIMARY_ORIGIN) === 0) {
            return Options::FALLBACK_ORIGIN . '/v1/siteverify';
        }
        if (strpos($url, Options::FALLBACK_ORIGIN) === 0) {
            return Options::PRIMARY_ORIGIN . '/v1/siteverify';
        }

        return '';
    }

    /**
     * Return true when the upstream circuit breaker is open (60s Fail-Open L1 window).
     */
    public function isCircuitOpen(): bool
    {
        if (!function_exists('get_transient')) {
            return false;
        }

        return get_transient(self::CIRCUIT_OPEN_KEY) !== false;
    }

    /**
     * @return array{ok: bool, checks: array<int, array{name: string, ok: bool, status: int, message: string}>}
     */
    public function testConnection(): array
    {
        return HealthCheck::run($this->options);
    }

    /**
     * @param array<string, mixed>|null $server
     */
    public static function clientIp(?array $server = null): string
    {
        $src = $server !== null ? $server : $_SERVER;
        $ip  = isset($src['REMOTE_ADDR']) ? trim((string) $src['REMOTE_ADDR']) : '';

        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : '';
    }

    /**
     * @param array<string, mixed> $postData
     */
    public static function extractWordYeahToken(array $postData): string
    {
        foreach (['wordyeah_token', 'wordyeah-token', 'altcha'] as $field) {
            if (isset($postData[$field]) && is_string($postData[$field])) {
                $val = trim($postData[$field]);
                if ($val !== '') {
                    return $val;
                }
            }
        }

        return '';
    }

    /**
     * @param array<string, mixed> $postData
     */
    public static function extractTurnstileToken(array $postData): string
    {
        if (isset($postData['cf-turnstile-response']) && is_string($postData['cf-turnstile-response'])) {
            return trim($postData['cf-turnstile-response']);
        }

        return '';
    }

    /**
     * @param array<string, mixed> $context
     * @return array{
     *     allowed: bool,
     *     success: bool,
     *     result: string,
     *     provider: string,
     *     degraded: bool,
     *     principal_type: string,
     *     agent_id: string,
     *     auth_method: string,
     *     action: string,
     *     error: \WP_Error|null
     * }
     */
    private function verifyWordYeahDetailed(string $token, string $remoteIp, array $context = []): array
    {
        $this->lastError = null;

        $expectedAction = self::resolveExpectedAction($context);
        $agentHeaders   = self::extractAgentHeaders($context);
        $bypassCircuit  = !empty($context['bypass_circuit_open']);

        $base = [
            'allowed'          => false,
            'success'          => false,
            'result'           => self::RESULT_UNAVAILABLE,
            'provider'         => Options::MODE_WORDYEAH,
            'captcha_provider' => Options::MODE_WORDYEAH,
            'solve_ms'         => self::extractTokenTookMs($token),
            'degraded'         => false,
            'principal_type'   => '',
            'agent_id'         => '',
            'auth_method'      => '',
            'action'           => $expectedAction,
            'error'            => null,
        ];

        if (!$bypassCircuit && $this->isCircuitOpen()) {
            $base['allowed']  = true;
            $base['degraded'] = true;
            $base['result']   = self::RESULT_CIRCUIT_OPEN;
            return $base;
        }

        $cleanToken = trim($token);
        if ($cleanToken === '' && !$agentHeaders['has_agent_auth']) {
            $base['result'] = self::RESULT_MISSING;
            return $base;
        }

        $settings  = $this->options->all();
        $secret    = trim((string) ($settings['wordyeah_secret'] ?? ''));
        $verifyUrl = trim((string) ($settings['wordyeah_verify_url'] ?? ''));

        if ($secret === '' || $verifyUrl === '') {
            $base['result'] = self::RESULT_UNAVAILABLE;
            return $base;
        }

        if ($cleanToken !== '' && $this->isReplayed('wy', $cleanToken)) {
            $base['result'] = self::RESULT_REPLAY;
            return $base;
        }

        $payload = [
            'secret'   => $secret,
            'token'    => $cleanToken,
            'remoteIp' => $remoteIp,
        ];
        if ($expectedAction !== '') {
            $payload['expected_action'] = $expectedAction;
        }

        $encoded = function_exists('wp_json_encode') ? wp_json_encode($payload) : json_encode($payload);
        if (!is_string($encoded) || $encoded === '') {
            $base['result'] = self::RESULT_UNAVAILABLE;
            return $base;
        }

        $response   = $this->postVerify($verifyUrl, $encoded, $agentHeaders['headers']);
        $statusCode = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);

        if (self::isUpstreamTransportOrServerError($response, $statusCode)) {
            $fallbackUrl = self::resolveFallbackVerifyUrl($verifyUrl);
            if ($fallbackUrl !== '' && $fallbackUrl !== $verifyUrl) {
                $response   = $this->postVerify($fallbackUrl, $encoded, $agentHeaders['headers']);
                $statusCode = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
            }
        }

        if (self::isUpstreamTransportOrServerError($response, $statusCode)) {
            $this->recordUpstreamFailure();
            $base['result'] = self::RESULT_UNAVAILABLE;
            return $base;
        }

        if ($statusCode !== 200) {
            $base['result'] = self::RESULT_UNAVAILABLE;
            return $base;
        }

        $body = json_decode((string) wp_remote_retrieve_body($response), true);
        if (!is_array($body)) {
            $this->recordUpstreamFailure();
            $base['result'] = self::RESULT_UNAVAILABLE;
            return $base;
        }

        $this->resetUpstreamFailures();

        $principalType = isset($body['principal_type']) && is_scalar($body['principal_type'])
            ? self::sanitizeHeaderValue((string) $body['principal_type'])
            : '';
        $agentId = isset($body['agent_id']) && is_scalar($body['agent_id'])
            ? self::sanitizeHeaderValue((string) $body['agent_id'])
            : '';
        $authMethod = isset($body['auth_method']) && is_scalar($body['auth_method'])
            ? self::sanitizeHeaderValue((string) $body['auth_method'])
            : '';
        $bodyAction = isset($body['action']) && is_scalar($body['action'])
            ? self::sanitizeAction((string) $body['action'])
            : '';
        $bodyProvider = isset($body['provider']) && is_scalar($body['provider'])
            ? self::sanitizeAction((string) $body['provider'])
            : '';

        if ($bodyProvider !== '') {
            $base['captcha_provider'] = $bodyProvider;
        }
        if (isset($body['solve_ms']) && is_numeric($body['solve_ms'])) {
            $base['solve_ms'] = max(0, (int) $body['solve_ms']);
        } elseif (isset($body['pow_ms']) && is_numeric($body['pow_ms'])) {
            $base['solve_ms'] = max(0, (int) $body['pow_ms']);
        }

        $base['principal_type'] = $principalType;
        $base['agent_id']       = $agentId;
        $base['auth_method']    = $authMethod;
        if ($bodyAction !== '') {
            $base['action'] = $bodyAction;
        }

        if (self::isReplayResponse($body)) {
            $base['result'] = self::RESULT_REPLAY;
            return $base;
        }

        $hasFlag = array_key_exists('success', $body)
            || array_key_exists('ok', $body)
            || array_key_exists('verified', $body);
        if (!$hasFlag) {
            $base['result'] = self::RESULT_UNAVAILABLE;
            return $base;
        }

        $passed = ($body['success'] ?? null) === true
            || ($body['ok'] ?? null) === true
            || ($body['verified'] ?? null) === true;

        if (!$passed) {
            $base['result'] = self::RESULT_FAIL;
            return $base;
        }

        if ($cleanToken !== '' && $principalType !== self::PRINCIPAL_VERIFIED_AGENT) {
            $this->markUsed('wy', $cleanToken);
        }

        $base['allowed'] = true;
        $base['success'] = true;
        $base['result']  = self::RESULT_PASS;

        if ($principalType === self::PRINCIPAL_VERIFIED_AGENT) {
            $hookContext = $context;
            if ($expectedAction !== '' && !isset($hookContext['action'])) {
                $hookContext['action'] = $expectedAction;
            }
            if ($remoteIp !== '' && !isset($hookContext['remote_ip'])) {
                $hookContext['remote_ip'] = $remoteIp;
            }

            $allowDecision = function_exists('apply_filters')
                ? apply_filters('wordyeah_captcha_allow_verified_agent', true, $base, $hookContext)
                : true;

            if (function_exists('is_wp_error') && is_wp_error($allowDecision)) {
                $base['allowed'] = false;
                $base['success'] = false;
                $base['result']  = self::RESULT_AGENT_DENIED;
                $base['error']   = $allowDecision;
                $this->lastError = $allowDecision;
                return $base;
            }

            if ($allowDecision === false || !$allowDecision) {
                $wpErr           = self::buildAgentDeniedError();
                $base['allowed'] = false;
                $base['success'] = false;
                $base['result']  = self::RESULT_AGENT_DENIED;
                $base['error']   = $wpErr;
                $this->lastError = $wpErr;
                return $base;
            }

            if (function_exists('do_action')) {
                do_action('wordyeah_captcha_verified_agent', $base, $hookContext);
            }
        }

        return $base;
    }

    private static function extractTokenTookMs(string $token): ?int
    {
        $clean = trim($token);
        if ($clean === '' || strlen($clean) > 4096) {
            return null;
        }
        $decoded = base64_decode($clean, true);
        if (!is_string($decoded) || $decoded === '' || $decoded[0] !== '{') {
            return null;
        }
        $json = json_decode($decoded, true);
        if (!is_array($json) || !isset($json['took']) || !is_numeric($json['took'])) {
            return null;
        }
        $ms = (int) $json['took'];
        return ($ms >= 0 && $ms <= 300000) ? $ms : null;
    }

    private static function buildAgentDeniedError(): ?\WP_Error
    {
        if (!class_exists('\\WP_Error')) {
            return null;
        }

        return new \WP_Error(
            'wordyeah_captcha_agent_denied',
            '当前站点策略拒绝该 AI Agent 执行此操作。'
        );
    }

    /**
     * Detect replay error codes across WordYeah and Turnstile-compatible responses.
     *
     * @param array<string, mixed> $body
     */
    private static function isReplayResponse(array $body): bool
    {
        $replayCodes = [
            'replay',
            'token_replayed',
            'challenge_replayed_or_unknown',
            'timeout-or-duplicate',
        ];

        foreach (['error', 'code', 'reason'] as $field) {
            if (isset($body[$field]) && is_scalar($body[$field])) {
                $val = strtolower(trim((string) $body[$field]));
                if ($val !== '' && in_array($val, $replayCodes, true)) {
                    return true;
                }
            }
        }

        if (isset($body['error-codes']) && is_array($body['error-codes'])) {
            foreach ($body['error-codes'] as $errCode) {
                if (is_scalar($errCode)) {
                    $val = strtolower(trim((string) $errCode));
                    if ($val !== '' && in_array($val, $replayCodes, true)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, string> $extraHeaders
     * @return mixed
     */
    private function postVerify(string $url, string $encodedBody, array $extraHeaders = [])
    {
        $headers = [
            'Content-Type' => 'application/json',
            'Accept'       => 'application/json',
        ];

        foreach ($extraHeaders as $headerName => $headerValue) {
            $safeValue = self::sanitizeHeaderValue((string) $headerValue);
            if ($safeValue !== '') {
                $headers[$headerName] = $safeValue;
            }
        }

        return wp_remote_post($url, [
            'timeout' => self::HTTP_TIMEOUT,
            'headers' => $headers,
            'body'    => $encodedBody,
        ]);
    }

    /**
     * @param mixed $response
     */
    private static function isUpstreamTransportOrServerError($response, int $statusCode): bool
    {
        return is_wp_error($response) || $statusCode === 0 || $statusCode >= 500;
    }

    private function recordUpstreamFailure(): void
    {
        if (!function_exists('get_transient') || !function_exists('set_transient')) {
            return;
        }

        $fails = (int) get_transient(self::CIRCUIT_FAIL_KEY) + 1;
        if ($fails >= self::CIRCUIT_THRESHOLD) {
            set_transient(self::CIRCUIT_OPEN_KEY, 1, self::CIRCUIT_OPEN_TTL);
            $this->resetUpstreamFailures();
            return;
        }

        set_transient(self::CIRCUIT_FAIL_KEY, $fails, self::CIRCUIT_FAIL_TTL);
    }

    private function resetUpstreamFailures(): void
    {
        if (function_exists('delete_transient')) {
            delete_transient(self::CIRCUIT_FAIL_KEY);
        } elseif (function_exists('set_transient')) {
            set_transient(self::CIRCUIT_FAIL_KEY, 0, 1);
        }
    }

    private function isReplayed(string $provider, string $token): bool
    {
        if (!function_exists('get_transient')) {
            return false;
        }

        $key = self::REPLAY_PREFIX . $provider . '_' . substr(hash('sha256', $token), 0, 32);
        return get_transient($key) !== false;
    }

    private function markUsed(string $provider, string $token): void
    {
        if (!function_exists('set_transient')) {
            return;
        }

        $key = self::REPLAY_PREFIX . $provider . '_' . substr(hash('sha256', $token), 0, 32);
        set_transient($key, 1, self::REPLAY_TTL);
    }
}
