<?php

declare(strict_types=1);

namespace WordYeah\Captcha;

/**
 * WordYeah /v1/siteverify execution, dual-node failover, verified-agent policy hooks,
 * replay protection, and transient circuit breaker helpers for Verifier.
 */
trait WordYeahVerifyTrait
{
    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function verifyWordYeahDetailed(string $token, string $remoteIp, array $context = []): array
    {
        $this->lastError = null;
        $expectedAction  = self::resolveExpectedAction($context);
        $agentHeaders    = self::extractAgentHeaders($context);
        $bypassCircuit   = !empty($context['bypass_circuit_open']);

        $base = [
            'allowed'          => false,
            'success'          => false,
            'result'           => self::RESULT_UNAVAILABLE,
            'provider'         => Options::MODE_WORDYEAH,
            'captcha_provider' => Options::MODE_WORDYEAH,
            'solve_ms'         => VerifierSupport::extractTokenTookMs($token),
            'degraded'         => false,
            'principal_type'   => '',
            'agent_id'         => '',
            'auth_method'      => '',
            'action'           => $expectedAction,
            'error'            => null,
        ];

        $settings = $this->options->all();
        if (!$this->options->isWordYeahConfigured($settings)) {
            $base['allowed']  = true;
            $base['degraded'] = true;
            $base['result']   = self::RESULT_UNCONFIGURED;
            return $base;
        }

        if (!$bypassCircuit && $this->isCircuitOpen()) {
            $base['allowed']  = true;
            $base['degraded'] = true;
            $base['result']   = self::RESULT_CIRCUIT_OPEN;
            return $base;
        }

        $cleanToken = trim($token);
        if ($cleanToken === '' && empty($agentHeaders['has_agent_auth'])) {
            $base['result'] = self::RESULT_MISSING;
            return $base;
        }

        if ($cleanToken !== '' && $this->isReplayed('wy', $cleanToken)) {
            $base['result'] = self::RESULT_REPLAY;
            return $base;
        }

        $payload = [
            'secret'   => trim((string) ($settings['wordyeah_secret'] ?? '')),
            'token'    => $cleanToken,
            'remoteIp' => $remoteIp,
        ];
        if ($expectedAction !== '') {
            $payload['expected_action'] = $expectedAction;
        }

        $encoded = function_exists('wp_json_encode') ? wp_json_encode($payload) : json_encode($payload);
        if (!is_string($encoded) || $encoded === '') {
            return $base;
        }

        $verifyUrl  = trim((string) ($settings['wordyeah_verify_url'] ?? ''));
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
            return $base;
        }
        if ($statusCode !== 200) {
            return $base;
        }

        $body = json_decode((string) wp_remote_retrieve_body($response), true);
        if (!is_array($body)) {
            $this->recordUpstreamFailure();
            return $base;
        }

        $this->resetUpstreamFailures();
        return $this->applyWordYeahResponseBody($base, $body, $cleanToken, $expectedAction, $remoteIp, $context);
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $body
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function applyWordYeahResponseBody(
        array $base,
        array $body,
        string $cleanToken,
        string $expectedAction,
        string $remoteIp,
        array $context
    ): array {
        $principalType = isset($body['principal_type']) && is_scalar($body['principal_type'])
            ? self::sanitizeHeaderValue((string) $body['principal_type']) : '';
        $bodyAction    = isset($body['action']) && is_scalar($body['action'])
            ? self::sanitizeAction((string) $body['action']) : '';
        $bodyProvider  = isset($body['provider']) && is_scalar($body['provider'])
            ? self::sanitizeAction((string) $body['provider']) : '';

        if ($bodyProvider !== '') {
            $base['captcha_provider'] = $bodyProvider;
        }
        if (isset($body['solve_ms']) && is_numeric($body['solve_ms'])) {
            $base['solve_ms'] = max(0, (int) $body['solve_ms']);
        } elseif (isset($body['pow_ms']) && is_numeric($body['pow_ms'])) {
            $base['solve_ms'] = max(0, (int) $body['pow_ms']);
        }

        $base['principal_type'] = $principalType;
        $base['agent_id']       = isset($body['agent_id']) && is_scalar($body['agent_id'])
            ? self::sanitizeHeaderValue((string) $body['agent_id']) : '';
        $base['auth_method']    = isset($body['auth_method']) && is_scalar($body['auth_method'])
            ? self::sanitizeHeaderValue((string) $body['auth_method']) : '';
        if ($bodyAction !== '') {
            $base['action'] = $bodyAction;
        }

        if (VerifierSupport::isReplayResponse($body)) {
            $base['result'] = self::RESULT_REPLAY;
            return $base;
        }

        $hasFlag = array_key_exists('success', $body) || array_key_exists('ok', $body) || array_key_exists('verified', $body);
        if (!$hasFlag) {
            return $base;
        }

        $passed = ($body['success'] ?? null) === true || ($body['ok'] ?? null) === true || ($body['verified'] ?? null) === true;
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
            return $this->evaluateVerifiedAgentPolicy($base, $expectedAction, $remoteIp, $context);
        }

        return $base;
    }

    /**
     * @param array<string, mixed> $base
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function evaluateVerifiedAgentPolicy(array $base, string $expectedAction, string $remoteIp, array $context): array
    {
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
            $wpErr = class_exists('\\WP_Error')
                ? new \WP_Error('wordyeah_captcha_agent_denied', __('当前站点策略拒绝该 AI Agent 执行此操作。', 'wordyeah-captcha'))
                : null;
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

        return $base;
    }

    /**
     * @param array<string, string> $extraHeaders
     * @return mixed
     */
    private function postVerify(string $url, string $encodedBody, array $extraHeaders = [])
    {
        $headers = ['Content-Type' => 'application/json', 'Accept' => 'application/json'];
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

    /** @param mixed $response */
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
