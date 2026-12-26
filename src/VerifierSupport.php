<?php

declare(strict_types=1);

namespace WordYeah\Captcha;

/**
 * Pure static helpers for Verifier: header/action sanitization, token extraction,
 * dual-node verify URL pairing, and replay response detection.
 */
final class VerifierSupport
{
    public const MAX_HEADER_BYTES  = 16384;
    public const MAX_ACTION_LENGTH = 64;

    private const AUTH_ACTIONS = [
        'wp_login',
        'wp_register',
        'wp_lostpassword',
        'woo_login',
        'woo_register',
    ];

    /**
     * Return true when the given action belongs to a login/authentication flow.
     */
    public static function isAuthAction(string $action): bool
    {
        return in_array(self::sanitizeAction($action), self::AUTH_ACTIONS, true);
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
            $forwardHeaders[Verifier::HEADER_AGENT_PASS] = $agentPass;
        }
        if ($hasRfc9421) {
            $forwardHeaders[Verifier::HEADER_SIGNATURE]       = $signature;
            $forwardHeaders[Verifier::HEADER_SIGNATURE_INPUT] = $signatureInput;
        }
        if ($hasAgentAuth && $signatureAgent !== '') {
            $forwardHeaders[Verifier::HEADER_SIGNATURE_AGENT] = $signatureAgent;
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

    public static function extractTokenTookMs(string $token): ?int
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

    /**
     * Detect replay error codes across WordYeah and Turnstile-compatible responses.
     *
     * @param array<string, mixed> $body
     */
    public static function isReplayResponse(array $body): bool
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
}
