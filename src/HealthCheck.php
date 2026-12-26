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

        if (!empty($settings['antispam_enabled'])) {
            $asCheck  = self::checkAntiSpam($settings);
            $checks[] = $asCheck;
            $allOk    = $allOk && $asCheck['ok'];
        }

        return [
            'ok'     => $allOk,
            'checks' => $checks,
        ];
    }

    /**
     * Map raw WordPress / cURL transport errors into plain Chinese guidance.
     */
    public static function humanizeWpError(\WP_Error $error): string
    {
        $raw = strtolower(trim($error->get_error_message()));

        if (strpos($raw, 'timed out') !== false || strpos($raw, 'timeout') !== false || strpos($raw, 'curl error 28') !== false) {
            return __('连接超时，请检查服务器外网连通性或防火墙策略', 'wordyeah-captcha');
        }
        if (strpos($raw, 'could not resolve host') !== false || strpos($raw, 'curl error 6') !== false || strpos($raw, 'getaddrinfo') !== false) {
            return __('域名解析失败，请核对接口地址与服务器 DNS 配置', 'wordyeah-captcha');
        }
        if (strpos($raw, 'failed to connect') !== false || strpos($raw, 'connection refused') !== false || strpos($raw, 'curl error 7') !== false) {
            return __('无法连接到目标接口，请确认服务已启动且端口可访问', 'wordyeah-captcha');
        }
        if (strpos($raw, 'ssl') !== false || strpos($raw, 'certificate') !== false || strpos($raw, 'curl error 35') !== false || strpos($raw, 'curl error 51') !== false || strpos($raw, 'curl error 60') !== false) {
            return __('HTTPS 证书校验失败，请检查服务器根证书或目标站点证书', 'wordyeah-captcha');
        }

        return __('网络请求失败，请检查服务器出站网络设置', 'wordyeah-captcha');
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{name: string, ok: bool, status: int, message: string}
     */
    private static function checkWordYeahIssue(array $settings): array
    {
        $name     = __('无言挑战签发接口', 'wordyeah-captcha');
        $issueUrl = trim((string) ($settings['wordyeah_issue_url'] ?? ''));
        if ($issueUrl !== '' && strpos($issueUrl, '/') === 0 && function_exists('home_url')) {
            $issueUrl = home_url($issueUrl);
        }

        if ($issueUrl === '') {
            return ['name' => $name, 'ok' => false, 'status' => 0, 'message' => __('未配置挑战签发地址', 'wordyeah-captcha')];
        }

        $sitekey = trim((string) ($settings['wordyeah_sitekey'] ?? ''));
        if ($sitekey === '') {
            return ['name' => $name, 'ok' => false, 'status' => 0, 'message' => __('未配置无言站点公钥', 'wordyeah-captcha')];
        }

        $encoded = function_exists('wp_json_encode') ? wp_json_encode(['sitekey' => $sitekey]) : json_encode(['sitekey' => $sitekey]);
        $res     = wp_remote_post($issueUrl, [
            'timeout' => self::HTTP_TIMEOUT,
            'headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            'body'    => (string) $encoded,
        ]);
        if (is_wp_error($res)) {
            return ['name' => $name, 'ok' => false, 'status' => 0, 'message' => self::humanizeWpError($res)];
        }

        $code = (int) wp_remote_retrieve_response_code($res);
        $ok   = $code >= 200 && $code < 300;

        return [
            'name'    => $name,
            'ok'      => $ok,
            'status'  => $code,
            'message' => $ok
                ? __('挑战签发接口连通正常', 'wordyeah-captcha')
                /* translators: %d: HTTP status code */
                : sprintf(__('接口返回异常状态（HTTP %d）', 'wordyeah-captcha'), $code),
        ];
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{name: string, ok: bool, status: int, message: string}
     */
    private static function checkWordYeahVerify(array $settings): array
    {
        $name      = __('无言服务端校验接口', 'wordyeah-captcha');
        $verifyUrl = trim((string) ($settings['wordyeah_verify_url'] ?? ''));
        $secret    = trim((string) ($settings['wordyeah_secret'] ?? ''));
        if ($verifyUrl === '' || $secret === '') {
            return ['name' => $name, 'ok' => false, 'status' => 0, 'message' => __('未配置校验地址或服务端密钥', 'wordyeah-captcha')];
        }

        $payload = ['secret' => $secret, 'token' => 'healthcheck-probe', 'remoteIp' => '127.0.0.1'];
        $encoded = function_exists('wp_json_encode') ? wp_json_encode($payload) : json_encode($payload);

        $res = wp_remote_post($verifyUrl, [
            'timeout' => self::HTTP_TIMEOUT,
            'headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            'body'    => (string) $encoded,
        ]);
        if (is_wp_error($res)) {
            return ['name' => $name, 'ok' => false, 'status' => 0, 'message' => self::humanizeWpError($res)];
        }

        $code      = (int) wp_remote_retrieve_response_code($res);
        $body      = json_decode((string) wp_remote_retrieve_body($res), true);
        $validJson = is_array($body)
            && (array_key_exists('success', $body) || array_key_exists('ok', $body) || array_key_exists('verified', $body));
        $badSecret = is_array($body) && self::hasInvalidSecretIndicator($body);
        $ok        = $code === 200 && $validJson && !$badSecret;

        return [
            'name'    => $name,
            'ok'      => $ok,
            'status'  => $code,
            'message' => $badSecret
                ? __('无言服务端密钥无效，请核对后重试', 'wordyeah-captcha')
                : ($ok
                    ? __('校验接口响应正常（密钥已验证）', 'wordyeah-captcha')
                    /* translators: %d: HTTP status code */
                    : sprintf(__('接口返回异常状态（HTTP %d）', 'wordyeah-captcha'), $code)),
        ];
    }

    /**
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
        $name     = __('Cloudflare Turnstile 校验接口', 'wordyeah-captcha');
        $tsSecret = trim((string) ($settings['turnstile_secret'] ?? ''));
        if ($tsSecret === '') {
            return ['name' => $name, 'ok' => false, 'status' => 0, 'message' => __('未配置 Turnstile 服务端密钥', 'wordyeah-captcha')];
        }

        $res = wp_remote_post(Verifier::TURNSTILE_VERIFY_URL, [
            'timeout' => self::HTTP_TIMEOUT,
            'body'    => ['secret' => $tsSecret, 'response' => 'healthcheck-probe', 'remoteip' => '127.0.0.1'],
        ]);
        if (is_wp_error($res)) {
            return ['name' => $name, 'ok' => false, 'status' => 0, 'message' => self::humanizeWpError($res)];
        }

        $code      = (int) wp_remote_retrieve_response_code($res);
        $body      = json_decode((string) wp_remote_retrieve_body($res), true);
        $errors    = (is_array($body) && isset($body['error-codes']) && is_array($body['error-codes'])) ? $body['error-codes'] : [];
        $badSecret = in_array('invalid-input-secret', $errors, true);
        $ok        = $code === 200 && is_array($body) && array_key_exists('success', $body) && !$badSecret;

        return [
            'name'    => $name,
            'ok'      => $ok,
            'status'  => $code,
            'message' => $badSecret
                ? __('Turnstile 服务端密钥无效，请核对后重试', 'wordyeah-captcha')
                : ($ok
                    ? __('Turnstile 校验接口连通正常', 'wordyeah-captcha')
                    /* translators: %d: HTTP status code */
                    : sprintf(__('接口返回异常状态（HTTP %d）', 'wordyeah-captcha'), $code)),
        ];
    }

    /**
     * Probe Anti-Spam check endpoint with a zero-PII synthetic L0 payload.
     *
     * @param array<string, mixed> $settings
     * @return array{name: string, ok: bool, status: int, message: string}
     */
    private static function checkAntiSpam(array $settings): array
    {
        $name     = __('无言反垃圾接口', 'wordyeah-captcha');
        $checkUrl = AntiSpamClient::resolveCheckUrl((string) ($settings['antispam_endpoint'] ?? ''));
        if ($checkUrl === '') {
            return ['name' => $name, 'ok' => false, 'status' => 0, 'message' => __('未配置有效的反垃圾服务地址', 'wordyeah-captcha')];
        }

        $payload = AntiSpamPrivacy::buildCheckPayload([
            'text'         => 'healthcheck probe',
            'comment_type' => 'comment',
        ], Options::PRIVACY_L0);
        $encoded = function_exists('wp_json_encode') ? wp_json_encode($payload) : json_encode($payload);

        $headers = [
            'Content-Type' => 'application/json; charset=utf-8',
            'Accept'       => 'application/json',
        ];
        $cleanKey = Verifier::sanitizeHeaderValue((string) ($settings['antispam_api_key'] ?? ''));
        if ($cleanKey !== '') {
            $headers['Authorization'] = 'Bearer ' . $cleanKey;
            $headers['X-API-Key']     = $cleanKey;
        }

        $res = wp_remote_post($checkUrl, [
            'timeout' => self::HTTP_TIMEOUT,
            'headers' => $headers,
            'body'    => (string) $encoded,
        ]);
        if (is_wp_error($res)) {
            return ['name' => $name, 'ok' => false, 'status' => 0, 'message' => self::humanizeWpError($res)];
        }

        $code = (int) wp_remote_retrieve_response_code($res);
        if ($code === 401 || $code === 403) {
            return [
                'name'    => $name,
                'ok'      => false,
                'status'  => $code,
                /* translators: %d: HTTP status code */
                'message' => sprintf(__('反垃圾服务密钥无效或无权限（HTTP %d）', 'wordyeah-captcha'), $code),
            ];
        }

        $body     = json_decode((string) wp_remote_retrieve_body($res), true);
        $decision = is_array($body) ? strtolower(trim((string) ($body['decision'] ?? ''))) : '';
        $ok       = $code === 200 && in_array($decision, [
            AntiSpamClient::DECISION_ALLOW,
            AntiSpamClient::DECISION_REVIEW,
            AntiSpamClient::DECISION_SPAM,
        ], true);

        return [
            'name'    => $name,
            'ok'      => $ok,
            'status'  => $code,
            'message' => $ok
                ? __('反垃圾接口连通正常', 'wordyeah-captcha')
                /* translators: %d: HTTP status code */
                : sprintf(__('反垃圾接口返回异常（HTTP %d）', 'wordyeah-captcha'), $code),
        ];
    }
}
