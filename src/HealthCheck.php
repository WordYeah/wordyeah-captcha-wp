<?php

declare(strict_types=1);

namespace WordYeah\Captcha;

/**
 * Live connectivity checker for the admin diagnostics tab (never exposes secrets).
 */
final class HealthCheck
{
    private const HTTP_TIMEOUT = 3;

    /**
     * @return array{ok: bool, checks: array<int, array{name: string, ok: bool, status: int, message: string}>}
     */
    public static function run(Options $options): array
    {
        $settings = $options->all();
        $mode     = (string) ($settings['mode'] ?? Options::MODE_WORDYEAH);
        $checks   = [];
        $allOk    = true;

        if ($mode === Options::MODE_WORDYEAH || $mode === Options::MODE_DUAL) {
            $issueCheck  = self::checkWordYeahIssue($settings);
            $verifyCheck = self::checkWordYeahVerify($settings);
            $checks[]    = $issueCheck;
            $checks[]    = $verifyCheck;
            $allOk       = $allOk && $issueCheck['ok'] && $verifyCheck['ok'];
        }

        if ($mode === Options::MODE_TURNSTILE || $mode === Options::MODE_DUAL) {
            $tsCheck  = self::checkTurnstile($settings);
            $checks[] = $tsCheck;
            $allOk    = $allOk && $tsCheck['ok'];
        }

        return [
            'ok'     => $allOk,
            'checks' => $checks,
        ];
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{name: string, ok: bool, status: int, message: string}
     */
    private static function checkWordYeahIssue(array $settings): array
    {
        $issueUrl = trim((string) ($settings['wordyeah_issue_url'] ?? ''));
        if ($issueUrl !== '' && strpos($issueUrl, '/') === 0 && function_exists('home_url')) {
            $issueUrl = home_url($issueUrl);
        }

        if ($issueUrl === '') {
            return ['name' => 'WordYeah Issue URL', 'ok' => false, 'status' => 0, 'message' => '未配置 Issue URL'];
        }

        $sitekey = trim((string) ($settings['wordyeah_sitekey'] ?? ''));
        $payload = ['sitekey' => $sitekey];
        $encoded = function_exists('wp_json_encode') ? wp_json_encode($payload) : json_encode($payload);

        $res = wp_remote_post($issueUrl, [
            'timeout' => self::HTTP_TIMEOUT,
            'headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            'body'    => (string) $encoded,
        ]);
        if (is_wp_error($res)) {
            return ['name' => 'WordYeah Issue URL', 'ok' => false, 'status' => 0, 'message' => $res->get_error_message()];
        }

        $code = (int) wp_remote_retrieve_response_code($res);
        $ok   = $code >= 200 && $code < 300;

        return [
            'name'    => 'WordYeah Issue URL',
            'ok'      => $ok,
            'status'  => $code,
            'message' => $ok ? '挑战签发接口可达' : ('HTTP ' . $code),
        ];
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{name: string, ok: bool, status: int, message: string}
     */
    private static function checkWordYeahVerify(array $settings): array
    {
        $verifyUrl = trim((string) ($settings['wordyeah_verify_url'] ?? ''));
        $secret    = trim((string) ($settings['wordyeah_secret'] ?? ''));
        if ($verifyUrl === '' || $secret === '') {
            return ['name' => 'WordYeah Verify URL', 'ok' => false, 'status' => 0, 'message' => '缺少 Verify URL 或 Secret'];
        }

        $payload = ['secret' => $secret, 'token' => 'healthcheck-probe', 'remoteIp' => '127.0.0.1'];
        $encoded = function_exists('wp_json_encode') ? wp_json_encode($payload) : json_encode($payload);

        $res = wp_remote_post($verifyUrl, [
            'timeout' => self::HTTP_TIMEOUT,
            'headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            'body'    => (string) $encoded,
        ]);
        if (is_wp_error($res)) {
            return ['name' => 'WordYeah Verify URL', 'ok' => false, 'status' => 0, 'message' => $res->get_error_message()];
        }

        $code      = (int) wp_remote_retrieve_response_code($res);
        $body      = json_decode((string) wp_remote_retrieve_body($res), true);
        $validJson = is_array($body)
            && (array_key_exists('success', $body) || array_key_exists('ok', $body) || array_key_exists('verified', $body));
        $badSecret = is_array($body) && self::hasInvalidSecretIndicator($body);
        $ok        = $code === 200 && $validJson && !$badSecret;

        return [
            'name'    => 'WordYeah Verify URL',
            'ok'      => $ok,
            'status'  => $code,
            'message' => $badSecret
                ? 'WordYeah Secret 无效'
                : ($ok ? '校验接口响应正常（密钥已验证）' : ('接口响应异常 (HTTP ' . $code . ')')),
        ];
    }

    /**
     * Detect invalid-secret indicators returned on HTTP 200 JSON responses.
     *
     * @param array<string, mixed> $body
     */
    private static function hasInvalidSecretIndicator(array $body): bool
    {
        $invalidSecretCodes = [
            'invalid-input-secret',
            'invalid_secret',
            'missing-input-secret',
            'missing_secret',
        ];

        if (isset($body['error-codes']) && is_array($body['error-codes'])) {
            foreach ($body['error-codes'] as $errCode) {
                if (is_scalar($errCode) && in_array(strtolower(trim((string) $errCode)), $invalidSecretCodes, true)) {
                    return true;
                }
            }
        }

        foreach (['reason', 'error', 'code'] as $field) {
            if (isset($body[$field]) && is_scalar($body[$field])) {
                if (in_array(strtolower(trim((string) $body[$field])), $invalidSecretCodes, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{name: string, ok: bool, status: int, message: string}
     */
    private static function checkTurnstile(array $settings): array
    {
        $tsSecret = trim((string) ($settings['turnstile_secret'] ?? ''));
        if ($tsSecret === '') {
            return ['name' => 'Cloudflare Turnstile', 'ok' => false, 'status' => 0, 'message' => '缺少 Turnstile Secret Key'];
        }

        $res = wp_remote_post(Verifier::TURNSTILE_VERIFY_URL, [
            'timeout' => self::HTTP_TIMEOUT,
            'body'    => ['secret' => $tsSecret, 'response' => 'healthcheck-probe', 'remoteip' => '127.0.0.1'],
        ]);
        if (is_wp_error($res)) {
            return ['name' => 'Cloudflare Turnstile', 'ok' => false, 'status' => 0, 'message' => $res->get_error_message()];
        }

        $code      = (int) wp_remote_retrieve_response_code($res);
        $body      = json_decode((string) wp_remote_retrieve_body($res), true);
        $errors    = (is_array($body) && isset($body['error-codes']) && is_array($body['error-codes'])) ? $body['error-codes'] : [];
        $badSecret = in_array('invalid-input-secret', $errors, true);
        $ok        = $code === 200 && is_array($body) && array_key_exists('success', $body) && !$badSecret;

        return [
            'name'    => 'Cloudflare Turnstile',
            'ok'      => $ok,
            'status'  => $code,
            'message' => $badSecret ? 'Turnstile Secret 无效' : ($ok ? 'Turnstile 校验接口可达' : ('HTTP ' . $code)),
        ];
    }
}
