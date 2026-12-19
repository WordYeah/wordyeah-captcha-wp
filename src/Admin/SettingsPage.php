<?php

declare(strict_types=1);

namespace WordYeah\Captcha\Admin;

use WordYeah\Captcha\Options;
use WordYeah\Captcha\Verifier;

require_once __DIR__ . '/SettingsDiagnosticsTrait.php';
require_once __DIR__ . '/SettingsAntiSpamTrait.php';

/**
 * WenPai-style 400-weight 4-tab Admin Settings Console with progressive disclosure,
 * AJAX health check, and real 7-day SVG statistics.
 */
final class SettingsPage
{
    use SettingsDiagnosticsTrait;
    use SettingsAntiSpamTrait;

    public const MENU_SLUG        = 'wordyeah-captcha';
    public const AJAX_TEST_ACTION = 'wordyeah_captcha_test_connection';
    public const AJAX_RESET_STATS = 'wordyeah_captcha_reset_stats';
    public const NONCE_ACTION     = 'wordyeah_captcha_admin_nonce';

    /** @var Options */
    private $options;

    /** @var Verifier */
    private $verifier;

    public function __construct(Options $options, Verifier $verifier)
    {
        $this->options  = $options;
        $this->verifier = $verifier;
    }

    public function register(): void
    {
        add_action('admin_menu', [$this, 'addMenuPage']);
        add_action('admin_init', [$this, 'registerSettings']);
        add_action('admin_enqueue_scripts', [$this, 'enqueueAssets']);
        add_action('wp_ajax_' . self::AJAX_TEST_ACTION, [$this, 'handleAjaxTest']);
        add_action('wp_ajax_' . self::AJAX_RESET_STATS, [$this, 'handleAjaxResetStats']);
    }

    public function addMenuPage(): void
    {
        add_options_page(
            'WordYeah Captcha',
            'WordYeah Captcha',
            'manage_options',
            self::MENU_SLUG,
            [$this, 'renderPage']
        );
    }

    public function registerSettings(): void
    {
        register_setting(
            'wordyeah_captcha_group',
            Options::OPTION_KEY,
            [
                'type'              => 'array',
                'sanitize_callback' => [$this->options, 'sanitize'],
                'default'           => Options::defaults(),
            ]
        );
    }

    /**
     * @param mixed $hookSuffix
     */
    public function enqueueAssets($hookSuffix = ''): void
    {
        if ((string) $hookSuffix !== 'settings_page_' . self::MENU_SLUG) {
            return;
        }

        if (defined('WORDYEAH_CAPTCHA_URL') && defined('WORDYEAH_CAPTCHA_VERSION')) {
            wp_enqueue_style(
                'wordyeah-captcha-admin',
                WORDYEAH_CAPTCHA_URL . 'assets/admin.css',
                [],
                WORDYEAH_CAPTCHA_VERSION
            );
        }
    }

