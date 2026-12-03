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
        echo $this->renderer->render('wp-login');
    }

    public function renderRegisterWidget(): void
    {
        echo $this->renderer->render('wp-register');
    }

    public function renderLostPasswordWidget(): void
    {
        echo $this->renderer->render('wp-lostpassword');
    }

    /**
     * Validate captcha on WordPress login form POST.
     *
     * @param mixed  $user
     * @param string $username
     * @param string $password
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

        $l1 = $this->l1Guard->evaluate($post);
        if (!$l1['passed']) {
            return new \WP_Error('wordyeah_l1_blocked', '人机校验未通过，请刷新页面后重试。');
        }

        $failOpen = !empty($this->options->get('fail_open_login', true));
        $ip       = $remoteIp !== null ? $remoteIp : Verifier::clientIp();
        $outcome  = $this->verifier->verifyRequest($post, $ip, $failOpen);

        if (!$outcome['allowed']) {
            return new \WP_Error('wordyeah_captcha_failed', '请先完成人机验证后再登录。');
        }

        return $user;
    }

    /**
     * Validate captcha on WordPress registration (fail-closed).
     *
     * @param \WP_Error $errors
     * @return \WP_Error
     */
    public function verifyRegistration($errors, string $sanitizedLogin = '', string $userEmail = '', ?array $postData = null, ?string $remoteIp = null)
    {
        $post = $postData !== null ? $postData : $_POST;

        $l1 = $this->l1Guard->evaluate($post);
        if (!$l1['passed']) {
            $errors->add('wordyeah_l1_blocked', '<strong>错误：</strong>人机校验未通过，请刷新页面后重试。');
            return $errors;
        }

        $ip      = $remoteIp !== null ? $remoteIp : Verifier::clientIp();
        $outcome = $this->verifier->verifyRequest($post, $ip, false);

        if (!$outcome['allowed']) {
            $errors->add('wordyeah_captcha_failed', '<strong>错误：</strong>请完成人机验证后再提交注册。');
        }

        return $errors;
    }

    /**
     * Validate captcha on WordPress lost password form (fail-closed).
     *
     * @param \WP_Error $errors
     */
    public function verifyLostPassword($errors, ?array $postData = null, ?string $remoteIp = null): void
    {
        if (!($errors instanceof \WP_Error)) {
            return;
        }

        $post = $postData !== null ? $postData : $_POST;

        $l1 = $this->l1Guard->evaluate($post);
        if (!$l1['passed']) {
            $errors->add('wordyeah_l1_blocked', '<strong>错误：</strong>人机校验未通过，请刷新页面后重试。');
            return;
        }

        $ip      = $remoteIp !== null ? $remoteIp : Verifier::clientIp();
        $outcome = $this->verifier->verifyRequest($post, $ip, false);

        if (!$outcome['allowed']) {
            $errors->add('wordyeah_captcha_failed', '<strong>错误：</strong>请完成人机验证后再重置密码。');
        }
    }
}
