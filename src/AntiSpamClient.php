<?php

declare(strict_types=1);

namespace WordYeah\Captcha;

/**
 * Modular HTTP client for WordYeah Anti-Spam online check and spam/ham feedback.
 *
 * Enforces strict 1.5s Fail-Open timeout, 3-failure transient circuit breaker,
 * CRLF-safe Bearer authentication, and delegates L0/L1 privacy projection to AntiSpamPrivacy.
 */
final class AntiSpamClient
{
    public const PRIVACY_L0 = Options::PRIVACY_L0;
    public const PRIVACY_L1 = Options::PRIVACY_L1;

    public const DECISION_ALLOW  = 'allow';
    public const DECISION_REVIEW = 'review';
    public const DECISION_SPAM   = 'spam';

    public const LABEL_SPAM = 'spam';
    public const LABEL_HAM  = 'ham';

    public const HTTP_TIMEOUT      = 1.5;
    public const CIRCUIT_FAIL_KEY  = 'wy_as_cb_fails';
    public const CIRCUIT_OPEN_KEY  = 'wy_as_cb_open';
    public const CIRCUIT_THRESHOLD = 3;
    public const CIRCUIT_OPEN_TTL  = 30;
    public const CIRCUIT_FAIL_TTL  = 120;

    /** @var Options */
    private $options;

    public function __construct(Options $options)
    {
        $this->options = $options;
    }

    public function isEnabled(): bool
    {
        $settings = $this->options->all();
        if (empty($settings['antispam_enabled'])) {
            return false;
        }

        return self::resolveBaseEndpoint((string) ($settings['antispam_endpoint'] ?? '')) !== '';
    }

    public function isCircuitOpen(): bool
    {
        return function_exists('get_transient') && get_transient(self::CIRCUIT_OPEN_KEY) !== false;
    }

    public static function resolveBaseEndpoint(string $rawEndpoint): string
    {
        $url = rtrim(trim($rawEndpoint), '/');
        if ($url === '' || preg_match('#^https?://#i', $url) !== 1) {
            return '';
        }
        foreach (['/v1/antispam/check', '/v1/antispam/feedback', '/v1/antispam'] as $suffix) {
            if (substr(strtolower($url), -strlen($suffix)) === $suffix) {
                $url = substr($url, 0, -strlen($suffix));
                break;
            }
        }
        $clean = function_exists('esc_url_raw') ? esc_url_raw($url) : filter_var($url, FILTER_SANITIZE_URL);
        return (is_string($clean) && preg_match('#^https?://#i', $clean) === 1) ? rtrim($clean, '/') : '';
    }

    public static function resolveCheckUrl(string $rawEndpoint): string
    {
        $base = self::resolveBaseEndpoint($rawEndpoint);
        return $base !== '' ? ($base . '/v1/antispam/check') : '';
    }

    public static function resolveFeedbackUrl(string $rawEndpoint): string
    {
        $base = self::resolveBaseEndpoint($rawEndpoint);
        return $base !== '' ? ($base . '/v1/antispam/feedback') : '';
    }

    public function hashIpPrefix(string $ip): string
    {
        return AntiSpamPrivacy::hashIpPrefix($ip);
    }

    public static function hashEmail(string $email): string
    {
        return AntiSpamPrivacy::hashEmail($email);
    }

    /**
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    public function buildCheckPayload(array $ctx, ?string $privacyMode = null): array
    {
        $mode = $privacyMode ?? (string) $this->options->get('antispam_privacy_mode', self::PRIVACY_L0);
        return AntiSpamPrivacy::buildCheckPayload($ctx, $mode);
    }

    /**
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    public function buildFeedbackPayload(string $label, array $ctx, ?string $privacyMode = null): array
    {
        $mode = $privacyMode ?? (string) $this->options->get('antispam_privacy_mode', self::PRIVACY_L0);
        return AntiSpamPrivacy::buildFeedbackPayload($label, $ctx, $mode);
    }

    /**
     * Execute online comment check with hard 1.5s Fail-Open timeout & circuit breaker.
     *
     * @param array<string, mixed> $ctx
     * @return array{ok: bool, decision: string, confidence: float, reasons: array<int, string>, request_id: string, degraded: bool, reason_code: string}
     */
    public function checkComment(array $ctx): array
    {
        $failOpen = [
            'ok'          => false,
            'decision'    => self::DECISION_ALLOW,
            'confidence'  => 0.0,
            'reasons'     => [],
            'request_id'  => '',
            'degraded'    => true,
            'reason_code' => 'disabled',
        ];

        $settings = $this->options->all();
        $checkUrl = self::resolveCheckUrl((string) ($settings['antispam_endpoint'] ?? ''));
        if (empty($settings['antispam_enabled']) || $checkUrl === '') {
            return $failOpen;
        }
        if ($this->isCircuitOpen()) {
            $failOpen['reason_code'] = 'circuit_open';
            return $failOpen;
        }

        $payload = $this->buildCheckPayload($ctx, (string) ($settings['antispam_privacy_mode'] ?? self::PRIVACY_L0));
        $res     = $this->postJson($checkUrl, $payload, (string) ($settings['antispam_api_key'] ?? ''), true);
        if ($res['transport_error']) {
            $this->recordUpstreamFailure();
            $failOpen['reason_code'] = 'upstream_unavailable';
            return $failOpen;
        }
        if ($res['status'] !== 200 || !is_array($res['json'])) {
            if ($res['status'] >= 500 || $res['status'] === 429 || $res['status'] === 0) {
                $this->recordUpstreamFailure();
            }
            $failOpen['reason_code'] = 'bad_response';
            return $failOpen;
        }

        $this->resetUpstreamFailures();
        $body     = $res['json'];
        $decision = strtolower(trim((string) ($body['decision'] ?? '')));
        if (!in_array($decision, [self::DECISION_ALLOW, self::DECISION_REVIEW, self::DECISION_SPAM], true)) {
            $failOpen['reason_code'] = 'invalid_decision';
            return $failOpen;
        }

        return [
            'ok'          => true,
            'decision'    => $decision,
            'confidence'  => isset($body['confidence']) && is_numeric($body['confidence']) ? (float) $body['confidence'] : 0.0,
            'reasons'     => self::parseReasons($body['reasons'] ?? []),
            'request_id'  => Verifier::sanitizeAction((string) ($body['request_id'] ?? '')),
            'degraded'    => !empty($body['degraded']),
            'reason_code' => 'ok',
        ];
    }

