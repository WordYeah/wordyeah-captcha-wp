<?php

declare(strict_types=1);

namespace WordYeah\Captcha\Integrations;

use WordYeah\Captcha\L1Guard;
use WordYeah\Captcha\Options;
use WordYeah\Captcha\Verifier;
use WordYeah\Captcha\WidgetRenderer;

/**
 * WPForms integration. Silently no-ops when WPForms is inactive.
 */
final class WPForms
{
    public const ACTION_SUBMIT = 'wpforms_submit';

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
        if (empty($this->options->get('enable_wpforms', true))) {
            return;
        }

        if (!function_exists('wpforms') && !defined('WPFORMS_VERSION')) {
            return;
        }

        add_action('wpforms_display_submit_before', [$this, 'renderWidget'], 10, 1);
        add_action('wpforms_process_validate', [$this, 'validateSubmission'], 10, 3);
    }

    /**
     * @param mixed $formData
     */
    public function renderWidget($formData = []): void
    {
        $formId = (is_array($formData) && isset($formData['id']) && is_scalar($formData['id']))
            ? (string) $formData['id']
            : '0';
        echo '<div class="wpforms-field wy-wpforms-wrap">'
            . $this->renderer->render('wpforms-' . $formId, self::ACTION_SUBMIT)
            . '</div>';
    }

    /**
     * Validate WPForms submission (fail-closed).
     *
     * @param mixed                     $fields
     * @param mixed                     $entry
     * @param mixed                     $formData
     * @param array<string, mixed>|null $postData
     */
    public function validateSubmission($fields = [], $entry = [], $formData = [], ?array $postData = null, ?string $remoteIp = null): bool
    {
        $post    = $postData !== null ? $postData : $_POST;
        $formId  = (is_array($formData) && isset($formData['id'])) ? (int) $formData['id'] : 0;
        $context = [
            'action'  => self::ACTION_SUBMIT,
            'form_id' => $formId,
        ];
        $gate = $this->verifier->evaluateL1Gate($this->l1Guard, $post, $context);

        if (!$gate['passed']) {
            $this->attachError($formId, '人机校验未通过，请刷新页面后重试。');
            return false;
        }

        if ($gate['force_live_verify']) {
            $context['bypass_circuit_open'] = true;
        }
        $ip      = $remoteIp !== null ? $remoteIp : Verifier::clientIp();
        $outcome = $this->verifier->verifyRequest($post, $ip, false, $context);

        if (!$outcome['allowed']) {
            $msg = isset($outcome['error']) && is_wp_error($outcome['error'])
                ? $outcome['error']->get_error_message()
                : '请完成人机验证后再提交表单。';
            $this->attachError($formId, $msg);
            return false;
        }

        return true;
    }

    private function attachError(int $formId, string $message): void
    {
        if (function_exists('wpforms')) {
            $instance = wpforms();
            if (is_object($instance) && isset($instance->process) && is_object($instance->process)) {
                $instance->process->errors[$formId]['header'] = $message;
            }
        }
    }
}
