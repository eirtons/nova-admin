# AGENTS.md

`inova/nova-admin` 是多站点复用的通用后台与前台基座 Composer 包（PHP `~8.2.0` + Laravel 12 + Filament 5 + Orchestra Testbench 10），不内置具体站点业务与密钥。

> 凡测试已守住的契约（`ConfigMergeTest` 深合并规则、`AdComponent`/`SeoComponent`、协议目标校验、`DoctorCommand`、`SitemapService` 5 万条/50MB 上限与优先级、`EdgeCacheService`、`StaticPage` 占位符与 `frontend.except`、安装命令等），直接跑 `vendor/bin/phpunit` 验证，不在此重复。

## 仅靠自动化抓不到的核心判断

1. **配置合并与向下兼容红线**
   - 宿主 `config/nova-admin.php` 只写差异，由 `NovaAdminServiceProvider::mergeConfig` 合并：关联数组逐键递归、列表整体替换、空数组忽略、非布尔键写 `false` 删除（布尔键 `false` 为普通关闭）。
   - 修改 `ad_positions`、`ads_protocol.position_map`、`ad_layout_positions`、`static_pages` 或默认配置键前，必须评估所有下游站点升级 `composer update` 后的静默继承与配置缓存（`configurationIsCached()` 时跳过合并）影响。

2. **webdeploy 协议与导出契约不可破坏**
   - `ads:import-site-ad-config` 依赖协议版本与 `position_map`（协议键带下划线如 `home_banner_1`，包内不带如 `home_banner1`），事务落库 `ad_spots` 并通过 `PublicTextFileService` 原子写入 `ads.txt`；`nova-admin:site-ops` 处理 `robots_txt` / `ads_txt` / `SwitchableSitePreset`。
   - 两条命令的 stdout marker（`__SITE_AD_CONFIG_RESULT_BEGIN__...__END__`、`__SITE_OPS_RESULT_BEGIN__...__END__`）、非零退出码及部件独立成败语义由 `webdeploy` 强解析，禁止擅改；新增预设机制须兼容 `nova-admin:export-site-presets` 与 `site-presets.json`。

3. **无会话前台与多层缓存联动**
   - `nova.public` 中间件组（`SubstituteBindings` + `CacheablePage`）、`/{staticPageSlug}`、`ads.txt`、`robots.txt`、`sitemap.xml` 刻意脱离 `web` 会话组，避免下发 `Set-Cookie` 导致 Cloudflare 拒绝边缘缓存。
   - 任何写入前台可见数据的路径（广告位、站点设置、静态页、公开文本）必须调用 `EdgeCacheService::purgeLater()`（请求/命令/队列任务结束合并清，仅在非 `local`/`testing` 生效）；改动 `StaticPage` 须同步清理 `SitemapService` 缓存。

4. **视图、资源与传输层边界**
   - 静态页正文存储 `{{site_name}}` / `{{site_description}}` / `{{contact_email}}` 占位符并在输出时替换，不要写死站点值；`AdLayoutHead` 固定最后输出 `global_head`（`enabled=false` 时仍保留），`AdLayoutBody` 不套居中容器。
   - `ensureLivewireAssetsPublished()` 仅镜像 `vendor/livewire/livewire/dist` 到 `public/vendor/livewire`，Filament 资产仍走其自身发布命令；HSTS 统一由 Nginx 下发，禁止在包内重新引入应用层 HSTS 中间件。

5. **联调、发版与验收**
   - 本地改包通过同级 `../nova-package-demo` 实时联调（或下游 `composer dev:link`），发版时更新 `CHANGELOG.md` 并打 `v*` tag；禁止提交真实 token/测试站点数据。
   - 交付前必须 `vendor/bin/phpunit` 全绿（不放宽断言）。
