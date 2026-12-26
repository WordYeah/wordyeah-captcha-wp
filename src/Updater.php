<?php

declare(strict_types=1);

namespace WordYeah\Captcha;

/**
 * Lightweight zero-dependency self-updater for WordYeah Captcha via updates.wenpai.net.
 *
 * Enforces HTTPS API/package validation, 15-minute failure negative caching,
 * 404/offline local readme fallback, and `wenpai_updater_override` filter yield.
 */
final class Updater
{
    public const DEFAULT_API_URL    = 'https://updates.wenpai.net/api/v1';
    public const DEFAULT_HOME_URL   = 'https://wordyeah.com';
    public const HTTP_TIMEOUT       = 5;
    public const NEGATIVE_CACHE_TTL = 900;
    public const INFO_CACHE_TTL     = 1800;

    /** @var string */
    private $pluginFile;

    /** @var string */
    private $slug;

    /** @var string */
    private $version;

    /** @var string */
    private $apiUrl;

    /** @var string */
    private $homeUrl;

    /** @var string */
    private $pluginDir;

    /** @var bool */
    private $registered = false;

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(string $pluginFile, string $version, array $options = [])
    {
        $this->pluginFile = ltrim(trim($pluginFile), '/\\');
        $this->slug       = isset($options['slug']) && is_string($options['slug']) && trim($options['slug']) !== ''
            ? trim($options['slug'])
            : 'wordyeah-captcha';
        $this->version    = trim($version);
        $this->apiUrl     = isset($options['api_url']) && is_string($options['api_url']) && trim($options['api_url']) !== ''
            ? rtrim(trim($options['api_url']), '/')
            : self::DEFAULT_API_URL;
        $this->homeUrl    = isset($options['home_url']) && is_string($options['home_url']) && trim($options['home_url']) !== ''
            ? trim($options['home_url'])
            : self::DEFAULT_HOME_URL;
        $this->pluginDir  = isset($options['plugin_dir']) && is_string($options['plugin_dir'])
            ? rtrim($options['plugin_dir'], '/\\')
            : (defined('WORDYEAH_CAPTCHA_DIR') ? rtrim((string) WORDYEAH_CAPTCHA_DIR, '/\\') : dirname(__DIR__));
    }

    /**
     * Register WordPress update hooks unless yielded to WPBridge / centralized updater.
     */
    public function register(): bool
    {
        if ($this->registered) {
            return true;
        }
        if ($this->isOverridden() || !function_exists('add_filter')) {
            return false;
        }

        add_filter('update_plugins_updates.wenpai.net', [$this, 'checkUpdate'], 10, 4);
        add_filter('plugins_api', [$this, 'pluginInfo'], 20, 3);
        if (function_exists('add_action')) {
            add_action('upgrader_process_complete', [$this, 'onUpgraderComplete'], 10, 2);
        }

        $this->registered = true;
        return true;
    }

    public function isRegistered(): bool
    {
        return $this->registered;
    }

    /**
     * Filter callback for `update_plugins_updates.wenpai.net`.
     *
     * @param mixed                $update
     * @param array<string, mixed> $pluginData
     * @param string               $pluginFile
     * @param array<int, string>   $locales
     * @return mixed
     */
    public function checkUpdate($update, array $pluginData, string $pluginFile, array $locales = [])
    {
        unset($locales);
        if ($pluginFile !== $this->pluginFile || is_array($update) || is_object($update)) {
            return $update;
        }

        if (defined('WENPAI_UPDATER_MANUAL_ONLY') && constant('WENPAI_UPDATER_MANUAL_ONLY') && function_exists('wp_doing_cron') && wp_doing_cron()) {
            return $update;
        }

        $diskVersion = isset($pluginData['Version']) && is_scalar($pluginData['Version']) ? trim((string) $pluginData['Version']) : '';
        if ($diskVersion !== '' && $diskVersion !== $this->version) {
            return $update;
        }

        if ($this->isManualForceCheck()) {
            $this->flushCache();
        }
        if ($this->hasNegativeCache()) {
            return $update;
        }

        $baseUrl = $this->resolveApiUrl();
        if ($baseUrl === '' || !function_exists('wp_remote_post')) {
            return $update;
        }

        $bodyJson = function_exists('wp_json_encode')
            ? wp_json_encode(['plugins' => [$this->pluginFile => ['Version' => $this->version]]])
            : json_encode(['plugins' => [$this->pluginFile => ['Version' => $this->version]]]);

        $response = wp_remote_post($baseUrl . '/update-check', [
            'timeout' => self::HTTP_TIMEOUT,
            'headers' => ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
            'body'    => (string) $bodyJson,
        ]);

        if ((function_exists('is_wp_error') && is_wp_error($response)) || (int) wp_remote_retrieve_response_code($response) !== 200) {
            $this->writeNegativeCache();
            return $update;
        }

        $decoded = json_decode((string) wp_remote_retrieve_body($response), true);
        if (!is_array($decoded)) {
            $this->writeNegativeCache();
            return $update;
        }

        $data = isset($decoded['plugins'][$this->pluginFile]) && is_array($decoded['plugins'][$this->pluginFile])
            ? $decoded['plugins'][$this->pluginFile]
            : null;
        if ($data === null) {
            return $update;
        }

        $newVersion = isset($data['version']) && is_string($data['version']) ? trim($data['version']) : '';
        $package    = isset($data['package']) && is_string($data['package']) ? trim($data['package']) : '';
        if ($newVersion === '' || !version_compare($newVersion, $this->version, '>') || strpos($package, 'https://') !== 0) {
            return $update;
        }

        $url = isset($data['url']) && is_string($data['url']) && strpos(trim($data['url']), 'https://') === 0
            ? trim($data['url'])
            : $this->homeUrl;

        return (object) [
            'id'           => isset($data['id']) && is_string($data['id']) && $data['id'] !== '' ? $data['id'] : $this->pluginFile,
            'slug'         => $this->slug,
            'plugin'       => $this->pluginFile,
            'version'      => $newVersion,
            'new_version'  => $newVersion,
            'url'          => $url,
            'package'      => $package,
            'icons'        => self::filterHttpsIcons(isset($data['icons']) && is_array($data['icons']) ? $data['icons'] : []),
            'banners'      => isset($data['banners']) && is_array($data['banners']) ? $data['banners'] : [],
            'requires'     => isset($data['requires']) && is_string($data['requires']) ? $data['requires'] : '',
            'tested'       => isset($data['tested']) && is_string($data['tested']) ? $data['tested'] : '',
            'requires_php' => isset($data['requires_php']) && is_string($data['requires_php']) ? $data['requires_php'] : '',
        ];
    }

