# WordYeah Captcha for WordPress 架构说明

## 1. 定位与技术栈

`wordyeah-captcha-wp`（仓库 `wordyeah/wordyeah-captcha-wp`，插件版本 `0.1.2`）是无言验证（WordYeah Captcha）的 WordPress 官方客户端插件，为 WordPress 原生认证、评论、WooCommerce、Contact Form 7 与 WPForms 提供隐私优先、可自托管的 Proof-of-Work（PoW）人机验证，并支持与 Cloudflare Turnstile 组成双引擎回退。

核心运行环境与技术栈：

- **语言与平台**：PHP 7.4+、WordPress 6.0+，采用 GPLv2 or later 开源协议（见 `LICENSE`、`NOTICE` 与 `wordyeah-captcha.php` 插件头）。
- **零外部依赖**：生产代码不使用 Composer 依赖目录，由 `wordyeah-captcha.php` 内置 `spl_autoload_register` 按 PSR-4 规则映射 `WordYeah\Captcha\` 至 `src/`。
- **前端与后台资产**：前台挑战交互使用原生脚本 `assets/js/wordyeah-challenge.js`，后台 400 字重纸墨风控制台使用 `assets/admin.css`，无外部构建链。
- **更新与源码真源**：原创真源托管于 FeiCode，插件头声明 `Update URI: https://updates.wenpai.net/plugins/wordyeah-captcha`。

## 2. 模块化目录地图（<=500L 重构后）

在提交 `d63d9a4` 完成 `<=500L` 模块化重构后，仓库全部 16 个核心 PHP 文件合计 2,714 行，单文件均不超过 374 行。原超长后台控制台已拆分为 `src/Admin/SettingsPage.php` 与 `src/Admin/SettingsDiagnosticsTrait.php`。

### 2.1 入口与核心服务层

| 文件路径 | 行数 | 职责说明 |
| --- | --- | --- |
| `wordyeah-captcha.php` | 45 | 插件主入口：声明版本与路径常量、注册 PSR-4 自动加载，在 `plugins_loaded` 启动单例 |
| `uninstall.php` | 20 | 卸载清理脚本：删除单站及多站点下的 `wordyeah_captcha_settings` 与 `wordyeah_captcha_stats_7d` |
| `src/Plugin.php` | 91 | 单例装配根：初始化 `Options`、`L1Guard`、`Verifier`、`WidgetRenderer`，挂载 5 个集成与后台页 |
| `src/Options.php` | 273 | 配置仓储与清洗：管理 `wordyeah_captcha_settings` 选项、三种验证模式（`wordyeah`、`dual`、`turnstile`）及默认接口路径 |
| `src/L1Guard.php` | 157 | 零外部请求 L1 本地防护：隐藏蜜罐字段 `wy_hp_website`、渲染时间戳 `wy_render_ts` 与 HMAC 签名 `wy_render_sig`（24 小时有效） |
| `src/Verifier.php` | 290 | 服务端核验器：调用无言验证或 Turnstile `siteverify`（超时 3 秒），使用 `wy_tok_` 前缀 Transient（300 秒 TTL）拦截重放 |
| `src/WidgetRenderer.php` | 243 | 前端组件渲染与资源入队：输出挑战容器、L1 隐藏字段与按需加载的 Turnstile 显式脚本 |
| `src/HealthCheck.php` | 145 | 上游连通性探针（超时 3 秒）：检测无言验证端点可达性与配置合法性 |
| `src/Stats.php` | 140 | 近 7 天滚动统计聚合（`wordyeah_captcha_stats_7d`）：按天统计通过、拒绝、蜜罐/极速拦截与超时降级 |

### 2.2 后台控制台与表单集成层

| 文件路径 | 行数 | 职责说明 |
| --- | --- | --- |
| `src/Admin/SettingsPage.php` | 374 | 后台 4 标签设置控制台：菜单注册（`wordyeah-captcha`）、设置项保存、样式入队及 AJAX 处理入口 |
| `src/Admin/SettingsDiagnosticsTrait.php` | 240 | 新拆诊断 Trait（由 `src/Admin/SettingsPage.php` 通过 `require_once` 加载）：渲染近 7 天统计条、SVG 趋势图、连通检测卡片与通用表单控件 |
| `src/Integrations/CoreAuth.php` | 164 | WordPress 原生登录、用户注册与找回密码表单集成 |
| `src/Integrations/Comments.php` | 156 | WordPress 评论表单渲染与提交前核验、审核状态过滤 |
| `src/Integrations/WooCommerce.php` | 157 | WooCommerce 登录、注册与结账提交核验 |
| `src/Integrations/ContactForm7.php` | 118 | Contact Form 7 自定义标签注册、表单注入与提交校验 |
| `src/Integrations/WPForms.php` | 101 | WPForms 提交按钮前渲染与字段校验 |

