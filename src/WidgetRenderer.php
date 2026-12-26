<?php

declare(strict_types=1);

namespace WordYeah\Captcha;

/**
 * Renders frontend captcha widget markup, CSS custom properties, L1 fields,
 * semantic data-action binding, and dual-mode 3.5s automatic fallback loader
 * without ever exposing secrets.
 */
final class WidgetRenderer
{
    public const TURNSTILE_SCRIPT_URL = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';

    /** @var Options */
    private $options;

    /** @var L1Guard */
    private $l1Guard;

    /** @var int */
    private $instanceCounter = 0;

    public function __construct(Options $options, L1Guard $l1Guard)
    {
        $this->options = $options;
        $this->l1Guard = $l1Guard;
    }

    /**
     * Render a gentle admin-only setup hint when active captcha keys are missing.
     * Always returns empty string for non-administrators so unauthenticated visitors see nothing.
     */
    public function renderAdminUnconfiguredNotice(): string
    {
        if (!function_exists('current_user_can') || !current_user_can('manage_options')) {
            return '';
        }

        $settingsUrl = function_exists('admin_url')
            ? admin_url('options-general.php?page=wordyeah-captcha')
            : '/wp-admin/options-general.php?page=wordyeah-captcha';
        $safeUrl     = function_exists('esc_url') ? esc_url($settingsUrl) : self::escAttr($settingsUrl);
        $safeText    = function_exists('esc_html__')
            ? esc_html__('无言验证尚未配置密钥，当前已暂停拦截以防止锁死登录。', 'wordyeah-captcha')
            : htmlspecialchars('无言验证尚未配置密钥，当前已暂停拦截以防止锁死登录。', ENT_QUOTES, 'UTF-8');
        $safeLink    = function_exists('esc_html__')
            ? esc_html__('前往设置填写密钥', 'wordyeah-captcha')
            : htmlspecialchars('前往设置填写密钥', ENT_QUOTES, 'UTF-8');

        return '<p class="wy-admin-setup-hint">'
            . $safeText
            . ' <a href="' . $safeUrl . '">' . $safeLink . '</a>'
            . '</p>';
    }

