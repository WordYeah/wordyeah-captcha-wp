<?php

declare(strict_types=1);

namespace WordYeah\Captcha\Admin;

use WordYeah\Captcha\Options;
use WordYeah\Captcha\Verifier;

/**
 * WenPai 4.0-style 4-tab Admin Settings Console with AJAX health check and real 7-day stats.
 */
final class SettingsPage
{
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

    public function enqueueAssets(string $hookSuffix): void
    {
        if ($hookSuffix !== 'settings_page_' . self::MENU_SLUG) {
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
            'general'      => '基础与模式',
            'integrations' => '防护场景',
            'appearance'   => '外观与高级',
            'diagnostics'  => '连通检测与统计',
        ];
        $activeTab = isset($_GET['tab']) ? sanitize_key((string) $_GET['tab']) : 'general';
        if (!array_key_exists($activeTab, $tabs)) {
            $activeTab = 'general';
        }

        $settings = $this->options->all();
        $baseUrl  = admin_url('options-general.php?page=' . self::MENU_SLUG);

        echo '<div class="wrap wy-admin-wrap">';
        echo '<div class="wy-header">'
            . '<div>'
            . '<h1>WordYeah Captcha</h1>'
            . '<p class="wy-subtitle">无言验证独立开源人机校验插件（GPLv2+），支持自托管、Cloudflare Turnstile 及双模自动降级。</p>'
            . '</div>'
            . '<span class="wy-badge">v' . esc_html(defined('WORDYEAH_CAPTCHA_VERSION') ? WORDYEAH_CAPTCHA_VERSION : '0.1.0') . '</span>'
            . '</div>';

        echo '<nav class="wy-tabs" aria-label="WordYeah Captcha 设置分类">';
        foreach ($tabs as $slug => $label) {
            $cls = $slug === $activeTab ? 'wy-tab is-active' : 'wy-tab';
            echo '<a class="' . esc_attr($cls) . '" href="' . esc_url(add_query_arg('tab', $slug, $baseUrl)) . '">' . esc_html($label) . '</a>';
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
            echo '<div class="wy-actions">';
            submit_button('保存设置', 'primary', 'submit', false);
            echo '</div></form>';
        }

        echo '</div>';
    }

