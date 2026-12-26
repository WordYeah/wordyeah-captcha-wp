# 无言验证 WordPress 插件（WordYeah Captcha）

开源、可自托管、零第三方运行时依赖的 WordPress 人机验证与评论反垃圾插件，支持无言工作量证明（Proof-of-Work）验证、Cloudflare Turnstile 双模自动切换，以及面向 WordPress 原生评论的可选反垃圾与双向纠偏。

- **当前版本**：v0.3.0
- **开源协议**：GPLv2 or later
- **运行要求**：WordPress 6.0+、PHP 7.4+（零 Composer 依赖，直接调用 WordPress 原生 HTTP 与选项接口）

## 核心能力

1. **三种人机验证模式**
   - **无言验证（默认）**：基于工作量证明的无追踪人机验证，默认对接双活云节点（`captcha.wenpai.net` 与 `captcha.wuyan.org`），也支持切换为私有自托管节点。
   - **双模自动切换**：以 Cloudflare Turnstile 为主，超时（默认 3.5 秒）或不可达时前端自动切回无言验证。
   - **纯 Turnstile 模式**：仅使用 Cloudflare Turnstile。
2. **七大表单原生集成**
   - WordPress 核心表单：登录、注册、找回密码、原生评论（支持管理员免校验与超时转待审）。
   - 第三方表单：WooCommerce（登录、注册、找回密码、结账）、Contact Form 7（`[wordyeah_captcha]` 短代码标签与自动注入）、WPForms。
3. **防锁死与高可用容灾**
   - **零密钥安全放行**：首次启用未填写站点公钥或服务端密钥时自动跳过拦截，绝不锁死 `wp-login.php`，并在后台向管理员展示配置提示。
   - **应急逃生开关**：支持在 `wp-config.php` 中定义 `define( 'WORDYEAH_CAPTCHA_BYPASS', true );` 临时跳过登录与认证表单验证。
   - **双节点自动容灾与熔断**：服务端校验强制 3 秒超时、自动向配对节点重试一次，连续 3 次上游失败自动开启 60 秒熔断降级。
4. **可选 WordPress 评论反垃圾**
   - 默认关闭，仅作用于 WordPress 原生评论，支持 1.5 秒超时自动放行与 30 秒熔断保护。
   - 提供两档隐私保护模式：「仅本地摘要」（默认，本地生成匿名特征不发送评论正文）与「云端脱敏联防」（显式开启，远端入库前自动抹除个人敏感信息）。
   - 在 WordPress 后台「评论」列表展示简洁判定标签与拦截理由；管理员标记垃圾或恢复批准时自动回传纠偏信号。
5. **标准生态与运维友好**
   - 内置轻量零依赖更新器（对接 `https://updates.wenpai.net`，支持 `wenpai_updater_override` 让权给文派云桥集中更新）。
   - 支持 13 个 `wp-config.php` 常量覆盖，并在后台输入框自动标注常量锁定状态。
   - 严格 CSP 友好（后台零内联脚本，前台支持 `wordyeah_captcha_script_nonce` 过滤器）。
   - 完整 `gettext` 国际化支持（文本域 `wordyeah-captcha`，附标准 `languages/wordyeah-captcha.pot`）。

## 快速安装与配置

1. 下载发布包 `wordyeah-captcha.zip`，在 WordPress 后台「插件 → 安装新插件 → 上传插件」中安装并启用。
2. 在插件列表点击「设置」，或前往「设置 → 无言验证」。
3. 选择验证模式，填写对应引擎的「站点公钥」与「服务端密钥」并保存。
4. 切换到「连通与统计」标签页，点击「测试接口连通」，确认签发与校验接口均返回正常。
5. （可选）前往「防护范围」按需勾选受保护表单，或开启「无言评论反垃圾」。

### 通过 `wp-config.php` 集中配置

支持在 `wp-config.php` 中定义以下常量强制锁定配置：

- `WORDYEAH_CAPTCHA_MODE`（`wordyeah` / `dual` / `turnstile`）
- `WORDYEAH_CAPTCHA_SITEKEY`、`WORDYEAH_CAPTCHA_SECRET`
- `WORDYEAH_CAPTCHA_WIDGET_URL`、`WORDYEAH_CAPTCHA_ISSUE_URL`、`WORDYEAH_CAPTCHA_FALLBACK_ENDPOINT`、`WORDYEAH_CAPTCHA_VERIFY_URL`
- `WORDYEAH_TURNSTILE_SITEKEY`、`WORDYEAH_TURNSTILE_SECRET`
- `WORDYEAH_ANTISPAM_ENABLED`、`WORDYEAH_ANTISPAM_ENDPOINT`、`WORDYEAH_ANTISPAM_API_KEY`、`WORDYEAH_ANTISPAM_PRIVACY_MODE`
- `WORDYEAH_CAPTCHA_BYPASS`（设为 `true` 时临时跳过登录与认证表单验证，用于紧急解锁后台）

## 相关链接

- 产品主页与文档：[https://wordyeah.com](https://wordyeah.com)
- 社区支持：[https://meta.cyberforums.com/c/wenpai/2](https://meta.cyberforums.com/c/wenpai/2)
- 原创源码仓库（FeiCode）：[https://feicode.com/wordyeah/wordyeah-captcha-wp](https://feicode.com/wordyeah/wordyeah-captcha-wp)
- GitHub 官方只读镜像：[https://github.com/WordYeah/wordyeah-captcha-wp](https://github.com/WordYeah/wordyeah-captcha-wp)
- 无言验证服务端仓库：[https://feicode.com/wordyeah/wordyeah-captcha](https://feicode.com/wordyeah/wordyeah-captcha)
