<?php

declare(strict_types=1);

namespace WordYeah\Captcha\Integrations;

use WordYeah\Captcha\AntiSpamClient;
use WordYeah\Captcha\L1Guard;
use WordYeah\Captcha\Options;
use WordYeah\Captcha\Verifier;

/**
 * WordPress comment anti-spam filtering and bidirectional spam/ham feedback hooks.
 */
final class AntiSpam
{
    public const META_DECISION   = '_wy_antispam_decision';
    public const META_REASONS    = '_wy_antispam_reasons';
    public const META_REQUEST_ID = '_wy_antispam_request_id';

    /** @var Options */
    private $options;
    /** @var AntiSpamClient */
    private $client;
    /** @var Verifier */
    private $verifier;
    /** @var L1Guard */
    private $l1Guard;
    /** @var array{decision: string, reasons: string, request_id: string}|null */
    private $pendingMeta = null;
    /** @var array<int, string> */
    private $lastFeedbackByComment = [];
    /** @var array<int, string> */
    private $knownCommentStatus = [];

    public function __construct(Options $options, AntiSpamClient $client, Verifier $verifier, L1Guard $l1Guard)
    {
        $this->options  = $options;
        $this->client   = $client;
        $this->verifier = $verifier;
        $this->l1Guard  = $l1Guard;
    }

    public function register(): void
    {
        if (empty($this->options->get('antispam_enabled', false))) {
            return;
        }
        if (empty($this->options->get('enable_comments', true))) {
            add_action('comment_form_after_fields', [$this, 'renderTimingFields']);
            add_action('comment_form_logged_in_after', [$this, 'renderTimingFields']);
        }
        add_filter('preprocess_comment', [$this, 'beginCommentCycle'], 1, 1);
        add_filter('pre_comment_approved', [$this, 'filterPreCommentApproved'], 100, 2);
        add_action('comment_post', [$this, 'persistPendingCommentMeta'], 10, 2);
        add_action('transition_comment_status', [$this, 'onTransitionCommentStatus'], 10, 3);
        add_action('wp_set_comment_status', [$this, 'onSetCommentStatus'], 10, 2);

        if (function_exists('is_admin') && is_admin()) {
            add_filter('comment_text', [$this, 'appendAdminReasonBadge'], 99, 2);
        }
    }

    /**
     * Display concise Anti-Spam decision badge and reasons inside wp-admin Comments list.
     *
     * @param mixed $commentText
     * @param mixed $comment
     */
    public function appendAdminReasonBadge($commentText, $comment = null): string
    {
        $text = is_string($commentText) ? $commentText : '';
        if (
            !function_exists('is_admin') || !is_admin()
            || !function_exists('current_user_can') || !current_user_can('moderate_comments')
            || !function_exists('get_comment_meta')
        ) {
            return $text;
        }

        if (function_exists('get_current_screen')) {
            $screen = get_current_screen();
            if (is_object($screen) && isset($screen->id) && (string) $screen->id !== 'edit-comments') {
                return $text;
            }
        }

        $data      = self::extractCommentArray($comment);
        $commentId = isset($data['comment_ID']) ? (int) $data['comment_ID'] : 0;
        if ($commentId <= 0) {
            return $text;
        }

        $decision = strtolower(trim((string) get_comment_meta($commentId, self::META_DECISION, true)));
        if ($decision !== AntiSpamClient::DECISION_SPAM && $decision !== AntiSpamClient::DECISION_REVIEW) {
            return $text;
        }

        $reasons  = trim((string) get_comment_meta($commentId, self::META_REASONS, true));
        $isSpam   = $decision === AntiSpamClient::DECISION_SPAM;
        $cls      = $isSpam ? 'wy-antispam-badge is-spam' : 'wy-antispam-badge is-review';
        $label    = $isSpam
            ? __('无言反垃圾：判定为垃圾', 'wordyeah-captcha')
            : __('无言反垃圾：建议人工复核', 'wordyeah-captcha');
        $escLabel = function_exists('esc_html') ? esc_html($label) : htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
        $escReas  = function_exists('esc_html') ? esc_html($reasons) : htmlspecialchars($reasons, ENT_QUOTES, 'UTF-8');

        $badge = '<p class="wy-antispam-note">'
            . '<span class="' . $cls . '">' . $escLabel . '</span>'
            . ($escReas !== '' ? ' <span class="wy-antispam-reason">' . $escReas . '</span>' : '')
            . '</p>';

        return $text . $badge;
    }