    /**
     * Filter callback for `plugins_api` with 404/offline local metadata fallback.
     *
     * @param mixed  $result
     * @param string $action
     * @param mixed  $args
     * @return mixed
     */
    public function pluginInfo($result, string $action, $args)
    {
        if ($action !== 'plugin_information' || !is_object($args) || (string) ($args->slug ?? '') !== $this->slug) {
            return $result;
        }
        if (is_object($result) || is_array($result)) {
            return $result;
        }

        $remote = function_exists('get_site_transient') ? get_site_transient($this->infoCacheKey()) : false;
        if (!is_array($remote)) {
            $remote = null;
        }

        if ($remote === null && !$this->hasNegativeCache()) {
            $baseUrl = $this->resolveApiUrl();
            if ($baseUrl !== '' && function_exists('wp_remote_get')) {
                $resp = wp_remote_get($baseUrl . '/plugins/' . rawurlencode($this->slug) . '/info', [
                    'timeout' => self::HTTP_TIMEOUT,
                    'headers' => ['Accept' => 'application/json'],
                ]);
                $code = (function_exists('is_wp_error') && is_wp_error($resp)) ? 0 : (int) wp_remote_retrieve_response_code($resp);
                $body = $code === 200 ? json_decode((string) wp_remote_retrieve_body($resp), true) : null;
                if ($code === 200 && is_array($body) && empty($body['error']) && !empty($body['name'])) {
                    $remote = $body;
                    if (function_exists('set_site_transient')) {
                        set_site_transient($this->infoCacheKey(), $remote, self::INFO_CACHE_TTL);
                    }
                } else {
                    $this->writeNegativeCache();
                }
            }
        }

        return $this->buildInfoObject(is_array($remote) ? $remote : []);
    }

    /**
     * @param mixed                $upgrader
     * @param array<string, mixed> $hookExtra
     */
    public function onUpgraderComplete($upgrader, array $hookExtra): void
    {
        unset($upgrader);
        $type = isset($hookExtra['type']) ? (string) $hookExtra['type'] : '';
        if (
            ($type !== '' && $type !== 'plugin')
            || (isset($hookExtra['plugin']) && is_string($hookExtra['plugin']) && $hookExtra['plugin'] !== $this->pluginFile)
            || (isset($hookExtra['plugins']) && is_array($hookExtra['plugins']) && !in_array($this->pluginFile, $hookExtra['plugins'], true))
        ) {
            return;
        }
        $this->flushCache();
    }

    public function flushCache(): void
    {
        if (function_exists('delete_site_transient')) {
            delete_site_transient($this->negCacheKey());
            delete_site_transient($this->infoCacheKey());
        }
    }

    private function isOverridden(): bool
    {
        if (!function_exists('apply_filters')) {
            return false;
        }

        if ((bool) apply_filters('wordyeah_captcha_updater_override', false, $this->slug, $this->pluginFile)) {
            return true;
        }

        return (bool) apply_filters('wenpai_updater_override', false, $this->slug, $this->pluginFile);
    }

    private function resolveApiUrl(): string
    {
        $candidate = $this->apiUrl;
        if (function_exists('apply_filters')) {
            $filtered = apply_filters('wenpai_updater_api_url', $candidate, $this->slug);
            if (is_string($filtered)) {
                $candidate = rtrim(trim($filtered), '/');
            }
        }

        return strpos($candidate, 'https://') === 0 ? $candidate : '';
    }

