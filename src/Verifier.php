<?php

declare(strict_types=1);

namespace WordYeah\Captcha;

require_once __DIR__ . '/VerifierSupport.php';
require_once __DIR__ . '/WordYeahVerifyTrait.php';

/**
 * Server-to-server verifier for WordYeah, Cloudflare Turnstile, and Dual modes.
 *
 * Enforces zero-key anti-lockout fail-open, emergency WORDYEAH_CAPTCHA_BYPASS,
 * strict 3s HTTP timeout, single-retry dual-node failover, 60s transient circuit
 * breaker, expected_action binding, and AI Agent passthrough.
 */
final class Verifier
{
    use WordYeahVerifyTrait;

    public const RESULT_PASS         = 'pass';
    public const RESULT_FAIL         = 'fail';
    public const RESULT_UNAVAILABLE  = 'unavailable';
    public const RESULT_MISSING      = 'missing';
    public const RESULT_REPLAY       = 'replay';
    public const RESULT_CIRCUIT_OPEN = 'circuit_open';
    public const RESULT_AGENT_DENIED = 'agent_denied';
    public const RESULT_UNCONFIGURED = 'unconfigured';
    public const RESULT_BYPASSED     = 'bypassed';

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
        $settings = $this->options->all();
        if (!$this->options->isTurnstileConfigured($settings)) {
            return self::RESULT_UNCONFIGURED;
        }

        $cleanToken = trim($token);
        if ($cleanToken === '') {
            return self::RESULT_MISSING;
        }

        if ($this->isReplayed('ts', $cleanToken)) {
            return self::RESULT_REPLAY;
        }

