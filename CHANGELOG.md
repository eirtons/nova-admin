# 更新日志

本文件记录 `inova/nova-admin` 每个版本的对外变更。格式参考 [Keep a Changelog](https://keepachangelog.com/zh-CN/1.1.0/)，版本号遵循语义化版本。

新增条目写在「未发布」下，打 tag 时整段移到新版本标题下。

## [未发布]

## [2.22.2] - 2026-12-31
### 修复
- 批量治理在覆盖历史 301 前定位原内容，避免通过别名执行 410 时漏下线原文，或改写 301 时误下线新目标。预检和执行共用相同的判定。

## [2.22.1] - 2026-12-31
### 修复
- URL 规则在事务中直接读取当前连接，最外层提交后切换缓存键。回滚不发布临时结果，延迟返回的旧请求无法覆盖新规则。内存快照仅在当前请求或队列任务内复用。
- 合并两份默认 500 页，沿用宿主视图优先级和原有视图命名空间，标题与 HTTP 500 一致。

## [2.22.0] - 2026-12-31
### 新增
- 新增宿主 PHPUnit 检查接口 `Testing\PackageBoundary::violations()`，检查重复的 URL 治理、模型钩子、默认错误页和包内代码。安装 nova-rewrite 的宿主还会检查定时上线、状态枚举与已知转发包装。
- 仅在测试中静态读取源码，报告文件、行号与复用建议。接入方法及检测边界见 README。

## [2.21.0] - 2026-12-31
### 新增
- 内容模型可挂载 `SyncsUrlRules`，统一处理上线清理、可见内容改址 301、撤回清除入链与删除 410。永久下线或复写合并可通过 `preserveIncomingRedirects()` 留存入链供后续处理。
- 提供无数据库依赖的 500 错误页，优先使用宿主自己的错误页。

### 修复
- 撤销治理时跳过已上线内容，能取得当前路径时校验其与规则源址一致。批量操作结束恢复外层静默状态。
- 按原始持久化状态和路径处理删除，兼容历史带尾斜杠的文件型路径规则。

## [2.20.0] - 2026-12-31
### 新增
- URL 治理服务及其 Facade 开放 `pathVariants()`、`removeSourceRules()` 和 `removeRedirectsTargeting()`，恢复内容和清理历史跳转时统一处理尾斜杠变体。
- `UrlRule::invalidate()` 统一处理模型变更和批量清理后的缓存失效，沿用静默批处理约定。

## [2.19.2] - 2026-12-31
### 修复
- `UrlGovernanceService`（及 `UrlGovernance` Facade）下沉 `recordGone(string|iterable $paths, string $reason = 'deleted')`：按 `pathVariants()` 跳过已有 301 规则（含历史无尾斜杠变体）、批量写入 410 并同步将指向这些路径的历史 301 规则转为 410，全程尊重 `UrlRule::$muted` 并统一失效规则缓存；`RecordsGoneOnDelete` 直接复用该方法，消除删稿遗留 `301 → 410` 死跳转与宿主重复补偿代码。

## [2.19.1] - 2026-12-31
### 修复
- `UrlGovernanceService` 批量 `preview()` / `apply()`（及单条 `saveRule()`）抽取 `pathVariants()` 与 `upsertRuleByVariants()`，先删多余尾斜杠变体行再更新留存行以杜绝 UNIQUE 冲突；`preview()` 合并历史 `url_rules`（先剔除本批覆盖源路径）统一完成跨批多跳链自动拍平、跨库环路与历史 410 目标阻断及最终目标存活校验；历史 301 拍平与转 410 同步按路径变体匹配。
- `UrlGovernanceService::revokeRules()` 调用 `ContentAdapter::$restore` 时仅在返回值 `!== false` 时递增 `restored` 计数，向下兼容 `void`/`null` 回调并支持宿主守卫拒绝恢复时避免通知谎报。
- `UrlGovernanceService::runLinkRewrite()` 支持 `excludedMatchKeys` 参数，`preview()` 在 `retire_content = true` 时自动排除本批待下线源文章自身，使预检内链统计与实际 `apply()` 完全一致。
- `UrlRuleResource` 单条编辑表单锁定 `source_path` 只读并补充操作提示，`EditAction::using` 直接读取 `$record->source_path`，避免禁用字段缺键报错。

## [2.19.0] - 2026-12-31
### 新增
- `UrlGovernanceService`（及 `UrlGovernance` Facade）新增 `isGoverned(string $pathOrUrl): bool` 与请求内规则映射缓存（`forgetCache()` 同步清空）；`SitemapService::generate()` 复用 `isGoverned()` 统一过滤已治理路径。
- `ContentAdapter` 与 `UrlGovernance::registerEloquent()` 新增可选回调 `afterLinkRewrite`（仅在 `! $dryRun` 且实际改写 `≥1` 条记录时于 `apply()` 事务提交后触发，供宿主精准清理正文渲染缓存）与 `restore`（撤销规则时联动恢复站内内容，配套 `supportsRestore()` 与 `revokeRules()`）。
- `UrlRuleResource` 单条与批量撤销动作统一接入 `UrlGovernanceService::revokeRules()`，当站点注册了 `restore` 回调时确认弹窗提供默认开启的「同步恢复站内对应内容」开关，并自动重建 Sitemap 与排队清理边缘缓存。
- `nova-admin:doctor` 新增 4 项零数据库连接门禁：尾斜杠 URL 生成器与 `url_governance.trailing_slash` 一致性（ERROR）、关闭包内 Sitemap 未接 `SiteOpsPage::rebuildSitemapUsing()`（存在 `/sitemap.xml` 路由判 ERROR，否则 WARN）、存在业务模型未注册 `ContentAdapter`（默认 WARN，`--strict` 升 ERROR，可通过新增配置 `url_governance.expect_content_adapters => false` 静音）、启用 URL 治理时 `ad_disabled_views` 必含 `errors::410` 与 `nova-admin::errors.410`（ERROR）。
- `resources/stubs/nova-admin.php` 增补 `url_governance` 与 `sitemap` 差异配置注释示例。

### 优化
- `SiteOpsPage::rebuildSitemapUsing(?Closure $callback, bool $managesEdgeCache = false)` 支持透传 `$purgeEdgeCache` 并新增 `hasCustomRebuildSitemap()`：默认 `managesEdgeCache = false` 时由包层兜底单清 `/sitemap.xml` 边缘缓存，多文件分片站可传 `managesEdgeCache: true` 自行接管且向后兼容既有 0 参回调。
- `UrlGovernanceService::rulesMap()` 构建与读取缓存时按当前 `url_governance.trailing_slash` 动态归一化非空 `target_path`，消除存量历史 301 规则尾斜杠两跳。
- `UrlRuleResource` 单条编辑保存成功后若启用或接入了 Sitemap 重建，同步调用 `SiteOpsPage::runRebuildSitemap(purgeEdgeCache: false)` 立即刷新静态/包内 Sitemap。

### 修复
- `UrlRule::saved` / `deleted`（非 `$muted` 且 `sitemap.enabled = true` 时）同步调用 `SitemapService::forget()`，修复单条增删改规则导致 Sitemap 缓存滞后问题。
- `UrlGovernanceService::saveRule()` 补齐间接环路拦截（2/3 跳及历史环）、多跳目标自动拍平与指向 410 死链阻断，并兼容历史带/不带尾斜杠变体。
- `NovaAdminServiceProvider::mergeConfig()` 兼容包内默认值为 `null` 的可空布尔配置键（如 `url_governance.expect_content_adapters`）在宿主写 `false` 时保留该值而非删除键。

## [2.18.5] - 2026-12-31
### 优化
- `SitemapService::generate()` 在 `url_governance.enabled` 开启时按 `url_rules` 规则映射自动过滤已登记的 301 / 410 路径（忽略大小写与尾斜杠差异），防止宿主未注册内容适配器或仅写单条规则时 Sitemap 与重定向/下线状态冲突。
- `SiteOpsPage::runRebuildSitemap()` 走包内 `SitemapService` 时默认同步调用 `EdgeCacheService::purgeUrls()` 单点清理 `/sitemap.xml` 边缘缓存；`UrlGovernanceService::apply()` 在后续执行整站清缓存时传入 `purgeEdgeCache: false` 避免重复请求 Cloudflare。

## [2.18.4] - 2026-12-30
### 修复
- `RecordsGoneOnDelete::isLiveForUrlGovernance()` 兼容 PHP 原生 `\BackedEnum` 解包，修复宿主模型将 `status` cast 为枚举后删除已发布内容时因严格字符串比较恒为 `false` 而静默跳过 410 `url_rules` 写入的问题，并同步更新 `UrlGovernanceTest` 示例与回归测试。

## [2.18.3] - 2026-12-26
### 优化
- `EdgeCacheService` 对自动延迟触发的 `flushPending()` 增加按站点 `host` 的冷却节流（`cloudflare.auto_purge_cooldown`，默认 `60` 秒；显式 `purge_edge_cache(..., now: true)` 与 `nova-admin:purge-edge-cache` 不受限），减少连续队列任务与多站并发撞 Cloudflare `purge_cache` HTTP 429 的概率。
- `EdgeCacheService::zoneId()` 在 Cloudflare API 正常返回但账号下不存在对应域名 Zone 时负缓存 24 小时（`cloudflare.missing_zone_ttl`，默认 `86400` 秒；接口异常不负缓存），消除未接入当前 Cloudflare 账号的站点在每次内容变更时重复逐级查询 `/zones` 的无效请求。

## [2.18.2] - 2026-12-26
### 修复
- `AdPerformanceHints` 在向 `Illuminate\Http\Response` 写回修改后的 HTML 字符串时保留原始 `View` 实例（`$response->original`），修复注入 `speculationrules` / 广告预连标签后下游宿主测试调用 `assertViewHas()` / `assertViewIs()` 报 `The response is not a view` 的问题。
- `composer.json` 配置 `config.audit.block-insecure = false`（移除无效 `conflict` 块），修复无 `composer.lock` 的 PHP 8.2 CI 环境在 Composer 2.9+ 默认拦截旧版 `openspout` 时无法安装依赖的问题。

## [2.18.1] - 2026-12-25
### 修复
- `<x-ad-body>` 居中样式补齐 `.ad iframe` 的 `margin-left/right: auto !important` 及 `.ad [id$="__container__"]` 的 `text-align: center !important`：修复 GAM 广告位同时勾选 `Fluid` 与固定尺寸（如 `300×250`）时，GPT 外层 `__container__` 撑满 `100%` 且默认左对齐、内层 `iframe` 在 PC 与移动端均贴左展示的问题（同时保持 AdSense 自适应 `<ins>` 100% 可用宽度不塌陷）。
- `composer.json` 补充 `conflict: {"openspout/openspout": ">=4.29.0"}`，修复无 `composer.lock` 的 PHP 8.2 CI 环境在解析最新 `filament/actions` 时命中仅支持 PHP ≥8.3 的 `openspout 4.33+` 导致依赖安装失败的问题。

## [2.18.0] - 2026-12-25
### 新增
- `AdPerformanceHints` 新增外部广告 SDK 脚本自动去重（`ad_performance_hints.deduplicate_ad_scripts` 默认 `true`）并扩充主流 SSP 预连白名单（`cdn.pubfuture-ssp.com`、`hb.vntsm.com`、`cdn.snigelweb.com`、`scripts.mediavine.com`、`ads.adthrive.com`），自动剔除 `<head>` 内重复粘贴的相同广告 loader `<script src>` 标签。
- `AdPerformanceHints` 新增零 JS 的原生 MPA 预取规则自动注入（`ad_performance_hints.speculation_rules` 默认 `true`）：在公开 200 HTML `</body>` 前自动注入 `eagerness: moderate` 的 `<script type="speculationrules">`，排除后台、登录、搜索、查询串与 `nofollow` 链接，大幅提速买量访客二次点击而不提前触发广告曝光。
- `config/nova-admin.php` 的 `ad_slot` 新增 `contain` 配置项（默认 `'layout'`），并将 `min_height` 默认值由 `null` 升级为 `'250px'`（按位数组支持 `'default'` 回退键，传 `null` 或 `''` 可关闭），开箱消除全站群内容横幅广告位回填引发的 CLS 跳动与误触风险（`anchor` / `interstitial` 等无包装布局级浮层位不受影响）。

## [2.17.0] - 2026-12-25
### 新增
- `AdPerformanceHints` 新增同源关键资源 103 Early Hints 自动提取（`ad_performance_hints.same_origin_early_hints` 默认 `true`，`max_early_hint_styles` 默认 `4`）：自动从 `<head>` 提取同源 LCP 图片 `preload` 与关键 CSS（排除 `media="print"`、`/vendor/`、`/filament/`），按「同源关键资源 → 宿主既有 Link → 广告预连与脚本预载」顺序去重合并输出 RFC 8288 `Link` 响应头。
- 新增 `NoIndexOutsideProduction` 中间件（默认挂入 `nova.public` 与包内静态页路由，开关 `seo.noindex_outside_production` 默认 `true`）：在非生产环境（`local` / `staging` / `development` 等，不含 `testing`）自动补齐 `X-Robots-Tag: noindex, nofollow`，已有 `X-Robots-Tag` 时保留原值不覆盖。
- `ad-slot.blade.php` 保留 `class="ad"` 并附加 `data-ad-position="{position}"`，新增 `ad_slot.margin` 与 `ad_slot.min_height`（支持全局字符串或按位数组）配置项，减少宿主 publish 覆盖。
- 新增零依赖 500 兜底模板 `nova-admin::errors.500`（不查库、不读配置、自带 `noindex`）。
- `CacheablePage` 新增 `page_cache.query_short_cache` 可选配置，支持按路由名对带非空查询参数的请求（如 `/search?q=...`）收紧 `max-age` / `s-maxage`。

## [2.16.0] - 2026-12-24
### 新增
- 新增 `AdPerformanceHints` 前台中间件（默认挂入 `nova.public` 组，由 `config/nova-admin.php` 的 `ad_performance_hints.enabled` 控制）：仅当 200 HTML `<head>` 真实包含白名单广告脚本时，自动注入入口域与必经二级域 `preconnect`（合计 ≤2 个）、Google 广告入口总脚本（`gpt.js` / `adsbygoogle.js`）带镜像 `crossorigin` 的 `preload as=script` 及 RFC 8288 `Link` 头（Cloudflare 103 Early Hints），无广告页零输出且对已有标签与 `Link` 头严格去重。
- 新增 `UrlGovernance` URL 治理体系（`url_rules` 迁移、`HandleUrlRules` 全局 301/410 拦截中间件、`410` 零依赖错误页、`UrlRuleResource` 后台页面、`url:govern` 命令、`RecordsGoneOnDelete` Trait 与 `UrlGovernance` Facade，配置段 `url_governance`）：支持单表统一维护 301 合并与 410 下线、联动宿主内容表及正文内链清理、Cloudflare 缓存清理与 `SiteOpsPage::runRebuildSitemap()` 公共重建入口。

## [2.15.1] - 2026-12-23
### 修复
- `StaticPage::plainText()` 在 `<br>` 及块级闭合标签（`</p>`、`</h[1-6]>`、`</li>`、`</div>`、`</blockquote>`、`</tr>`、`</td>`、`</th>`）处补空格后再去标签，避免留空 `meta_description` 自动截取时发生跨段文字粘连，并在 `leadingH1Text()` 同步折叠多余空白。

## [2.15.0] - 2026-12-22
### 新增
- `config/nova-admin.php` 的 `ops_pages` 新增向后兼容配置项：`site_ops` / `queue_jobs` 分页开关（默认均 `true`，`enabled=false` 仍整体关闭）、`site_ops_widgets` / `queue_jobs_widgets` 页头卡片配置与 `hidden_run_commands`（按命令名或前缀隐藏「立即执行」按钮）。
- `SiteOpsPage` 新增静态扩展钩子 `rebuildSitemapUsing()` / `sitemapSummaryUsing()`（兼容 `config:cache`），未注册自定义回调且 `sitemap.enabled=false` 时自动隐藏「重建 Sitemap」按钮。
- `QueueJobsPage` 新增 `beforeDeleting()` 钩子（单条删除与「清空待执行任务」均触发，供宿主释放关联业务状态），并将 `pendingTable()` / `failedTable()` 调整为 `protected` 便于子类扩展。

### 修复
- `QueueJobsPage` 失败任务异常搜索改用 `str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search)` 配合 `ESCAPE '!'`，避免 `%` / `_` / `!` 被误当作 SQL 通配符（同步新增 `escapeLike()` 静态方法与单元测试）。

## [2.14.1] - 2026-12-22
### 变更
- 将 `SiteOpsPage` 菜单名与页面标题由「站点运维」调整为「计划任务」，与「队列任务」保持命名一致（slug 仍保留 `site-ops`）。

## [2.14.0] - 2026-12-22
### 新增
- `config/nova-admin.php` 新增 `ops_pages` 配置段：`enabled`（默认 `true`，极简站可设 `false` 隐藏）与 `schedule_labels`（按命令名补充中文说明）。
- 新增 `ScheduleMonitor` 服务并在 `NovaAdminServiceProvider::boot()` 自动监听 Laravel 调度事件记录运行结果、耗时与心跳（正确处理 `runInBackground`）。
- 新增 `RunScheduledCommand` 队列任务（白名单校验防任意命令注入、`ShouldBeUnique` 防重复入队、带默认值普通属性防反序列化失败）。
- 新增只读视图模型 `QueuedJob`、`FailedJob` 与通用视图 `table.blade.php`、`queue-jobs.blade.php`。
- 新增后台「站点运维」（`SiteOpsPage`：Scheduler 心跳、定时任务表与立即执行、清边缘缓存、重建 Sitemap）与「队列任务」（`QueueJobsPage`：合并「待执行 / 执行中」与「失败任务」双 Tab，角标优先显示红色失败数）。

## [2.13.0] - 2026-12-17
### 新增
- `config/nova-admin.php` 的 `page_cache` 新增向后兼容配置项：`cap_at_end_of_day`（默认 `false`）、`stale_while_revalidate`（默认 `3600`）与 `stale_if_error`（默认 `86400`）。
- `SiteConfigService::flush()`（同步暴露于 `SiteConfig` Facade）：统一清理 `Cache::memo()`、底层缓存与请求内状态。

### 变更
- `SiteConfigService` 改为通过 `Cache::memo()->remember('nova_admin:site_configs', 3600, ...)` 一次性整表拉取并跨请求缓存站点配置，消除同页多 key 逐条查库；`set()`、`forget()` 与 `SiteConfig` 模型 `saved`/`deleted` 事件同步失效缓存，保留迁移前空库 `QueryException` 降级（不缓存异常态）及无 `cache` 绑定容错。
- `AdService` 启用广告位升级为 `Cache::memo()->remember('nova_admin:active_ad_spots', 3600, ...)` 跨请求缓存，`flush()` 与 `AdSpot` 模型事件 / 批量清空停用同步清理 memo 与底层缓存，保留空库与无 `cache` 绑定容错。
- `CacheablePage` 默认取消按自然日午夜截断 `s-maxage`（仅在 `page_cache.cap_at_end_of_day=true` 时封顶并保留 300 秒下限），避免全站边缘缓存在 00:00 同步过期引发回源雪崩，并按配置动态拼装 `stale-while-revalidate` 与 `stale-if-error` 指令。

## [2.12.0] - 2026-12-11
### 新增
- `config/nova-admin.php` 的 `static_pages.frontend` 新增 `except` 配置项（默认 `[]`），允许仅将个别静态页（如带 `@csrf` 联系表单的 `contact`）排除出包内自动前台路由与内置静态页 sitemap，由宿主自行注册 `web` 路由；其余法务页继续自动走包内 `CacheablePage` 边缘缓存，被排除的 slug 仍保留后台「静态页面」编辑与 `$footerPages` 注入。

## [2.11.0] - 2026-12-08
### 移除
- 彻底移除应用层全局 HSTS 中间件 `SecurityHeaders` 与 `config/nova-admin.php` 中的 `security`（`NOVA_HSTS` / `hsts_max_age`）配置段，统一由宝塔 Nginx 传输层下发 `Strict-Transport-Security`，避免双 HSTS 响应头（保留 `trustProxies()` 反代 HTTPS 识别逻辑）。

## [2.10.1] - 2026-11-25
### 修复
- `SitemapService` 解析首页相对路径 `'/'` 时不再额外追加尾斜杠，保持与 Laravel 默认 `url('/')`、`route()` 及 `<x-nova-seo />` canonical 一致。

## [2.10.0] - 2026-11-25
### 新增
- `Sitemap::register(callable $provider, int $priority = 0)` 支持优先级排序（越大越靠前，同级保持注册顺序）；包内激活静态页默认以 `SitemapService::STATIC_PAGES_PRIORITY`（`-100`）置后，不再排在核心业务内容之前。
- `Sitemap::rebuild(): int` 与命令 `php artisan nova-admin:build-sitemap`：通过缓存锁原子覆盖缓存（不先 `forget()`，消除冷缓存空窗与并发回源），仅在内容变化或原缓存为空时清理 Cloudflare 上的 `/sitemap.xml` 单条边缘缓存。
- `EdgeCacheService::purgeUrls(array $urls, string $reason)`：支持按单个 URL 清理 Cloudflare 边缘缓存，不波及全站其余页面。

### 变更
- `GET /sitemap.xml` 响应头补 `X-Robots-Tag: noindex`。
- `SitemapService` 改为流式遍历与拼接（保留 `lazy()` / `cursor()` 的省内存效果）、按 `loc` 自动去重并跳过空 `loc`、相对路径按 `config('app.url')` 解析（防止冷缓存被异常 Host 污染），并增加单文件 50,000 条 / 50MB 协议上限保护（`xml()` 记告警并截断不返 500，`rebuild()` 抛异常并保留旧缓存）。
- 包内静态页进 sitemap 改为 `route($routeName, $page->slug, absolute: false)` 且仅查 `slug`、`updated_at` 两列，兼容尾斜杠 URL 生成器与自定义路由名。

### 修复
- `StaticPage` 保存或删除时同步清理 `SitemapService` 缓存，避免 Cloudflare 清边缘缓存后立即回源又把旧 sitemap 缓存下来。
- `nova-admin:clear-sitemap-cache` 同步清理 Cloudflare 上的 `/sitemap.xml` 边缘缓存。

## [2.9.3] - 2026-11-25
### 修复
- 后台「清空广告位」按钮改为调用 `AdSpot::clearAll()`（同步用于 `AdSpot::seedTestSpots()` 清表），
  批量删除后手动失效 `AdService` 请求内缓存并登记清理 Cloudflare 边缘缓存。

## [2.9.2] - 2026-11-19
### 修复
- 2.9.1 的 `restore_static_page_placeholders` 迁移经 `SiteConfigService` 读设置，会把本进程读到的值缓存下来，
  同进程之后直接写库的站点设置读不到（测试里站名变成默认值）。改为直接查 `site_configs` 表。

## [2.9.1] - 2026-11-19
### 修复
- 已有站点的静态页正文里是 2.9 前 seed 时写死的站名 / 联系邮箱，改站点设置后不变。新增迁移
  `restore_static_page_placeholders`：把正文中等于当前站名、站点描述、联系邮箱的文字换回占位符（整词匹配，不动域名、邮箱、路径），
  只改 `content`，不动 `updated_at`，迁移当下页面输出不变。seed 之后改过站名 / 邮箱的站点，正文里的旧值匹配不到，需在后台手工改回占位符。

## [2.9.0] - 2026-11-18
### 变更
- 静态页占位符（`{{site_name}}` / `{{site_description}}` / `{{contact_email}}`）改为前台输出时替换：seed 原样入库，
  `StaticPage::body_html` 与 `title` 读取时按当前站点设置替换（`StaticPage::placeholders()`），后台改站名、联系邮箱后静态页即时生效。
  已有站点的正文里是 seed 时替换好的固定值，不会自动变；要跟随设置，在后台把正文里的站名 / 邮箱改回占位符即可。

## [2.8.1] - 2026-10-14
### 修复
- 默认隐私政策（`resources/defaults/static-pages/privacy-policy.html`）补上 AdSense 要求的
  `https://policies.google.com/technologies/ads` 链接（How Google uses cookies in advertising）。默认文案只在 seed 时
  隐私政策页尚不存在才写入（`firstOrCreate`），已有站点不会自动更新，需在后台「静态页面」手工补一句。

## [2.8.0] - 2026-10-13
### 修复
- 内容位广告不居中：包装层只有 `text-align:center`，管不住块级元素；GPT 渲染时在槽位里插入的固定宽度 `…__container__`、
  广告商的固定尺寸块级代码都会贴左。`<x-ad-body>` 现在每个请求输出一次样式，给包装内的块级子元素与 GPT 容器加
  `margin-inline:auto`；宽度 auto 的元素（AdSense 自适应 `ins`）不受影响。样式由组件输出，publish 覆盖了 `ad-slot` 视图也生效。
### 变更
- `ad-slot` 包装加上 `class="ad"`（居中样式靠它定位，主题也可用 `:has(.ad)` 预留高度）。已 publish 覆盖该视图的项目，
  请在覆盖里同样保留 `class="ad"`，否则居中样式选不中。

## [2.7.0] - 2026-10-12
### 新增
- `nova-admin:site-ops {file}`：webdeploy「站点配置」下发协议，单站修改 robots.txt / ads.txt、切换建站预设，各部件独立成败，
  回包总带 `presets_current`；只发 meta 即只读。结果 marker：`__SITE_OPS_RESULT_BEGIN__…__SITE_OPS_RESULT_END__`。
- 接口 `SitePresets\SwitchableSitePreset`（`current()` / `apply()`）：Provider 选择实现后，webdeploy 才能读取与远程切换该预设；不实现的回 `not_applicable`。

## [2.6.0] - 2026-10-12
### 新增
- 建站预设 `site_presets`：宿主登记领域 / 主题等的 `SitePresetProvider`，webdeploy 发起建站时即可下拉预选，不选仍随机。
  - `nova-admin:export-site-presets` 生成仓库根目录 `site-presets.json`（webdeploy 每天拉取渲染下拉）。
  - `site_preset('<key>')` 读取部署写入 `.env` 的 `NOVA_PRESET_<KEY>`：没选返回 null；不在清单内抛异常，让部署失败而不是悄悄随机。
  - `nova-admin:doctor` 校验 `site-presets.json` 与代码一致；默认未登记，对现有项目无影响。

## [2.5.1] - 2026-10-08
### 修复
- `<x-nova-seo />` 默认 canonical 保留分页参数：`/?page=2` 此前被指回 `/`，等于把分页声明成首页副本，
  分页里的内容链接不会被跟进。现在 `page > 1` 时 canonical 带 `?page=N`，其余查询参数（utm 等）仍去掉。

## [2.5.0] - 2026-10-08
### 新增
- 通用内容位 `category_banner1` / `category_banner2`（分类页 Banner 1 / 2），协议映射 `category_banner_1` / `category_banner_2`
  与 webdeploy `AdUnitSlot` 对齐。此前只有资讯站自研的广告系统能接收这两个键，基于本包的站点勾选后会整单导入失败。
  未放渲染点的项目只在 `nova-admin:doctor` 中警告（`--strict` 才失败），不影响现有站点。

## [2.4.2] - 2026-10-08
### 变更
- 测试广告（后台「填充测试广告」/ `ad:seed`）按 webdeploy 默认尺寸生成：Banner 占位 300×250；
  Anchor、Interstitial 与真实 GAM 代码一致只有 head，由脚本插入贴底 320×50 浮条、全屏遮罩 320×480 弹层（可点 × 关闭）。

## [2.4.1] - 2026-10-08
### 修复
- 静态页从正文 H1 取的标题、自动生成的 meta description 未解码 HTML 实体，含 `&`、`'` 的页面在前台显示成
  `&amp;amp;`、`&amp;#039;`。现在存纯文本，由 Blade 输出时统一转义。

## [2.4.0] - 2026-10-07
### 新增
- `<x-nova-seo />` 支持页面级 `@section('keywords' | 'robots' | 'og_type')`（及同名属性 `keywords` / `robots` / `og-type`）：
  keywords 覆盖站点设置，robots 有值才输出，og:type 默认 `website`。
- `<x-nova-seo />` 补齐 `twitter:title`、`twitter:description`、`twitter:image`。

## [2.3.0] - 2026-10-07
### 新增
- 后台改广告位、站点设置、静态页、ads.txt / robots.txt 后自动清本站 Cloudflare 边缘缓存（只清 `APP_URL` 的 host，
  请求 / 命令 / 队列任务结束时合并清一次）。此前要等 `s-maxage` 过期或到 webdeploy 手动 `cloudflare:purge`。
- helper `purge_edge_cache($reason, now: false)` 与命令 `nova-admin:purge-edge-cache`，供项目自己的批量改动
  （切换领域、删内容、换主题）调用。
- 配置 `nova-admin.cloudflare`：`CLOUDFLARE_API_TOKEN`（需 Zone.Read + Zone.Cache Purge），
  `CLOUDFLARE_ZONE_ID` 留空时按域名自动查。未配置 token 或 local / testing 环境不清。

## [2.2.0] - 2026-09-23
### 新增
- `<x-nova-seo />`：按后台「站点设置」输出 title（`meta_title_template`，支持 `{title}` / `{site_name}` / `%s`）、
  description、keywords、canonical、favicon、OG / Twitter 卡片；页面用 `@section('title' | 'description' | 'canonical' | 'og_image')` 覆盖。
  此前站点设置页的 SEO、副标题、版权、Favicon、Logo 需要各站自己在布局里接，未接的前台看不到后台改动。
- helper `site_setting()`（未保存时回退 `site_defaults`）与 `site_media_url()`。

## [2.1.0] - 2026-09-23
### 新增
- `Inova\NovaAdmin\Concerns\HasNovaAdminAccess`：后台准入统一为「`nova-admin.panel.id` 对应的 Panel 且 `users.is_admin` 为真」。
  `nova-admin:install` 给 User 接入 `FilamentUser` 并 use 该 trait（原先写入 `return true`，任何用户都能进后台）；User 已有 `canAccessPanel` 的不动。
- `nova-admin:doctor` 模板检查新增：动态 `:position`、模板引用未启用的广告位，均判失败。

### 修复
- install 插入 import 时不再在 namespace 后留下多余空行，trait 与原有 `@use` 注释不再错位。

## [2.0.0] - 2026-09-23
本版起 nova-admin 是底层核心库，`nova-laravel-starter` 只保留前台薄骨架；可复用逻辑全部收进包，改包发版、项目升级即得。

### 变更（不兼容）
- **配置改为差异合并**：宿主 `config/nova-admin.php` 只写与包默认不同的部分，包新增的广告位、协议映射等升级后自动继承。
  关联数组递归合并；列表整体替换；空数组等于没写；写 `false` 删除包内的键（包里是布尔值的键除外）。配置已缓存时不再合并。
- `nova-admin:install` 生成差异版 `config/nova-admin.php`（仅注释示例），不再写入 `NOVA_STATIC_FRONTEND`。
- `static_pages.frontend.enabled` 默认改为 `true`。
- `CacheablePage` 只读 `nova-admin.page_cache`，不再读宿主 `config/page-cache.php`。

### 新增
- 布局级广告位 `ad_layout_positions` 与组件 `<x-ad-layout-head />`、`<x-ad-layout-body />`：输出全部布局级位，global_head 固定最后，body 不套容器；`:enabled="false"` 时只输出 global_head。
- `ad_disabled_views`：向法务页、404 等视图注入 `$section->ads_enabled = false`。
- `static_pages.footer_views`：向布局注入 `$footerPages`（已启用静态页，按 presets 排序）。
- 中间件组 `nova.public`（SubstituteBindings + CacheablePage），供宿主前台只读路由使用；全局共享空 `$errors`，无会话路由引用不再 500。
- 全局 HSTS 中间件 `SecurityHeaders`（仅 HTTPS，`nova-admin.security.hsts` 可关）。
- 迁移：`users.is_admin`（已存在则跳过）。
- `nova-admin:doctor` 扫描模板渲染点：内容位只放一半即失败，完全没放默认警告，`--strict` 时失败。

## [1.6.2] - 2026-09-20
### 修复
- `CacheablePage` 在 `local` / `testing` 环境不再下发 `Cache-Control`。`max-age` 那份副本存在浏览器里、清不掉，
  后台切换主题或改站点配置后，本地前台仍会拿到旧页面（点站内链接回来时尤其明显，只有按 F5 才回源）。
  正式环境行为不变。

## [1.6.1] - 2026-09-12
### 变更
- `nova-admin.page_cache.ttl` 回退默认值 600 → 3600 秒，与各站 `config/page-cache.php` 对齐。
  仅影响没有 `config/page-cache.php` 的项目；有该文件的以宿主为准，不受影响。


## [1.6.0] - 2026-09-11
### 新增
- `Inova\NovaAdmin\Http\Middleware\CacheablePage`：给包注册的前台响应补 `Cache-Control`（`public` + `max-age` + `s-maxage` + `stale-while-revalidate`），边缘副本按自然日封顶，避免跨天把昨天的内容带到今天
- 配置 `nova-admin.page_cache.ttl` / `cdn_ttl`（默认 600 / 86400 秒）。宿主若有 `config/page-cache.php` 以宿主为准，这里只是老项目的回退默认值
- 配置 `nova-admin.static_pages.frontend.cacheable`（env `NOVA_STATIC_FRONTEND_CACHEABLE`，默认 `true`）

### 变更
- **静态页前台路由默认不再挂 `web` 中间件组**。原本每个静态页响应都带 `Set-Cookie`，Cloudflare 一律按 `DYNAMIC` 处理、每次回源，`/about`、`/privacy-policy` 这类几乎永不变的页面完全进不了边缘缓存。改挂 `CacheablePage` 后无 Cookie、可缓存。
- `ads.txt` / `robots.txt` / `sitemap.xml` 三个路由同样挂上 `CacheablePage`

### 升级注意
- 包内默认静态页模板不含表单，脱离会话无影响。**若项目用 `static_pages.frontend.view` 指向了自己的模板，且模板里有 `@csrf` 表单或引用 `$errors`**，升级后会 419 或 500 —— 置 `NOVA_STATIC_FRONTEND_CACHEABLE=false` 可退回 `web` 组。
- 宿主前台若也脱离了会话，建议在 `AppServiceProvider::boot()` 里 `View::share('errors', new ViewErrorBag)` 兜底，避免视图引用 `$errors` 时 500。

## [1.5.1] - 2026-09-08
### 新增
- CI：GitHub Actions 在 push（master 与 `v*` tag）和 PR 时跑 PHPUnit（PHP 8.2）
- 本更新日志

### 修复
- `AdSpot::deactivateAll()` 走批量更新不触发模型事件，改为手动 `AdService::flush()`，避免同一请求内继续读到已禁用的广告

## [1.5.0] - 2026-09-08
### 新增
- `php artisan nova-admin:doctor` 自检广告位与协议映射一致性
- `config/nova-admin.php` 中 `ad_positions` / `ads_protocol` 标注为只可追加不可删行（浅合并会让整块删除悄悄回落成包默认值）

## [1.4.1] - 2026-08-28
### 新增
- ads.txt 大内容支持：静态文件原子写（tmp + rename）+ 后台编辑适配

## [1.4.0] - 2026-08-28
### 新增
- `<x-ad-body>` 支持 `wrapper=false`，供锚定/插屏这类自定位浮层使用
- README 补齐 `<x-ad-head>` / `<x-ad-body>` 成对出现、`global_head` 排最后的约定

## [1.3.1] - 2026-08-28
### 修复
- 默认管理员被写成非管理员

## [1.3.0] - 2026-08-28
### 优化
- 广告与站点配置读取加请求内缓存
- 广告位包装改为可覆盖视图

## [1.2.0] - 2026-08-27
### 变更
- 站点设置上传限制改为可配置
- 联系邮箱加格式校验

## [1.1.0] - 2026-08-27
### 新增
- 接入 webdeploy 站点广告配置下发协议（`ads:import-site-ad-config`）

## [1.0.23] - 2026-08-13
### 变更
- 限定 PHP 版本为 `~8.2.0`

## [1.0.22] - 2026-08-13
### 移除
- 移除免密登录
### 优化
- 增强配置容错

## [1.0.21] - 2026-07-24
### 移除
- 移除插屏与锚定代码生成功能

## [1.0.20] - 2026-07-21
### 新增
- 内置信任反代，宿主无需再配 TrustProxies

## [1.0.19] - 2026-07-08
### 新增
- 静态页前台路由内置，单一数据源开箱即用

## [1.0.18] - 2026-06-26
### 优化
- 广告位后台：测试数据填充/清空、一位一条约束、保存后跳列表、主色可配置

## [1.0.17] - 2026-06-26
### 变更
- robots 移除 `route_only` 开关，统一走静态文件

## [1.0.16] - 2026-06-26
### 新增
- 插屏与锚定工具页：代码生成、语法高亮、粘贴识别（后于 1.0.21 移除）

## [1.0.15] - 2026-06-25
### 变更
- quick-login 所有环境开放，宿主零配置直达后台（后于 1.0.22 移除）

## [1.0.14] - 2026-06-25
### 修复
- install 自动接入 FilamentUser，避免生产后台 403

## [1.0.13] - 2026-06-24
### 变更
- 命名空间 `Nova` → `Inova`，包名改为 `inova/nova-admin`

## [1.0.12] - 2026-06-24
### 修复
- `InstallCommand` use 语句转义

## [1.0.11] - 2026-06-24
### 变更
- 命名空间 `Nbutl` → `Nova`

## [1.0.10] - 2026-06-24
### 移除
- 删除 ads.txt / robots.txt 表单说明文字

## [1.0.9] - 2026-06-23
### 变更
- robots.txt 强制走路由，避免静态文件冻结域名

## [1.0.8] - 2026-06-22

## [1.0.7] - 2026-06-22
### 变更
- 基座默认日志按天切割：single channel driver 切为 daily

## [1.0.6] - 2026-06-15
### 变更
- 修改上传

## [1.0.5] - 2026-06-15
### 优化
- 优化广告组件

## [1.0.4] - 2026-06-11
### 新增
- 一键创建并接入后台 Panel

## [1.0.3] - 2026-06-11
### 文档
- 更新安装文档使用最新稳定版本

## [1.0.2] - 2026-06-11
### 修复
- 账号登录错误提示与中文校验

## [1.0.1] - 2026-06-11
### 优化
- 简化安装流程并自动注册 Filament 插件

## [1.0.0] - 2026-06-11
- 首个开源版本：移除 .idea 跟踪，补充 MIT LICENSE
