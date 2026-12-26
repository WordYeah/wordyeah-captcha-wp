<?php

declare(strict_types=1);

namespace WordYeah\Captcha\Integrations;

use WordYeah\Captcha\L1Guard;
use WordYeah\Captcha\Options;
use WordYeah\Captcha\Verifier;
use WordYeah\Captcha\WidgetRenderer;

/**
 * WordPress core authentication integrations: Login, Registration, Lost Password.
 */
final class CoreAuth
{
    public const ACTION_LOGIN        = 'wp_login';
    public const ACTION_REGISTER     = 'wp_register';
    public const ACTION_LOSTPASSWORD = 'wp_lostpassword';

    /** @var Options */
    private $options;

    /** @var Verifier */
    private $verifier;

    /** @var L1Guard */
    private $l1Guard;

    /** @var WidgetRenderer */
    private $renderer;

    /** @var bool */
    private static $loginVerifiedInRequest = false;

    /** @var bool */
    private static $appPasswordAuthenticated = false;

    public function __construct(Options $options, Verifier $verifier, L1Guard $l1Guard, WidgetRenderer $renderer)
    {
        $this->options  = $options;
        $this->verifier = $verifier;
        $this->l1Guard  = $l1Guard;
        $this->renderer = $renderer;
    }

    public function register(): void
    {
        $settings = $this->options->all();

        if (!empty($settings['enable_login'])) {
            add_action('login_form', [$this, 'renderLoginWidget']);
            add_action('application_password_did_authenticate', [$this, 'markApplicationPasswordAuthenticated'], 10, 2);
            add_filter('authenticate', [$this, 'verifyLogin'], 30, 3);
        }

        if (!empty($settings['enable_register'])) {
            add_action('register_form', [$this, 'renderRegisterWidget']);
            add_filter('registration_errors', [$this, 'verifyRegistration'], 10, 3);
        }

        if (!empty($settings['enable_lostpassword'])) {
            add_action('lostpassword_form', [$this, 'renderLostPasswordWidget']);
            add_action('lostpassword_post', [$this, 'verifyLostPassword'], 10, 1);
        }
    }

    public function renderLoginWidget(): void
    {
        if (Options::isBypassed()) {
            return;
        }
        if (!$this->options->isConfigured()) {
            echo $this->renderer->renderAdminUnconfiguredNotice();
            return;
        }

        echo $this->renderer->render(self::ACTION_LOGIN, self::ACTION_LOGIN);
    }

    public function renderRegisterWidget(): void
    {
        if (Options::isBypassed()) {
            return;
        }
        if (!$this->options->isConfigured()) {
            echo $this->renderer->renderAdminUnconfiguredNotice();
            return;
        }

        echo $this->renderer->render(self::ACTION_REGISTER, self::ACTION_REGISTER);
    }

    public function renderLostPasswordWidget(): void
    {
        if (Options::isBypassed()) {
            return;
        }
        if (!$this->options->isConfigured()) {
            echo $this->renderer->renderAdminUnconfiguredNotice();
            return;
        }

        echo $this->renderer->render(self::ACTION_LOSTPASSWORD, self::ACTION_LOSTPASSWORD);
    }

    public static function markLoginVerifiedForRequest(): void
    {
        self::$loginVerifiedInRequest = true;
    }

    public static function consumeLoginVerifiedForRequest(): bool
    {
        if (!self::$loginVerifiedInRequest) {
            return false;
        }

        self::$loginVerifiedInRequest = false;
        return true;
    }

    public static function resetRequestState(): void
    {
        self::$loginVerifiedInRequest   = false;
        self::$appPasswordAuthenticated = false;
    }

    /**
     * Record that WordPress authenticated the current request via an Application Password.
     *
     * @param mixed $user
     * @param mixed $item
     */
    public function markApplicationPasswordAuthenticated($user = null, $item = null): void
    {
        self::$appPasswordAuthenticated = true;
    }

    /**
     * Validate captcha on WordPress login form POST.
     *
     * @param mixed                     $user
     * @param mixed                     $username
     * @param mixed                     $password
     * @param array<string, mixed>|null $postData
     * @return mixed
     */
    public function verifyLogin($user, $username = '', $password = '', ?array $postData = null, ?string $remoteIp = null)
    {
        if (is_wp_error($user)) {
            self::resetRequestState();
            return $user;
        }

        if (Options::isBypassed() || !$this->options->isConfigured()) {
            return $user;
        }

        // Skip WP-CLI, XML-RPC, REST API, and verified Application Password non-interactive auth flows.
        if (
            (defined('WP_CLI') && WP_CLI)
            || (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST)
            || (defined('REST_REQUEST') && REST_REQUEST)
        ) {
            return $user;
        }

        if (self::$appPasswordAuthenticated) {
            self::$appPasswordAuthenticated = false;
            return $user;
        }

        $usernameStr = is_scalar($username) ? (string) $username : '';
        $passwordStr = is_scalar($password) ? (string) $password : '';

        $post = $postData !== null ? $postData : $_POST;
        if (empty($post) || ($usernameStr === '' && $passwordStr === '')) {
            return $user;
        }

        if (self::consumeLoginVerifiedForRequest()) {
            return $user;
        }

        $context = ['action' => self::ACTION_LOGIN];
        $gate    = $this->verifier->evaluateL1Gate($this->l1Guard, $post, $context);
        if (!$gate['passed']) {
            return new \WP_Error('wordyeah_l1_blocked', __('人机校验未通过，请刷新页面后重试。', 'wordyeah-captcha'));
        }

        $failOpen = $gate['force_live_verify'] ? false : !empty($this->options->get('fail_open_login', true));
        if ($gate['force_live_verify']) {
            $context['bypass_circuit_open'] = true;
        }
        $ip      = $remoteIp !== null ? $remoteIp : Verifier::clientIp();
        $outcome = $this->verifier->verifyRequest($post, $ip, $failOpen, $context);

        if (!$outcome['allowed']) {
            if (isset($outcome['error']) && is_wp_error($outcome['error'])) {
                return $outcome['error'];
            }
            return new \WP_Error('wordyeah_captcha_failed', __('请先完成人机验证后再登录。', 'wordyeah-captcha'));
        }

        return $user;
    }