    public function handleAjaxTest(): void
    {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => '权限不足'], 403);
            return;
        }
        check_ajax_referer(self::NONCE_ACTION, 'nonce');
        wp_send_json_success($this->verifier->testConnection());
    }

    public function handleAjaxResetStats(): void
    {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => '权限不足'], 403);
            return;
        }
        check_ajax_referer(self::NONCE_ACTION, 'nonce');
        $this->options->resetStats();
        wp_send_json_success(['reset' => true]);
    }

    public function renderPage(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $tabs = [
            'general'      => '基础设置',
            'integrations' => '防护范围',
            'appearance'   => '外观定制',
            'diagnostics'  => '连通与统计',
        ];
        $activeTab = isset($_GET['tab']) ? sanitize_key((string) $_GET['tab']) : 'general';
        if (!array_key_exists($activeTab, $tabs)) {
            $activeTab = 'general';
        }

        $settings = $this->options->all();
        $baseUrl  = admin_url('options-general.php?page=' . self::MENU_SLUG);
        $version  = defined('WORDYEAH_CAPTCHA_VERSION') ? WORDYEAH_CAPTCHA_VERSION : '0.3.0';

        echo '<div class="wrap wy-admin-wrap">';
        echo '<header class="wy-header">'
            . '<div class="wy-header-main">'
            . '<h1>WordYeah Captcha</h1>'
            . '<p class="wy-subtitle">隐私优先的 WordPress 人机校验插件</p>'
            . '</div>'
            . '<span class="wy-badge">v' . esc_html($version) . '</span>'
            . '</header>';

        echo '<nav class="wy-tabs" aria-label="WordYeah Captcha 设置导航">';
        foreach ($tabs as $slug => $label) {
            $cls  = $slug === $activeTab ? 'wy-tab is-active' : 'wy-tab';
            $aria = $slug === $activeTab ? ' aria-current="page"' : '';
            echo '<a class="' . esc_attr($cls) . '" href="' . esc_url(add_query_arg('tab', $slug, $baseUrl)) . '"' . $aria . '>'
                . esc_html($label)
                . '</a>';
        }
        echo '</nav>';

        if ($activeTab === 'diagnostics') {
            $this->renderDiagnosticsTab();
        } else {
            echo '<form method="post" action="options.php" class="wy-card">';
            settings_fields('wordyeah_captcha_group');
            if ($activeTab === 'general') {
                $this->renderGeneralTab($settings);
            } elseif ($activeTab === 'integrations') {
                $this->renderIntegrationsTab($settings);
            } else {
                $this->renderAppearanceTab($settings);
            }
            echo '<div class="wy-actions">'
                . '<button type="submit" class="wy-btn wy-btn-primary">保存设置</button>'
                . '</div></form>';
        }

        echo '<footer class="wy-footer">'
            . '<span>WordYeah Captcha · GPLv2+</span>'
            . '<span class="wy-footer-links">'
            . '<a href="https://feicode.com/wordyeah/wordyeah-captcha-wp" target="_blank" rel="noopener noreferrer">FeiCode 源码库</a>'
            . '<a href="https://github.com/WordYeah/wordyeah-captcha-wp" target="_blank" rel="noopener noreferrer">GitHub 镜像</a>'
            . '</span>'
            . '</footer>';

        echo '</div>';
    }

    /**
     * @param array<string, mixed> $s
     */
    private function renderGeneralTab(array $s): void
    {
        $k           = Options::OPTION_KEY;
        $mode        = (string) ($s['mode'] ?? Options::MODE_WORDYEAH);
        $hasWySecret = trim((string) ($s['wordyeah_secret'] ?? '')) !== '';
        $hasTsSecret = trim((string) ($s['turnstile_secret'] ?? '')) !== '';

        $showWordYeah  = $mode === Options::MODE_WORDYEAH || $mode === Options::MODE_DUAL;
        $showTurnstile = $mode === Options::MODE_TURNSTILE || $mode === Options::MODE_DUAL;
        $showTimeout   = $mode === Options::MODE_DUAL;

        echo '<section class="wy-section">';
        echo '<h2 class="wy-section-title">验证模式</h2>';
        echo '<div class="wy-segmented" role="radiogroup" aria-label="验证模式">';
        $modes = [
            Options::MODE_WORDYEAH  => '无言自托管',
            Options::MODE_DUAL      => '双模自动切换',
            Options::MODE_TURNSTILE => 'Cloudflare Turnstile',
        ];
        foreach ($modes as $val => $label) {
            $isActive = $mode === $val;
            echo '<label class="wy-segmented-item' . ($isActive ? ' is-active' : '') . '" data-mode-option="' . esc_attr($val) . '">'
                . '<input class="wy-segmented-input" type="radio" name="' . esc_attr($k) . '[mode]" value="' . esc_attr($val) . '"'
                . checked($isActive, true, false) . ' />'
                . '<span>' . esc_html($label) . '</span>'
                . '</label>';
        }
        echo '</div>';

        echo '<div id="wy-dual-timeout-wrap" class="wy-field wy-field-inline"' . ($showTimeout ? '' : ' hidden') . '>'
            . '<label for="wy-dual-timeout">双模降级超时（毫秒）</label>'
            . '<input id="wy-dual-timeout" type="number" min="1000" max="15000" step="100" name="' . esc_attr($k) . '[dual_timeout_ms]" value="' . esc_attr((string) $s['dual_timeout_ms']) . '" />'
            . '<p class="wy-field-desc">Turnstile 超过该时长未响应时自动切至无言验证</p>'
            . '</div>';
        echo '</section>';

        echo '<section id="wy-section-wordyeah" class="wy-section"' . ($showWordYeah ? '' : ' hidden') . '>';
        echo '<h2 class="wy-section-title">无言验证配置</h2>';
        echo '<div class="wy-grid">';
        $this->textField('wordyeah_sitekey', 'Site Key', (string) $s['wordyeah_sitekey'], 'wy_site_...');
        echo '<div class="wy-field">'
            . '<label for="wy-secret">Secret Key</label>'
            . '<input id="wy-secret" type="password" autocomplete="new-password" name="' . esc_attr($k) . '[wordyeah_secret]" value="" placeholder="' . esc_attr($hasWySecret ? '已保存，留空保持不变' : '输入无言 Secret Key') . '" />';
        if ($hasWySecret) {
            $this->toggleRow('clear_wordyeah_secret', '保存时清除已存密钥', '', false, true);
        }
        echo '</div>';
        $this->textField('wordyeah_widget_url', 'Widget 脚本地址', (string) $s['wordyeah_widget_url'], '/_challenge/widget.js');
        $this->textField('wordyeah_issue_url', '挑战签发地址', (string) $s['wordyeah_issue_url'], '/_challenge/issue');
        $this->textField('fallback_endpoint', '备援签发地址（可选）', (string) ($s['fallback_endpoint'] ?? ''), Options::resolveFallbackEndpoint((string) $s['wordyeah_issue_url']));
        $this->textField('wordyeah_verify_url', '服务端校验地址', (string) $s['wordyeah_verify_url'], 'https://captcha.wuyan.org/v1/siteverify', true);
        echo '</div>';
        echo '</section>';

        echo '<section id="wy-section-turnstile" class="wy-section"' . ($showTurnstile ? '' : ' hidden') . '>';
        echo '<h2 class="wy-section-title">Cloudflare Turnstile 配置</h2>';
        echo '<div class="wy-grid">';
        $this->textField('turnstile_sitekey', 'Site Key', (string) $s['turnstile_sitekey'], '0x4AAA...');
        echo '<div class="wy-field">'
            . '<label for="ts-secret">Secret Key</label>'
            . '<input id="ts-secret" type="password" autocomplete="new-password" name="' . esc_attr($k) . '[turnstile_secret]" value="" placeholder="' . esc_attr($hasTsSecret ? '已保存，留空保持不变' : '输入 Turnstile Secret Key') . '" />';
        if ($hasTsSecret) {
            $this->toggleRow('clear_turnstile_secret', '保存时清除已存密钥', '', false, true);
        }
        echo '</div>';
        echo '</div>';
        echo '</section>';

        echo '<section class="wy-section">';
        echo '<h2 class="wy-section-title">容灾策略</h2>';
        $this->toggleRow(
            'fail_open_login',
            '登录接口超时放行',
            '校验服务不可达时允许登录通过，注册与找回密码始终拦截',
            !empty($s['fail_open_login'])
        );
        echo '</section>';

        echo '<script>(function(){'
            . 'var inputs=document.querySelectorAll("input[name=\\"wordyeah_captcha_settings[mode]\\"]");'
            . 'var wySec=document.getElementById("wy-section-wordyeah");'
            . 'var tsSec=document.getElementById("wy-section-turnstile");'
            . 'var toWrap=document.getElementById("wy-dual-timeout-wrap");'
            . 'function syncMode(val){'
            . 'if(wySec){wySec.hidden=(val==="turnstile");}'
            . 'if(tsSec){tsSec.hidden=(val==="wordyeah");}'
            . 'if(toWrap){toWrap.hidden=(val!=="dual");}'
            . 'document.querySelectorAll("[data-mode-option]").forEach(function(el){'
            . 'el.classList.toggle("is-active",el.getAttribute("data-mode-option")===val);'
            . '});'
            . '}'
            . 'inputs.forEach(function(inp){inp.addEventListener("change",function(){if(inp.checked){syncMode(inp.value);}});});'
            . '})();</script>';
    }

    /**
     * @param array<string, mixed> $s
     */
    private function renderIntegrationsTab(array $s): void
    {
        $commentsEnabled = !empty($s['enable_comments']);
        $timingEnabled   = !empty($s['enable_l1_timing']);

        echo '<section class="wy-section">';
        echo '<h2 class="wy-section-title">WordPress 核心表单</h2>';
        echo '<div class="wy-toggle-grid">';
        $this->toggleRow('enable_login', '登录表单', '', !empty($s['enable_login']));
        $this->toggleRow('enable_register', '注册表单', '', !empty($s['enable_register']));
        $this->toggleRow('enable_lostpassword', '找回密码', '', !empty($s['enable_lostpassword']));
        $this->toggleRow('enable_comments', '原生评论表单', '', $commentsEnabled);
        echo '</div>';

        echo '<div id="wy-comments-subpanel" class="wy-subpanel"' . ($commentsEnabled ? '' : ' hidden') . '>';
        echo '<p class="wy-subpanel-title">评论表单附加策略</p>';
        echo '<div class="wy-toggle-grid">';
        $this->toggleRow('comments_skip_admins', '管理员免校验', '已登录管理员发表评论时直接放行', !empty($s['comments_skip_admins']));
        $this->toggleRow('comments_degrade_hold', '超时转为待审', '校验超时时保留评论正文并进入待审队列', !empty($s['comments_degrade_hold']));
        echo '</div>';
        echo '</div>';
        echo '</section>';

        $this->renderAntiSpamSection($s);

        echo '<section class="wy-section">';
        echo '<h2 class="wy-section-title">第三方表单插件</h2>';
        echo '<p class="wy-section-note">未安装或未启用的插件将自动跳过</p>';
        echo '<div class="wy-toggle-grid">';
        $this->toggleRow('enable_woocommerce', 'WooCommerce', '覆盖登录、注册与结账表单', !empty($s['enable_woocommerce']));
        $this->toggleRow('enable_cf7', 'Contact Form 7', '支持短代码标签与自动注入', !empty($s['enable_cf7']));
        $this->toggleRow('enable_wpforms', 'WPForms', '自动保护已发布表单提交', !empty($s['enable_wpforms']));
        echo '</div>';
        echo '</section>';

        echo '<details class="wy-fold">';
        echo '<summary class="wy-fold-summary">'
            . '<span>高级静默防护</span>'
            . '<span class="wy-fold-meta">蜜罐与提交耗时</span>'
            . $this->chevronSvg()
            . '</summary>';
        echo '<div class="wy-fold-body">';
        echo '<div class="wy-toggle-grid">';
        $this->toggleRow('enable_l1_honeypot', '隐藏蜜罐字段', '拦截自动填充隐藏项的脚本提交', !empty($s['enable_l1_honeypot']));
        $this->toggleRow('enable_l1_timing', '提交耗时检测', '拦截页面刚渲染即提交的极速请求', $timingEnabled);
        echo '</div>';
        echo '<div id="wy-timing-ms-wrap" class="wy-field wy-field-inline"' . ($timingEnabled ? '' : ' hidden') . '>'
            . '<label for="wy-min-ms">最短提交耗时（毫秒）</label>'
            . '<input id="wy-min-ms" type="number" min="200" max="10000" step="50" name="' . esc_attr(Options::OPTION_KEY) . '[l1_min_submit_ms]" value="' . esc_attr((string) $s['l1_min_submit_ms']) . '" />'
            . '</div>';
        echo '</div>';
        echo '</details>';

        echo '<script>(function(){'
            . 'var cInp=document.getElementById("wy-sw-enable_comments"),cSub=document.getElementById("wy-comments-subpanel");'
            . 'if(cInp&&cSub){cInp.addEventListener("change",function(){cSub.hidden=!cInp.checked;});}'
            . 'var tInp=document.getElementById("wy-sw-enable_l1_timing"),tWrap=document.getElementById("wy-timing-ms-wrap");'
            . 'if(tInp&&tWrap){tInp.addEventListener("change",function(){tWrap.hidden=!tInp.checked;});}'
            . '})();</script>';
    }

    /**
     * @param array<string, mixed> $s
     */
    private function renderAppearanceTab(array $s): void
    {
        echo '<section class="wy-section">';
        echo '<h2 class="wy-section-title">组件外观</h2>';
        echo '<div class="wy-grid">';
        $this->textField('accent_color', '主强调色', (string) $s['accent_color'], '#3858e9');
        $this->textField('border_radius', '圆角半径（像素）', (string) $s['border_radius'], '8');
        echo '</div>';
        echo '</section>';

        echo '<section class="wy-section">';
        echo '<h2 class="wy-section-title">脚本加载</h2>';
        $this->toggleRow(
            'local_fallback_js',
            '启用本地脚本回退',
            '远端脚本加载失败时自动使用插件内置版本',
            !empty($s['local_fallback_js'])
        );
        echo '</section>';

        echo '<details class="wy-fold">';
        echo '<summary class="wy-fold-summary">'
            . '<span>白标与安全策略</span>'
            . '<span class="wy-fold-meta">品牌角标与 CSP</span>'
            . $this->chevronSvg()
            . '</summary>';
        echo '<div class="wy-fold-body">';
        echo '<div class="wy-grid">';
        $this->textField('brand_label', '自定义品牌角标', (string) $s['brand_label'], '留空即隐藏品牌标识');
        echo '</div>';
        echo '<div class="wy-code-row">'
            . '<span>CSP Nonce 过滤器</span>'
            . '<code>wordyeah_captcha_script_nonce</code>'
            . '</div>';
        echo '</div>';
        echo '</details>';
    }
}