    /**
     * Render full captcha block for a given form context and semantic action.
     */
    public function render(string $context = 'default', ?string $action = null): string
    {
        $this->instanceCounter++;
        $settings    = $this->options->all();
        $mode        = (string) ($settings['mode'] ?? Options::MODE_WORDYEAH);
        $safeContext = preg_replace('/[^a-zA-Z0-9_-]/', '', $context) ?: 'default';
        $rawAction   = $action !== null ? $action : $context;
        $safeAction  = Verifier::sanitizeAction($rawAction);
        if ($safeAction === '') {
            $safeAction = 'default';
        }
        $domId = 'wy-captcha-' . $safeContext . '-' . $this->instanceCounter;

        $styleAttr = $this->buildStyleAttr($settings);
        $nonceAttr = $this->buildNonceAttr();
        $l1Html    = $this->l1Guard->renderFields($safeContext);

        $innerHtml = '';
        if ($mode === Options::MODE_WORDYEAH) {
            $innerHtml = $this->renderWordYeahMarkup($settings, $domId, false, $nonceAttr, $safeAction);
        } elseif ($mode === Options::MODE_TURNSTILE) {
            $innerHtml = $this->renderTurnstileMarkup($settings, $domId, $nonceAttr, $safeAction);
        } else {
            $innerHtml = $this->renderDualMarkup($settings, $domId, $nonceAttr, $safeAction);
        }

        return '<div class="wy-captcha-root" id="' . self::escAttr($domId) . '" data-mode="' . self::escAttr($mode) . '" data-action="' . self::escAttr($safeAction) . '"' . $styleAttr . '>'
            . $l1Html
            . $innerHtml
            . '</div>';
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function renderWordYeahMarkup(array $settings, string $domId, bool $hidden, string $nonceAttr, string $safeAction = 'default'): string
    {
        $widgetUrl        = (string) ($settings['wordyeah_widget_url'] ?? Options::DEFAULT_WIDGET_URL);
        $issueUrl         = (string) ($settings['wordyeah_issue_url'] ?? Options::DEFAULT_ISSUE_URL);
        $fallbackEndpoint = Options::resolveFallbackEndpoint($issueUrl, (string) ($settings['fallback_endpoint'] ?? ''));
        $timeoutMs        = max(1000, (int) ($settings['dual_timeout_ms'] ?? 3500));
        $sitekey          = (string) ($settings['wordyeah_sitekey'] ?? '');
        $brandLabel       = (string) ($settings['brand_label'] ?? '');
        $fallbackUrl      = !empty($settings['local_fallback_js']) ? $this->localFallbackUrl() : '';

        $slotStyle    = $hidden ? ' style="display:none;"' : '';
        $fallbackAttr = $fallbackEndpoint !== ''
            ? ' data-fallback-endpoint="' . self::escAttr($fallbackEndpoint) . '"'
            : '';

        $html = '<div class="wy-wordyeah-slot" data-wy-slot="wordyeah"' . $slotStyle . '>'
            . '<div class="wordyeah-widget"'
            . ' data-wordyeah-challenge="1"'
            . ' data-endpoint="' . self::escAttr($issueUrl) . '"'
            . ' data-challengeurl="' . self::escAttr($issueUrl) . '"'
            . $fallbackAttr
            . ' data-timeout-ms="' . self::escAttr((string) $timeoutMs) . '"'
            . ' data-sitekey="' . self::escAttr($sitekey) . '"'
            . ' data-action="' . self::escAttr($safeAction) . '"'
            . ' data-brand="' . self::escAttr($brandLabel) . '"'
            . ' data-input-name="wordyeah_token"'
            . ' data-field="wordyeah_token">'
            . '</div>'
            . '</div>';

        if (!$hidden) {
            $configJson = self::encodeJson([
                'rootId'      => $domId,
                'widgetUrl'   => $widgetUrl,
                'fallbackUrl' => $fallbackUrl,
            ]);
            $html .= '<script' . $nonceAttr . '>'
                . '(function(c){'
                . self::bridgeJs()
                . 'var B=window.__wyWpBridge;'
                . 'function mountRoot(){var r=document.getElementById(c.rootId);B.mount(r||document);}'
                . 'function load(u,fb){if(!u)return;'
                . 'if(window.wordyeahChallenge&&typeof window.wordyeahChallenge.render==="function"){mountRoot();return;}'
                . 'var ex=B.findScript(u);'
                . 'if(ex){ex.addEventListener("load",mountRoot);mountRoot();return;}'
                . 'var s=document.createElement("script");s.async=true;s.defer=true;s.src=u;s.setAttribute("data-wy-src",u);'
                . 's.addEventListener("load",mountRoot);'
                . 'if(fb){s.onerror=function(){load(fb,"");};}document.head.appendChild(s);}'
                . 'load(c.widgetUrl,c.fallbackUrl);'
                . '})(' . $configJson . ');'
                . '</script>';
        }

        return $html;
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function renderTurnstileMarkup(array $settings, string $domId, string $nonceAttr, string $safeAction = 'default'): string
    {
        $tsSitekey = (string) ($settings['turnstile_sitekey'] ?? '');
        $slotId    = $domId . '-ts';
        $tsAction  = preg_replace('/[^a-zA-Z0-9_-]/', '_', $safeAction) ?: 'default';
        $tsAction  = substr($tsAction, 0, 32);

        $configJson = self::encodeJson([
            'slotId'    => $slotId,
            'sitekey'   => $tsSitekey,
            'action'    => $tsAction,
            'scriptUrl' => self::TURNSTILE_SCRIPT_URL,
        ]);

        return '<div class="wy-turnstile-slot" id="' . self::escAttr($slotId) . '" data-sitekey="' . self::escAttr($tsSitekey) . '" data-action="' . self::escAttr($safeAction) . '"></div>'
            . '<script' . $nonceAttr . '>'
            . '(function(c){'
            . self::bridgeJs()
            . 'function mount(){var el=document.getElementById(c.slotId);if(!el||!window.turnstile||el.dataset.wyMounted)return;'
            . 'el.dataset.wyMounted="1";var wid=window.turnstile.render(el,{sitekey:c.sitekey,action:c.action});if(wid!=null)el.dataset.wyTsId=String(wid);}'
            . 'if(window.turnstile){mount();return;}'
            . 'var s=document.querySelector("script[data-wy-ts]");'
            . 'if(!s){s=document.createElement("script");s.async=true;s.defer=true;s.src=c.scriptUrl;s.setAttribute("data-wy-ts","1");document.head.appendChild(s);}'
            . 's.addEventListener("load",mount);'
            . '})(' . $configJson . ');'
            . '</script>';
    }

    /**
     * Dual mode: Turnstile primary with automatic timeout fallback to WordYeah.
     *
     * @param array<string, mixed> $settings
     */
    private function renderDualMarkup(array $settings, string $domId, string $nonceAttr, string $safeAction = 'default'): string
    {
        $tsSitekey   = (string) ($settings['turnstile_sitekey'] ?? '');
        $timeoutMs   = max(1000, (int) ($settings['dual_timeout_ms'] ?? 3500));
        $widgetUrl   = (string) ($settings['wordyeah_widget_url'] ?? Options::DEFAULT_WIDGET_URL);
        $fallbackUrl = !empty($settings['local_fallback_js']) ? $this->localFallbackUrl() : '';
        $tsSlotId    = $domId . '-ts';
        $tsAction    = preg_replace('/[^a-zA-Z0-9_-]/', '_', $safeAction) ?: 'default';
        $tsAction    = substr($tsAction, 0, 32);

        $wyHiddenMarkup = $this->renderWordYeahMarkup($settings, $domId, true, $nonceAttr, $safeAction);

        $configJson = self::encodeJson([
            'rootId'      => $domId,
            'tsSlotId'    => $tsSlotId,
            'tsSitekey'   => $tsSitekey,
            'tsAction'    => $tsAction,
            'tsScriptUrl' => self::TURNSTILE_SCRIPT_URL,
            'timeoutMs'   => $timeoutMs,
            'wyWidgetUrl' => $widgetUrl,
            'wyFallback'  => $fallbackUrl,
        ]);

        return '<div class="wy-turnstile-slot" id="' . self::escAttr($tsSlotId) . '" data-wy-slot="turnstile" data-sitekey="' . self::escAttr($tsSitekey) . '" data-action="' . self::escAttr($safeAction) . '"></div>'
            . $wyHiddenMarkup
            . '<script' . $nonceAttr . '>'
            . '(function(c){'
            . self::bridgeJs()
            . 'var B=window.__wyWpBridge;'
            . 'var root=document.getElementById(c.rootId);if(!root)return;'
            . 'var tsEl=document.getElementById(c.tsSlotId);'
            . 'var wyEl=root.querySelector("[data-wy-slot=wordyeah]");'
            . 'var done=false;'
            . 'function mountWy(){B.mount(root);}'
            . 'function loadWy(u,fb){if(!u)return;'
            . 'if(window.wordyeahChallenge&&typeof window.wordyeahChallenge.render==="function"){mountWy();return;}'
            . 'var ex=B.findScript(u);'
            . 'if(ex){ex.addEventListener("load",mountWy);mountWy();return;}'
            . 'var s=document.createElement("script");s.async=true;s.defer=true;s.src=u;s.setAttribute("data-wy-src",u);'
            . 's.addEventListener("load",mountWy);'
            . 'if(fb){s.onerror=function(){loadWy(fb,"");};}document.head.appendChild(s);}'
            . 'function activateFallback(){if(done)return;done=true;if(tsEl){tsEl.style.display="none";}if(wyEl){wyEl.style.display="block";}loadWy(c.wyWidgetUrl,c.wyFallback);}'
            . 'if(!c.tsSitekey){activateFallback();return;}'
            . 'var timer=window.setTimeout(activateFallback,c.timeoutMs);'
            . 'function mountTs(){if(done||!window.turnstile||!tsEl)return;done=true;window.clearTimeout(timer);'
            . 'try{var wid=window.turnstile.render(tsEl,{sitekey:c.tsSitekey,action:c.tsAction,"error-callback":function(){done=false;activateFallback();}});if(wid!=null)tsEl.dataset.wyTsId=String(wid);}catch(e){done=false;activateFallback();}}'
            . 'if(window.turnstile){mountTs();return;}'
            . 'var s=document.querySelector("script[data-wy-ts]");'
            . 'if(!s){s=document.createElement("script");s.async=true;s.defer=true;s.src=c.tsScriptUrl;s.setAttribute("data-wy-ts","1");s.onerror=activateFallback;document.head.appendChild(s);}'
            . 's.addEventListener("load",mountTs);'
            . '})(' . $configJson . ');'
            . '</script>';
    }

    /**
     * Idempotent page-level bridge handling multi-form & AJAX mounting (WooCommerce
     * updated_checkout) and post-submit/post-failure resets for CF7, WPForms, and WooCommerce.
     */
    private static function bridgeJs(): string
    {
        return 'if(!window.__wyWpBridge){'
            . 'var B=window.__wyWpBridge={'
            . 'findScript:function(u){var list=document.querySelectorAll("script[data-wy-src]");for(var i=0;i<list.length;i++){if(list[i].getAttribute("data-wy-src")===u)return list[i];}return null;},'
            . 'mount:function(scope){var r=scope&&scope.querySelectorAll?scope:document;'
            . 'if(window.wordyeahChallenge&&typeof window.wordyeahChallenge.render==="function"){'
            . 'r.querySelectorAll(".wordyeah-widget[data-wordyeah-challenge]").forEach(function(w){'
            . 'var sl=w.closest?w.closest("[data-wy-slot=wordyeah]"):null;if(sl&&sl.style&&sl.style.display==="none")return;'
            . 'if(w._wy)return;w._wy=1;var id=window.wordyeahChallenge.render(w);if(id)w.dataset.wyId=id;});return;}'
            . 'if(window.WordYeahCaptcha&&typeof window.WordYeahCaptcha.mountAll==="function"){window.WordYeahCaptcha.mountAll(r);}},'
            . 'reset:function(scope){var r=scope&&scope.querySelectorAll?scope:document;'
            . 'r.querySelectorAll(".wordyeah-widget").forEach(function(w){if(!window.wordyeahChallenge)return;'
            . 'if(w.dataset.wyId&&typeof window.wordyeahChallenge.reset==="function"){window.wordyeahChallenge.reset(w.dataset.wyId);}'
            . 'else if(typeof window.wordyeahChallenge.render==="function"){var inp=w.querySelector("input[type=hidden]");if(inp)inp.value="";var nid=window.wordyeahChallenge.render(w);if(nid)w.dataset.wyId=nid;}});'
            . 'if(window.turnstile&&typeof window.turnstile.reset==="function"){r.querySelectorAll(".wy-turnstile-slot").forEach(function(t){if(t.dataset.wyTsId){try{window.turnstile.reset(t.dataset.wyTsId);}catch(e){}}});}}'
            . '};'
            . 'document.addEventListener("wordyeah:verified",function(e){if(e&&e.target&&e.detail&&e.detail.id){e.target.dataset.wyId=e.detail.id;}});'
            . 'document.addEventListener("wordyeah:error",function(e){if(e&&e.target&&e.detail&&e.detail.id){e.target.dataset.wyId=e.detail.id;}});'
            . '["wpcf7invalid","wpcf7spam","wpcf7mailfailed","wpcf7mailsent","wpformsAjaxSubmitFailed","wpformsAjaxSubmitCompleted"].forEach(function(ev){'
            . 'document.addEventListener(ev,function(e){B.reset(e&&e.target&&e.target.querySelectorAll?e.target:document);});});'
            . 'function bindJq(){if(B._jq||!window.jQuery)return;B._jq=1;var $=window.jQuery;'
            . '$(document).on("wpformsAjaxSubmitFailed wpformsAjaxSubmitCompleted",function(e){B.reset(e&&e.target&&e.target.querySelectorAll?e.target:document);});'
            . '$(document.body).on("updated_checkout",function(){B.mount(document);});'
            . '$(document.body).on("checkout_error",function(){B.reset(document);});}'
            . 'bindJq();if(!B._jq){document.addEventListener("DOMContentLoaded",bindJq);}'
            . '}';
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function buildStyleAttr(array $settings): string
    {
        $vars   = [];
        $accent = trim((string) ($settings['accent_color'] ?? ''));
        $radius = trim((string) ($settings['border_radius'] ?? ''));

        if ($accent !== '' && preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $accent) === 1) {
            $vars[] = '--wy-accent:' . $accent;
        }
        if ($radius !== '' && ctype_digit($radius)) {
            $vars[] = '--wy-radius:' . $radius . 'px';
        }

        if (empty($vars)) {
            return '';
        }

        return ' style="' . self::escAttr(implode(';', $vars)) . '"';
    }

    private function buildNonceAttr(): string
    {
        $nonce = '';
        if (function_exists('apply_filters')) {
            $nonce = trim((string) apply_filters('wordyeah_captcha_script_nonce', ''));
        }

        if ($nonce === '') {
            return '';
        }

        return ' nonce="' . self::escAttr($nonce) . '"';
    }

    private function localFallbackUrl(): string
    {
        if (defined('WORDYEAH_CAPTCHA_URL')) {
            return rtrim((string) WORDYEAH_CAPTCHA_URL, '/') . '/assets/js/wordyeah-challenge.js';
        }

        return '/wp-content/plugins/wordyeah-captcha/assets/js/wordyeah-challenge.js';
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function encodeJson(array $data): string
    {
        $json = function_exists('wp_json_encode') ? wp_json_encode($data) : json_encode($data);
        if (!is_string($json)) {
            return '{}';
        }

        return str_replace('</script', '<\/script', $json);
    }

    private static function escAttr(string $value): string
    {
        if (function_exists('esc_attr')) {
            return esc_attr($value);
        }

        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}
