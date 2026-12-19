<?php

declare(strict_types=1);

namespace WordYeah\Captcha;

/**
 * L0/L1 outbound privacy whitelist projector, IPv4 /24 & IPv6 /64 HMAC truncation,
 * Email SHA-256 hashing, URL domain extraction, and 64-bit BLAKE2b SimHash.
 */
final class AntiSpamPrivacy
{
    /**
     * Mask IPv4 to /24 or IPv6 to /64 before computing HMAC-SHA256.
     */
    public static function normalizeIpPrefix(string $ip): string
    {
        $candidate = trim($ip);
        if ($candidate === '') {
            return '';
        }
        if (filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $parts = explode('.', $candidate);
            return $parts[0] . '.' . $parts[1] . '.' . $parts[2] . '.0/24';
        }
        if (filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $packed = @inet_pton($candidate);
            if (is_string($packed) && strlen($packed) === 16) {
                $ntop = @inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8));
                if (is_string($ntop) && $ntop !== '') {
                    return strtolower($ntop) . '/64';
                }
            }
        }
        return '';
    }

    public static function hashIpPrefix(string $ip, ?string $hmacKey = null): string
    {
        $prefix = self::normalizeIpPrefix($ip);
        if ($prefix === '') {
            return '';
        }
        $key = $hmacKey !== null && $hmacKey !== '' ? $hmacKey : self::defaultHmacKey();
        return hash_hmac('sha256', $prefix, $key);
    }

    public static function hashEmail(string $email): string
    {
        $clean = strtolower(trim($email));
        return $clean !== '' ? hash('sha256', $clean) : '';
    }

    /**
     * Compute deterministic 16-hex 64-bit SimHash over CJK bigrams & ASCII tokens (zero ext-sodium dependency).
     */
    public static function computeSimhash64(string $normalizedText): string
    {
        $lower = function_exists('mb_strtolower') ? mb_strtolower($normalizedText, 'UTF-8') : strtolower($normalizedText);
        $feats = [];

        if (preg_match_all('/[\x{4e00}-\x{9fff}]+/u', $lower, $cjkMatches) && !empty($cjkMatches[0])) {
            foreach ($cjkMatches[0] as $run) {
                $chars = preg_split('//u', $run, -1, PREG_SPLIT_NO_EMPTY);
                if (!is_array($chars) || $chars === []) {
                    continue;
                }
                $len = count($chars);
                if ($len === 1) {
                    $feats[] = 'c:' . $chars[0];
                } else {
                    for ($i = 0; $i < $len - 1; $i++) {
                        $feats[] = 'b:' . $chars[$i] . $chars[$i + 1];
                    }
                }
            }
        }

        if (preg_match_all('/[a-z0-9]{2,}/', $lower, $asciiMatches) && !empty($asciiMatches[0])) {
            foreach ($asciiMatches[0] as $tok) {
                $feats[] = 'w:' . $tok;
            }
        }

        if ($feats === []) {
            $collapsed = preg_replace('/\s+/u', '', $lower) ?? '';
            if ($collapsed !== '') {
                $head    = function_exists('mb_substr') ? mb_substr($collapsed, 0, 64, 'UTF-8') : substr($collapsed, 0, 64);
                $feats[] = 'f:' . $head;
            }
        }
        if ($feats === []) {
            return str_repeat('0', 16);
        }

        $weights = array_fill(0, 64, 0);
        foreach ($feats as $token) {
            $raw8  = substr(hash('sha256', $token, true), 0, 8);
            $parts = unpack('Nhi/Nlo', $raw8);
            if (!is_array($parts)) {
                continue;
            }
            $lo = (int) $parts['lo'];
            $hi = (int) $parts['hi'];
            for ($b = 0; $b < 32; $b++) {
                $weights[$b]      += (($lo >> $b) & 1) === 1 ? 1 : -1;
                $weights[32 + $b] += (($hi >> $b) & 1) === 1 ? 1 : -1;
            }
        }

        $outLo = 0;
        $outHi = 0;
        for ($b = 0; $b < 32; $b++) {
            if ($weights[$b] > 0) {
                $outLo |= (1 << $b);
            }
            if ($weights[32 + $b] > 0) {
                $outHi |= (1 << $b);
            }
        }

        return sprintf('%08x%08x', $outHi, $outLo);
    }

    /**
     * Build L0 (zero raw text/PII) or L1 outbound payload for POST /v1/antispam/check.
     *
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    public static function buildCheckPayload(array $ctx, string $privacyMode = Options::PRIVACY_L0): array
    {
        $mode     = Options::normalizePrivacyMode($privacyMode);
        $rawText  = (string) ($ctx['text'] ?? '');
        $rawUrl   = (string) ($ctx['author_url'] ?? '');
        $normText = self::normalizeText($rawText);
        $domains  = self::extractUrlDomains($rawUrl, $rawText);
        $approved = max(0, (int) ($ctx['author_approved_count'] ?? 0));
        $elapsed  = isset($ctx['submit_elapsed_ms']) && is_numeric($ctx['submit_elapsed_ms'])
            ? max(0, (int) $ctx['submit_elapsed_ms'])
            : null;

        $capVerified  = isset($ctx['captcha_verified']) && is_bool($ctx['captcha_verified']) ? $ctx['captcha_verified'] : null;
        $capPowMs     = isset($ctx['captcha_pow_ms']) && is_numeric($ctx['captcha_pow_ms']) ? max(0, (int) $ctx['captcha_pow_ms']) : null;
        $capProvider  = Verifier::sanitizeAction((string) ($ctx['captcha_provider'] ?? ''));
        $capAgentPass = !empty($ctx['captcha_agent_pass']);

        $payload = [
            'privacy_mode'          => $mode,
            'site_id'               => self::resolveSiteId((string) ($ctx['site_id'] ?? '')),
            'comment_type'          => Verifier::sanitizeAction((string) ($ctx['comment_type'] ?? 'comment')) ?: 'comment',
            'ip_prefix_24_hmac'     => self::hashIpPrefix((string) ($ctx['user_ip'] ?? '')),
            'email_sha256'          => self::hashEmail((string) ($ctx['author_email'] ?? '')),
            'author_url'            => $mode === Options::PRIVACY_L0 ? self::sanitizeOriginUrl($rawUrl) : self::sanitizeCleanUrl($rawUrl),
            'url_domains'           => $domains,
            'simhash64'             => self::computeSimhash64($normText),
            'exact_text_hash'       => $normText !== '' ? hash('sha256', $normText) : '',
            'numeric_features'      => self::buildNumericFeatures($rawText, $domains, $rawUrl, $elapsed, $approved, $capVerified),
            'author_approved_count' => $approved,
            'submit_elapsed_ms'     => $elapsed,
            'captcha_verified'      => $capVerified,
            'captcha_pow_ms'        => $capPowMs,
            'captcha_provider'      => $capProvider,
            'captcha'               => [
                'captcha_verified'   => $capVerified,
                'captcha_pow_ms'     => $capPowMs,
                'captcha_provider'   => $capProvider,
                'captcha_agent_pass' => $capAgentPass,
            ],
        ];

        if ($mode === Options::PRIVACY_L1) {
            $payload['text']          = substr($rawText, 0, 65536);
            $payload['author']        = self::truncateCleanText((string) ($ctx['author'] ?? ''), 256);
            $payload['permalink']     = self::sanitizeCleanUrl((string) ($ctx['permalink'] ?? ''));
            $payload['context_title'] = self::truncateCleanText((string) ($ctx['context_title'] ?? ''), 256);
        }

        return $payload;
    }

    /**
     * Build L0 or L1 outbound payload for POST /v1/antispam/feedback.
     *
     * @param array<string, mixed> $ctx
     * @return array<string, mixed>
     */
    public static function buildFeedbackPayload(string $label, array $ctx, string $privacyMode = Options::PRIVACY_L0): array
    {
        $normLabel = strtolower(trim($label)) === AntiSpamClient::LABEL_HAM ? AntiSpamClient::LABEL_HAM : AntiSpamClient::LABEL_SPAM;
        $mode      = Options::normalizePrivacyMode($privacyMode);
        $rawText   = (string) ($ctx['text'] ?? '');
        $rawUrl    = (string) ($ctx['author_url'] ?? '');
        $normText  = self::normalizeText($rawText);

        $payload = [
            'label'             => $normLabel,
            'privacy_mode'      => $mode,
            'source'            => 'wordpress_admin',
            'site_id'           => self::resolveSiteId((string) ($ctx['site_id'] ?? '')),
            'ip_prefix_24_hmac' => self::hashIpPrefix((string) ($ctx['user_ip'] ?? '')),
            'email_sha256'      => self::hashEmail((string) ($ctx['author_email'] ?? '')),
            'author_url'        => $mode === Options::PRIVACY_L0 ? self::sanitizeOriginUrl($rawUrl) : self::sanitizeCleanUrl($rawUrl),
            'url_domains'       => self::extractUrlDomains($rawUrl, $rawText),
            'simhash64'         => self::computeSimhash64($normText),
            'exact_text_hash'   => $normText !== '' ? hash('sha256', $normText) : '',
        ];

        $reqId = Verifier::sanitizeAction((string) ($ctx['request_id'] ?? ''));
        if ($reqId !== '') {
            $payload['request_id'] = $reqId;
        }
        if ($mode === Options::PRIVACY_L1) {
            $payload['text'] = substr($rawText, 0, 65536);
        }

        return $payload;
    }

    /**
     * @return array<int, string>
     */
    public static function extractUrlDomains(string $authorUrl, string $text): array
    {
        $urls = $authorUrl !== '' ? [$authorUrl] : [];
        if (preg_match_all('#https?://[^\s<>"\'()]+#i', $text, $matches) && !empty($matches[0])) {
            foreach ($matches[0] as $u) {
                $urls[] = $u;
            }
        }
        $domains = [];
        foreach ($urls as $u) {
            $host = strtolower(rtrim((string) parse_url($u, PHP_URL_HOST), '.'));
            if ($host !== '' && filter_var($host, FILTER_VALIDATE_IP) === false && !in_array($host, $domains, true)) {
                $domains[] = $host;
                if (count($domains) >= 8) {
                    break;
                }
            }
        }
        return $domains;
    }

    public static function truncateCleanText(string $value, int $maxChars): string
    {
        $clean = preg_replace('/[\x00-\x1F\x7F]+/', ' ', trim(strip_tags($value))) ?? '';
        return function_exists('mb_substr') ? mb_substr($clean, 0, $maxChars, 'UTF-8') : substr($clean, 0, $maxChars);
    }

    private static function defaultHmacKey(): string
    {
        $salt = function_exists('wp_salt') ? wp_salt('nonce') : (defined('NONCE_SALT') ? (string) NONCE_SALT : __FILE__);
        return 'wordyeah_antispam_ip|' . $salt;
    }

    private static function resolveSiteId(string $explicit): string
    {
        if (trim($explicit) !== '') {
            return strtolower(trim($explicit));
        }
        $home = function_exists('home_url') ? (string) home_url() : '';
        $host = $home !== '' ? parse_url($home, PHP_URL_HOST) : null;
        return is_string($host) && $host !== '' ? strtolower($host) : 'wordpress';
    }

    private static function normalizeText(string $raw): string
    {
        $stripped = html_entity_decode(strip_tags($raw), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $cleaned  = preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}\x{FEFF}\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', $stripped) ?? $stripped;
        return trim(preg_replace('/\s+/u', ' ', $cleaned) ?? $cleaned);
    }

    private static function sanitizeOriginUrl(string $raw): string
    {
        $url = trim($raw);
        if ($url === '' || preg_match('#^https?://#i', $url) !== 1) {
            return '';
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host   = strtolower((string) parse_url($url, PHP_URL_HOST));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '' || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return '';
        }
        return $scheme . '://' . $host;
    }

    private static function sanitizeCleanUrl(string $raw): string
    {
        $url = preg_replace('#^(https?://)[^/@]+@#i', '$1', trim($raw)) ?? '';
        if ($url === '' || preg_match('#^https?://#i', $url) !== 1) {
            return '';
        }
        $clean = function_exists('esc_url_raw') ? esc_url_raw($url) : filter_var($url, FILTER_SANITIZE_URL);
        return (is_string($clean) && preg_match('#^https?://#i', $clean) === 1) ? substr($clean, 0, 1024) : '';
    }

    /**
     * @param array<int, string> $domains
     * @return array<string, int|float|null>
     */
    private static function buildNumericFeatures(string $text, array $domains, string $authorUrl, ?int $elapsedMs, int $approved, ?bool $capOk): array
    {
        $plain   = trim(strip_tags($text));
        $charLen = function_exists('mb_strlen') ? mb_strlen($plain, 'UTF-8') : strlen($plain);
        $digits  = preg_match_all('/\d/', $plain, $m1) ? count($m1[0]) : 0;
        $cjk     = preg_match_all('/[\x{4e00}-\x{9fff}]/u', $plain, $m2) ? count($m2[0]) : 0;
        $denom   = max(1, $charLen);

        return [
            'char_len'              => $charLen,
            'url_count'             => count($domains),
            'has_author_url'        => trim($authorUrl) !== '' ? 1 : 0,
            'digit_ratio'           => round($digits / $denom, 4),
            'cjk_ratio'             => round($cjk / $denom, 4),
            'submit_elapsed_ms'     => $elapsedMs,
            'submit_fast_flag'      => ($elapsedMs !== null && $elapsedMs < 1500) ? 1 : 0,
            'author_approved_count' => $approved,
            'captcha_verified_flag' => $capOk === true ? 1 : 0,
        ];
    }
}
