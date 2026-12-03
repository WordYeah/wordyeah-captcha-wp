<?php

declare(strict_types=1);

namespace WordYeah\Captcha;

/**
 * Server-to-server verifier for WordYeah, Cloudflare Turnstile, and Dual modes.
 */
final class Verifier
{
    public const RESULT_PASS        = 'pass';
    public const RESULT_FAIL        = 'fail';
    public const RESULT_UNAVAILABLE = 'unavailable';
    public const RESULT_MISSING     = 'missing';
    public const RESULT_REPLAY      = 'replay';

    public const TURNSTILE_VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

    private const HTTP_TIMEOUT  = 3;
    private const REPLAY_TTL    = 300;
    private const REPLAY_PREFIX = 'wy_tok_';

    /** @var Options */
    private $options;

    public function __construct(Options $options)
    {
        $this->options = $options;
    }

    /**
     * Verify a WordYeah challenge token against the configured verify_url.
     */
    public function verifyWordYeah(string $token, string $remoteIp): string
    {
        $cleanToken = trim($token);
        if ($cleanToken === '') {
            return self::RESULT_MISSING;
        }

        $settings  = $this->options->all();
        $secret    = trim((string) ($settings['wordyeah_secret'] ?? ''));
        $verifyUrl = trim((string) ($settings['wordyeah_verify_url'] ?? ''));

        if ($secret === '' || $verifyUrl === '') {
            return self::RESULT_UNAVAILABLE;
        }

        if ($this->isReplayed('wy', $cleanToken)) {
            return self::RESULT_REPLAY;
        }

        $payload = [
            'secret'   => $secret,
            'token'    => $cleanToken,
            'remoteIp' => $remoteIp,
        ];
        $encoded = function_exists('wp_json_encode') ? wp_json_encode($payload) : json_encode($payload);
        if (!is_string($encoded) || $encoded === '') {
            return self::RESULT_UNAVAILABLE;
        }

        $response = wp_remote_post($verifyUrl, [
            'timeout' => self::HTTP_TIMEOUT,
            'headers' => [
                'Content-Type' => 'application/json',
                'Accept'       => 'application/json',
            ],
            'body'    => $encoded,
        ]);

        if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            return self::RESULT_UNAVAILABLE;
        }

        $body = json_decode((string) wp_remote_retrieve_body($response), true);
        if (!is_array($body)) {
            return self::RESULT_UNAVAILABLE;
        }

        $errorCode = strtolower((string) ($body['error'] ?? ($body['code'] ?? '')));
        if ($errorCode === 'replay' || $errorCode === 'token_replayed') {
            return self::RESULT_REPLAY;
        }

        $hasFlag = array_key_exists('success', $body)
            || array_key_exists('ok', $body)
            || array_key_exists('verified', $body);
        if (!$hasFlag) {
            return self::RESULT_UNAVAILABLE;
        }

        $passed = ($body['success'] ?? null) === true
            || ($body['ok'] ?? null) === true
            || ($body['verified'] ?? null) === true;

        if ($passed) {
            $this->markUsed('wy', $cleanToken);
            return self::RESULT_PASS;
        }

        return self::RESULT_FAIL;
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
     * @return array{allowed: bool, result: string, provider: string, degraded: bool}
     */
    public function verifyRequest(array $postData, string $remoteIp, bool $failOpen = false): array
    {
        $mode    = (string) $this->options->get('mode', Options::MODE_WORDYEAH);
        $wyToken = self::extractWordYeahToken($postData);
        $tsToken = self::extractTurnstileToken($postData);

        $provider = $mode;
        if ($mode === Options::MODE_WORDYEAH) {
            $result = $this->verifyWordYeah($wyToken, $remoteIp);
        } elseif ($mode === Options::MODE_DUAL) {
            if ($wyToken !== '') {
                $provider = Options::MODE_WORDYEAH;
                $result   = $this->verifyWordYeah($wyToken, $remoteIp);
            } elseif ($tsToken !== '') {
                $provider = Options::MODE_TURNSTILE;
                $result   = $this->verifyTurnstile($tsToken, $remoteIp);
            } else {
                $provider = Options::MODE_DUAL;
                $result   = self::RESULT_MISSING;
            }
        } else {
            $provider = Options::MODE_TURNSTILE;
            $result   = $this->verifyTurnstile($tsToken, $remoteIp);
        }

        $allowed  = self::allows($result, $failOpen);
        $degraded = $allowed && ($result === self::RESULT_UNAVAILABLE || $result === self::RESULT_MISSING);

        if ($result === self::RESULT_PASS) {
            $this->options->recordStat('verified');
        } elseif ($degraded) {
            $this->options->recordStat('degraded');
        } else {
            $this->options->recordStat('rejected');
        }

        return [
            'allowed'  => $allowed,
            'result'   => $result,
            'provider' => $provider,
            'degraded' => $degraded,
        ];
    }

    public static function allows(string $result, bool $failOpen): bool
    {
        switch ($result) {
            case self::RESULT_PASS:
                return true;
            case self::RESULT_FAIL:
            case self::RESULT_REPLAY:
                return false;
            case self::RESULT_UNAVAILABLE:
            case self::RESULT_MISSING:
                return $failOpen;
            default:
                return false;
        }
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
        foreach (['wordyeah_token', 'altcha'] as $field) {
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