    public function renderTimingFields(): void
    {
        if (!$this->shouldSkipCurrentUser()) {
            echo $this->l1Guard->renderFields(Comments::ACTION_COMMENT);
        }
    }

    /** @param mixed $commentData @return mixed */
    public function beginCommentCycle($commentData)
    {
        $this->pendingMeta = null;
        $this->verifier->clearLastVerification();
        return $commentData;
    }

    /**
     * @param int|string|\WP_Error      $approved
     * @param mixed                     $commentData
     * @param array<string, mixed>|null $postData
     * @return int|string|\WP_Error
     */
    public function filterPreCommentApproved($approved, $commentData = [], ?array $postData = null, ?string $remoteIp = null)
    {
        $this->pendingMeta = null;
        if ((function_exists('is_wp_error') && is_wp_error($approved)) || $approved === 'spam' || $approved === 'trash') {
            return $approved;
        }
        if (!$this->client->isEnabled() || !is_array($commentData)) {
            return $approved;
        }
        if ($this->shouldSkipCurrentUser() || $this->isExemptAdminReply($postData)) {
            return $approved;
        }

        $type = trim((string) ($commentData['comment_type'] ?? 'comment'));
        if (!in_array($type, ['', 'comment', 'pingback', 'trackback'], true)) {
            return $approved;
        }

        $post    = $postData !== null ? $postData : $_POST;
        $verdict = $this->client->checkComment(
            $this->buildSubmissionContext($commentData, is_array($post) ? $post : [], $remoteIp)
        );
        if (!$verdict['ok'] || $verdict['decision'] === AntiSpamClient::DECISION_ALLOW) {
            return $approved;
        }

        $reasonsText = !empty($verdict['reasons'])
            ? implode('；', $verdict['reasons'])
            : ($verdict['decision'] === AntiSpamClient::DECISION_SPAM
                ? __('命中反垃圾拦截策略', 'wordyeah-captcha')
                : __('命中反垃圾待复核策略', 'wordyeah-captcha'));

        $this->pendingMeta = [
            'decision'   => $verdict['decision'],
            'reasons'    => $reasonsText,
            'request_id' => $verdict['request_id'],
        ];

        $immediateId = isset($commentData['comment_ID']) ? (int) $commentData['comment_ID'] : 0;
        if ($immediateId > 0) {
            $this->persistPendingCommentMeta($immediateId);
        }

        if ($verdict['decision'] === AntiSpamClient::DECISION_SPAM) {
            if ($immediateId > 0) {
                $this->knownCommentStatus[$immediateId] = 'spam';
            }
            return 'spam';
        }

        $onReview = Options::normalizeReviewAction((string) $this->options->get('antispam_action_on_review', Options::REVIEW_HOLD));
        return $onReview === Options::REVIEW_ALLOW ? $approved : 0;
    }

    /** @param int|string $commentId @param int|string $commentApproved */
    public function persistPendingCommentMeta($commentId, $commentApproved = ''): void
    {
        $id = (int) $commentId;
        if ($id > 0 && $commentApproved !== '') {
            $this->knownCommentStatus[$id] = self::normalizeWpStatus((string) $commentApproved);
        }
        if ($id <= 0 || $this->pendingMeta === null) {
            return;
        }
        $meta              = $this->pendingMeta;
        $this->pendingMeta = null;
        if (!function_exists('update_comment_meta')) {
            return;
        }
        update_comment_meta($id, self::META_DECISION, $meta['decision']);
        update_comment_meta($id, self::META_REASONS, $meta['reasons']);
        if ($meta['request_id'] !== '') {
            update_comment_meta($id, self::META_REQUEST_ID, $meta['request_id']);
        }
    }

