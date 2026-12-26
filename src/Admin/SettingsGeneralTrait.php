<?php

declare(strict_types=1);

namespace WordYeah\Captcha\Admin;

use WordYeah\Captcha\Options;

/**
 * General settings tab renderer (engine mode, keys, collapsible custom node URLs,
 * fail-open login policy, and uninstall data retention).
 */
trait SettingsGeneralTrait
{
    /**
     * @param array<string, mixed> $s
     */
    private function renderGeneralTab(array $s): void
    {
        $k           = Options::OPTION_KEY;
        $mode        = (string) ($s['mode'] ?? Options::MODE_WORDYEAH);
        $modeLock    = Options::getOverridingConstant('mode');
        $hasWySecret = trim((string) ($s['wordyeah_secret'] ?? '')) !== '';
        $hasTsSecret = trim((string) ($s['turnstile_secret'] ?? '')) !== '';
        $wySecLock   = Options::getOverridingConstant('wordyeah_secret');
        $tsSecLock   = Options::getOverridingConstant('turnstile_secret');

        $showWordYeah  = $mode === Options::MODE_WORDYEAH || $mode === Options::MODE_DUAL;
        $showTurnstile = $mode === Options::MODE_TURNSTILE || $mode === Options::MODE_DUAL;
        $showTimeout   = $mode === Options::MODE_DUAL;

        $customNodesOpen = (string) ($s['wordyeah_widget_url'] ?? '') !== Options::DEFAULT_WIDGET_URL
            || (string) ($s['wordyeah_issue_url'] ?? '') !== Options::DEFAULT_ISSUE_URL
            || (string) ($s['wordyeah_verify_url'] ?? '') !== Options::DEFAULT_VERIFY_URL
            || trim((string) ($s['fallback_endpoint'] ?? '')) !== ''
            || Options::getOverridingConstant('wordyeah_widget_url') !== null
            || Options::getOverridingConstant('wordyeah_issue_url') !== null
            || Options::getOverridingConstant('fallback_endpoint') !== null
            || Options::getOverridingConstant('wordyeah_verify_url') !== null;

        echo '<section class="wy-section">';
        echo '<div class="wy-section-head">'
            . '<h2 class="wy-section-title">' . esc_html__('验证模式', 'wordyeah-captcha') . $this->lockBadge($modeLock) . '</h2>'
            . '</div>';
        echo '<div class="wy-segmented" role="radiogroup" aria-label="' . esc_attr__('验证模式', 'wordyeah-captcha') . '">';
        $modes = [
            Options::MODE_WORDYEAH  => __('无言验证（默认）', 'wordyeah-captcha'),
            Options::MODE_DUAL      => __('双模自动切换', 'wordyeah-captcha'),
            Options::MODE_TURNSTILE => __('Cloudflare Turnstile', 'wordyeah-captcha'),
        ];
        foreach ($modes as $val => $label) {
            $isActive = $mode === $val;
            $disabled = $modeLock !== null ? ' disabled="disabled"' : '';
            echo '<label class="wy-segmented-item' . ($isActive ? ' is-active' : '') . ($modeLock !== null ? ' is-locked' : '') . '" data-mode-option="' . esc_attr($val) . '">'
                . '<input class="wy-segmented-input" type="radio" name="' . esc_attr($k) . '[mode]" value="' . esc_attr($val) . '"'
                . checked($isActive, true, false) . $disabled . ' />'
                . '<span>' . esc_html($label) . '</span>'
                . '</label>';
        }
        echo '</div>';

        echo '<div id="wy-dual-timeout-wrap" class="wy-field wy-field-inline"' . ($showTimeout ? '' : ' hidden') . '>'
            . '<label for="wy-dual-timeout">' . esc_html__('双模降级超时（毫秒）', 'wordyeah-captcha') . '</label>'
            . '<input id="wy-dual-timeout" type="number" min="1000" max="15000" step="100" name="' . esc_attr($k) . '[dual_timeout_ms]" value="' . esc_attr((string) $s['dual_timeout_ms']) . '" />'
            . '<p class="wy-field-desc">' . esc_html__('Turnstile 超过该时长未响应时自动切至无言验证', 'wordyeah-captcha') . '</p>'
            . '</div>';
        echo '</section>';

        echo '<section id="wy-section-wordyeah" class="wy-section"' . ($showWordYeah ? '' : ' hidden') . '>';
        echo '<div class="wy-section-head">'
            . '<h2 class="wy-section-title">' . esc_html__('无言验证配置', 'wordyeah-captcha') . '</h2>'
            . '<a class="wy-section-link" href="https://wordyeah.com" target="_blank" rel="noopener noreferrer">' . esc_html__('获取站点密钥 ↗', 'wordyeah-captcha') . '</a>'
            . '</div>';
        echo '<div class="wy-grid">';
        $this->textField('wordyeah_sitekey', __('站点公钥', 'wordyeah-captcha'), (string) $s['wordyeah_sitekey'], 'wy_site_...');
        echo '<div class="wy-field">'
            . '<label for="wy-secret">' . esc_html__('服务端密钥', 'wordyeah-captcha') . $this->lockBadge($wySecLock) . '</label>'
            . '<input id="wy-secret" type="password" autocomplete="new-password" name="' . esc_attr($k) . '[wordyeah_secret]" value="" placeholder="'
            . esc_attr($wySecLock !== null
                ? __('已由 wp-config.php 常量提供', 'wordyeah-captcha')
                : ($hasWySecret ? __('已保存，留空保持不变', 'wordyeah-captcha') : __('输入无言服务端密钥', 'wordyeah-captcha')))
            . '"' . ($wySecLock !== null ? ' disabled="disabled"' : '') . ' />';
        if ($hasWySecret && $wySecLock === null) {
            $this->toggleRow('clear_wordyeah_secret', __('保存时清除已存密钥', 'wordyeah-captcha'), '', false, true);
        }
        echo '</div>';
        echo '</div>';

        echo '<details class="wy-fold"' . ($customNodesOpen ? ' open' : '') . '>';
        echo '<summary class="wy-fold-summary">'
            . '<span>' . esc_html__('自定义节点地址（自托管 / 私有部署）', 'wordyeah-captcha') . '</span>'
            . '<span class="wy-fold-meta">' . esc_html__('默认使用无言双活云节点', 'wordyeah-captcha') . '</span>'
            . $this->chevronSvg()
            . '</summary>';
        echo '<div class="wy-fold-body"><div class="wy-grid">';
        $this->textField('wordyeah_widget_url', __('前端脚本地址', 'wordyeah-captcha'), (string) $s['wordyeah_widget_url'], Options::DEFAULT_WIDGET_URL);
        $this->textField('wordyeah_issue_url', __('挑战签发地址', 'wordyeah-captcha'), (string) $s['wordyeah_issue_url'], Options::DEFAULT_ISSUE_URL);
        $this->textField('fallback_endpoint', __('备援签发地址（可选）', 'wordyeah-captcha'), (string) ($s['fallback_endpoint'] ?? ''), Options::resolveFallbackEndpoint((string) $s['wordyeah_issue_url']));
        $this->textField('wordyeah_verify_url', __('服务端校验地址', 'wordyeah-captcha'), (string) $s['wordyeah_verify_url'], Options::DEFAULT_VERIFY_URL, true);
        echo '</div></div>';
        echo '</details>';
        echo '</section>';

        echo '<section id="wy-section-turnstile" class="wy-section"' . ($showTurnstile ? '' : ' hidden') . '>';
        echo '<h2 class="wy-section-title">' . esc_html__('Cloudflare Turnstile 配置', 'wordyeah-captcha') . '</h2>';
        echo '<div class="wy-grid">';
        $this->textField('turnstile_sitekey', __('Turnstile 站点公钥', 'wordyeah-captcha'), (string) $s['turnstile_sitekey'], '0x4AAA...');
        echo '<div class="wy-field">'
            . '<label for="ts-secret">' . esc_html__('Turnstile 服务端密钥', 'wordyeah-captcha') . $this->lockBadge($tsSecLock) . '</label>'
            . '<input id="ts-secret" type="password" autocomplete="new-password" name="' . esc_attr($k) . '[turnstile_secret]" value="" placeholder="'
            . esc_attr($tsSecLock !== null
                ? __('已由 wp-config.php 常量提供', 'wordyeah-captcha')
                : ($hasTsSecret ? __('已保存，留空保持不变', 'wordyeah-captcha') : __('输入 Turnstile 服务端密钥', 'wordyeah-captcha')))
            . '"' . ($tsSecLock !== null ? ' disabled="disabled"' : '') . ' />';
        if ($hasTsSecret && $tsSecLock === null) {
            $this->toggleRow('clear_turnstile_secret', __('保存时清除已存密钥', 'wordyeah-captcha'), '', false, true);
        }
        echo '</div>';
        echo '</div>';
        echo '</section>';

        echo '<section class="wy-section">';
        echo '<h2 class="wy-section-title">' . esc_html__('容灾与数据保留', 'wordyeah-captcha') . '</h2>';
        echo '<div class="wy-toggle-grid">';
        $this->toggleRow(
            'fail_open_login',
            __('登录接口超时放行', 'wordyeah-captcha'),
            __('校验服务不可达时允许登录通过，注册与找回密码始终拦截', 'wordyeah-captcha'),
            !empty($s['fail_open_login'])
        );
        $this->toggleRow(
            'keep_data_on_uninstall',
            __('卸载时保留配置与记录', 'wordyeah-captcha'),
            __('默认卸载会清空密钥、7 天统计及评论反垃圾标记；开启后卸载将保留数据', 'wordyeah-captcha'),
            !empty($s['keep_data_on_uninstall'])
        );
        echo '</div>';
        echo '</section>';
    }
}
