<?php

declare(strict_types=1);

namespace WordYeah\Captcha;

use WordYeah\Captcha\Admin\SettingsPage;
use WordYeah\Captcha\Integrations\AntiSpam;
use WordYeah\Captcha\Integrations\Comments;
use WordYeah\Captcha\Integrations\ContactForm7;
use WordYeah\Captcha\Integrations\CoreAuth;
use WordYeah\Captcha\Integrations\WooCommerce;
use WordYeah\Captcha\Integrations\WPForms;

/**
 * Main plugin singleton wiring core services, integrations, coexistence filters,
 * lightweight updater, and admin console.
 */
final class Plugin
{
    /** @var self|null */
    private static $instance = null;

    /** @var bool */
    private $booted = false;

    /** @var Options */
    private $options;

    /** @var L1Guard */
    private $l1Guard;

    /** @var Verifier */
    private $verifier;

    /** @var WidgetRenderer */
    private $renderer;

    /** @var AntiSpamClient */
    private $antiSpamClient;

    /** @var Updater|null */
    private $updater = null;

    private function __construct()
    {
        $this->options        = new Options();
        $this->l1Guard        = new L1Guard($this->options);
        $this->verifier       = new Verifier($this->options);
        $this->renderer       = new WidgetRenderer($this->options, $this->l1Guard);
        $this->antiSpamClient = new AntiSpamClient($this->options);
    }

    public static function instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    public function boot(): void
    {
        if ($this->booted) {
            return;
        }
        $this->booted = true;

        (new CoreAuth($this->options, $this->verifier, $this->l1Guard, $this->renderer))->register();
        (new Comments($this->options, $this->verifier, $this->l1Guard, $this->renderer))->register();
        (new AntiSpam($this->options, $this->antiSpamClient, $this->verifier, $this->l1Guard))->register();
        (new WooCommerce($this->options, $this->verifier, $this->l1Guard, $this->renderer))->register();
        (new ContactForm7($this->options, $this->verifier, $this->l1Guard, $this->renderer))->register();
        (new WPForms($this->options, $this->verifier, $this->l1Guard, $this->renderer))->register();

        if (function_exists('add_filter')) {
            add_filter('wordyeah_captcha_active_forms', [$this, 'filterActiveForms'], 10, 1);
        }

        if (function_exists('add_action')) {
            add_action('init', [$this, 'registerUpdater'], 20);
        }

        if (function_exists('is_admin') && is_admin()) {
            (new SettingsPage($this->options, $this->verifier))->register();
        }
    }

    public function registerUpdater(): void
    {
        if ($this->updater !== null) {
            return;
        }

        $pluginFile = (defined('WORDYEAH_CAPTCHA_FILE') && function_exists('plugin_basename'))
            ? plugin_basename(WORDYEAH_CAPTCHA_FILE)
            : 'wordyeah-captcha/wordyeah-captcha.php';
        $version = defined('WORDYEAH_CAPTCHA_VERSION') ? (string) WORDYEAH_CAPTCHA_VERSION : '0.3.0';

        $this->updater = new Updater($pluginFile, $version);
        $this->updater->register();
    }

    /**
     * Filter callback exposing actively enforced form slugs for sibling plugin coexistence.
     *
     * @param mixed $forms
     * @return array<int, string>
     */
    public function filterActiveForms($forms = []): array
    {
        $base   = is_array($forms) ? $forms : [];
        $active = $this->options->getActiveForms();

        return array_values(array_unique(array_merge($base, $active)));
    }

    /**
     * Query actively enforced form slugs across filters (for wpcaptcha / third-party coexistence).
     *
     * @return array<int, string>
     */
    public function activeForms(): array
    {
        if (function_exists('apply_filters')) {
            $result = apply_filters('wordyeah_captcha_active_forms', []);
            return is_array($result) ? array_values($result) : [];
        }

        return $this->options->getActiveForms();
    }

    public function options(): Options
    {
        return $this->options;
    }

    public function l1Guard(): L1Guard
    {
        return $this->l1Guard;
    }

    public function verifier(): Verifier
    {
        return $this->verifier;
    }

    public function renderer(): WidgetRenderer
    {
        return $this->renderer;
    }

    public function antiSpamClient(): AntiSpamClient
    {
        return $this->antiSpamClient;
    }

    public function updater(): ?Updater
    {
        return $this->updater;
    }
}
