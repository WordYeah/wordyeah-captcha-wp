<?php

declare(strict_types=1);

namespace WordYeah\Captcha\Integrations;

use WordYeah\Captcha\L1Guard;
use WordYeah\Captcha\Options;
use WordYeah\Captcha\Verifier;
use WordYeah\Captcha\WidgetRenderer;

/**
 * Contact Form 7 integration ([wordyeah_captcha] form tag + auto-injection + validation).
 * Silently no-ops when Contact Form 7 is inactive.
 */
final class ContactForm7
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
        if (empty($this->options->get('enable_cf7', true))) {
            return;
        }

        if (!defined('WPCF7_VERSION') && !class_exists('WPCF7_ContactForm')) {
            return;
        }

        add_action('wpcf7_init', [$this, 'registerFormTag']);
        add_filter('wpcf7_form_elements', [$this, 'injectIntoForm'], 20, 1);
        add_filter('wpcf7_validate', [$this, 'validateSubmission'], 20, 2);
    }

    public function registerFormTag(): void
    {
        if (function_exists('wpcf7_add_form_tag')) {
            wpcf7_add_form_tag('wordyeah_captcha', [$this, 'renderFormTag']);
        }
    }

    /**
     * Render explicit [wordyeah_captcha] shortcode tag inside CF7 templates.
     *
     * @param mixed $tag
     */
    public function renderFormTag($tag = null): string
    {
        return $this->renderer->render('cf7');
    }

    /**
     * Auto-inject widget before submit button if [wordyeah_captcha] was not manually placed.
     */
    public function injectIntoForm(string $elements): string
    {
        if (strpos($elements, 'wy-captcha-root') !== false) {
            return $elements;
        }

        $widget = $this->renderer->render('cf7');
        if (preg_match('/<input[^>]+type=["\']submit["\'][^>]*>/i', $elements) === 1) {
            return (string) preg_replace('/(<input[^>]+type=["\']submit["\'][^>]*>)/i', $widget . '$1', $elements, 1);
        }

        return $elements . $widget;
    }

    /**
     * Validate CF7 submission (fail-closed).
     *
     * @param object                    $result WPCF7_Validation instance
     * @param array<int, mixed>         $tags
     * @param array<string, mixed>|null $postData
     * @return object
     */
    public function validateSubmission($result, array $tags = [], ?array $postData = null, ?string $remoteIp = null)
    {
        $post = $postData !== null ? $postData : $_POST;

        $l1 = $this->l1Guard->evaluate($post);
        if (!$l1['passed']) {
            if (is_object($result) && method_exists($result, 'invalidate')) {
                $result->invalidate('', '人机校验未通过，请刷新页面后重试。');
            }
            return $result;
        }

        $ip      = $remoteIp !== null ? $remoteIp : Verifier::clientIp();
        $outcome = $this->verifier->verifyRequest($post, $ip, false);

        if (!$outcome['allowed']) {
            if (is_object($result) && method_exists($result, 'invalidate')) {
                $result->invalidate('', '请完成人机验证后再提交表单。');
            }
        }

        return $result;
    }
}
