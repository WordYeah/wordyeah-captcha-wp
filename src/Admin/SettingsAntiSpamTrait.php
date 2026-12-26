<?php

declare(strict_types=1);

namespace WordYeah\Captcha\Admin;

use WordYeah\Captcha\Options;

/**
 * Admin console section renderer for opt-in WordPress comment Anti-Spam.
 */
trait SettingsAntiSpamTrait
{
    /**
     * Render the opt-in Anti-Spam & spam/ham bidirectional feedback section.
     *
     * @param array<string, mixed> $s
     */
    private function renderAntiSpamSection(array $s): void
    {
        $k           = Options::OPTION_KEY;
        $enabled     = !empty($s['antispam_enabled']);
        $endpoint    = (string) ($s['antispam_endpoint'] ?? '');
        $hasApiKey   = trim((string) ($s['antispam_api_key'] ?? '')) !== '';
        $privacyMode = Options::normalizePrivacyMode((string) ($s['antispam_privacy_mode'] ?? Options::PRIVACY_L0));
        $onReview    = Options::normalizeReviewAction((string) ($s['antispam_action_on_review'] ?? Options::REVIEW_HOLD));

        $apiKeyLock  = Options::getOverridingConstant('antispam_api_key');
        $privacyLock = Options::getOverridingConstant('antispam_privacy_mode');

        echo '<section id="wy-section-antispam" class="wy-section">';
        echo '<h2 class="wy-section-title">' . esc_html__('无言评论反垃圾', 'wordyeah-captcha') . '</h2>';
        echo '<p class="wy-section-note">'
            . esc_html__('默认关闭，不影响现有评论流程；开启后仅作用于 WordPress 原生评论，接口超时 1.5 秒自动放行。', 'wordyeah-captcha')
            . '</p>';

        $this->toggleRow(
            'antispam_enabled',
            __('启用评论反垃圾与双向纠偏', 'wordyeah-captcha'),
            __('提交评论时结合人机验证信号实时判别垃圾，后台标记垃圾或恢复批准时自动回传纠偏', 'wordyeah-captcha'),
            $enabled
        );

        echo '<div id="wy-antispam-subpanel" class="wy-subpanel"' . ($enabled ? '' : ' hidden') . '>';
        echo '<div class="wy-grid">';

        $this->textField(
            'antispam_endpoint',
            __('反垃圾服务地址', 'wordyeah-captcha'),
            $endpoint,
            __('输入自托管或云端反垃圾服务根地址', 'wordyeah-captcha')
        );

        echo '<div class="wy-field">'
            . '<label for="wy-antispam-api-key">' . esc_html__('服务接口密钥', 'wordyeah-captcha') . $this->lockBadge($apiKeyLock) . '</label>'
            . '<input id="wy-antispam-api-key" type="password" autocomplete="new-password" name="' . esc_attr($k) . '[antispam_api_key]" value="" placeholder="'
            . esc_attr($apiKeyLock !== null
                ? __('已由 wp-config.php 常量提供', 'wordyeah-captcha')
                : ($hasApiKey ? __('已保存，留空保持不变', 'wordyeah-captcha') : __('输入反垃圾服务接口密钥', 'wordyeah-captcha')))
            . '"' . ($apiKeyLock !== null ? ' disabled="disabled"' : '') . ' />';
        if ($hasApiKey && $apiKeyLock === null) {
            $this->toggleRow('clear_antispam_api_key', __('保存时清除已存密钥', 'wordyeah-captcha'), '', false, true);
        }
        echo '</div>';

        echo '<div class="wy-field">'
            . '<label for="wy-antispam-privacy">' . esc_html__('隐私保护档位', 'wordyeah-captcha') . $this->lockBadge($privacyLock) . '</label>'
            . '<select id="wy-antispam-privacy" name="' . esc_attr($k) . '[antispam_privacy_mode]"' . ($privacyLock !== null ? ' disabled="disabled"' : '') . '>'
            . '<option value="L0"' . ($privacyMode === Options::PRIVACY_L0 ? ' selected="selected"' : '') . '>'
            . esc_html__('仅本地摘要（默认，不发送评论正文）', 'wordyeah-captcha')
            . '</option>'
            . '<option value="L1"' . ($privacyMode === Options::PRIVACY_L1 ? ' selected="selected"' : '') . '>'
            . esc_html__('云端脱敏联防（显式开启，远端自动抹除隐私）', 'wordyeah-captcha')
            . '</option>'
            . '</select>'
            . '<p class="wy-field-desc">'
            . esc_html__('「仅本地摘要」在站点本地生成匿名指纹，不发送评论正文、昵称、邮箱与完整 IP；「云端脱敏联防」仅在您手动切换后发送评论正文参与联防，远端入库前自动抹除个人敏感信息。', 'wordyeah-captcha')
            . '</p>'
            . '</div>';

        echo '<div class="wy-field">'
            . '<label for="wy-antispam-review-action">' . esc_html__('疑似垃圾处置方式', 'wordyeah-captcha') . '</label>'
            . '<select id="wy-antispam-review-action" name="' . esc_attr($k) . '[antispam_action_on_review]">'
            . '<option value="hold"' . ($onReview === Options::REVIEW_HOLD ? ' selected="selected"' : '') . '>'
            . esc_html__('转入待审队列（推荐，不删评论）', 'wordyeah-captcha')
            . '</option>'
            . '<option value="allow"' . ($onReview === Options::REVIEW_ALLOW ? ' selected="selected"' : '') . '>'
            . esc_html__('仅记录判定原因（保持默认审核状态）', 'wordyeah-captcha')
            . '</option>'
            . '</select>'
            . '<p class="wy-field-desc">'
            . esc_html__('疑似垃圾评论不会静默删除；判定原因会显示在后台评论列表中，恢复批准时会自动回传误判纠偏信号。', 'wordyeah-captcha')
            . '</p>'
            . '</div>';

        echo '</div>';
        echo '</div>';
        echo '</section>';
    }
}
