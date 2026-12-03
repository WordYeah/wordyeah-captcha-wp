<?php

declare(strict_types=1);

namespace WordYeah\Captcha\Admin;

use WordYeah\Captcha\Options;
use WordYeah\Captcha\Verifier;

/**
 * WenPai-style 400-weight 4-tab Admin Settings Console with progressive disclosure,
 * AJAX health check, and real 7-day SVG statistics.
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
        $version  = defined('WORDYEAH_CAPTCHA_VERSION') ? WORDYEAH_CAPTCHA_VERSION : '0.1.0';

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
            $cls = $slug === $activeTab ? 'wy-tab is-active' : 'wy-tab';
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
        $this->textField('wordyeah_verify_url', '服务端校验地址', (string) $s['wordyeah_verify_url'], 'https://captcha.wordyeah.org/v1/siteverify', true);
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

    private function renderDiagnosticsTab(): void
    {
        $stats = $this->options->getStats7d();
        $nonce = wp_create_nonce(self::NONCE_ACTION);
        $ajax  = admin_url('admin-ajax.php');

        $t        = $stats['totals'];
        $verified = (int) ($t['verified'] ?? 0);
        $blocked  = (int) ($t['rejected'] ?? 0) + (int) ($t['honeypot_blocked'] ?? 0) + (int) ($t['timing_blocked'] ?? 0);
        $degraded = (int) ($t['degraded'] ?? 0);
        $total    = $verified + $blocked + $degraded;

        echo '<div class="wy-summary-strip" aria-label="近 7 天核心统计">';
        echo $this->summaryItem('总核验', $total, '近 7 天累计');
        echo $this->summaryItem('已通过', $verified, $total > 0 ? sprintf('通过率 %.1f%%', ($verified / $total) * 100) : '暂无记录');
        echo $this->summaryItem('已拦截', $blocked, '含蜜罐与极速拦截');
        echo $this->summaryItem('超时降级', $degraded, '上游不可达回退');
        echo '</div>';

        echo '<div class="wy-card">';
        echo '<div class="wy-section-head">'
            . '<h2 class="wy-section-title">接口连通检测</h2>'
            . '<button type="button" class="wy-btn wy-btn-secondary" id="wy-run-check">测试接口连通</button>'
            . '</div>';
        echo '<p class="wy-section-note">实时探测当前模式下的签发与校验接口，不在浏览器中暴露密钥</p>';
        echo '<div id="wy-check-output" class="wy-check-output" aria-live="polite"></div>';
        echo '</div>';

        echo '<div class="wy-card">';
        echo '<div class="wy-section-head">'
            . '<h2 class="wy-section-title">近 7 天验证趋势</h2>'
            . '<button type="button" class="wy-btn wy-btn-ghost" id="wy-reset-stats">清空计数</button>'
            . '</div>';

        if (!$stats['has_data']) {
            echo '<p class="wy-empty">近 7 天暂无校验记录，受保护表单收到提交后将按日自动统计。</p>';
        } else {
            echo $this->renderStatsSvg($stats['days']);
            echo '<div class="wy-table-wrap"><table class="wy-stat-table"><thead><tr>'
                . '<th>日期</th><th>总核验</th><th>已通过</th><th>已拦截</th><th>超时降级</th>'
                . '</tr></thead><tbody>';
            foreach ($stats['days'] as $day) {
                $dVerified = (int) $day['verified'];
                $dBlocked  = (int) $day['rejected'] + (int) $day['honeypot_blocked'] + (int) $day['timing_blocked'];
                $dDegraded = (int) $day['degraded'];
                $dTotal    = $dVerified + $dBlocked + $dDegraded;
                echo '<tr>'
                    . '<td>' . esc_html((string) $day['date']) . '</td>'
                    . '<td>' . $dTotal . '</td>'
                    . '<td>' . $dVerified . '</td>'
                    . '<td>' . $dBlocked . '</td>'
                    . '<td>' . $dDegraded . '</td>'
                    . '</tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</div>';

        echo '<script>(function(){'
            . 'var ajaxUrl=' . wp_json_encode($ajax) . ',nonce=' . wp_json_encode($nonce) . ';'
            . 'var btn=document.getElementById("wy-run-check"),out=document.getElementById("wy-check-output");'
            . 'if(btn){btn.addEventListener("click",function(){btn.disabled=true;out.textContent="检测中...";'
            . 'var fd=new FormData();fd.append("action",' . wp_json_encode(self::AJAX_TEST_ACTION) . ');fd.append("nonce",nonce);'
            . 'fetch(ajaxUrl,{method:"POST",body:fd,credentials:"same-origin"}).then(function(r){return r.json();}).then(function(d){'
            . 'btn.disabled=false;if(!d||!d.success){out.textContent="检测失败";return;}'
            . 'out.innerHTML=(d.data.checks||[]).map(function(c){return "<div class=\\"wy-check-row "+(c.ok?"is-ok":"is-err")+"\\"><span class=\\"wy-check-name\\">"+c.name+"</span><span>"+c.message+"</span></div>";}).join("");'
            . '}).catch(function(){btn.disabled=false;out.textContent="请求异常";});});}'
            . 'var rst=document.getElementById("wy-reset-stats");'
            . 'if(rst){rst.addEventListener("click",function(){var fd=new FormData();fd.append("action",' . wp_json_encode(self::AJAX_RESET_STATS) . ');fd.append("nonce",nonce);'
            . 'fetch(ajaxUrl,{method:"POST",body:fd,credentials:"same-origin"}).then(function(){window.location.reload();});});}'
            . '})();</script>';
    }

    /**
     * Render a minimal native SVG 7-day stacked bar chart.
     *
     * @param array<int, array<string, mixed>> $days
     */
    private function renderStatsSvg(array $days): string
    {
        $maxVal = 1;
        $series = [];
        foreach ($days as $day) {
            $v = (int) $day['verified'];
            $b = (int) $day['rejected'] + (int) $day['honeypot_blocked'] + (int) $day['timing_blocked'];
            $d = (int) $day['degraded'];
            $t = $v + $b + $d;
            if ($t > $maxVal) {
                $maxVal = $t;
            }
            $dateStr  = (string) $day['date'];
            $series[] = [
                'date'     => $dateStr,
                'short'    => strlen($dateStr) >= 10 ? substr($dateStr, 5) : $dateStr,
                'verified' => $v,
                'blocked'  => $b,
                'degraded' => $d,
                'total'    => $t,
            ];
        }

        $width     = 700;
        $height    = 148;
        $padTop    = 12;
        $padBottom = 26;
        $plotH     = $height - $padTop - $padBottom;
        $colW      = $width / max(1, count($series));
        $barW      = 22;

        $svg = '<div class="wy-chart-wrap">'
            . '<div class="wy-chart-legend">'
            . '<span class="wy-legend-item"><span class="wy-legend-dot" style="background:#3858e9"></span>已通过</span>'
            . '<span class="wy-legend-item"><span class="wy-legend-dot" style="background:#5c6170"></span>已拦截</span>'
            . '<span class="wy-legend-item"><span class="wy-legend-dot" style="background:#c5c8d4"></span>超时降级</span>'
            . '</div>'
            . '<svg class="wy-chart-svg" viewBox="0 0 ' . $width . ' ' . $height . '" role="img" aria-label="近 7 天验证统计柱状图">';

        // Subtle horizontal baseline & midpoint gridline
        $midY  = $padTop + (int) round($plotH / 2);
        $baseY = $padTop + $plotH;
        $svg  .= '<line x1="0" y1="' . $midY . '" x2="' . $width . '" y2="' . $midY . '" stroke="#efeff3" stroke-width="1" />'
            . '<line x1="0" y1="' . $baseY . '" x2="' . $width . '" y2="' . $baseY . '" stroke="#e5e5ea" stroke-width="1" />';

        foreach ($series as $idx => $item) {
            $cx = ($idx + 0.5) * $colW;
            $x  = round($cx - ($barW / 2), 1);

            $hVerified = ($item['verified'] / $maxVal) * $plotH;
            $hBlocked  = ($item['blocked'] / $maxVal) * $plotH;
            $hDegraded = ($item['degraded'] / $maxVal) * $plotH;

            $cursorY = $baseY;
            $title   = sprintf(
                '%s：总核验 %d（通过 %d，拦截 %d，降级 %d）',
                $item['date'],
                $item['total'],
                $item['verified'],
                $item['blocked'],
                $item['degraded']
            );

            $svg .= '<g><title>' . esc_html($title) . '</title>';
            if ($item['total'] === 0) {
                $svg .= '<rect x="' . $x . '" y="' . ($baseY - 2) . '" width="' . $barW . '" height="2" rx="1" fill="#e5e5ea" />';
            } else {
                if ($hVerified > 0) {
                    $h       = max(2.0, round($hVerified, 1));
                    $cursorY = round($cursorY - $h, 1);
                    $svg    .= '<rect x="' . $x . '" y="' . $cursorY . '" width="' . $barW . '" height="' . $h . '" rx="2" fill="#3858e9" />';
                }
                if ($hBlocked > 0) {
                    $h       = max(2.0, round($hBlocked, 1));
                    $cursorY = round($cursorY - $h, 1);
                    $svg    .= '<rect x="' . $x . '" y="' . $cursorY . '" width="' . $barW . '" height="' . $h . '" rx="2" fill="#5c6170" />';
                }
                if ($hDegraded > 0) {
                    $h       = max(2.0, round($hDegraded, 1));
                    $cursorY = round($cursorY - $h, 1);
                    $svg    .= '<rect x="' . $x . '" y="' . $cursorY . '" width="' . $barW . '" height="' . $h . '" rx="2" fill="#c5c8d4" />';
                }
            }
            $svg .= '<text x="' . round($cx, 1) . '" y="' . ($height - 6) . '" text-anchor="middle" fill="#8b91a0" font-size="11">'
                . esc_html($item['short'])
                . '</text></g>';
        }

        $svg .= '</svg></div>';
        return $svg;
    }

    private function textField(
        string $key,
        string $label,
        string $value,
        string $placeholder,
        bool $fullWidth = false
    ): void {
        $name = Options::OPTION_KEY . '[' . $key . ']';
        $id   = 'wy-f-' . $key;
        $cls  = $fullWidth ? 'wy-field wy-field-full' : 'wy-field';
        echo '<div class="' . esc_attr($cls) . '">'
            . '<label for="' . esc_attr($id) . '">' . esc_html($label) . '</label>'
            . '<input id="' . esc_attr($id) . '" type="text" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '" placeholder="' . esc_attr($placeholder) . '" />'
            . '</div>';
    }

    private function toggleRow(
        string $key,
        string $label,
        string $desc,
        bool $checked,
        bool $compact = false
    ): void {
        $name = Options::OPTION_KEY . '[' . $key . ']';
        $id   = 'wy-sw-' . $key;
        $cls  = $compact ? 'wy-toggle-row wy-toggle-row-compact' : 'wy-toggle-row';
        echo '<div class="' . esc_attr($cls) . '">'
            . '<div class="wy-toggle-text">'
            . '<label class="wy-toggle-label" for="' . esc_attr($id) . '">' . esc_html($label) . '</label>';
        if ($desc !== '') {
            echo '<span class="wy-toggle-desc">' . esc_html($desc) . '</span>';
        }
        echo '</div>'
            . '<label class="wy-switch" for="' . esc_attr($id) . '">'
            . '<input type="hidden" name="' . esc_attr($name) . '" value="0" />'
            . '<input id="' . esc_attr($id) . '" class="wy-switch-input" type="checkbox" name="' . esc_attr($name) . '" value="1"' . checked($checked, true, false) . ' />'
            . '<span class="wy-switch-track" aria-hidden="true"></span>'
            . '</label>'
            . '</div>';
    }

    private function summaryItem(string $label, int $count, string $sub): string
    {
        return '<div class="wy-summary-item">'
            . '<span class="wy-summary-label">' . esc_html($label) . '</span>'
            . '<span class="wy-summary-val">' . $count . '</span>'
            . '<span class="wy-summary-sub">' . esc_html($sub) . '</span>'
            . '</div>';
    }

    private function chevronSvg(): string
    {
        return '<svg class="wy-fold-chevron" viewBox="0 0 16 16" fill="none" aria-hidden="true">'
            . '<path d="M6 4l4 4-4 4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>'
            . '</svg>';
    }
}