    /**
     * Send async/non-blocking spam or ham feedback; silently degrades on any network failure.
     *
     * @param array<string, mixed> $ctx
     * @return array{sent: bool, label: string, reason_code: string}
     */
    public function sendFeedback(string $label, array $ctx, bool $blocking = false): array
    {
        $normLabel = strtolower(trim($label)) === self::LABEL_HAM ? self::LABEL_HAM : self::LABEL_SPAM;
        $settings  = $this->options->all();
        $fbUrl     = self::resolveFeedbackUrl((string) ($settings['antispam_endpoint'] ?? ''));

        if (empty($settings['antispam_enabled']) || $fbUrl === '') {
            return ['sent' => false, 'label' => $normLabel, 'reason_code' => 'disabled'];
        }
        if ($this->isCircuitOpen()) {
            return ['sent' => false, 'label' => $normLabel, 'reason_code' => 'circuit_open'];
        }

        $payload = $this->buildFeedbackPayload($normLabel, $ctx, (string) ($settings['antispam_privacy_mode'] ?? self::PRIVACY_L0));
        $res     = $this->postJson($fbUrl, $payload, (string) ($settings['antispam_api_key'] ?? ''), $blocking);
        if ($res['transport_error']) {
            $this->recordUpstreamFailure();
            return ['sent' => false, 'label' => $normLabel, 'reason_code' => 'upstream_unavailable'];
        }
        if ($blocking && ($res['status'] >= 500 || $res['status'] === 0)) {
            $this->recordUpstreamFailure();
            return ['sent' => false, 'label' => $normLabel, 'reason_code' => 'server_error'];
        }

        return ['sent' => true, 'label' => $normLabel, 'reason_code' => 'ok'];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{transport_error: bool, status: int, json: array<string, mixed>|null}
     */
    private function postJson(string $url, array $payload, string $apiKey, bool $blocking): array
    {
        $encoded = function_exists('wp_json_encode') ? wp_json_encode($payload) : json_encode($payload);
        if (!is_string($encoded) || $encoded === '' || !function_exists('wp_remote_post')) {
            return ['transport_error' => true, 'status' => 0, 'json' => null];
        }

        $version = defined('WORDYEAH_CAPTCHA_VERSION') ? (string) WORDYEAH_CAPTCHA_VERSION : '0.2.2';
        $headers = [
            'Content-Type' => 'application/json; charset=utf-8',
            'Accept'       => 'application/json',
            'User-Agent'   => 'WordYeah-Captcha-WP/' . $version,
        ];
        $cleanKey = Verifier::sanitizeHeaderValue($apiKey);
        if ($cleanKey !== '') {
            $headers['Authorization'] = 'Bearer ' . $cleanKey;
            $headers['X-API-Key']     = $cleanKey;
        }

        try {
            $response = wp_remote_post($url, [
                'timeout'  => self::HTTP_TIMEOUT,
                'blocking' => $blocking,
                'headers'  => $headers,
                'body'     => $encoded,
            ]);
        } catch (\Throwable $e) {
            return ['transport_error' => true, 'status' => 0, 'json' => null];
        }

        if (function_exists('is_wp_error') && is_wp_error($response)) {
            return ['transport_error' => true, 'status' => 0, 'json' => null];
        }
        if (!$blocking) {
            return ['transport_error' => false, 'status' => 202, 'json' => null];
        }

        $status  = function_exists('wp_remote_retrieve_response_code') ? (int) wp_remote_retrieve_response_code($response) : 0;
        $rawBody = function_exists('wp_remote_retrieve_body') ? (string) wp_remote_retrieve_body($response) : '';
        $decoded = $rawBody !== '' ? json_decode($rawBody, true) : null;

        return ['transport_error' => $status === 0, 'status' => $status, 'json' => is_array($decoded) ? $decoded : null];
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

    /**
     * @param mixed $rawReasons
     * @return array<int, string>
     */
    private static function parseReasons($rawReasons): array
    {
        if (!is_array($rawReasons)) {
            return [];
        }
        $out = [];
        foreach ($rawReasons as $item) {
            $msg = is_string($item)
                ? $item
                : (is_array($item) ? (string) ($item['message_zh'] ?? $item['message'] ?? $item['rule_id'] ?? '') : '');
            $clean = AntiSpamPrivacy::truncateCleanText($msg, 180);
            if ($clean !== '') {
                $out[] = $clean;
                if (count($out) >= 8) {
                    break;
                }
            }
        }
        return $out;
    }
}
