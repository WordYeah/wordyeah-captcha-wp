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
    public const ACTION_LOGIN    = 'woo_login';
    public const ACTION_REGISTER = 'woo_register';
    public const ACTION_CHECKOUT = 'woo_checkout';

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

        if (!empty($this->options->get('enable_lostpassword', true))) {
            add_action('woocommerce_lostpassword_form', [$this, 'renderLostPasswordWidget']);
        }

        add_action('woocommerce_review_order_before_submit', [$this, 'renderCheckoutWidget']);
        add_action('woocommerce_checkout_process', [$this, 'verifyCheckout']);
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
        echo $this->renderer->render(CoreAuth::ACTION_LOSTPASSWORD, CoreAuth::ACTION_LOSTPASSWORD);
    }

    public function renderCheckoutWidget(): void
    {
        echo $this->renderer->render(self::ACTION_CHECKOUT, self::ACTION_CHECKOUT);
    }

    /**
     * @param mixed                     $validationError
     * @param mixed                     $username
     * @param mixed                     $password
     * @param array<string, mixed>|null $postData
     * @return mixed
     */
    public function verifyLogin($validationError, $username = '', $password = '', ?array $postData = null, ?string $remoteIp = null)
    {
        CoreAuth::consumeLoginVerifiedForRequest();

        if (!($validationError instanceof \WP_Error)) {
            return $validationError;
        }

        $post    = $postData !== null ? $postData : $_POST;
        $context = ['action' => self::ACTION_LOGIN];
        $gate    = $this->verifier->evaluateL1Gate($this->l1Guard, $post, $context);

        if (!$gate['passed']) {
            $validationError->add('wordyeah_wc_l1', '人机校验未通过，请刷新页面后重试。');
            return $validationError;
        }

        $failOpen = $gate['force_live_verify'] ? false : !empty($this->options->get('fail_open_login', true));
        if ($gate['force_live_verify']) {
            $context['bypass_circuit_open'] = true;
        }
        $ip      = $remoteIp !== null ? $remoteIp : Verifier::clientIp();
        $outcome = $this->verifier->verifyRequest($post, $ip, $failOpen, $context);

        if (!$outcome['allowed']) {
            if (isset($outcome['error']) && is_wp_error($outcome['error'])) {
                $validationError->add(self::extractErrorCode($outcome['error'], 'wordyeah_captcha_agent_denied'), $outcome['error']->get_error_message());
            } else {
                $validationError->add('wordyeah_wc_login', '请完成人机验证后再登录。');
            }
        } else {
            CoreAuth::markLoginVerifiedForRequest();
        }

        return $validationError;
    }

    /**
     * @param mixed                     $validationError
     * @param mixed                     $username
     * @param mixed                     $password
     * @param mixed                     $email
     * @param array<string, mixed>|null $postData
     * @return mixed
     */
    public function verifyRegistration($validationError, $username = '', $password = '', $email = '', ?array $postData = null, ?string $remoteIp = null)
    {
        if (!($validationError instanceof \WP_Error)) {
            return $validationError;
        }

        $post    = $postData !== null ? $postData : $_POST;
        $context = ['action' => self::ACTION_REGISTER];
        $gate    = $this->verifier->evaluateL1Gate($this->l1Guard, $post, $context);

        if (!$gate['passed']) {
            $validationError->add('wordyeah_wc_l1', '人机校验未通过，请刷新页面后重试。');
            return $validationError;
        }

        if ($gate['force_live_verify']) {
            $context['bypass_circuit_open'] = true;
        }
        $ip      = $remoteIp !== null ? $remoteIp : Verifier::clientIp();
        $outcome = $this->verifier->verifyRequest($post, $ip, false, $context);

        if (!$outcome['allowed']) {
            if (isset($outcome['error']) && is_wp_error($outcome['error'])) {
                $validationError->add(self::extractErrorCode($outcome['error'], 'wordyeah_captcha_agent_denied'), $outcome['error']->get_error_message());
            } else {
                $validationError->add('wordyeah_wc_register', '请完成人机验证后再注册账户。');
            }
        }

        return $validationError;
    }

    /**
     * Validate WooCommerce checkout submission (fail-closed).
     *
     * @param array<string, mixed>|null $postData
     */
    public function verifyCheckout(?array $postData = null, ?string $remoteIp = null): bool
    {
        $post    = $postData !== null ? $postData : $_POST;
        $context = ['action' => self::ACTION_CHECKOUT];
        $gate    = $this->verifier->evaluateL1Gate($this->l1Guard, $post, $context);

        if (!$gate['passed']) {
            if (function_exists('wc_add_notice')) {
                wc_add_notice('人机校验未通过，请刷新页面后重新下单。', 'error');
            }
            return false;
        }

        if ($gate['force_live_verify']) {
            $context['bypass_circuit_open'] = true;
        }
        $ip      = $remoteIp !== null ? $remoteIp : Verifier::clientIp();
        $outcome = $this->verifier->verifyRequest($post, $ip, false, $context);

        if (!$outcome['allowed']) {
            if (function_exists('wc_add_notice')) {
                $msg = isset($outcome['error']) && is_wp_error($outcome['error'])
                    ? $outcome['error']->get_error_message()
                    : '请完成人机验证后再提交订单。';
                wc_add_notice($msg, 'error');
            }
            return false;
        }

        return true;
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