    private function isManualForceCheck(): bool
    {
        if (!function_exists('current_user_can') || !current_user_can('update_plugins')) {
            return false;
        }
        return isset($_GET['force-check']) && is_scalar($_GET['force-check']) && trim((string) $_GET['force-check']) === '1';
    }

    private function hasNegativeCache(): bool
    {
        return function_exists('get_site_transient') && !empty(get_site_transient($this->negCacheKey()));
    }

    private function writeNegativeCache(): void
    {
        if (function_exists('set_site_transient')) {
            set_site_transient($this->negCacheKey(), 1, self::NEGATIVE_CACHE_TTL);
        }
    }

    private function negCacheKey(): string
    {
        return 'wy_upd_neg_' . md5($this->pluginFile);
    }

    private function infoCacheKey(): string
    {
        return 'wy_upd_inf_' . md5($this->pluginFile);
    }

    /**
     * Build plugin_information stdClass from remote JSON or local readme.txt fallback.
     *
     * @param array<string, mixed> $remote
     */
    private function buildInfoObject(array $remote): \stdClass
    {
        $local = $this->readLocalMetadata();
        $info  = new \stdClass();

        $info->name          = isset($remote['name']) && is_string($remote['name']) && $remote['name'] !== ''
            ? $remote['name']
            : ($local['name'] ?: 'WordYeah Captcha');
        $info->slug          = $this->slug;
        $info->version       = isset($remote['version']) && is_string($remote['version']) && $remote['version'] !== ''
            ? trim($remote['version'])
            : $this->version;
        $info->author        = isset($remote['author']) && is_string($remote['author']) && $remote['author'] !== ''
            ? $remote['author']
            : ($local['author'] ?: 'WordYeah Contributors');
        $info->homepage      = isset($remote['homepage']) && is_string($remote['homepage']) && strpos(trim($remote['homepage']), 'https://') === 0
            ? trim($remote['homepage'])
            : $this->homeUrl;
        $info->download_link = isset($remote['download_link']) && is_string($remote['download_link']) && strpos(trim($remote['download_link']), 'https://') === 0
            ? trim($remote['download_link'])
            : '';
        $info->requires      = isset($remote['requires']) && is_string($remote['requires']) && $remote['requires'] !== ''
            ? $remote['requires']
            : $local['requires'];
        $info->tested        = isset($remote['tested']) && is_string($remote['tested']) && $remote['tested'] !== ''
            ? $remote['tested']
            : $local['tested'];
        $info->requires_php  = isset($remote['requires_php']) && is_string($remote['requires_php']) && $remote['requires_php'] !== ''
            ? $remote['requires_php']
            : $local['requires_php'];
        $info->icons         = self::filterHttpsIcons(isset($remote['icons']) && is_array($remote['icons']) ? $remote['icons'] : []);
        $info->banners       = isset($remote['banners']) && is_array($remote['banners']) ? $remote['banners'] : [];
        $info->sections      = isset($remote['sections']) && is_array($remote['sections'])
            ? $remote['sections']
            : ['description' => $local['description']];
        $info->external      = true;

        return $info;
    }

    /**
     * @return array{name: string, author: string, description: string, requires: string, tested: string, requires_php: string}
     */
    private function readLocalMetadata(): array
    {
        $meta = ['name' => 'WordYeah Captcha', 'author' => 'WordYeah Contributors', 'description' => '', 'requires' => '6.0', 'tested' => '6.9', 'requires_php' => '7.4'];
        $readme = $this->pluginDir . '/readme.txt';
        if (is_readable($readme)) {
            $raw = (string) file_get_contents($readme, false, null, 0, 4096);
            if (preg_match('/^Requires at least:\s*(\S+)/mi', $raw, $m) === 1) {
                $meta['requires'] = trim($m[1]);
            }
            if (preg_match('/^Tested up to:\s*(\S+)/mi', $raw, $m) === 1) {
                $meta['tested'] = trim($m[1]);
            }
            if (preg_match('/^Requires PHP:\s*(\S+)/mi', $raw, $m) === 1) {
                $meta['requires_php'] = trim($m[1]);
            }
        }
        $main = $this->pluginDir . '/wordyeah-captcha.php';
        if (is_readable($main)) {
            $head = (string) file_get_contents($main, false, null, 0, 2048);
            if (preg_match('/^\s*\*\s*Description:\s*(.+)$/mi', $head, $m) === 1) {
                $meta['description'] = function_exists('esc_html') ? esc_html(trim($m[1])) : htmlspecialchars(trim($m[1]), ENT_QUOTES, 'UTF-8');
            }
        }
        return $meta;
    }

    /**
     * @param array<string, mixed> $icons
     * @return array<string, string>
     */
    private static function filterHttpsIcons(array $icons): array
    {
        unset($icons['svg']);
        $clean = [];
        foreach ($icons as $k => $url) {
            if (is_string($k) && is_string($url) && strpos(trim($url), 'https://') === 0) {
                $clean[$k] = trim($url);
            }
        }
        return $clean;
    }
}
