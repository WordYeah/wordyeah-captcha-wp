<?php

declare(strict_types=1);

namespace WordYeah\Captcha\Integrations;

use WordYeah\Captcha\L1Guard;
use WordYeah\Captcha\Options;
use WordYeah\Captcha\Verifier;
use WordYeah\Captcha\WidgetRenderer;

/**
 * WooCommerce Login, Registration, and Checkout integration.
 * Silently no-ops when WooCommerce is inactive.
 */
final class WooCommerce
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
        if (empty($this->options->get('enable_woocommerce', true))) {
            return;
        }

        if (!class_exists('WooCommerce')) {
            return;
        }

        add_action('woocommerce_login_form', [$this, 'renderLoginWidget']);
        add_filter('woocommerce_process_login_errors', [$this, 'verifyLogin'], 10, 3);

        add_action('woocommerce_register_form', [$this, 'renderRegisterWidget']);
        add_filter('woocommerce_process_registration_errors', [$this, 'verifyRegistration'], 10, 4);

        add_action('woocommerce_review_order_before_submit', [$this, 'renderCheckoutWidget']);
        add_action('woocommerce_checkout_process', [$this, 'verifyCheckout']);
    }

    public function renderLoginWidget(): void
    {
        echo $this->renderer->render('wc-login');
    }

    public function renderRegisterWidget(): void
    {
        echo $this->renderer->render('wc-register');
    }

    public function renderCheckoutWidget(): void
    {
        echo $this->renderer->render('wc-checkout');
    }

    /**
     * @param \WP_Error $validationError
     * @return \WP_Error
     */
    public function verifyLogin($validationError, string $username = '', string $password = '', ?array $postData = null, ?string $remoteIp = null)
    {
        if (!($validationError instanceof \WP_Error)) {
            return $validationError;
        }

        $post = $postData !== null ? $postData : $_POST;

        $l1 = $this->l1Guard->evaluate($post);
        if (!$l1['passed']) {
            $validationError->add('wordyeah_wc_l1', '人机校验未通过，请刷新页面后重试。');
            return $validationError;
        }

        $failOpen = !empty($this->options->get('fail_open_login', true));
        $ip       = $remoteIp !== null ? $remoteIp : Verifier::clientIp();
        $outcome  = $this->verifier->verifyRequest($post, $ip, $failOpen);

        if (!$outcome['allowed']) {
            $validationError->add('wordyeah_wc_login', '请完成人机验证后再登录。');
        }

        return $validationError;
    }

    /**
     * @param \WP_Error $validationError
     * @return \WP_Error
     */
    public function verifyRegistration($validationError, string $username = '', string $password = '', string $email = '', ?array $postData = null, ?string $remoteIp = null)
    {
        if (!($validationError instanceof \WP_Error)) {
            return $validationError;
        }

        $post = $postData !== null ? $postData : $_POST;

        $l1 = $this->l1Guard->evaluate($post);
        if (!$l1['passed']) {
            $validationError->add('wordyeah_wc_l1', '人机校验未通过，请刷新页面后重试。');
            return $validationError;
        }

        $ip      = $remoteIp !== null ? $remoteIp : Verifier::clientIp();
        $outcome = $this->verifier->verifyRequest($post, $ip, false);

        if (!$outcome['allowed']) {
            $validationError->add('wordyeah_wc_register', '请完成人机验证后再注册账户。');
        }

        return $validationError;
    }

    /**
     * Validate WooCommerce checkout submission (fail-closed).
     */
    public function verifyCheckout(?array $postData = null, ?string $remoteIp = null): bool
    {
        $post = $postData !== null ? $postData : $_POST;

        $l1 = $this->l1Guard->evaluate($post);
        if (!$l1['passed']) {
            if (function_exists('wc_add_notice')) {
                wc_add_notice('人机校验未通过，请刷新页面后重新下单。', 'error');
            }
            return false;
        }

        $ip      = $remoteIp !== null ? $remoteIp : Verifier::clientIp();
        $outcome = $this->verifier->verifyRequest($post, $ip, false);

        if (!$outcome['allowed']) {
            if (function_exists('wc_add_notice')) {
                wc_add_notice('请完成人机验证后再提交订单。', 'error');
            }
            return false;
        }

        return true;
    }
}
