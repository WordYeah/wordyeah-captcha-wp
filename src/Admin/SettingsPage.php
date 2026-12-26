<?php

declare(strict_types=1);

namespace WordYeah\Captcha\Admin;

use WordYeah\Captcha\Options;
use WordYeah\Captcha\Verifier;

require_once __DIR__ . '/SettingsGeneralTrait.php';
require_once __DIR__ . '/SettingsDiagnosticsTrait.php';
require_once __DIR__ . '/SettingsAntiSpamTrait.php';

/**
 * Zero-dependency 4-tab Admin Settings Console with progressive disclosure,
 * wp-config constant lock badges, CSP-safe external assets, AJAX health check,
 * and 7-day SVG statistics.
 */
final class SettingsPage
{
    use SettingsGeneralTrait;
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
        add_action('admin_notices', [$this, 'renderAdminNotices']);
        add_action('wp_ajax_' . self::AJAX_TEST_ACTION, [$this, 'handleAjaxTest']);
        add_action('wp_ajax_' . self::AJAX_RESET_STATS, [$this, 'handleAjaxResetStats']);

        if (defined('WORDYEAH_CAPTCHA_FILE') && function_exists('plugin_basename') && function_exists('add_filter')) {
            add_filter('plugin_action_links_' . plugin_basename(WORDYEAH_CAPTCHA_FILE), [$this, 'addPluginActionLinks']);
        }
    }

    /**
     * Prepend a Settings shortcut link on the WordPress Plugins screen.
     *
     * @param mixed $links
     * @return array<int, string>
     */
    public function addPluginActionLinks($links): array
    {
        $list = is_array($links) ? $links : [];
        $url  = admin_url('options-general.php?page=' . self::MENU_SLUG);
        $link = '<a href="' . esc_url($url) . '">' . esc_html__('设置', 'wordyeah-captcha') . '</a>';
        array_unshift($list, $link);

        return $list;
    }

    public function addMenuPage(): void
    {
        $title = __('无言验证', 'wordyeah-captcha');
        add_options_page(
            $title,
            $title,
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
     * Enqueue external admin CSS and JS (zero inline scripts for strict CSP compatibility).
     *
     * @param mixed $hookSuffix
     */
    public function enqueueAssets($hookSuffix = ''): void
    {
        $hook = is_scalar($hookSuffix) ? (string) $hookSuffix : '';
        if (!defined('WORDYEAH_CAPTCHA_URL') || !defined('WORDYEAH_CAPTCHA_VERSION')) {
            return;
        }

        if ($hook === 'edit-comments.php' && !empty($this->options->get('antispam_enabled', false))) {
            wp_enqueue_style(
                'wordyeah-captcha-admin',
                WORDYEAH_CAPTCHA_URL . 'assets/admin.css',
                [],
                WORDYEAH_CAPTCHA_VERSION
            );
            return;
        }

        if ($hook !== 'settings_page_' . self::MENU_SLUG) {
            return;
        }

        wp_enqueue_style(
            'wordyeah-captcha-admin',
            WORDYEAH_CAPTCHA_URL . 'assets/admin.css',
            [],
            WORDYEAH_CAPTCHA_VERSION
        );

        wp_enqueue_script(
            'wordyeah-captcha-admin',
            WORDYEAH_CAPTCHA_URL . 'assets/admin.js',
            [],
            WORDYEAH_CAPTCHA_VERSION,
            true
        );

        if (function_exists('wp_localize_script')) {
            wp_localize_script('wordyeah-captcha-admin', 'wordyeahCaptchaAdmin', [
                'ajaxUrl'     => admin_url('admin-ajax.php'),
                'nonce'       => wp_create_nonce(self::NONCE_ACTION),
                'testAction'  => self::AJAX_TEST_ACTION,
                'resetAction' => self::AJAX_RESET_STATS,
                'i18n'        => [
                    'checking'     => __('正在检测接口连通性…', 'wordyeah-captcha'),
                    'checkFailed'  => __('检测失败，请稍后重试。', 'wordyeah-captcha'),
                    'requestError' => __('网络请求异常，请检查后台连接后重试。', 'wordyeah-captcha'),
                    'resetting'    => __('正在清空统计…', 'wordyeah-captcha'),
                    'resetFailed'  => __('清空失败，请刷新页面后重试。', 'wordyeah-captcha'),
                    'unsavedLeave' => __('当前页面存在未保存的更改，离开后将丢失。', 'wordyeah-captcha'),
                ],
            ]);
        }
    }

    /**
     * Render gentle admin-only setup or emergency-bypass notice across wp-admin screens.
     */
    public function renderAdminNotices(): void
    {
        if (!function_exists('current_user_can') || !current_user_can('manage_options')) {
            return;
        }

        if (isset($_GET['page']) && sanitize_key((string) $_GET['page']) === self::MENU_SLUG) {
            return;
        }

        $settingsUrl = admin_url('options-general.php?page=' . self::MENU_SLUG);
        if (Options::isBypassed()) {
            echo '<div class="notice notice-warning"><p>'
                . esc_html__('无言验证当前处于应急跳过状态（wp-config.php 已定义 WORDYEAH_CAPTCHA_BYPASS），登录与认证表单暂不拦截。恢复正常后请及时移除该常量。', 'wordyeah-captcha')
                . ' <a href="' . esc_url(add_query_arg('tab', 'diagnostics', $settingsUrl)) . '">'
                . esc_html__('查看连通与统计', 'wordyeah-captcha')
                . '</a></p></div>';
            return;
        }

        if (!$this->options->isConfigured()) {
            echo '<div class="notice notice-info"><p>'
                . esc_html__('无言验证尚未完成密钥配置，当前已暂停拦截以防止锁死登录。填写站点公钥与服务端密钥后即可生效。', 'wordyeah-captcha')
                . ' <a href="' . esc_url($settingsUrl) . '">'
                . esc_html__('前往配置无言验证', 'wordyeah-captcha')
                . '</a></p></div>';
        }
    }

    public function handleAjaxTest(): void
    {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('权限不足', 'wordyeah-captcha')], 403);
            return;
        }
        check_ajax_referer(self::NONCE_ACTION, 'nonce');
        wp_send_json_success($this->verifier->testConnection());
    }

    public function handleAjaxResetStats(): void
    {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('权限不足', 'wordyeah-captcha')], 403);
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
            'general'      => __('基础设置', 'wordyeah-captcha'),
            'integrations' => __('防护范围', 'wordyeah-captcha'),
            'appearance'   => __('外观定制', 'wordyeah-captcha'),
            'diagnostics'  => __('连通与统计', 'wordyeah-captcha'),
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
            . '<h1>' . esc_html__('无言验证', 'wordyeah-captcha') . '</h1>'
            . '<p class="wy-subtitle">' . esc_html__('隐私优先的 WordPress 人机验证与评论反垃圾插件', 'wordyeah-captcha') . '</p>'
            . '</div>'
            . '<span class="wy-badge">v' . esc_html($version) . '</span>'
            . '</header>';

        $this->renderInlineStatusBanner($settings);

        echo '<nav class="wy-tabs" aria-label="' . esc_attr__('无言验证设置导航', 'wordyeah-captcha') . '">';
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
            echo '<div id="wy-dirty-bar" class="wy-inline-confirm" hidden role="status" aria-live="polite">'
                . '<span class="wy-inline-confirm-text">' . esc_html__('当前标签页有未保存的更改，切换后会丢失。', 'wordyeah-captcha') . '</span>'
                . '<span class="wy-inline-confirm-actions">'
                . '<button type="button" class="wy-btn wy-btn-danger" id="wy-dirty-leave">' . esc_html__('放弃更改并切换', 'wordyeah-captcha') . '</button>'
                . '<button type="button" class="wy-btn wy-btn-secondary" id="wy-dirty-stay">' . esc_html__('留在本页', 'wordyeah-captcha') . '</button>'
                . '</span>'
                . '</div>';

            echo '<form method="post" action="options.php" class="wy-card" data-wy-settings-form="1">';
            settings_fields('wordyeah_captcha_group');
            if ($activeTab === 'general') {
                $this->renderGeneralTab($settings);
            } elseif ($activeTab === 'integrations') {
                $this->renderIntegrationsTab($settings);
            } else {
                $this->renderAppearanceTab($settings);
            }
            echo '<div class="wy-actions">'
                . '<button type="submit" class="wy-btn wy-btn-primary">' . esc_html__('保存设置', 'wordyeah-captcha') . '</button>'
                . '</div></form>';
        }

        echo '<footer class="wy-footer">'
            . '<span>' . esc_html__('无言验证 · GPLv2+', 'wordyeah-captcha') . '</span>'
            . '<span class="wy-footer-links">'
            . '<a href="https://wordyeah.com" target="_blank" rel="noopener noreferrer">' . esc_html__('使用文档', 'wordyeah-captcha') . '</a>'
            . '<a href="https://meta.cyberforums.com/c/wenpai/2" target="_blank" rel="noopener noreferrer">' . esc_html__('社区支持', 'wordyeah-captcha') . '</a>'
            . '<a href="https://feicode.com/wordyeah/wordyeah-captcha-wp" target="_blank" rel="noopener noreferrer">' . esc_html__('源码仓库', 'wordyeah-captcha') . '</a>'
            . '</span>'
            . '</footer>';

        echo '</div>';
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function renderInlineStatusBanner(array $settings): void
    {
        if (Options::isBypassed()) {
            echo '<div class="wy-notice is-warn" role="status">'
                . esc_html__('当前已启用应急跳过常量（WORDYEAH_CAPTCHA_BYPASS），登录与认证表单暂不拦截。排查完成后请及时从 wp-config.php 移除。', 'wordyeah-captcha')
                . '</div>';
            return;
        }

        if (!$this->options->isConfigured($settings)) {
            echo '<div class="wy-notice is-info" role="status">'
                . esc_html__('当前验证模式尚未配置完整密钥，插件已自动放行表单以免锁死登录。填写站点公钥与服务端密钥并保存后，防护将立即生效。', 'wordyeah-captcha')
                . '</div>';
        }
    }

    /**
     * @param array<string, mixed> $s
     */
    private function renderIntegrationsTab(array $s): void
    {
        $commentsEnabled = !empty($s['enable_comments']);
        $timingEnabled   = !empty($s['enable_l1_timing']);

        echo '<section class="wy-section">';
        echo '<h2 class="wy-section-title">' . esc_html__('WordPress 核心表单', 'wordyeah-captcha') . '</h2>';
        echo '<div class="wy-toggle-grid">';
        $this->toggleRow('enable_login', __('登录表单', 'wordyeah-captcha'), '', !empty($s['enable_login']));
        $this->toggleRow('enable_register', __('注册表单', 'wordyeah-captcha'), '', !empty($s['enable_register']));
        $this->toggleRow('enable_lostpassword', __('找回密码', 'wordyeah-captcha'), '', !empty($s['enable_lostpassword']));
        $this->toggleRow('enable_comments', __('原生评论表单', 'wordyeah-captcha'), '', $commentsEnabled);
        echo '</div>';

        echo '<div id="wy-comments-subpanel" class="wy-subpanel"' . ($commentsEnabled ? '' : ' hidden') . '>';
        echo '<p class="wy-subpanel-title">' . esc_html__('评论表单附加策略', 'wordyeah-captcha') . '</p>';
        echo '<div class="wy-toggle-grid">';
        $this->toggleRow('comments_skip_admins', __('管理员免校验', 'wordyeah-captcha'), __('已登录管理员发表评论时直接放行', 'wordyeah-captcha'), !empty($s['comments_skip_admins']));
        $this->toggleRow('comments_degrade_hold', __('超时转为待审', 'wordyeah-captcha'), __('校验超时时保留评论正文并进入待审队列', 'wordyeah-captcha'), !empty($s['comments_degrade_hold']));
        echo '</div>';
        echo '</div>';
        echo '</section>';

        $this->renderAntiSpamSection($s);

        echo '<section class="wy-section">';
        echo '<h2 class="wy-section-title">' . esc_html__('第三方表单插件', 'wordyeah-captcha') . '</h2>';
        echo '<p class="wy-section-note">' . esc_html__('未安装或未启用的插件将自动跳过', 'wordyeah-captcha') . '</p>';
        echo '<div class="wy-toggle-grid">';
        $this->toggleRow('enable_woocommerce', 'WooCommerce', __('覆盖登录、注册、找回密码与结账表单', 'wordyeah-captcha'), !empty($s['enable_woocommerce']));
        $this->toggleRow('enable_cf7', 'Contact Form 7', __('支持短代码标签与自动注入', 'wordyeah-captcha'), !empty($s['enable_cf7']));
        $this->toggleRow('enable_wpforms', 'WPForms', __('自动保护已发布表单提交', 'wordyeah-captcha'), !empty($s['enable_wpforms']));
        echo '</div>';
        echo '</section>';

        echo '<details class="wy-fold">';
        echo '<summary class="wy-fold-summary">'
            . '<span>' . esc_html__('静默行为防护', 'wordyeah-captcha') . '</span>'
            . '<span class="wy-fold-meta">' . esc_html__('蜜罐与提交耗时', 'wordyeah-captcha') . '</span>'
            . $this->chevronSvg()
            . '</summary>';
        echo '<div class="wy-fold-body">';
        echo '<div class="wy-toggle-grid">';
        $this->toggleRow('enable_l1_honeypot', __('隐藏蜜罐字段', 'wordyeah-captcha'), __('拦截自动填充隐藏项的脚本提交', 'wordyeah-captcha'), !empty($s['enable_l1_honeypot']));
        $this->toggleRow('enable_l1_timing', __('提交耗时检测', 'wordyeah-captcha'), __('拦截页面刚加载即提交的极速请求', 'wordyeah-captcha'), $timingEnabled);
        echo '</div>';
        echo '<div id="wy-timing-ms-wrap" class="wy-field wy-field-inline"' . ($timingEnabled ? '' : ' hidden') . '>'
            . '<label for="wy-min-ms">' . esc_html__('最短提交耗时（毫秒）', 'wordyeah-captcha') . '</label>'
            . '<input id="wy-min-ms" type="number" min="200" max="10000" step="50" name="' . esc_attr(Options::OPTION_KEY) . '[l1_min_submit_ms]" value="' . esc_attr((string) $s['l1_min_submit_ms']) . '" />'
            . '</div>';
        echo '</div>';
        echo '</details>';
    }

    /**
     * @param array<string, mixed> $s
     */
    private function renderAppearanceTab(array $s): void
    {
        echo '<section class="wy-section">';
        echo '<h2 class="wy-section-title">' . esc_html__('组件外观', 'wordyeah-captcha') . '</h2>';
        echo '<div class="wy-grid">';
        $this->textField('accent_color', __('主强调色', 'wordyeah-captcha'), (string) $s['accent_color'], '#3858e9');
        $this->textField('border_radius', __('圆角半径（像素）', 'wordyeah-captcha'), (string) $s['border_radius'], '8');
        echo '</div>';
        echo '</section>';

        echo '<section class="wy-section">';
        echo '<h2 class="wy-section-title">' . esc_html__('脚本加载', 'wordyeah-captcha') . '</h2>';
        $this->toggleRow(
            'local_fallback_js',
            __('启用本地脚本回退', 'wordyeah-captcha'),
            __('远端脚本加载失败时自动使用插件内置版本', 'wordyeah-captcha'),
            !empty($s['local_fallback_js'])
        );
        echo '</section>';

        echo '<details class="wy-fold">';
        echo '<summary class="wy-fold-summary">'
            . '<span>' . esc_html__('白标与内容安全策略', 'wordyeah-captcha') . '</span>'
            . '<span class="wy-fold-meta">' . esc_html__('品牌标识与脚本安全', 'wordyeah-captcha') . '</span>'
            . $this->chevronSvg()
            . '</summary>';
        echo '<div class="wy-fold-body">';
        echo '<div class="wy-grid">';
        $this->textField('brand_label', __('自定义品牌角标', 'wordyeah-captcha'), (string) $s['brand_label'], __('留空即隐藏品牌标识', 'wordyeah-captcha'));
        echo '</div>';
        echo '<div class="wy-code-row">'
            . '<span>' . esc_html__('内容安全策略脚本令牌过滤器', 'wordyeah-captcha') . '</span>'
            . '<code>wordyeah_captcha_script_nonce</code>'
            . '</div>';
        echo '</div>';
        echo '</details>';
    }
}
