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
        echo $this->renderer->render(self::ACTION_LOGIN, self::ACTION_LOGIN);
    }

    public function renderRegisterWidget(): void
    {
        echo $this->renderer->render(self::ACTION_REGISTER, self::ACTION_REGISTER);
    }

    public function renderLostPasswordWidget(): void
    {
        echo $this->renderer->render(self::ACTION_LOSTPASSWORD, self::ACTION_LOSTPASSWORD);
    }

    /**
     * Validate captcha on WordPress login form POST.
     *
     * @param mixed                     $user
     * @param array<string, mixed>|null $postData
     * @return mixed
     */
    public function verifyLogin($user, string $username = '', string $password = '', ?array $postData = null, ?string $remoteIp = null)
    {
        if (is_wp_error($user)) {
            return $user;
        }

        $post = $postData !== null ? $postData : $_POST;
        if (empty($post) || ($username === '' && $password === '')) {
            return $user;
        }

        // Skip XML-RPC and REST API non-form auth flows.
        if ((defined('XMLRPC_REQUEST') && XMLRPC_REQUEST) || (defined('REST_REQUEST') && REST_REQUEST)) {
            return $user;
        }

        $context = ['action' => self::ACTION_LOGIN];
        $gate    = $this->verifier->evaluateL1Gate($this->l1Guard, $post, $context);
        if (!$gate['passed']) {
            return new \WP_Error('wordyeah_l1_blocked', '人机校验未通过，请刷新页面后重试。');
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
            return new \WP_Error('wordyeah_captcha_failed', '请先完成人机验证后再登录。');
        }

        return $user;
    }

    /**
     * Validate captcha on WordPress registration (fail-closed).
     *
     * @param \WP_Error                 $errors
     * @param array<string, mixed>|null $postData
     * @return \WP_Error
     */
    public function verifyRegistration($errors, string $sanitizedLogin = '', string $userEmail = '', ?array $postData = null, ?string $remoteIp = null)
    {
        $post    = $postData !== null ? $postData : $_POST;
        $context = ['action' => self::ACTION_REGISTER];
        $gate    = $this->verifier->evaluateL1Gate($this->l1Guard, $post, $context);

        if (!$gate['passed']) {
            $errors->add('wordyeah_l1_blocked', '<strong>错误：</strong>人机校验未通过，请刷新页面后重试。');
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
                $errors->add($code, '<strong>错误：</strong>' . $outcome['error']->get_error_message());
            } else {
                $errors->add('wordyeah_captcha_failed', '<strong>错误：</strong>请完成人机验证后再提交注册。');
            }
        }

        return $errors;
    }

    /**
     * Validate captcha on WordPress lost password form (fail-closed).
     *
     * @param \WP_Error                 $errors
     * @param array<string, mixed>|null $postData
     */
    public function verifyLostPassword($errors, ?array $postData = null, ?string $remoteIp = null): void
    {
        if (!($errors instanceof \WP_Error)) {
            return;
        }

        $post    = $postData !== null ? $postData : $_POST;
        $context = ['action' => self::ACTION_LOSTPASSWORD];
        $gate    = $this->verifier->evaluateL1Gate($this->l1Guard, $post, $context);

        if (!$gate['passed']) {
            $errors->add('wordyeah_l1_blocked', '<strong>错误：</strong>人机校验未通过，请刷新页面后重试。');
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
                $errors->add($code, '<strong>错误：</strong>' . $outcome['error']->get_error_message());
            } else {
                $errors->add('wordyeah_captcha_failed', '<strong>错误：</strong>请完成人机验证后再重置密码。');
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
