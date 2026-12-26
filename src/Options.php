<?php

declare(strict_types=1);

namespace WordYeah\Captcha;

/**
 * Typed plugin options, sanitization, wp-config overrides, active-mode readiness,
 * coexistence discovery, and stats delegation.
 */
final class Options
{
    public const OPTION_KEY       = 'wordyeah_captcha_settings';
    public const STATS_OPTION_KEY = Stats::OPTION_KEY;

    public const MODE_WORDYEAH  = 'wordyeah';
    public const MODE_DUAL      = 'dual';
    public const MODE_TURNSTILE = 'turnstile';

    public const PRIVACY_L0   = 'L0';
    public const PRIVACY_L1   = 'L1';
    public const REVIEW_HOLD  = 'hold';
    public const REVIEW_ALLOW = 'allow';

    public const PRIMARY_ORIGIN  = 'https://captcha.wenpai.net';
    public const FALLBACK_ORIGIN = 'https://captcha.wuyan.org';

    public const DEFAULT_WIDGET_URL        = 'https://captcha.wenpai.net/v1/public/widget.js';
    public const DEFAULT_ISSUE_URL         = 'https://captcha.wenpai.net/v1/public/challenge/issue';
    public const DEFAULT_FALLBACK_ENDPOINT = 'https://captcha.wuyan.org/v1/public/challenge/issue';
    public const DEFAULT_VERIFY_URL        = 'https://captcha.wenpai.net/v1/siteverify';

