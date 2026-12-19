<?php

declare(strict_types=1);

namespace WordYeah\Captcha\Admin;

use WordYeah\Captcha\Options;

/**
 * Admin console section renderer for WordYeah Anti-Spam (experimental / community defense).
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

        echo '<section id="wy-section-antispam" class="wy-section">';
        echo '<h2 class="wy-section-title">无言反垃圾（实验/社区联防）</h2>';
        echo '<p class="wy-section-note">默认关闭，不改变现有评论流程；开启后联动无言验证信号执行实时反垃圾，超时 1.5 秒自动放行</p>';

        $this->toggleRow(
            'antispam_enabled',
            '启用无言评论反垃圾与双向反馈',
            '在评论提交时联合人机耗时信号判别垃圾，并在后台标记垃圾或恢复批准时自动回流学习',
            $enabled
        );

        echo '<div id="wy-antispam-subpanel" class="wy-subpanel"' . ($enabled ? '' : ' hidden') . '>';
        echo '<div class="wy-grid">';

        $this->textField(
            'antispam_endpoint',
            '反垃圾服务地址',
            $endpoint,
            '输入自托管或云端反垃圾服务根地址'
        );

        echo '<div class="wy-field">'
            . '<label for="wy-antispam-api-key">接口密钥（Bearer）</label>'
            . '<input id="wy-antispam-api-key" type="password" autocomplete="new-password" name="' . esc_attr($k) . '[antispam_api_key]" value="" placeholder="' . esc_attr($hasApiKey ? '已保存，留空保持不变' : '输入无言反垃圾 Bearer 密钥') . '" />';
        if ($hasApiKey) {
            $this->toggleRow('clear_antispam_api_key', '保存时清除已存密钥', '', false, true);
        }
        echo '</div>';

        echo '<div class="wy-field">'
            . '<label for="wy-antispam-privacy">隐私出站模式</label>'
            . '<select id="wy-antispam-privacy" name="' . esc_attr($k) . '[antispam_privacy_mode]">'
            . '<option value="L0"' . ($privacyMode === Options::PRIVACY_L0 ? ' selected="selected"' : '') . '>L0 零原文模式（默认，仅传截断哈希）</option>'
            . '<option value="L1"' . ($privacyMode === Options::PRIVACY_L1 ? ' selected="selected"' : '') . '>L1 社区联防模式（显式开启，远端脱敏）</option>'
            . '</select>'
            . '<p class="wy-field-desc">'
            . 'L0 模式在 PHP 本地完成 IP /24 网段哈希与邮箱 SHA-256，不向远端发送评论正文、昵称、明文邮箱与完整 IP；'
            . 'L1 模式仅在您显式开启后随同发送评论内容参与联防，远端入库前强制经 RedactionVault 不可逆抹除个人敏感信息。'
            . '</p>'
            . '</div>';

        echo '<div class="wy-field">'
            . '<label for="wy-antispam-review-action">可疑评论（Review）处置方式</label>'
            . '<select id="wy-antispam-review-action" name="' . esc_attr($k) . '[antispam_action_on_review]">'
            . '<option value="hold"' . ($onReview === Options::REVIEW_HOLD ? ' selected="selected"' : '') . '>转为待审队列（默认推荐，绝不删评）</option>'
            . '<option value="allow"' . ($onReview === Options::REVIEW_ALLOW ? ' selected="selected"' : '') . '>仅记录原因（保持默认审核状态）</option>'
            . '</select>'
            . '<p class="wy-field-desc">所有待复核评论均不会静默删除；在后台将误判垃圾点击恢复批准时，会自动向服务端发送非垃圾纠偏信号。</p>'
            . '</div>';

        echo '</div>';
        echo '</div>';
        echo '</section>';

        echo '<script>(function(){'
            . 'var asInp=document.getElementById("wy-sw-antispam_enabled"),asSub=document.getElementById("wy-antispam-subpanel");'
            . 'if(asInp&&asSub){asInp.addEventListener("change",function(){asSub.hidden=!asInp.checked;});}'
            . '})();</script>';
    }
}
