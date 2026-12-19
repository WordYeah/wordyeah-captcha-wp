=== WordYeah Captcha ===
Contributors: wordyeah
Tags: captcha, anti-spam, proof-of-work, turnstile, woocommerce
Requires at least: 6.0
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 0.3.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Open-source, self-hosted, privacy-first Proof-of-Work CAPTCHA for WordPress with optional Cloudflare Turnstile dual fallback.

== Description ==

WordYeah Captcha adds lightweight, privacy-first human verification to WordPress without tracking cookies or third-party data harvesting.

Source Code & Mirror:

* Canonical original source is hosted on FeiCode: https://feicode.com/wordyeah/wordyeah-captcha-wp
* Official read-only sync mirror on GitHub (`WordYeah` organization): https://github.com/WordYeah/wordyeah-captcha-wp

Key features:

* **Three Operating Modes**:
  * **WordYeah (Default)**: Self-hosted or cloud WordYeah Proof-of-Work challenge.
  * **Dual Mode**: Cloudflare Turnstile primary with automatic 3.5-second client fallback to WordYeah when Turnstile is unreachable or slow.
  * **Turnstile Mode**: Pure Cloudflare Turnstile verification.
* **Seven Native Integrations** (each independently toggleable):
  * WordPress Login
  * WordPress Registration
  * WordPress Lost Password
  * WordPress Comments (skips admins optionally; degrades safely to pending moderation on upstream timeout so visitor comment text is preserved)
  * WooCommerce Login, Registration, and Checkout
  * Contact Form 7 (`[wordyeah_captcha]` tag and automatic form injection)
  * WPForms
* **L1 Silent Guard**: Accessible off-screen honeypot field and HMAC-signed form render timestamp check (blocks sub-800ms automated submissions before backend verification).
* **Customizable Appearance**: Custom brand label (or empty string for white-label), `--wy-accent` color override, `--wy-radius` corner radius override, and CSP `nonce` filter support.
* **Diagnostics and Real 7-Day Stats**: One-click AJAX endpoint health check and real 7-day rolling counters stored in `wp_options`.

== Installation ==

1. Upload the `wordyeah-captcha` folder to `/wp-content/plugins/` or install the release ZIP from Plugins > Add New.
2. Activate the plugin through the Plugins menu in WordPress.
3. Navigate to Settings > WordYeah Captcha to configure your operating mode, keys, and protected forms.

== Frequently Asked Questions ==

= Does WordYeah Captcha require Composer or external PHP libraries? =

No. The plugin has zero runtime Composer dependencies and uses standard WordPress HTTP and option APIs.

= Can I configure keys via wp-config.php? =

Yes. You may define `WORDYEAH_CAPTCHA_MODE`, `WORDYEAH_CAPTCHA_SITEKEY`, `WORDYEAH_CAPTCHA_SECRET`, `WORDYEAH_CAPTCHA_VERIFY_URL`, `WORDYEAH_CAPTCHA_WIDGET_URL`, `WORDYEAH_CAPTCHA_ISSUE_URL`, `WORDYEAH_CAPTCHA_FALLBACK_ENDPOINT`, `WORDYEAH_TURNSTILE_SITEKEY`, and `WORDYEAH_TURNSTILE_SECRET`.

= How do I pass a Content-Security-Policy nonce to inline scripts? =

Use the `wordyeah_captcha_script_nonce` filter to return the active request nonce string.

== Changelog ==

= 0.3.0 =
* Added built-in Akismet-class WordYeah Anti-Spam integration (`src/Integrations/AntiSpam.php`, `src/AntiSpamClient.php`, `src/AntiSpamPrivacy.php`) supporting WordPress comments, Contact Form 7, WPForms, and WooCommerce reviews via `https://api.wordyeah.com/v1/antispam/check`.
* Enforced L0 zero-raw-text privacy by default (with selectable L0/L1/L2 tiers in Settings > WordYeah Captcha), local HMAC-SHA256 /24 IP & email hashing, and strict `fail-open` degradation to moderation hold so legitimate comments are never lost.
* Added bidirectional `spam` / `ham` feedback hooks (`spam_comment`, `unspam_comment`, `transition_comment_status`) reporting site moderator corrections back to the WordYeah cross-site reputation engine.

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