    /** @param mixed $newStatus @param mixed $oldStatus @param mixed $comment */
    public function onTransitionCommentStatus($newStatus, $oldStatus, $comment): void
    {
        if (!$this->client->isEnabled()) {
            return;
        }
        $normNew = self::normalizeWpStatus((string) $newStatus);
        $normOld = self::normalizeWpStatus((string) $oldStatus);
        if ($normNew === $normOld || $normOld === 'new') {
            return;
        }
        $data      = self::extractCommentArray($comment);
        $commentId = (int) ($data['comment_ID'] ?? 0);
        if ($commentId > 0) {
            $this->knownCommentStatus[$commentId] = $normNew;
        }
        if ($normNew === 'spam') {
            $this->dispatchFeedbackOnce($commentId, AntiSpamClient::LABEL_SPAM, $data);
        } elseif ($normOld === 'spam' && in_array($normNew, ['approved', 'unapproved'], true)) {
            $this->dispatchFeedbackOnce($commentId, AntiSpamClient::LABEL_HAM, $data);
        }
    }

    /** @param int|string $commentId @param mixed $commentStatus */
    public function onSetCommentStatus($commentId, $commentStatus): void
    {
        if (!$this->client->isEnabled()) {
            return;
        }
        $id      = (int) $commentId;
        $normNew = self::normalizeWpStatus((string) $commentStatus);
        $prev    = $this->knownCommentStatus[$id] ?? '';
        $data    = self::extractCommentArray(($id > 0 && function_exists('get_comment')) ? get_comment($id) : null);

        if ($prev === '' && $id > 0 && function_exists('get_comment_meta')) {
            if ((string) get_comment_meta($id, self::META_DECISION, true) === AntiSpamClient::DECISION_SPAM) {
                $prev = 'spam';
            }
        }
        if ($id > 0) {
            $this->knownCommentStatus[$id] = $normNew;
        }
        if ($normNew === 'spam') {
            $this->dispatchFeedbackOnce($id, AntiSpamClient::LABEL_SPAM, $data);
        } elseif ($prev === 'spam' && in_array($normNew, ['approved', 'unapproved'], true)) {
            $this->dispatchFeedbackOnce($id, AntiSpamClient::LABEL_HAM, $data);
        }
    }

    /** @param array<string, mixed> $commentData */
    private function dispatchFeedbackOnce(int $commentId, string $label, array $commentData): void
    {
        if ($commentId > 0 && ($this->lastFeedbackByComment[$commentId] ?? '') === $label) {
            return;
        }
        if ($commentId > 0) {
            $this->lastFeedbackByComment[$commentId] = $label;
        }
        $reqId = ($commentId > 0 && function_exists('get_comment_meta'))
            ? (string) get_comment_meta($commentId, self::META_REQUEST_ID, true)
            : '';

        $this->client->sendFeedback($label, [
            'text'         => (string) ($commentData['comment_content'] ?? ''),
            'author_email' => (string) ($commentData['comment_author_email'] ?? ''),
            'author_url'   => (string) ($commentData['comment_author_url'] ?? ''),
            'user_ip'      => (string) ($commentData['comment_author_IP'] ?? ''),
            'request_id'   => $reqId,
        ], false);
    }

