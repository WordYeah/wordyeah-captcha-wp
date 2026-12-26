<?php

declare(strict_types=1);

namespace WordYeah\Captcha\Integrations;

use WordYeah\Captcha\L1Guard;
use WordYeah\Captcha\Options;
use WordYeah\Captcha\Verifier;
use WordYeah\Captcha\WidgetRenderer;

/**
 * Contact Form 7 integration ([wordyeah_captcha] form tag + auto-injection + validation).
 * Silently no-ops when Contact Form 7 is inactive or captcha keys are unconfigured.
 */
final class ContactForm7
{
    public const ACTION_SUBMIT = 'cf7_submit';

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
        if (!$this->options->isConfigured()) {
            return $this->renderer->renderAdminUnconfiguredNotice();
        }

        $fieldName = 'wordyeah_token';
        if (is_object($tag) && isset($tag->name) && is_string($tag->name) && trim($tag->name) !== '') {
            $fieldName = trim($tag->name);
        } elseif (is_array($tag) && isset($tag['name']) && is_string($tag['name']) && trim($tag['name']) !== '') {
            $fieldName = trim($tag['name']);
        }

        return self::wrapControl($this->renderer->render(self::ACTION_SUBMIT, self::ACTION_SUBMIT), $fieldName);
    }

    /**
     * Auto-inject widget before submit button if [wordyeah_captcha] was not manually placed.
     *
     * @param mixed $elements
     */
    public function injectIntoForm($elements): string
    {
        $html = is_string($elements) ? $elements : (is_scalar($elements) ? (string) $elements : '');
        if (!$this->options->isConfigured()) {
            $notice = $this->renderer->renderAdminUnconfiguredNotice();
            return $notice !== '' ? ($html . $notice) : $html;
        }

        if (strpos($html, 'wy-captcha-root') !== false) {
            return $html;
        }

        $widget  = self::wrapControl($this->renderer->render(self::ACTION_SUBMIT, self::ACTION_SUBMIT), 'wordyeah_token');
        $pattern = '/(?:<input[^>]+type=["\']submit["\'][^>]*>|<button[^>]+type=["\']submit["\'][^>]*>)/i';
        if (preg_match($pattern, $html) === 1) {
            $replaced = preg_replace_callback(
                $pattern,
                static function (array $matches) use ($widget): string {
                    return $widget . $matches[0];
                },
                $html,
                1
            );
            return is_string($replaced) ? $replaced : ($html . $widget);
        }

        return $html . $widget;
    }

    /**
     * Validate CF7 submission (fail-closed when configured).
     *
     * @param mixed                     $result WPCF7_Validation instance
     * @param mixed                     $tags
     * @param array<string, mixed>|null $postData
     * @return mixed
     */
    public function validateSubmission($result, $tags = [], ?array $postData = null, ?string $remoteIp = null)
    {
        if (!$this->options->isConfigured()) {
            return $result;
        }

        $post    = $postData !== null ? $postData : $_POST;
        $context = ['action' => self::ACTION_SUBMIT];
        $gate    = $this->verifier->evaluateL1Gate($this->l1Guard, $post, $context);
        $target  = self::resolveInvalidationTarget($tags);

        if (!$gate['passed']) {
            if (is_object($result) && method_exists($result, 'invalidate')) {
                $result->invalidate($target, __('人机校验未通过，请刷新页面后重试。', 'wordyeah-captcha'));
            }
            return $result;
        }

        if ($gate['force_live_verify']) {
            $context['bypass_circuit_open'] = true;
        }
        $ip      = $remoteIp !== null ? $remoteIp : Verifier::clientIp();
        $outcome = $this->verifier->verifyRequest($post, $ip, false, $context);

        if (!$outcome['allowed']) {
            if (is_object($result) && method_exists($result, 'invalidate')) {
                $msg = isset($outcome['error']) && is_wp_error($outcome['error'])
                    ? $outcome['error']->get_error_message()
                    : __('请完成人机验证后再提交表单。', 'wordyeah-captcha');
                $result->invalidate($target, $msg);
            }
        }

        return $result;
    }

    private static function wrapControl(string $widgetHtml, string $fieldName): string
    {
        $safeName = preg_replace('/[^a-zA-Z0-9_-]/', '', $fieldName);
        if (!is_string($safeName) || $safeName === '') {
            $safeName = 'wordyeah_token';
        }
        $escaped = function_exists('esc_attr') ? esc_attr($safeName) : htmlspecialchars($safeName, ENT_QUOTES, 'UTF-8');

        return '<span class="wpcf7-form-control-wrap" data-name="' . $escaped . '">' . $widgetHtml . '</span>';
    }

    /**
     * Resolve a valid non-empty CF7 form tag target for WPCF7_Validation::invalidate().
     *
     * @param mixed $tags
     * @return mixed
     */
    private static function resolveInvalidationTarget($tags)
    {
        if (is_array($tags)) {
            foreach ($tags as $tag) {
                if (is_object($tag)) {
                    $name = isset($tag->name) && is_string($tag->name) ? trim($tag->name) : '';
                    $type = isset($tag->basetype) && is_string($tag->basetype)
                        ? $tag->basetype
                        : (isset($tag->type) && is_string($tag->type) ? $tag->type : '');
                    if ($type === 'wordyeah_captcha' && $name !== '') {
                        return $tag;
                    }
                } elseif (is_array($tag)) {
                    $name = isset($tag['name']) && is_string($tag['name']) ? trim($tag['name']) : '';
                    $type = isset($tag['basetype']) && is_string($tag['basetype'])
                        ? $tag['basetype']
                        : (isset($tag['type']) && is_string($tag['type']) ? $tag['type'] : '');
                    if ($type === 'wordyeah_captcha' && $name !== '') {
                        return ['type' => 'wordyeah_captcha', 'name' => $name];
                    }
                }
            }
        }

        return ['type' => 'wordyeah_captcha', 'name' => 'wordyeah_token'];
    }
}
