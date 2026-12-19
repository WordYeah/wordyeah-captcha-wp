<?php

declare(strict_types=1);

namespace WordYeah\Captcha;

/**
 * L1 Silent Signals guard: accessible off-screen honeypot + HMAC-signed render timestamp.
 */
final class L1Guard
{
    public const HONEYPOT_FIELD  = 'wy_hp_website';
    public const TIMESTAMP_FIELD = 'wy_render_ts';
    public const SIGNATURE_FIELD = 'wy_render_sig';
    public const CONTEXT_FIELD   = 'wy_render_ctx';

    private const MAX_AGE_MS = 86400000; // 24 hours

    /** @var Options */
    private $options;

    public function __construct(Options $options)
    {
        $this->options = $options;
    }

    /**
     * Render hidden honeypot and signed timestamp HTML inputs.
     */
    public function renderFields(string $context = 'default', ?int $nowMs = null): string
    {
        $settings    = $this->options->all();
        $useHoneypot = !empty($settings['enable_l1_honeypot']);
        $useTiming   = !empty($settings['enable_l1_timing']);

        if (!$useHoneypot && !$useTiming) {
            return '';
        }

        $safeContext = preg_replace('/[^a-zA-Z0-9_-]/', '', $context) ?: 'default';
        $html        = '';

        if ($useHoneypot) {
            $inputId = 'wy-hp-' . $safeContext . '-' . substr(md5($safeContext . (string) $nowMs), 0, 6);
            $html   .= '<div class="wy-hp-wrap" aria-hidden="true" style="position:absolute!important;left:-9999px!important;width:1px!important;height:1px!important;overflow:hidden!important;">'
                . '<label for="' . self::escAttr($inputId) . '">Website</label>'
                . '<input type="text" id="' . self::escAttr($inputId) . '" name="' . self::HONEYPOT_FIELD . '" value="" tabindex="-1" autocomplete="off" />'
                . '</div>';
        }

        if ($useTiming) {
            $ts  = $nowMs !== null ? $nowMs : (int) round(microtime(true) * 1000);
            $sig = $this->sign($ts, $safeContext);

            $html .= '<input type="hidden" name="' . self::TIMESTAMP_FIELD . '" value="' . self::escAttr((string) $ts) . '" />'
                . '<input type="hidden" name="' . self::CONTEXT_FIELD . '" value="' . self::escAttr($safeContext) . '" />'
                . '<input type="hidden" name="' . self::SIGNATURE_FIELD . '" value="' . self::escAttr($sig) . '" />';
        }

        return $html;
    }

    /**
     * Evaluate L1 silent signals from submitted POST payload.
     *
     * @param array<string, mixed> $postData
     * @return array{passed: bool, reason: string}
     */
    public function evaluate(array $postData, ?int $nowMs = null): array
    {
        $settings    = $this->options->all();
        $useHoneypot = !empty($settings['enable_l1_honeypot']);
        $useTiming   = !empty($settings['enable_l1_timing']);

        if ($useHoneypot) {
            $hpValue = isset($postData[self::HONEYPOT_FIELD]) ? trim((string) $postData[self::HONEYPOT_FIELD]) : '';
            if ($hpValue !== '') {
                $this->options->recordStat('honeypot_blocked');
                return [
                    'passed' => false,
                    'reason' => 'honeypot',
                ];
            }
        }

        if ($useTiming) {
            $rawTs = isset($postData[self::TIMESTAMP_FIELD]) ? trim((string) $postData[self::TIMESTAMP_FIELD]) : '';
            $rawSig = isset($postData[self::SIGNATURE_FIELD]) ? trim((string) $postData[self::SIGNATURE_FIELD]) : '';
            $ctx = isset($postData[self::CONTEXT_FIELD]) ? preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $postData[self::CONTEXT_FIELD]) : 'default';
            if ($ctx === '' || $ctx === null) {
                $ctx = 'default';
            }

            if ($rawTs === '' || !ctype_digit($rawTs) || $rawSig === '') {
                $this->options->recordStat('timing_blocked');
                return [
                    'passed' => false,
                    'reason' => 'timing_invalid',
                ];
            }

            $tsInt       = (int) $rawTs;
            $expectedSig = $this->sign($tsInt, $ctx);
            if (!hash_equals($expectedSig, $rawSig)) {
                $this->options->recordStat('timing_blocked');
                return [
                    'passed' => false,
                    'reason' => 'timing_invalid',
                ];
            }

            $currentMs = $nowMs !== null ? $nowMs : (int) round(microtime(true) * 1000);
            $elapsedMs = $currentMs - $tsInt;
            $minMs     = max(200, (int) ($settings['l1_min_submit_ms'] ?? 800));

            if ($elapsedMs < $minMs) {
                $this->options->recordStat('timing_blocked');
                return [
                    'passed' => false,
                    'reason' => 'timing_too_fast',
                ];
            }

            // Full-page caches (WP Rocket / Nginx fastcgi_cache / CDN) may legitimately serve
            // a valid HMAC-signed form older than 24h; degrade to L2 PoW verification instead
            // of falsely blocking real users.
            if ($elapsedMs > self::MAX_AGE_MS) {
                return [
                    'passed' => true,
                    'reason' => 'ok_cached_page',
                ];
            }
        }

        return [
            'passed' => true,
            'reason' => 'ok',
        ];
    }

    /**
     * Extract HMAC-authenticated elapsed render-to-submit milliseconds from POST payload.
     *
     * @param array<string, mixed> $postData
     */
    public function extractElapsedMs(array $postData, ?int $nowMs = null): ?int
    {
        $rawTs  = isset($postData[self::TIMESTAMP_FIELD]) ? trim((string) $postData[self::TIMESTAMP_FIELD]) : '';
        $rawSig = isset($postData[self::SIGNATURE_FIELD]) ? trim((string) $postData[self::SIGNATURE_FIELD]) : '';
        if ($rawTs === '' || !ctype_digit($rawTs) || $rawSig === '') {
            return null;
        }

        $ctx = isset($postData[self::CONTEXT_FIELD])
            ? preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $postData[self::CONTEXT_FIELD])
            : 'default';
        if ($ctx === '' || $ctx === null) {
            $ctx = 'default';
        }

        $tsInt = (int) $rawTs;
        if (!hash_equals($this->sign($tsInt, $ctx), $rawSig)) {
            return null;
        }

        $currentMs = $nowMs !== null ? $nowMs : (int) round(microtime(true) * 1000);
        $elapsedMs = $currentMs - $tsInt;
        if ($elapsedMs < 0 || $elapsedMs > self::MAX_AGE_MS) {
            return null;
        }

        return $elapsedMs;
    }

    /**
     * Compute HMAC-SHA256 signature for render timestamp and context.
     */
    public function sign(int $timestampMs, string $context): string
    {
        return hash_hmac('sha256', $timestampMs . '|' . $context, $this->hmacKey());
    }

    private function hmacKey(): string
    {
        if (function_exists('wp_salt')) {
            return 'wordyeah_l1|' . wp_salt('nonce');
        }

        $fallback = defined('NONCE_SALT') ? (string) NONCE_SALT : __FILE__;
        return 'wordyeah_l1|' . $fallback;
    }

    private static function escAttr(string $value): string
    {
        if (function_exists('esc_attr')) {
            return esc_attr($value);
        }

        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