    /**
     * @param array<string, mixed> $commentData
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function buildSubmissionContext(array $commentData, array $post, ?string $remoteIp): array
    {
        $ip     = $remoteIp !== null ? $remoteIp : ((string) ($commentData['comment_author_IP'] ?? '') ?: Verifier::clientIp());
        $postId = (int) ($commentData['comment_post_ID'] ?? 0);
        $lastV  = $this->verifier->getLastVerification();

        $capVerified  = null;
        $capPowMs     = null;
        $capProvider  = '';
        $capAgentPass = false;

        if (is_array($lastV)) {
            $res = (string) ($lastV['result'] ?? '');
            if ($res === Verifier::RESULT_PASS) {
                $capVerified = true;
            } elseif (in_array($res, [Verifier::RESULT_FAIL, Verifier::RESULT_REPLAY, Verifier::RESULT_AGENT_DENIED], true)) {
                $capVerified = false;
            }
            $capPowMs     = isset($lastV['solve_ms']) && is_numeric($lastV['solve_ms']) ? (int) $lastV['solve_ms'] : null;
            $capProvider  = (string) ($lastV['captcha_provider'] ?? $lastV['provider'] ?? '');
            $capAgentPass = ($lastV['principal_type'] ?? '') === Verifier::PRINCIPAL_VERIFIED_AGENT;
        }

        return [
            'text'                  => (string) ($commentData['comment_content'] ?? ''),
            'author'                => (string) ($commentData['comment_author'] ?? ''),
            'author_email'          => (string) ($commentData['comment_author_email'] ?? ''),
            'author_url'            => (string) ($commentData['comment_author_url'] ?? ''),
            'user_ip'               => $ip,
            'comment_type'          => trim((string) ($commentData['comment_type'] ?? 'comment')) ?: 'comment',
            'permalink'             => ($postId > 0 && function_exists('get_permalink')) ? (string) get_permalink($postId) : '',
            'context_title'         => ($postId > 0 && function_exists('get_the_title')) ? (string) get_the_title($postId) : '',
            'author_approved_count' => self::resolveAuthorApprovedCount($commentData),
            'submit_elapsed_ms'     => $this->l1Guard->extractElapsedMs($post),
            'captcha_verified'      => $capVerified,
            'captcha_pow_ms'        => $capPowMs,
            'captcha_provider'      => $capProvider,
            'captcha_agent_pass'    => $capAgentPass,
        ];
    }

    /** @param array<string, mixed> $commentData */
    private static function resolveAuthorApprovedCount(array $commentData): int
    {
        if (isset($commentData['author_approved_count']) && is_numeric($commentData['author_approved_count'])) {
            return max(0, (int) $commentData['author_approved_count']);
        }
        if (!function_exists('get_comments')) {
            return 0;
        }
        $userId = (int) ($commentData['user_id'] ?? $commentData['user_ID'] ?? 0);
        $email  = trim((string) ($commentData['comment_author_email'] ?? ''));
        if ($userId > 0) {
            $res = get_comments(['user_id' => $userId, 'status' => 'approve', 'count' => true]);
        } elseif ($email !== '') {
            $res = get_comments(['author_email' => $email, 'status' => 'approve', 'count' => true]);
        } else {
            return 0;
        }
        return is_numeric($res) ? max(0, (int) $res) : (is_array($res) ? count($res) : 0);
    }

    private function shouldSkipCurrentUser(): bool
    {
        return !empty($this->options->get('comments_skip_admins', true))
            && function_exists('current_user_can')
            && current_user_can('manage_options');
    }

    /** @param array<string, mixed>|null $postData */
    private function isExemptAdminReply(?array $postData): bool
    {
        $isAdmin     = function_exists('is_admin') && is_admin();
        $isDoingAjax = function_exists('wp_doing_ajax') && wp_doing_ajax();
        if ($isAdmin && !$isDoingAjax) {
            return true;
        }
        $post   = $postData !== null ? $postData : $_POST;
        $action = is_array($post) && isset($post['action']) && is_scalar($post['action']) ? trim((string) $post['action']) : '';
        if ($isAdmin && $isDoingAjax && $action === 'replyto-comment' && function_exists('current_user_can') && current_user_can('moderate_comments')) {
            return true;
        }
        return defined('REST_REQUEST') && REST_REQUEST && function_exists('current_user_can') && current_user_can('moderate_comments');
    }

    /** @param mixed $comment @return array<string, mixed> */
    private static function extractCommentArray($comment): array
    {
        return is_array($comment) ? $comment : (is_object($comment) ? get_object_vars($comment) : []);
    }

    private static function normalizeWpStatus(string $raw): string
    {
        $s = strtolower(trim($raw));
        if (in_array($s, ['1', 'approve', 'approved'], true)) {
            return 'approved';
        }
        if (in_array($s, ['0', 'hold', 'unapproved', 'pending'], true)) {
            return 'unapproved';
        }
        return $s;
    }
}
