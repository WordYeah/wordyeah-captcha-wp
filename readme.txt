=== WordYeah Captcha ===
Contributors: wordyeah
Tags: captcha, anti-spam, proof-of-work, turnstile, woocommerce
Requires at least: 6.0
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 0.3.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Open-source, self-hosted, privacy-first Proof-of-Work CAPTCHA and opt-in comment anti-spam for WordPress with optional Cloudflare Turnstile dual fallback.

== Description ==

WordYeah Captcha adds lightweight, privacy-first human verification and opt-in WordPress comment anti-spam without tracking cookies, external PHP dependencies, or third-party data harvesting.

Product & Source Links:

* Documentation & Homepage: https://wordyeah.com
* Community Support: https://meta.cyberforums.com/c/wenpai/2
* Canonical original source (FeiCode): https://feicode.com/wordyeah/wordyeah-captcha-wp
* Official read-only mirror (GitHub): https://github.com/WordYeah/wordyeah-captcha-wp

Key features:

* **Three Operating Modes**:
  * **WordYeah (Default)**: Self-hosted or cloud WordYeah Proof-of-Work challenge with dual-node failover (`captcha.wenpai.net` and `captcha.wuyan.org`).
  * **Dual Mode**: Cloudflare Turnstile primary with automatic 3.5-second client fallback to WordYeah when Turnstile is unreachable or slow.
  * **Turnstile Mode**: Pure Cloudflare Turnstile verification.
* **Seven Native CAPTCHA Integrations** (each independently toggleable):
  * WordPress Login
  * WordPress Registration
  * WordPress Lost Password
  * WordPress Comments (skips admins optionally; degrades safely to pending moderation on upstream timeout so visitor comment text is preserved)
  * WooCommerce Login, Registration, Lost Password, and Checkout
  * Contact Form 7 (`[wordyeah_captcha]` tag and automatic form injection)
  * WPForms
* **Opt-In WordPress Comment Anti-Spam**:
  * Disabled by default; hooks native WordPress comments only (`preprocess_comment`, `pre_comment_approved`, `comment_post`, `transition_comment_status`, `wp_set_comment_status`).
  * Two privacy tiers: default local-hash-only mode (`L0`, zero raw comment text or PII transmitted) and opt-in redacted community defense mode (`L1`).
  * Hard 1.5-second fail-open timeout, 30-second circuit breaker, inline moderation badges in the WordPress Comments list, and bidirectional `spam` / `ham` correction feedback.
* **Anti-Lockout Safety & Escape Hatch**:
  * Safely skips blocking when the active engine keys are not configured yet (never locks out `wp-login.php` on fresh activation) and shows an admin-only setup notice.
  * Supports `WORDYEAH_CAPTCHA_BYPASS` in `wp-config.php` as an emergency escape hatch for login/authentication forms.
* **Silent Behavior Guard**: Accessible off-screen honeypot field and HMAC-signed form render timestamp check (blocks sub-800ms automated submissions before backend verification).
* **Customizable Appearance & Strict CSP Support**: Custom brand label (or empty string for white-label), `--wy-accent` color override, `--wy-radius` corner radius override, zero inline admin scripts, and `wordyeah_captcha_script_nonce` filter support.
* **Diagnostics, Real 7-Day Stats & Lightweight Updater**: One-click AJAX endpoint health check (including Anti-Spam when enabled), 7-day rolling counters stored in `wp_options`, optional data retention on uninstall, and a zero-dependency updater for `https://updates.wenpai.net`.

== Installation ==

1. Upload the `wordyeah-captcha` folder to `/wp-content/plugins/` or install the release ZIP from Plugins > Add New.
2. Activate the plugin through the Plugins menu in WordPress.
3. Click Settings from the Plugins list or navigate to Settings > 无言验证 (WordYeah Captcha) to enter your site key and secret key.
4. Open the Diagnostics tab and run the connectivity test to verify endpoints before relying on protection.

== Frequently Asked Questions ==

= Does WordYeah Captcha require Composer or external PHP libraries? =

No. The plugin has zero runtime Composer or UI framework dependencies and uses standard WordPress HTTP and option APIs.

= Will activating the plugin without keys lock me out of wp-login.php? =

No. When the active mode lacks a required site key or secret key, WordYeah Captcha skips rendering and blocking and shows an administrator-only setup reminder.

= How can I temporarily bypass verification if I get locked out due to misconfigured keys? =

Add `define( 'WORDYEAH_CAPTCHA_BYPASS', true );` to your `wp-config.php` file to bypass CAPTCHA verification on login and authentication forms, then remove the constant once resolved.

= Can I configure keys via wp-config.php? =

Yes. You may define `WORDYEAH_CAPTCHA_MODE`, `WORDYEAH_CAPTCHA_SITEKEY`, `WORDYEAH_CAPTCHA_SECRET`, `WORDYEAH_CAPTCHA_VERIFY_URL`, `WORDYEAH_CAPTCHA_WIDGET_URL`, `WORDYEAH_CAPTCHA_ISSUE_URL`, `WORDYEAH_CAPTCHA_FALLBACK_ENDPOINT`, `WORDYEAH_TURNSTILE_SITEKEY`, `WORDYEAH_TURNSTILE_SECRET`, `WORDYEAH_ANTISPAM_ENABLED`, `WORDYEAH_ANTISPAM_ENDPOINT`, `WORDYEAH_ANTISPAM_API_KEY`, and `WORDYEAH_ANTISPAM_PRIVACY_MODE`. Locked fields are clearly marked in the settings screen.

