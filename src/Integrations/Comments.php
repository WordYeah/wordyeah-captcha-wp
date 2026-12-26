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
 * Skips logged-in manage_options admins when configured, fails open safely when
 * keys are not configured, and degrades cleanly to pending/hold on upstream timeout.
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

    /** @var \WP_Error|null */
    private $restRejectionError = null;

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
        if (!$this->options->isConfigured()) {
            echo $this->renderer->renderAdminUnconfiguredNotice();
            return;
        }

        echo $this->renderer->render(self::ACTION_COMMENT, self::ACTION_COMMENT);
    }

    /**
     * Validate comment submission.
     *
     * @param mixed                     $commentData
     * @param array<string, mixed>|null $postData
     * @return mixed
     */
    public function verifyComment($commentData, ?array $postData = null, ?string $remoteIp = null)
    {
        $this->forceHoldCurrentComment = false;
        $this->restRejectionError      = null;

        if (!is_array($commentData)) {
            return $commentData;
        }

        if (!$this->options->isConfigured() || $this->shouldSkipCurrentUser()) {
            return $commentData;
        }

        // Skip pingbacks / trackbacks or admin-panel quick replies.
        $type = (string) ($commentData['comment_type'] ?? 'comment');
        if ($type !== '' && $type !== 'comment') {
            return $commentData;
        }

        $isAdmin     = function_exists('is_admin') && is_admin();
        $isDoingAjax = function_exists('wp_doing_ajax') && wp_doing_ajax();
        if ($isAdmin && !$isDoingAjax) {
            return $commentData;
        }

        $post = $postData !== null ? $postData : $_POST;

        // Exempt authenticated moderators using wp-admin Quick Reply (admin-ajax.php action=replyto-comment).
        if (
            $isAdmin
            && $isDoingAjax
            && self::resolveRequestAction($post) === 'replyto-comment'
            && function_exists('current_user_can')
            && current_user_can('moderate_comments')
        ) {
            return $commentData;
        }

        $isRest = defined('REST_REQUEST') && REST_REQUEST;
        if ($isRest && function_exists('current_user_can') && current_user_can('moderate_comments')) {
            return $commentData;
        }

        $context = ['action' => self::ACTION_COMMENT];
        $gate    = $this->verifier->evaluateL1Gate($this->l1Guard, $post, $context);

        if (!$gate['passed']) {
            $this->rejectComment(__('人机校验未通过，请返回页面重新提交评论。', 'wordyeah-captcha'), 'wordyeah_l1_blocked', $isRest);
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
                $code = method_exists($outcome['error'], 'get_error_code')
                    ? ((string) $outcome['error']->get_error_code() ?: 'wordyeah_captcha_agent_denied')
                    : 'wordyeah_captcha_agent_denied';
                $this->rejectComment($outcome['error']->get_error_message(), $code, $isRest);
            } else {
                $this->rejectComment(__('请完成人机验证后再发表评论。', 'wordyeah-captcha'), 'wordyeah_captcha_failed', $isRest);
            }
            return $commentData;
        }

        if ($outcome['degraded'] && $degradeHold) {
            $this->forceHoldCurrentComment = true;
        }

        return $commentData;
    }

    /**
     * Force degraded comments into pending/hold (0) without discarding content,
     * or return a structured WP_Error for rejected REST API comment requests.
     *
     * @param int|string|\WP_Error $approved
     * @param mixed                $commentData
     * @return int|string|\WP_Error
     */
    public function filterApprovedStatus($approved, $commentData = [])
    {
        if ($this->restRejectionError instanceof \WP_Error) {
            $err                      = $this->restRejectionError;
            $this->restRejectionError = null;
            return $err;
        }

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

    /**
     * @param array<string, mixed> $post
     */
    private static function resolveRequestAction(array $post): string
    {
        if (isset($post['action']) && is_scalar($post['action'])) {
            return trim((string) $post['action']);
        }
        if (isset($_REQUEST['action']) && is_scalar($_REQUEST['action'])) {
            return trim((string) $_REQUEST['action']);
        }

        return '';
    }

    private function rejectComment(string $message, string $code = 'wordyeah_captcha_failed', bool $isRest = false): void
    {
        if ($isRest) {
            $this->restRejectionError = new \WP_Error($code, $message, ['status' => 403]);
            return;
        }

        if (function_exists('wp_die')) {
            wp_die(
                $message,
                __('评论校验失败', 'wordyeah-captcha'),
                [
                    'response'  => 403,
                    'back_link' => true,
                ]
            );
        }
    }
}
