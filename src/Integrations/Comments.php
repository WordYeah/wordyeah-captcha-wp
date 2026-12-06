<?php

declare(strict_types=1);

namespace WordYeah\Captcha\Integrations;

use WordYeah\Captcha\L1Guard;
use WordYeah\Captcha\Options;
use WordYeah\Captcha\Verifier;
use WordYeah\Captcha\WidgetRenderer;

/**
 * WordPress native comments integration.
 *
 * Skips logged-in manage_options admins when configured, and degrades cleanly
 * to pending/hold on upstream timeout so visitor comment text is never lost.
 */
final class Comments
{
    public const ACTION_COMMENT = 'wp_comment';

    /** @var Options */
    private $options;

    /** @var Verifier */
    private $verifier;

    /** @var L1Guard */
    private $l1Guard;

    /** @var WidgetRenderer */
    private $renderer;

    /** @var bool */
    private $forceHoldCurrentComment = false;

    public function __construct(Options $options, Verifier $verifier, L1Guard $l1Guard, WidgetRenderer $renderer)
    {
        $this->options  = $options;
        $this->verifier = $verifier;
        $this->l1Guard  = $l1Guard;
        $this->renderer = $renderer;
    }

    public function register(): void
    {
        if (empty($this->options->get('enable_comments', true))) {
            return;
        }

        add_action('comment_form_after_fields', [$this, 'renderWidget']);
        add_action('comment_form_logged_in_after', [$this, 'renderWidget']);
        add_filter('preprocess_comment', [$this, 'verifyComment'], 10, 1);
        add_filter('pre_comment_approved', [$this, 'filterApprovedStatus'], 99, 2);
    }

    public function renderWidget(): void
    {
        if ($this->shouldSkipCurrentUser()) {
            return;
        }

        echo $this->renderer->render(self::ACTION_COMMENT, self::ACTION_COMMENT);
    }

    /**
     * Validate comment submission.
     *
     * @param array<string, mixed>      $commentData
     * @param array<string, mixed>|null $postData
     * @return array<string, mixed>
     */
    public function verifyComment(array $commentData, ?array $postData = null, ?string $remoteIp = null): array
    {
        $this->forceHoldCurrentComment = false;

        if ($this->shouldSkipCurrentUser()) {
            return $commentData;
        }

        // Skip pingbacks / trackbacks or admin-panel quick replies.
        $type = (string) ($commentData['comment_type'] ?? 'comment');
        if ($type !== '' && $type !== 'comment') {
            return $commentData;
        }
        if (function_exists('is_admin') && is_admin() && !(function_exists('wp_doing_ajax') && wp_doing_ajax())) {
            return $commentData;
        }

        $post    = $postData !== null ? $postData : $_POST;
        $context = ['action' => self::ACTION_COMMENT];
        $gate    = $this->verifier->evaluateL1Gate($this->l1Guard, $post, $context);

        if (!$gate['passed']) {
            $this->rejectComment('人机校验未通过，请返回页面重新提交评论。');
            return $commentData;
        }

        $degradeHold = $gate['force_live_verify'] ? false : !empty($this->options->get('comments_degrade_hold', true));
        if ($gate['force_live_verify']) {
            $context['bypass_circuit_open'] = true;
        }
        $ip      = $remoteIp !== null ? $remoteIp : Verifier::clientIp();
        $outcome = $this->verifier->verifyRequest($post, $ip, $degradeHold, $context);

        if (!$outcome['allowed']) {
            if (isset($outcome['error']) && is_wp_error($outcome['error'])) {
                $this->rejectComment($outcome['error']->get_error_message());
            } else {
                $this->rejectComment('请完成人机验证后再发表评论。');
            }
            return $commentData;
        }

        if ($outcome['degraded'] && $degradeHold) {
            $this->forceHoldCurrentComment = true;
        }

        return $commentData;
    }

    /**
     * Force degraded comments into pending/hold (0) without discarding content.
     *
     * @param int|string|\WP_Error $approved
     * @param array<string, mixed> $commentData
     * @return int|string|\WP_Error
     */
    public function filterApprovedStatus($approved, array $commentData = [])
    {
        if ($this->forceHoldCurrentComment) {
            $this->forceHoldCurrentComment = false;
            return 0;
        }

        return $approved;
    }

    public function isHoldingCurrentComment(): bool
    {
        return $this->forceHoldCurrentComment;
    }

    private function shouldSkipCurrentUser(): bool
    {
        if (empty($this->options->get('comments_skip_admins', true))) {
            return false;
        }

        return function_exists('current_user_can') && current_user_can('manage_options');
    }

    private function rejectComment(string $message): void
    {
        if (function_exists('wp_die')) {
            wp_die(
                $message,
                '评论校验失败',
                [
                    'response'  => 403,
                    'back_link' => true,
                ]
            );
        }
    }
}