= How do I pass a Content-Security-Policy nonce to inline scripts? =

Use the `wordyeah_captcha_script_nonce` filter to return the active request nonce string.

== Changelog ==

= 0.3.0 =
* Added opt-in WordPress comment Anti-Spam integration (`src/Integrations/AntiSpam.php`, `src/AntiSpamClient.php`, `src/AntiSpamPrivacy.php`) connecting to a user-configured `/v1/antispam/check` and `/v1/antispam/feedback` endpoint (disabled by default; currently hooks WordPress native comments).
* Enforced local-hash-only zero-plaintext privacy (`L0`) by default with opt-in community defense (`L1`), local HMAC-SHA256 /24 IPv4 and /64 IPv6 prefix hashing, email SHA-256 hashing, 1.5-second fail-open timeout, and 30-second circuit breaker.
* Added bidirectional `spam` / `ham` admin feedback hooks (`transition_comment_status`, `wp_set_comment_status`) and inline Anti-Spam decision/reason badges in the WordPress Comments list.
* Added zero-key anti-lockout fail-open protection across all integrations and `Verifier`, emergency `WORDYEAH_CAPTCHA_BYPASS` constant, and aligned `Options::DEFAULT_VERIFY_URL` to `https://captcha.wenpai.net/v1/siteverify`.
* Added zero-dependency `updates.wenpai.net` updater (`src/Updater.php`) with HTTPS validation, negative caching, 404 local fallback, and `wenpai_updater_override` yield; added full `gettext` i18n (`wordyeah-captcha`) and `languages/wordyeah-captcha.pot`.
* Extracted all admin JavaScript into `assets/admin.js`, removed inline admin styles for strict CSP compliance, humanized Chinese labels and error messages, added inline reset confirmation, dirty-form tab guard, `wp-config.php` constant lock badges, collapsible custom node URLs, `plugin_action_links` Settings shortcut, `keep_data_on_uninstall` option with `_wy_antispam_*` comment meta cleanup, and `wordyeah_captcha_active_forms` coexistence filter.

= 0.2.2 =
* Security: Fail closed when verification token is missing while upstream is healthy (preventing empty-token bypass under default fail-open login settings).
* Security: Escaped admin diagnostics output via DOM textContent instead of innerHTML.
* Fixed WooCommerce login double-verification via in-memory per-request guard and hooked WooCommerce lost-password form widget rendering.
* Upgraded embedded widget (`assets/js/wordyeah-challenge.js`) to v0.9.4 with `wordyeah-pow-v2`, pure-JS SHA-256 HTTP fallback, Shadow DOM, silent CSP worker fallback, and WCAG 2.2 AA.
* Fixed HealthCheck (`POST` to `/v1/public/challenge/issue` and strict invalid-secret detection), multi-form/WooCommerce AJAX re-rendering, CF7/WPForms post-submit widget reset, wp-admin comment quick-reply and REST comment handling, strict-types null guards, WP-CLI/App Password support, and Multisite uninstall cleanup.

= 0.2.1 =
* Added AI Agent authentication header passthrough (`X-WordYeah-Agent-Pass`, RFC 9421 `Signature` + `Signature-Input`, and optional `Signature-Agent`) to `/v1/siteverify` with CRLF and control-byte sanitization, allowing verified agents to authenticate even without a browser captcha token.
* Added `principal_type`, `agent_id`, and `auth_method` parsing with `wordyeah_captcha_allow_verified_agent` policy filter (returning explicit `WP_Error` on rejection) and `wordyeah_captcha_verified_agent` action hook.
* Added semantic action binding (`data-action` on rendered widgets and `expected_action` in `/v1/siteverify` payloads) across `CoreAuth` (`wp_login`, `wp_register`, `wp_lostpassword`), `Comments` (`wp_comment`), `WooCommerce` (`woo_login`, `woo_register`, `woo_checkout`), `ContactForm7` (`cf7_submit`), and `WPForms` (`wpforms_submit`).

= 0.2.0 =
* Upgraded bundled widget (`assets/js/wordyeah-challenge.js`, 8.05 KB raw) with dual-node failover, inline Blob Web Worker PoW solver, WCAG 2.1 AA accessibility, and Fail-Open L1 degradation.
* Added `fallback_endpoint` option (auto-pairing `captcha.wenpai.net` and `captcha.wuyan.org`, customizable in settings or `WORDYEAH_CAPTCHA_FALLBACK_ENDPOINT`) and `data-fallback-endpoint` + `data-timeout-ms="3500"` widget attributes.
* Added server-side single retry failover (`captcha.wenpai.net/v1/siteverify` <-> `captcha.wuyan.org/v1/siteverify`) with strict 3-second HTTP timeout and lightweight transient circuit breaker (3 consecutive upstream failures open a 60-second circuit for graceful Fail-Open L1).

= 0.1.0 =
* Initial open-source release with WordYeah, Dual, and Turnstile modes, seven native integrations, L1 silent guard, 4-tab admin console, AJAX health check, and 7-day real statistics.
