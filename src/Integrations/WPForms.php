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
     * @param array<string, mixed> $formData
     */
    public function renderWidget(array $formData = []): void
    {
        $formId = isset($formData['id']) ? (string) $formData['id'] : '0';
        echo '<div class="wpforms-field wy-wpforms-wrap">'
            . $this->renderer->render('wpforms-' . $formId)
            . '</div>';
    }

    /**
     * Validate WPForms submission (fail-closed).
     *
     * @param array<string, mixed>      $fields
     * @param array<string, mixed>      $entry
     * @param array<string, mixed>      $formData
     * @param array<string, mixed>|null $postData
     */
    public function validateSubmission(array $fields, array $entry, array $formData, ?array $postData = null, ?string $remoteIp = null): bool
    {
        $post   = $postData !== null ? $postData : $_POST;
        $formId = (int) ($formData['id'] ?? 0);

        $l1 = $this->l1Guard->evaluate($post);
        if (!$l1['passed']) {
            $this->attachError($formId, '人机校验未通过，请刷新页面后重试。');
            return false;
        }

        $ip      = $remoteIp !== null ? $remoteIp : Verifier::clientIp();
        $outcome = $this->verifier->verifyRequest($post, $ip, false);

        if (!$outcome['allowed']) {
            $this->attachError($formId, '请完成人机验证后再提交表单。');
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