    /** @var array<string, string> */
    public const CONSTANT_MAP = [
        'mode'                  => 'WORDYEAH_CAPTCHA_MODE',
        'wordyeah_sitekey'      => 'WORDYEAH_CAPTCHA_SITEKEY',
        'wordyeah_secret'       => 'WORDYEAH_CAPTCHA_SECRET',
        'wordyeah_widget_url'   => 'WORDYEAH_CAPTCHA_WIDGET_URL',
        'wordyeah_issue_url'    => 'WORDYEAH_CAPTCHA_ISSUE_URL',
        'fallback_endpoint'     => 'WORDYEAH_CAPTCHA_FALLBACK_ENDPOINT',
        'wordyeah_verify_url'   => 'WORDYEAH_CAPTCHA_VERIFY_URL',
        'turnstile_sitekey'     => 'WORDYEAH_TURNSTILE_SITEKEY',
        'turnstile_secret'      => 'WORDYEAH_TURNSTILE_SECRET',
        'antispam_enabled'      => 'WORDYEAH_ANTISPAM_ENABLED',
        'antispam_endpoint'     => 'WORDYEAH_ANTISPAM_ENDPOINT',
        'antispam_api_key'      => 'WORDYEAH_ANTISPAM_API_KEY',
        'antispam_privacy_mode' => 'WORDYEAH_ANTISPAM_PRIVACY_MODE',
    ];

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'mode'                      => self::MODE_WORDYEAH,
            'wordyeah_sitekey'          => '',
            'wordyeah_secret'           => '',
            'wordyeah_widget_url'       => self::DEFAULT_WIDGET_URL,
            'wordyeah_issue_url'        => self::DEFAULT_ISSUE_URL,
            'fallback_endpoint'         => '',
            'wordyeah_verify_url'       => self::DEFAULT_VERIFY_URL,
            'turnstile_sitekey'         => '',
            'turnstile_secret'          => '',
            'dual_timeout_ms'           => 3500,
            'fail_open_login'           => true,
            'enable_login'              => true,
            'enable_register'           => true,
            'enable_lostpassword'       => true,
            'enable_comments'           => true,
            'comments_skip_admins'      => true,
            'comments_degrade_hold'     => true,
            'enable_woocommerce'        => true,
            'enable_cf7'                => true,
            'enable_wpforms'            => true,
            'enable_l1_honeypot'        => true,
            'enable_l1_timing'          => true,
            'l1_min_submit_ms'          => 800,
            'brand_label'               => '无言验证',
            'accent_color'              => '',
            'border_radius'             => '',
            'local_fallback_js'         => true,
            'antispam_enabled'          => false,
            'antispam_endpoint'         => '',
            'antispam_api_key'          => '',
            'antispam_privacy_mode'     => self::PRIVACY_L0,
            'antispam_action_on_review' => self::REVIEW_HOLD,
            'keep_data_on_uninstall'    => false,
        ];
    }

    public static function normalizePrivacyMode(string $raw): string
    {
        return strtoupper(trim($raw)) === self::PRIVACY_L1 ? self::PRIVACY_L1 : self::PRIVACY_L0;
    }

    public static function normalizeReviewAction(string $raw): string
    {
        return strtolower(trim($raw)) === self::REVIEW_ALLOW ? self::REVIEW_ALLOW : self::REVIEW_HOLD;
    }

    public static function normalizeMode(string $raw): string
    {
        $mode = strtolower(trim($raw));
        if (in_array($mode, [self::MODE_WORDYEAH, self::MODE_DUAL, self::MODE_TURNSTILE], true)) {
            return $mode;
        }

        return self::MODE_WORDYEAH;
    }

    /**
     * Return true when the emergency wp-config.php escape hatch constant is enabled.
     */
    public static function isBypassed(): bool
    {
        return defined('WORDYEAH_CAPTCHA_BYPASS') && self::toBool(constant('WORDYEAH_CAPTCHA_BYPASS'));
    }

    /**
     * Return the wp-config.php constant name currently overriding the given option key, or null.
     */
    public static function getOverridingConstant(string $key): ?string
    {
        if (!isset(self::CONSTANT_MAP[$key])) {
            return null;
        }

        $constName = self::CONSTANT_MAP[$key];
        if (!defined($constName)) {
            return null;
        }

        if ($key === 'antispam_enabled') {
            return $constName;
        }

        return trim((string) constant($constName)) !== '' ? $constName : null;
    }

    /**
     * Read merged settings with wp-config constant overrides applied.
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        $saved = function_exists('get_option') ? get_option(self::OPTION_KEY, []) : [];
        if (!is_array($saved)) {
            $saved = [];
        }

        $merged = array_merge(self::defaults(), $saved);

        foreach (self::CONSTANT_MAP as $key => $constName) {
            if (!defined($constName)) {
                continue;
            }
            if ($key === 'antispam_enabled') {
                $merged[$key] = self::toBool(constant($constName));
                continue;
            }
            $val = trim((string) constant($constName));
            if ($val !== '') {
                $merged[$key] = $key === 'mode' ? self::normalizeMode($val) : $val;
            }
        }

        $merged['mode']                      = self::normalizeMode((string) $merged['mode']);
        $merged['antispam_privacy_mode']     = self::normalizePrivacyMode((string) $merged['antispam_privacy_mode']);
        $merged['antispam_action_on_review'] = self::normalizeReviewAction((string) $merged['antispam_action_on_review']);

        return $merged;
    }

    /**
     * Return true when WordYeah engine has both sitekey, secret, and verify URL configured.
     *
     * @param array<string, mixed>|null $settings
     */
    public function isWordYeahConfigured(?array $settings = null): bool
    {
        $s = $settings !== null ? $settings : $this->all();
        return trim((string) ($s['wordyeah_sitekey'] ?? '')) !== ''
            && trim((string) ($s['wordyeah_secret'] ?? '')) !== ''
            && trim((string) ($s['wordyeah_verify_url'] ?? '')) !== '';
    }

    /**
     * Return true when Cloudflare Turnstile has both sitekey and secret configured.
     *
     * @param array<string, mixed>|null $settings
     */
    public function isTurnstileConfigured(?array $settings = null): bool
    {
        $s = $settings !== null ? $settings : $this->all();
        return trim((string) ($s['turnstile_sitekey'] ?? '')) !== ''
            && trim((string) ($s['turnstile_secret'] ?? '')) !== '';
    }

    /**
     * Return true when the currently active captcha engine is fully configured and safe to enforce.
     *
     * @param array<string, mixed>|null $settings
     */
    public function isConfigured(?array $settings = null): bool
    {
        $s    = $settings !== null ? $settings : $this->all();
        $mode = self::normalizeMode((string) ($s['mode'] ?? self::MODE_WORDYEAH));

        if ($mode === self::MODE_WORDYEAH) {
            return $this->isWordYeahConfigured($s);
        }
        if ($mode === self::MODE_TURNSTILE) {
            return $this->isTurnstileConfigured($s);
        }

        return $this->isWordYeahConfigured($s) || $this->isTurnstileConfigured($s);
    }

    /**
     * Return form slugs currently actively enforced by this plugin (used for mutual coexistence).
     *
     * @param array<string, mixed>|null $settings
     * @return array<int, string>
     */
    public function getActiveForms(?array $settings = null): array
    {
        $s = $settings !== null ? $settings : $this->all();
        if (!$this->isConfigured($s)) {
            return [];
        }

        $bypassed = self::isBypassed();
        $forms    = [];

        if (!$bypassed) {
            if (!empty($s['enable_login'])) {
                $forms[] = 'login';
            }
            if (!empty($s['enable_register'])) {
                $forms[] = 'register';
            }
            if (!empty($s['enable_lostpassword'])) {
                $forms[] = 'lostpassword';
            }
        }

        if (!empty($s['enable_comments'])) {
            $forms[] = 'comment';
        }

        if (!empty($s['enable_woocommerce']) && class_exists('WooCommerce')) {
            if (!$bypassed) {
                $forms[] = 'woocommerce_login';
                $forms[] = 'woocommerce_register';
                if (!empty($s['enable_lostpassword'])) {
                    $forms[] = 'woocommerce_lostpassword';
                }
            }
            $forms[] = 'woocommerce_checkout';
        }

        if (!empty($s['enable_cf7']) && (defined('WPCF7_VERSION') || class_exists('WPCF7_ContactForm'))) {
            $forms[] = 'cf7';
        }

        if (!empty($s['enable_wpforms']) && (function_exists('wpforms') || defined('WPFORMS_VERSION'))) {
            $forms[] = 'wpforms';
        }

        return $forms;
    }

    /**
     * Resolve effective fallback challenge issue endpoint for dual-node failover.
     */
    public static function resolveFallbackEndpoint(string $issueUrl, string $customFallback = ''): string
    {
        $custom = trim($customFallback);
        if ($custom !== '') {
            return $custom;
        }

        $primary = trim($issueUrl);
        if (strpos($primary, self::PRIMARY_ORIGIN) === 0) {
            return self::FALLBACK_ORIGIN . '/v1/public/challenge/issue';
        }
        if (strpos($primary, self::FALLBACK_ORIGIN) === 0) {
            return self::PRIMARY_ORIGIN . '/v1/public/challenge/issue';
        }

        return '';
    }

    /**
     * @param mixed $default
     * @return mixed
     */
    public function get(string $key, $default = null)
    {
        $all = $this->all();
        return array_key_exists($key, $all) ? $all[$key] : $default;
    }

    /**
     * Sanitize incoming settings array before persisting to wp_options.
     *
     * @param mixed                     $input
     * @param array<string, mixed>|null $existing
     * @return array<string, mixed>
     */
    public function sanitize($input, ?array $existing = null): array
    {
        if (!is_array($input)) {
            $input = [];
        }

        if ($existing === null) {
            $saved    = function_exists('get_option') ? get_option(self::OPTION_KEY, []) : [];
            $existing = is_array($saved) ? array_merge(self::defaults(), $saved) : self::defaults();
        } else {
            $existing = array_merge(self::defaults(), $existing);
        }

        $clean = $existing;

        if (array_key_exists('mode', $input)) {
            $clean['mode'] = self::normalizeMode((string) $input['mode']);
        }

        foreach (['wordyeah_sitekey', 'turnstile_sitekey'] as $key) {
            if (array_key_exists($key, $input)) {
                $clean[$key] = self::cleanText((string) $input[$key]);
            }
        }

        $secretKeys = [
            'wordyeah_secret'  => 'clear_wordyeah_secret',
            'turnstile_secret' => 'clear_turnstile_secret',
            'antispam_api_key' => 'clear_antispam_api_key',
        ];
        foreach ($secretKeys as $key => $clearFlag) {
            if (!empty($input[$clearFlag])) {
                $clean[$key] = '';
            } elseif (array_key_exists($key, $input)) {
                $candidate = trim((string) $input[$key]);
                if ($candidate !== '' && strpos($candidate, '••••') === false) {
                    $clean[$key] = self::cleanText($candidate);
                }
            }
        }

        if (array_key_exists('wordyeah_widget_url', $input)) {
            $url = self::cleanEndpoint((string) $input['wordyeah_widget_url'], true);
            $clean['wordyeah_widget_url'] = $url !== '' ? $url : self::DEFAULT_WIDGET_URL;
        }

        if (array_key_exists('wordyeah_issue_url', $input)) {
            $url = self::cleanEndpoint((string) $input['wordyeah_issue_url'], true);
            $clean['wordyeah_issue_url'] = $url !== '' ? $url : self::DEFAULT_ISSUE_URL;
        }

        if (array_key_exists('fallback_endpoint', $input)) {
            $clean['fallback_endpoint'] = self::cleanEndpoint((string) $input['fallback_endpoint'], true);
        }

        if (array_key_exists('wordyeah_verify_url', $input)) {
            $url = self::cleanEndpoint((string) $input['wordyeah_verify_url'], false);
            $clean['wordyeah_verify_url'] = $url !== '' ? $url : self::DEFAULT_VERIFY_URL;
        }

        if (array_key_exists('antispam_endpoint', $input)) {
            $clean['antispam_endpoint'] = rtrim(self::cleanEndpoint((string) $input['antispam_endpoint'], false), '/');
        }

        if (array_key_exists('antispam_privacy_mode', $input)) {
            $clean['antispam_privacy_mode'] = self::normalizePrivacyMode((string) $input['antispam_privacy_mode']);
        }

        if (array_key_exists('antispam_action_on_review', $input)) {
            $clean['antispam_action_on_review'] = self::normalizeReviewAction((string) $input['antispam_action_on_review']);
        }

        if (array_key_exists('dual_timeout_ms', $input)) {
            $clean['dual_timeout_ms'] = max(1000, min(15000, (int) $input['dual_timeout_ms']));
        }

        if (array_key_exists('l1_min_submit_ms', $input)) {
            $clean['l1_min_submit_ms'] = max(200, min(10000, (int) $input['l1_min_submit_ms']));
        }

        $boolKeys = [
            'fail_open_login', 'enable_login', 'enable_register', 'enable_lostpassword',
            'enable_comments', 'comments_skip_admins', 'comments_degrade_hold',
            'enable_woocommerce', 'enable_cf7', 'enable_wpforms',
            'enable_l1_honeypot', 'enable_l1_timing', 'local_fallback_js',
            'antispam_enabled', 'keep_data_on_uninstall',
        ];
        foreach ($boolKeys as $key) {
            if (array_key_exists($key, $input)) {
                $clean[$key] = self::toBool($input[$key]);
            }
        }

        if (array_key_exists('brand_label', $input)) {
            $label = self::cleanText((string) $input['brand_label']);
            $clean['brand_label'] = function_exists('mb_substr') ? mb_substr($label, 0, 48) : substr($label, 0, 48);
        }

        if (array_key_exists('accent_color', $input)) {
            $color = trim((string) $input['accent_color']);
            $clean['accent_color'] = preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $color) === 1 ? strtolower($color) : '';
        }

        if (array_key_exists('border_radius', $input)) {
            $rawRadius = trim((string) $input['border_radius']);
            $clean['border_radius'] = ($rawRadius !== '' && is_numeric($rawRadius))
                ? (string) max(0, min(32, (int) $rawRadius))
                : '';
        }

        return $clean;
    }

    public function recordStat(string $metric, ?string $dateYmd = null): void
    {
        Stats::record($metric, $dateYmd);
    }

    /**
     * @return array{days: array<int, array<string, mixed>>, totals: array<string, int>, has_data: bool}
     */
    public function getStats7d(?string $todayYmd = null): array
    {
        return Stats::get7d($todayYmd);
    }

    public function resetStats(): void
    {
        Stats::reset();
    }

    private static function cleanText(string $value): string
    {
        $trimmed = trim(strip_tags($value));
        return preg_replace('/[\x00-\x1F\x7F]+/', '', $trimmed) ?? $trimmed;
    }

    private static function cleanEndpoint(string $value, bool $allowRelative): string
    {
        $url = trim($value);
        if ($url === '') {
            return '';
        }

        if ($allowRelative && strpos($url, '/') === 0 && strpos($url, '//') !== 0) {
            return preg_replace('/[\s<>"\'`]+/', '', $url) ?? '';
        }

        if (preg_match('#^https?://#i', $url) !== 1) {
            return '';
        }

        $sanitized = function_exists('esc_url_raw') ? esc_url_raw($url) : filter_var($url, FILTER_SANITIZE_URL);
        return (is_string($sanitized) && preg_match('#^https?://#i', $sanitized) === 1) ? $sanitized : '';
    }

    /**
     * @param mixed $value
     */
    private static function toBool($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (int) $value === 1;
        }
        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }
}
