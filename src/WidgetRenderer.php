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
                . 'function load(u,fb){if(!u)return;if(document.querySelector("script[data-wy-src=\""+u+"\"]"))return;'
                . 'var s=document.createElement("script");s.async=true;s.defer=true;s.src=u;s.setAttribute("data-wy-src",u);'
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
            . 'function mount(){var el=document.getElementById(c.slotId);if(!el||!window.turnstile||el.dataset.wyMounted)return;'
            . 'el.dataset.wyMounted="1";window.turnstile.render(el,{sitekey:c.sitekey,action:c.action});}'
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
            . 'var root=document.getElementById(c.rootId);if(!root)return;'
            . 'var tsEl=document.getElementById(c.tsSlotId);'
            . 'var wyEl=root.querySelector("[data-wy-slot=wordyeah]");'
            . 'var done=false;'
            . 'function loadWy(u,fb){if(!u)return;if(document.querySelector("script[data-wy-src=\""+u+"\"]")){if(window.WordYeahCaptcha&&window.WordYeahCaptcha.mountAll){window.WordYeahCaptcha.mountAll(root);}else if(window.wordyeahChallenge&&window.wordyeahChallenge.render){var w=root.querySelector(".wordyeah-widget");if(w&&!w._wy){w._wy=1;window.wordyeahChallenge.render(w);}}return;}'
            . 'var s=document.createElement("script");s.async=true;s.defer=true;s.src=u;s.setAttribute("data-wy-src",u);'
            . 'if(fb){s.onerror=function(){loadWy(fb,"");};}document.head.appendChild(s);}'
            . 'function activateFallback(){if(done)return;done=true;if(tsEl){tsEl.style.display="none";}if(wyEl){wyEl.style.display="block";}loadWy(c.wyWidgetUrl,c.wyFallback);}'
            . 'if(!c.tsSitekey){activateFallback();return;}'
            . 'var timer=window.setTimeout(activateFallback,c.timeoutMs);'
            . 'function mountTs(){if(done||!window.turnstile||!tsEl)return;done=true;window.clearTimeout(timer);'
            . 'try{window.turnstile.render(tsEl,{sitekey:c.tsSitekey,action:c.tsAction,"error-callback":function(){done=false;activateFallback();}});}catch(e){done=false;activateFallback();}}'
            . 'if(window.turnstile){mountTs();return;}'
            . 'var s=document.querySelector("script[data-wy-ts]");'
            . 'if(!s){s=document.createElement("script");s.async=true;s.defer=true;s.src=c.tsScriptUrl;s.setAttribute("data-wy-ts","1");s.onerror=activateFallback;document.head.appendChild(s);}'
            . 's.addEventListener("load",mountTs);'
            . '})(' . $configJson . ');'
            . '</script>';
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