    /**
     * Validate captcha on WordPress registration (fail-closed when configured).
     *
     * @param mixed                     $errors
     * @param mixed                     $sanitizedLogin
     * @param mixed                     $userEmail
     * @param array<string, mixed>|null $postData
     * @return mixed
     */
    public function verifyRegistration($errors, $sanitizedLogin = '', $userEmail = '', ?array $postData = null, ?string $remoteIp = null)
    {
        if (!($errors instanceof \WP_Error)) {
            return $errors;
        }

        if (Options::isBypassed() || !$this->options->isConfigured()) {
            return $errors;
        }

        $post    = $postData !== null ? $postData : $_POST;
        $context = ['action' => self::ACTION_REGISTER];
        $gate    = $this->verifier->evaluateL1Gate($this->l1Guard, $post, $context);

        if (!$gate['passed']) {
            $errors->add('wordyeah_l1_blocked', '<strong>' . __('错误：', 'wordyeah-captcha') . '</strong>' . __('人机校验未通过，请刷新页面后重试。', 'wordyeah-captcha'));
            return $errors;
        }

        if ($gate['force_live_verify']) {
            $context['bypass_circuit_open'] = true;
        }
        $ip      = $remoteIp !== null ? $remoteIp : Verifier::clientIp();
        $outcome = $this->verifier->verifyRequest($post, $ip, false, $context);

        if (!$outcome['allowed']) {
            if (isset($outcome['error']) && is_wp_error($outcome['error'])) {
                $code = self::extractErrorCode($outcome['error'], 'wordyeah_captcha_agent_denied');
                $errors->add($code, '<strong>' . __('错误：', 'wordyeah-captcha') . '</strong>' . $outcome['error']->get_error_message());
            } else {
                $errors->add('wordyeah_captcha_failed', '<strong>' . __('错误：', 'wordyeah-captcha') . '</strong>' . __('请完成人机验证后再提交注册。', 'wordyeah-captcha'));
            }
        }

        return $errors;
    }

    /**
     * Validate captcha on WordPress lost password form (fail-closed when configured).
     *
     * @param mixed $errors
     * @param mixed $postData Accepts explicit test POST array; ignores non-array WP hook args (e.g. WP_User|false).
     */
    public function verifyLostPassword($errors, $postData = null, ?string $remoteIp = null): void
    {
        if (!($errors instanceof \WP_Error)) {
            return;
        }

        if (Options::isBypassed() || !$this->options->isConfigured()) {
            return;
        }

        $post    = is_array($postData) ? $postData : $_POST;
        $context = ['action' => self::ACTION_LOSTPASSWORD];
        $gate    = $this->verifier->evaluateL1Gate($this->l1Guard, $post, $context);

        if (!$gate['passed']) {
            $errors->add('wordyeah_l1_blocked', '<strong>' . __('错误：', 'wordyeah-captcha') . '</strong>' . __('人机校验未通过，请刷新页面后重试。', 'wordyeah-captcha'));
            return;
        }

        if ($gate['force_live_verify']) {
            $context['bypass_circuit_open'] = true;
        }
        $ip      = $remoteIp !== null ? $remoteIp : Verifier::clientIp();
        $outcome = $this->verifier->verifyRequest($post, $ip, false, $context);

        if (!$outcome['allowed']) {
            if (isset($outcome['error']) && is_wp_error($outcome['error'])) {
                $code = self::extractErrorCode($outcome['error'], 'wordyeah_captcha_agent_denied');
                $errors->add($code, '<strong>' . __('错误：', 'wordyeah-captcha') . '</strong>' . $outcome['error']->get_error_message());
            } else {
                $errors->add('wordyeah_captcha_failed', '<strong>' . __('错误：', 'wordyeah-captcha') . '</strong>' . __('请完成人机验证后再重置密码。', 'wordyeah-captcha'));
            }
        }
    }

    /**
     * @param object $error
     */
    private static function extractErrorCode($error, string $fallback): string
    {
        if (method_exists($error, 'get_error_code')) {
            $code = (string) $error->get_error_code();
            if ($code !== '') {
                return $code;
            }
        }
        if (isset($error->errors) && is_array($error->errors)) {
            foreach ($error->errors as $key => $_messages) {
                if (is_string($key) && $key !== '') {
                    return $key;
                }
            }
        }

        return $fallback;
    }
}