        $response = wp_remote_post(self::TURNSTILE_VERIFY_URL, [
            'timeout' => self::HTTP_TIMEOUT,
            'body'    => [
                'secret'   => trim((string) ($settings['turnstile_secret'] ?? '')),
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
     * @return array<string, mixed>
     */
    public function verifyRequest(array $postData, string $remoteIp, bool $failOpen = false, array $context = []): array
    {
        $this->lastError = null;
        $settings        = $this->options->all();
        $mode            = (string) ($settings['mode'] ?? Options::MODE_WORDYEAH);
        $expectedAction  = self::resolveExpectedAction($context);

        if (Options::isBypassed() && ($expectedAction === '' || VerifierSupport::isAuthAction($expectedAction))) {
            $outcome                = $this->buildPassThroughOutcome(self::RESULT_BYPASSED, $mode, $expectedAction, false);
            $this->lastVerification = $outcome;
            return $outcome;
        }

        if (!$this->options->isConfigured($settings)) {
            $outcome                = $this->buildPassThroughOutcome(self::RESULT_UNCONFIGURED, $mode, $expectedAction, true);
            $this->lastVerification = $outcome;
            return $outcome;
        }

        $wyToken       = self::extractWordYeahToken($postData);
        $tsToken       = self::extractTurnstileToken($postData);
        $agentHeaders  = self::extractAgentHeaders($context);
        $bypassCircuit = !empty($context['bypass_circuit_open']);

        $outcome = $this->dispatchByMode(
            $mode,
            $wyToken,
            $tsToken,
            $agentHeaders,
            $bypassCircuit,
            $remoteIp,
            $expectedAction,
            $context
        );

        $allowMissingDegrade = (!$bypassCircuit && $this->isCircuitOpen()) || !empty($context['degraded_mode']);
        $result              = (string) $outcome['result'];
        $allowed             = self::allows($result, $failOpen, $allowMissingDegrade);
        $degraded            = $allowed && in_array(
            $result,
            [self::RESULT_UNAVAILABLE, self::RESULT_MISSING, self::RESULT_CIRCUIT_OPEN, self::RESULT_UNCONFIGURED],
            true
        );

        if ($result === self::RESULT_PASS) {
            $this->options->recordStat('verified');
        } elseif ($degraded && $result !== self::RESULT_UNCONFIGURED) {
            $this->options->recordStat('degraded');
        } elseif (!$allowed) {
            $this->options->recordStat('rejected');
        }

        $outcome['allowed']     = $allowed;
        $outcome['degraded']    = $degraded;
        $this->lastVerification = $outcome;

        return $outcome;
    }

    /**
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
            __('人机验证未通过，请重试。', 'wordyeah-captcha')
        );
    }

    /**
     * @param array<string, mixed> $postData
     * @param array<string, mixed> $context
     * @return array{passed: bool, force_live_verify: bool}
     */
    public function evaluateL1Gate(L1Guard $l1Guard, array $postData, array $context = []): array
    {
        if (!$this->canVerifyAgentRequest($context)) {
            $l1 = $l1Guard->evaluate($postData);
            return ['passed' => $l1['passed'], 'force_live_verify' => false];
        }

        if (!empty($this->options->get('enable_l1_honeypot', true))) {
            $hpValue = isset($postData[L1Guard::HONEYPOT_FIELD]) ? trim((string) $postData[L1Guard::HONEYPOT_FIELD]) : '';
            if ($hpValue !== '') {
                $this->options->recordStat('honeypot_blocked');
                return ['passed' => false, 'force_live_verify' => false];
            }
        }

        $hasSignedTiming = isset($postData[L1Guard::TIMESTAMP_FIELD], $postData[L1Guard::SIGNATURE_FIELD])
            && trim((string) $postData[L1Guard::TIMESTAMP_FIELD]) !== ''
            && trim((string) $postData[L1Guard::SIGNATURE_FIELD]) !== '';

        if ($hasSignedTiming) {
            $l1 = $l1Guard->evaluate($postData);
            return ['passed' => true, 'force_live_verify' => !$l1['passed']];
        }

        return ['passed' => true, 'force_live_verify' => true];
    }

    /**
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
            case self::RESULT_UNCONFIGURED:
            case self::RESULT_BYPASSED:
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

    public static function sanitizeAction(string $raw): string
    {
        return VerifierSupport::sanitizeAction($raw);
    }

    /** @param array<string, mixed> $context */
    public static function resolveExpectedAction(array $context): string
    {
        return VerifierSupport::resolveExpectedAction($context);
    }

    public static function sanitizeHeaderValue(string $value): string
    {
        return VerifierSupport::sanitizeHeaderValue($value);
    }

    /**
     * @param array<string, mixed>      $context
     * @param array<string, mixed>|null $server
     * @return array<string, mixed>
     */
    public static function extractAgentHeaders(array $context = [], ?array $server = null): array
    {
        return VerifierSupport::extractAgentHeaders($context, $server);
    }

    public static function resolveFallbackVerifyUrl(string $verifyUrl): string
    {
        return VerifierSupport::resolveFallbackVerifyUrl($verifyUrl);
    }

    public function isCircuitOpen(): bool
    {
        return function_exists('get_transient') && get_transient(self::CIRCUIT_OPEN_KEY) !== false;
    }

    /**
     * @return array{ok: bool, checks: array<int, array{name: string, ok: bool, status: int, message: string}>}
     */
    public function testConnection(): array
    {
        return HealthCheck::run($this->options);
    }

    /** @param array<string, mixed>|null $server */
    public static function clientIp(?array $server = null): string
    {
        return VerifierSupport::clientIp($server);
    }

    /** @param array<string, mixed> $postData */
    public static function extractWordYeahToken(array $postData): string
    {
        return VerifierSupport::extractWordYeahToken($postData);
    }

    /** @param array<string, mixed> $postData */
    public static function extractTurnstileToken(array $postData): string
    {
        return VerifierSupport::extractTurnstileToken($postData);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPassThroughOutcome(string $result, string $mode, string $action, bool $degraded): array
    {
        return [
            'allowed'          => true,
            'result'           => $result,
            'provider'         => $mode,
            'captcha_provider' => $mode,
            'solve_ms'         => null,
            'degraded'         => $degraded,
            'principal_type'   => '',
            'agent_id'         => '',
            'auth_method'      => '',
            'action'           => $action,
            'error'            => null,
        ];
    }

    /**
     * @param array<string, mixed> $agentHeaders
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function dispatchByMode(
        string $mode,
        string $wyToken,
        string $tsToken,
        array $agentHeaders,
        bool $bypassCircuit,
        string $remoteIp,
        string $expectedAction,
        array $context
    ): array {
        $base = [
            'allowed'          => false,
            'result'           => self::RESULT_MISSING,
            'provider'         => $mode,
            'captcha_provider' => $mode,
            'solve_ms'         => null,
            'degraded'         => false,
            'principal_type'   => '',
            'agent_id'         => '',
            'auth_method'      => '',
            'action'           => $expectedAction,
            'error'            => null,
        ];

        if ($mode === Options::MODE_WORDYEAH) {
            return $this->verifyWordYeahDetailed($wyToken, $remoteIp, $context);
        }

        if ($mode === Options::MODE_DUAL) {
            if ($wyToken !== '' || ($tsToken === '' && !empty($agentHeaders['has_agent_auth']))) {
                return $this->verifyWordYeahDetailed($wyToken, $remoteIp, $context);
            }
            if ($tsToken !== '') {
                $base['provider']         = Options::MODE_TURNSTILE;
                $base['captcha_provider'] = Options::MODE_TURNSTILE;
                $base['result']           = $this->verifyTurnstile($tsToken, $remoteIp);
                return $base;
            }
            if (!$bypassCircuit && $this->isCircuitOpen()) {
                $base['provider']         = Options::MODE_WORDYEAH;
                $base['captcha_provider'] = Options::MODE_WORDYEAH;
                $base['result']           = self::RESULT_CIRCUIT_OPEN;
            }
            return $base;
        }

        $base['provider']         = Options::MODE_TURNSTILE;
        $base['captcha_provider'] = Options::MODE_TURNSTILE;
        $base['result']           = $this->verifyTurnstile($tsToken, $remoteIp);
        return $base;
    }
}