### 2.3 资产、脚本、测试与合规文档

- **前端与样式**：`assets/js/wordyeah-challenge.js`、`assets/admin.css`。
- **测试与预览**：`tests/run-tests.php`（零数据库离线全量单测）、`tests/render-preview.php`（后台设置页离线渲染预览）。
- **打包与 CI**：`scripts/build-zip.sh`、`.github/workflows/ci.yml`、`.github/workflows/release.yml`。
- **说明与合规文档**：`README.md`、`readme.txt`、`PRIVACY.md`、`SECURITY.md`、`LICENSE`、`NOTICE`。

## 3. 核心入口与数据流

### 3.1 启动装配与 Hook 矩阵

插件由 `wordyeah-captcha.php` 在 `plugins_loaded` 触发 `WordYeah\Captcha\Plugin::instance()->boot()`，内部通过 `$booted` 幂等锁避免重复注册。各模块挂载的 WordPress 钩子如下：

| 集成 / 控制台文件 | 渲染 / 注册钩子 | 校验 / 动作钩子 | 覆盖场景 |
| --- | --- | --- | --- |
| `src/Integrations/CoreAuth.php` | `login_form`、`register_form`、`lostpassword_form` | `authenticate`（30）、`registration_errors`、`lostpassword_post` | WordPress 原生登录、注册、找回密码 |
| `src/Integrations/Comments.php` | `comment_form_after_fields`、`comment_form_logged_in_after` | `preprocess_comment`、`pre_comment_approved`（99） | 访客与登录用户评论 |
| `src/Integrations/WooCommerce.php` | `woocommerce_login_form`、`woocommerce_register_form`、`woocommerce_review_order_before_submit` | `woocommerce_process_login_errors`、`woocommerce_process_registration_errors`、`woocommerce_checkout_process` | 商城登录、注册与结账下单 |
| `src/Integrations/ContactForm7.php` | `wpcf7_init`、`wpcf7_form_elements`（20） | `wpcf7_validate`（20） | Contact Form 7 表单提交 |
| `src/Integrations/WPForms.php` | `wpforms_display_submit_before` | `wpforms_process_validate` | WPForms 表单提交 |
| `src/Admin/SettingsPage.php` | `admin_menu`、`admin_init`、`admin_enqueue_scripts` | `wp_ajax_wordyeah_captcha_test_connection`、`wp_ajax_wordyeah_captcha_reset_stats` | 仅 `is_admin()` 加载，受 Nonce 与权限校验保护 |

### 3.2 验证数据流与持久化边界

1. **表单渲染阶段**：对应 Integration 调用 `src/WidgetRenderer.php` 输出 PoW 挑战容器，同时嵌入 `src/L1Guard.php` 生成的蜜罐字段（`wy_hp_website`）、时间戳（`wy_render_ts`）、上下文标识（`wy_render_ctx`）与基于 `wp_salt()` 的 HMAC 签名（`wy_render_sig`）。
2. **本地 L1 拦截阶段**：用户提交后先由 `src/L1Guard.php` 校验蜜罐是否被填充、提交耗时是否异常或签名是否过期（超过 24 小时），命中则直接拦截并计入统计，不消耗上游接口。
3. **远端核验与防重放阶段**：通过 L1 后交由 `src/Verifier.php` 检查防重放 Transient（`wy_tok_` 前缀，300 秒 TTL），随后在 3 秒超时限制内向无言验证端点（默认 `/_challenge/issue` 与 `/_challenge/widget.js`）或 Turnstile `siteverify` 发起校验。
4. **核验结果状态码（`src/Verifier.php`）**：
   - `pass`：上游核验通过，写入短期防重放 Transient 并放行表单提交。
   - `fail`：挑战未通过或签名无效，拦截提交并计入 `rejected`。
   - `missing`：请求缺少挑战令牌，拦截提交并提示用户重新完成验证。
   - `replay`：命中 `wy_tok_*` 防重放缓存，直接拒绝重复提交。
   - `unavailable`：上游超时或网络不可达，在 `dual` 模式下触发备选通道或按配置执行降级放行并计入 `degraded`。