    /**
     * @param array<string, mixed> $s
     */
    private function renderGeneralTab(array $s): void
    {
        $k = Options::OPTION_KEY;
        $hasWySecret = trim((string) ($s['wordyeah_secret'] ?? '')) !== '';
        $hasTsSecret = trim((string) ($s['turnstile_secret'] ?? '')) !== '';

        echo '<h2>运行模式</h2><div class="wy-grid">';
        echo '<div class="wy-field"><label for="wy-mode">验证模式</label><select id="wy-mode" name="' . esc_attr($k) . '[mode]">';
        $modes = [
            Options::MODE_WORDYEAH  => 'WordYeah（默认，自托管/隐私优先）',
            Options::MODE_DUAL      => 'Dual 双模（Turnstile 优先 + 3.5 秒自动降级 WordYeah）',
            Options::MODE_TURNSTILE => 'Turnstile（纯 Cloudflare Turnstile）',
        ];
        foreach ($modes as $val => $label) {
            echo '<option value="' . esc_attr($val) . '"' . selected((string) $s['mode'], $val, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></div>';
        echo '<div class="wy-field"><label for="wy-dual-timeout">双模降级超时（毫秒）</label>'
            . '<input id="wy-dual-timeout" type="number" min="1000" max="15000" step="100" name="' . esc_attr($k) . '[dual_timeout_ms]" value="' . esc_attr((string) $s['dual_timeout_ms']) . '" /></div>';
        echo '</div>';

        echo '<h2>WordYeah 配置</h2><div class="wy-grid">';
        $this->textField('wordyeah_sitekey', 'Site Key', (string) $s['wordyeah_sitekey'], 'wy_site_...');
        echo '<div class="wy-field"><label for="wy-secret">Secret Key</label>'
            . '<input id="wy-secret" type="password" autocomplete="new-password" name="' . esc_attr($k) . '[wordyeah_secret]" value="" placeholder="' . esc_attr($hasWySecret ? '已配置（留空保持不变）' : '输入 WordYeah Secret') . '" />';
        if ($hasWySecret) {
            echo '<label class="wy-inline-check"><input type="checkbox" name="' . esc_attr($k) . '[clear_wordyeah_secret]" value="1" /> 清除已保存的 Secret</label>';
        }
        echo '</div>';
        $this->textField('wordyeah_widget_url', 'Widget JS URL', (string) $s['wordyeah_widget_url'], '/_challenge/widget.js');
        $this->textField('wordyeah_issue_url', 'Challenge Issue URL', (string) $s['wordyeah_issue_url'], '/_challenge/issue');
        $this->textField('wordyeah_verify_url', 'Server Verify URL', (string) $s['wordyeah_verify_url'], 'https://example.com/_challenge/verify');
        echo '</div>';

        echo '<h2>Cloudflare Turnstile 配置（Turnstile / Dual 模式）</h2><div class="wy-grid">';
        $this->textField('turnstile_sitekey', 'Turnstile Site Key', (string) $s['turnstile_sitekey'], '0x4AAA...');
        echo '<div class="wy-field"><label for="ts-secret">Turnstile Secret Key</label>'
            . '<input id="ts-secret" type="password" autocomplete="new-password" name="' . esc_attr($k) . '[turnstile_secret]" value="" placeholder="' . esc_attr($hasTsSecret ? '已配置（留空保持不变）' : '输入 Turnstile Secret') . '" />';
        if ($hasTsSecret) {
            echo '<label class="wy-inline-check"><input type="checkbox" name="' . esc_attr($k) . '[clear_turnstile_secret]" value="1" /> 清除已保存的 Turnstile Secret</label>';
        }
        echo '</div></div>';

        echo '<h2>故障策略</h2>';
        $this->checkboxField('fail_open_login', '登录场景在上游验证服务不可达时允许放行（fail-open），注册与找回密码始终严格拦截（fail-closed）', !empty($s['fail_open_login']));
    }

    /**
     * @param array<string, mixed> $s
     */
    private function renderIntegrationsTab(array $s): void
    {
        echo '<h2>WordPress 生态防护场景</h2>';
        $this->checkboxField('enable_login', 'WordPress 登录表单（wp-login.php）', !empty($s['enable_login']));
        $this->checkboxField('enable_register', 'WordPress 用户注册表单', !empty($s['enable_register']));
        $this->checkboxField('enable_lostpassword', 'WordPress 找回密码表单', !empty($s['enable_lostpassword']));
        $this->checkboxField('enable_comments', 'WordPress 原生评论表单', !empty($s['enable_comments']));
        $this->checkboxField('comments_skip_admins', '评论校验自动跳过已登录管理员（manage_options）', !empty($s['comments_skip_admins']));
        $this->checkboxField('comments_degrade_hold', '评论校验超时时转为待审（pending/hold）以保留访客正文内容', !empty($s['comments_degrade_hold']));
        $this->checkboxField('enable_woocommerce', 'WooCommerce 登录、注册与结账（未启用时自动静默跳过）', !empty($s['enable_woocommerce']));
        $this->checkboxField('enable_cf7', 'Contact Form 7（支持 [wordyeah_captcha] 标签及自动注入）', !empty($s['enable_cf7']));
        $this->checkboxField('enable_wpforms', 'WPForms 表单（未启用时自动静默跳过）', !empty($s['enable_wpforms']));

        echo '<h2>L1 静默信号防护（零交互摩擦）</h2>';
        $this->checkboxField('enable_l1_honeypot', '启用无障碍隐藏蜜罐字段（aria-hidden + 屏外定位）', !empty($s['enable_l1_honeypot']));
        $this->checkboxField('enable_l1_timing', '启用 HMAC 签名表单渲染耗时检测（拦截极速机器提交）', !empty($s['enable_l1_timing']));
        echo '<div class="wy-field wy-field-narrow"><label for="wy-min-ms">最短提交耗时阈值（毫秒，默认 800）</label>'
            . '<input id="wy-min-ms" type="number" min="200" max="10000" step="50" name="' . esc_attr(Options::OPTION_KEY) . '[l1_min_submit_ms]" value="' . esc_attr((string) $s['l1_min_submit_ms']) . '" /></div>';
    }

    /**
     * @param array<string, mixed> $s
     */
    private function renderAppearanceTab(array $s): void
    {
        echo '<h2>外观与白标设置</h2><div class="wy-grid">';
        $this->textField('brand_label', '品牌标签（留空即白标模式，如“无言验证”或“人机校验”）', (string) $s['brand_label'], '无言验证');
        $this->textField('accent_color', '主强调色 --wy-accent（可选十六进制，如 #2563eb）', (string) $s['accent_color'], '#2563eb');
        $this->textField('border_radius', '圆角半径 --wy-radius（可选像素整数 0-32）', (string) $s['border_radius'], '8');
        echo '</div>';

        echo '<h2>脚本加载与 CSP</h2>';
        $this->checkboxField('local_fallback_js', '远端 Widget JS 加载失败时自动回退至插件内置 assets/js/wordyeah-challenge.js', !empty($s['local_fallback_js']));
        echo '<p class="wy-hint">CSP Nonce 接入：在主题或 MU 插件中挂载 <code>wordyeah_captcha_script_nonce</code> Filter 返回当前请求 nonce 即可。</p>';
    }

    private function renderDiagnosticsTab(): void
    {
        $stats = $this->options->getStats7d();
        $nonce = wp_create_nonce(self::NONCE_ACTION);
        $ajax  = admin_url('admin-ajax.php');

        echo '<div class="wy-card"><h2>一键连通性检测</h2>'
            . '<p class="wy-hint">实时探测已配置的挑战签发与服务端校验接口，检测过程不会在浏览器 DOM 中暴露任何密钥。</p>'
            . '<button type="button" class="button button-primary" id="wy-run-check">立即检测接口连通性</button>'
            . '<div id="wy-check-output" class="wy-check-output" aria-live="polite"></div></div>';

        $t = $stats['totals'];
        echo '<div class="wy-card"><div class="wy-card-head"><h2>近 7 天真实统计</h2>'
            . '<button type="button" class="button" id="wy-reset-stats">清空计数</button></div>';
        echo '<div class="wy-stat-grid">'
            . $this->statCard('通过验证', (int) $t['verified'])
            . $this->statCard('校验拦截', (int) $t['rejected'])
            . $this->statCard('L1 蜜罐拦截', (int) $t['honeypot_blocked'])
            . $this->statCard('L1 极速拦截', (int) $t['timing_blocked'])
            . $this->statCard('超时降级', (int) $t['degraded'])
            . '</div>';

        if (!$stats['has_data']) {
            echo '<p class="wy-empty">当前暂无统计记录（全部真实计数为 0）。有访客提交受保护表单后，这里将按天滚动记录真实数据。</p>';
        } else {
            echo '<table class="widefat striped wy-stat-table"><thead><tr>'
                . '<th>日期 (UTC)</th><th>通过</th><th>拦截</th><th>蜜罐</th><th>极速</th><th>降级</th>'
                . '</tr></thead><tbody>';
            foreach ($stats['days'] as $day) {
                echo '<tr><td>' . esc_html((string) $day['date']) . '</td>'
                    . '<td>' . (int) $day['verified'] . '</td>'
                    . '<td>' . (int) $day['rejected'] . '</td>'
                    . '<td>' . (int) $day['honeypot_blocked'] . '</td>'
                    . '<td>' . (int) $day['timing_blocked'] . '</td>'
                    . '<td>' . (int) $day['degraded'] . '</td></tr>';
            }
            echo '</tbody></table>';
        }
        echo '</div>';

        echo '<script>(function(){'
            . 'var ajaxUrl=' . wp_json_encode($ajax) . ',nonce=' . wp_json_encode($nonce) . ';'
            . 'var btn=document.getElementById("wy-run-check"),out=document.getElementById("wy-check-output");'
            . 'if(btn){btn.addEventListener("click",function(){btn.disabled=true;out.textContent="检测中...";'
            . 'var fd=new FormData();fd.append("action",' . wp_json_encode(self::AJAX_TEST_ACTION) . ');fd.append("nonce",nonce);'
            . 'fetch(ajaxUrl,{method:"POST",body:fd,credentials:"same-origin"}).then(function(r){return r.json();}).then(function(d){'
            . 'btn.disabled=false;if(!d||!d.success){out.textContent="检测失败";return;}'
            . 'out.innerHTML=(d.data.checks||[]).map(function(c){return "<div class=\\"wy-check-row "+(c.ok?"is-ok":"is-err")+"\\"><strong>"+c.name+"</strong>: "+c.message+"</div>";}).join("");'
            . '}).catch(function(){btn.disabled=false;out.textContent="请求异常";});});}'
            . 'var rst=document.getElementById("wy-reset-stats");'
            . 'if(rst){rst.addEventListener("click",function(){var fd=new FormData();fd.append("action",' . wp_json_encode(self::AJAX_RESET_STATS) . ');fd.append("nonce",nonce);'
            . 'fetch(ajaxUrl,{method:"POST",body:fd,credentials:"same-origin"}).then(function(){window.location.reload();});});}'
            . '})();</script>';
    }

    private function textField(string $key, string $label, string $value, string $placeholder): void
    {
        $name = Options::OPTION_KEY . '[' . $key . ']';
        $id   = 'wy-f-' . $key;
        echo '<div class="wy-field"><label for="' . esc_attr($id) . '">' . esc_html($label) . '</label>'
            . '<input id="' . esc_attr($id) . '" type="text" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '" placeholder="' . esc_attr($placeholder) . '" /></div>';
    }

    private function checkboxField(string $key, string $label, bool $checked): void
    {
        $name = Options::OPTION_KEY . '[' . $key . ']';
        echo '<label class="wy-check-row-input">'
            . '<input type="hidden" name="' . esc_attr($name) . '" value="0" />'
            . '<input type="checkbox" name="' . esc_attr($name) . '" value="1"' . checked($checked, true, false) . ' /> '
            . '<span>' . esc_html($label) . '</span></label>';
    }

    private function statCard(string $label, int $count): string
    {
        return '<div class="wy-stat-card"><span class="wy-stat-label">' . esc_html($label) . '</span>'
            . '<strong class="wy-stat-value">' . $count . '</strong></div>';
    }
}