5. **统计与数据读写边界**：核验结果由 `src/Stats.php` 聚合写入 `wordyeah_captcha_stats_7d`；插件不创建自定义数据库表，全部持久化严格限定在以下存储键内：

| 存储类型 | 键名 / 前缀 | 维护文件 | 说明 |
| --- | --- | --- | --- |
| WP Option | `wordyeah_captcha_settings` | `src/Options.php` | 模式、端点地址、密钥与各表单启用开关 |
| WP Option | `wordyeah_captcha_stats_7d` | `src/Stats.php` | 近 7 天按日汇总的通过、拦截与降级计数 |
| WP Transient | `wy_tok_*`（TTL 300 秒） | `src/Verifier.php` | 单次 Token 防重放缓存 |

## 4. 离线验证与测试命令

仓库内置零数据库、零 Composer 依赖的独立测试套件 `tests/run-tests.php`（内含最小 WordPress 运行时 Stub），可直接在本机或 CI 工作流中离线运行：

```bash
# 1. 全量 PHP 语法检查
find src tests wordyeah-captcha.php uninstall.php -name '*.php' -print0 | xargs -0 -n1 php -l

# 2. 运行离线全量单元测试（覆盖 Options、L1Guard、Verifier、Stats 及 5 个表单 Integration）
php tests/run-tests.php

# 3. 验证后台设置页离线渲染预览无报错
php tests/render-preview.php > /dev/null

# 4. 校验所有核心 PHP 文件严格满足 <=500 行约束
wc -l wordyeah-captcha.php uninstall.php src/*.php src/*/*.php

# 5. 构建发布 ZIP 包并执行禁打包路径自检
bash scripts/build-zip.sh
```

CI 与发布自动化入口：

- `.github/workflows/ci.yml`：每次推送与 PR 自动运行 PHP 语法检查、`php tests/run-tests.php` 单元测试与 `scripts/build-zip.sh` 打包自检。
- `.github/workflows/release.yml`：打版本标签后自动构建并上传白名单 ZIP 包至 Release。

## 5. 发版前检查与回滚提示

### 5.1 发版前必检项

- **版本号三处一致**：发版前必须同步检查 `wordyeah-captcha.php` 头部 `Version`、`WORDYEAH_CAPTCHA_VERSION` 常量以及 `readme.txt` 中的 `Stable tag`，确认一致后再打 Tag 触发 `.github/workflows/release.yml`。
- **白名单打包红线**：统一使用 `scripts/build-zip.sh` 生成发布压缩包，脚本仅白名单复制 `wordyeah-captcha.php`、`uninstall.php`、`readme.txt`、`LICENSE`、`NOTICE`、`PRIVACY.md`、`SECURITY.md`、`src/` 与 `assets/`，并自动校验压缩包不含 `.git`、`tests`、`scripts`、`dist`、`node_modules`、`vendor` 或 `.DS_Store`。
- **Trait 文件同步部署**：`src/Admin/SettingsPage.php` 依赖同目录 `src/Admin/SettingsDiagnosticsTrait.php`（显式 `require_once`），手工增量覆盖时必须确保两文件同步更新。
- **连通性预检**：升级后进入后台设置页点击连通检测（调用 `src/HealthCheck.php`），确认上游 PoW 端点返回正常且前端挑战组件可正常加载 `assets/js/wordyeah-challenge.js`。

### 5.2 回滚提示

- **无损降级与代码回退**：插件无自定义数据库表结构变更；线上如遇验证异常或站点兼容问题，可先在后台将模式切为备选引擎或关闭受影响表单的验证开关，或直接用上一版本发布包覆盖插件目录完成回滚。
- **禁止通过卸载回滚**：切勿通过 WordPress 后台“删除插件”操作回滚，否则会触发 `uninstall.php` 清空 `wordyeah_captcha_settings` 与 `wordyeah_captcha_stats_7d`。
