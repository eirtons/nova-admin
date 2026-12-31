<?php

return [

    /*
    |--------------------------------------------------------------------------
    | 信任代理
    |--------------------------------------------------------------------------
    | 站点普遍跑在 Nginx/CDN 后面，不信任代理会导致 https 判断和真实 IP 出错。
    | '*' = 信任全部（默认）；留空则不注册，交由项目自己的 TrustProxies 配置决定。
    */
    'trusted_proxies' => env('TRUSTED_PROXIES', '*'),

    /*
    |--------------------------------------------------------------------------
    | Filament Panel
    |--------------------------------------------------------------------------
    | install 命令会自动将插件接入此 ID 的 Panel，无需手动修改 PanelProvider。
    */
    'panel' => [
        'id' => env('NOVA_ADMIN_PANEL_ID', 'admin'),
        // 主色：Filament 内置色板名（amber/blue/indigo/emerald/slate/rose…）。null = 用 Filament 默认
        'primary_color' => env('NOVA_ADMIN_PRIMARY_COLOR', 'indigo'),
    ],

    /*
    |--------------------------------------------------------------------------
    | 后台导航分组
    |--------------------------------------------------------------------------
    */
    'navigation' => [
        'groups' => [
            'settings' => '基础设置',
            'content'  => '内容管理',
            'system'   => '系统',
        ],
        'sort' => 90,
    ],

    /*
    |--------------------------------------------------------------------------
    | 广告位枚举
    |--------------------------------------------------------------------------
    | 每个 position 对应一条 AdSpot 记录（position 唯一）。
    |
    | 宿主 config/nova-admin.php 只写差异：追加专属位直接加一行；
    | 去掉包内某个位写 'interstitial' => false，并同步去掉 position_map 里对应的键。
    */
    'ad_positions' => [
        'global_head'    => '全局 Head',
        'home_banner1'   => '首页 Banner 1',
        'home_banner2'   => '首页 Banner 2',
        'detail_banner1' => '详情页 Banner 1',
        'detail_banner2' => '详情页 Banner 2',
        'category_banner1' => '分类页 Banner 1',
        'category_banner2' => '分类页 Banner 2',
        'anchor'         => 'Anchor（锚定）',
        'interstitial'   => 'Interstitial（插屏）',
    ],

    /*
    |--------------------------------------------------------------------------
    | 站点广告配置下发协议（webdeploy）
    |--------------------------------------------------------------------------
    | `php artisan ads:import-site-ad-config <file>` 读取 webdeploy 下发的 JSON，
    | 把 GAM 广告位代码写入 ad_spots、ads.txt 走 PublicTextFileService。
    |
    | position_map：协议键 → 本包 ad_positions 的 position。协议键带下划线分隔
    | （home_banner_1），本包 position 不带（home_banner1），必须显式映射。
    | 未在此列出的协议键一律判为未知键并整体失败；映射目标也必须在 ad_positions 里，
    | 否则写进去 AdService 也不会输出。
    |
    | 没填代码的位不产生任何 DOM，保留不用的位没有代价；去掉一个位反而会让
    | 平台勾到它时整体导入失败。改完跑 `php artisan nova-admin:doctor` 自检。
    */
    'ads_protocol' => [
        'version'         => 1,
        'global_head_key' => 'global_head',
        'position_map'    => [
            'global_head'      => 'global_head',
            'home_banner_1'    => 'home_banner1',
            'home_banner_2'    => 'home_banner2',
            'detail_banner_1'  => 'detail_banner1',
            'detail_banner_2'  => 'detail_banner2',
            'category_banner_1' => 'category_banner1',
            'category_banner_2' => 'category_banner2',
            'anchor'           => 'anchor',
            'interstitial'     => 'interstitial',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | 布局级广告位
    |--------------------------------------------------------------------------
    | 浮层 / 脚本类的位，位置与页面结构无关，由布局里的
    | <x-ad-layout-head /> 与 <x-ad-layout-body /> 统一输出（body 不套居中容器），
    | 包新增此类位后，项目升级、后台填码即可展示，不用改模板。
    | global_head 不在此列：组件固定把它放在最后输出，且不受 enabled 开关影响。
    | 其余位是内容位，由各页面模板自行放置，doctor 会扫描模板检查渲染点。
    */
    'ad_layout_positions' => [
        'anchor'       => true,
        'interstitial' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | 不投广告的视图
    |--------------------------------------------------------------------------
    | 向这些视图注入 $section->ads_enabled = false，布局据此关掉浮层位与内容位，
    | global_head 不受影响。法务页与错误页投放踩 AdSense 政策线，收益也约等于零。
    | 错误页走 errors:: 命名空间（Laravel 的 renderHttpException 如此解析）。
    */
    'ad_disabled_views' => ['pages.show', 'errors::404', 'errors::410', 'nova-admin::errors.410'],

    /*
    |--------------------------------------------------------------------------
    | 广告位包装样式（ad-slot.blade.php）
    |--------------------------------------------------------------------------
    | 保留 class="ad" 并附加 data-ad-position="{position}"，便于按位定制样式与防 CLS 预留高度。
    | min_height 默认 '250px'（对齐主流 300x250 / Fluid 内容横幅位，消除回填前后跳动与误触）；
    | 支持全局字符串、null/''（关闭默认预留）或按位映射数组（如 ['home_banner1' => '250px', 'top_strip' => '90px']）。
    | contain 默认 'layout' 隔离广告容器回流重排（设为 null/'' 可关闭）。
    */
    'ad_slot' => [
        'margin'     => '10px auto',
        'min_height' => '250px',
        'contain'    => 'layout',
    ],

    /*
    |--------------------------------------------------------------------------
    | 前台性能加速（同源 103 Early Hints + 条件广告 preconnect / preload + Speculation Rules）
    |--------------------------------------------------------------------------
    | 挂在 nova.public 中间件组上：
    | - same_origin_early_hints：自动提取 <head> 中的同源关键 CSS 与 LCP 图片 preload，输出
    |   RFC 8288 Link 响应头以启用 Cloudflare 103 Early Hints（排在广告预连之前）；
    | - 广告加速：仅当页面 <head> 真实输出白名单广告脚本时自动补齐入口域与必经二级域
    |   preconnect（≤2 个）及 gpt.js / adsbygoogle.js preload；
    | - deduplicate_ad_scripts：自动剔除 <head> 中完全重复的外部白名单广告 SDK <script src> 标签；
    | - speculation_rules：向公开 200 HTML </body> 前自动注入零 JS 的 <script type="speculationrules">
    |   （eagerness=moderate 同源链接预取，自动排除后台/登录/搜索/静态文件与 nofollow 链接），加速 MPA 二次点击。
    */
    'ad_performance_hints' => [
        'enabled'                  => true,
        'same_origin_early_hints'  => true,
        'max_early_hint_styles'    => 4,
        'deduplicate_ad_scripts'   => true,
        'speculation_rules'        => true,
        'speculation_exclude_urls' => [
            '/admin', '/admin/*',
            '/login', '/login/*',
            '/logout', '/logout/*',
            '/livewire/*',
            '/search', '/search/*', '/*\\?*',
            '/ads.txt', '/robots.txt', '/sitemap.xml',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | SEO 防护
    |--------------------------------------------------------------------------
    | 非生产环境（local / staging / development 等，不含 testing）自动向公开响应注入
    | X-Robots-Tag: noindex, nofollow，防止测试/预发域名被搜索引擎收录稀释主站权重。
    */
    'seo' => [
        'noindex_outside_production' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | ads.txt
    |--------------------------------------------------------------------------
    */
    'ads_txt' => [
        'enabled'        => true,
        'path'           => public_path('ads.txt'),
        'config_key'     => 'ads_txt_content',
        'empty_behavior' => 'delete', // keep_empty | delete
    ],

    /*
    |--------------------------------------------------------------------------
    | robots.txt
    |--------------------------------------------------------------------------
    */
    'robots_txt' => [
        'enabled'          => true,
        'path'             => public_path('robots.txt'),
        'config_key'       => 'robots_txt_content',
        'empty_behavior'   => 'keep_empty',
        'sitemap_url'      => null,   // null = url('/sitemap.xml')
        'default_template' => null,   // null = 内置模板
        // 落 public/robots.txt 静态文件，Sitemap 行按 APP_URL 生成写入（单域名/每站独立部署）。
        // /robots.txt 路由仅作兜底：静态文件丢失或写失败时降级动态输出。
    ],

    /*
    |--------------------------------------------------------------------------
    | 后台布局
    |--------------------------------------------------------------------------
    | 侧边栏默认收窄至 16rem（Filament 默认 20rem 偏宽）。
    | max_content_width 默认 null = Filament 默认上限（表单页协调）；
    | 需要全局放宽时可设 \Filament\Support\Enums\Width 枚举或 CSS 值，
    | 系统日志等需要大空间的页面已自行覆盖为全宽。
    */
    'layout' => [
        'max_content_width' => null,
        'sidebar_width'     => '16rem',
    ],

    /*
    |--------------------------------------------------------------------------
    | 系统日志（后台查看 / 下载 / 删除）
    |--------------------------------------------------------------------------
    | paths 为空时默认 storage/logs，兼容单文件 laravel.log 与按天分割；
    | 生产可追加其它目录（如 supervisor 日志 /www/wwwlogs/supervisor）。
    */
    'logs' => [
        'enabled'      => true,
        'paths'        => [],      // 空 = [storage_path('logs')]
        'pattern'      => '*.log',
        'view_tail_kb' => 256,     // 无筛选浏览时每个文件读取的尾部大小
        'search_limit' => 100,     // 浏览/检索展示的最大条目数
    ],

    /*
    |--------------------------------------------------------------------------
    | 静态页面（关于 / 隐私政策 / 服务条款等富文本落地页）
    |--------------------------------------------------------------------------
    | presets 为安装时预置的页面，结构 slug => [英文标签, 中文备注]：
    | 英文标签存为 title（前台展示用），中文备注仅后台标签页显示，便于辨认。
    | 后台标签页渲染为「About（关于我们）」。前台读取：static_page('about')->content。
    |
    | 安装时读取 defaults/static-pages/{slug}.html 模板写入 content，
    | 占位符（{{site_name}} / {{site_description}} / {{contact_email}}）原样保存、
    | 前台输出时按当前站点设置替换（StaticPage::placeholders()），改设置即生效；
    | 作为 AdSense 合规初稿（隐私政策含 Cookie / AdSense / GDPR 措辞）。
    | 模板查找顺序：宿主 resources/defaults/static-pages/ 优先，回退包内默认，
    | 故个别站点可放同名 .html 覆盖默认文案，无需改包。
    | site_description 为站点业务一句话描述，由各站点在此填写。
    |
    | frontend：包直接注册前台路由 GET /{slug}（仅限 presets 里的 slug），
    | static_pages 表即唯一数据源，后台保存前台立即生效，无需项目自建 pages 表。
    | view 可换成项目自己的 Blade（多主题项目指向主题 page 模板），
    | 模板契约：$page->title / $page->body_html（已剥标题 H1）/ $page->meta_description。
    |
    | footer_views：向这些视图注入 $footerPages（已启用的静态页，按 presets 顺序），
    | 页脚法务链接不要硬编码 slug，否则后台停用某页后会指向 404。
    */
    'static_pages' => [
        'enabled' => true,
        'site_description' => env('NOVA_SITE_DESCRIPTION', 'an online service'),
        'presets' => [
            'about'            => ['About', '关于我们'],
            'contact'          => ['Contact', '联系我们'],
            'privacy-policy'   => ['Privacy Policy', '隐私政策'],
            'terms-of-service' => ['Terms of Service', '服务条款'],
            'disclaimer'       => ['Disclaimer', '免责声明'],
            'faq'              => ['FAQ', '常见问题'],
            'dmca'             => ['DMCA', 'DMCA 版权'],
            'cookie-policy'    => ['Cookie Policy', 'Cookie 政策'],
        ],
        'frontend' => [
            // 静态页脱离 web 组（无会话、无 Cookie）才能进 CDN 边缘缓存。
            // 若把 view 换成了含 @csrf 表单的模板，置 false 退回 web 组；
            // 仅个别页（如带联系表单的 contact）需要自建 web 路由时，用 except 排除即可，
            // 其余法务页仍自动走包内缓存路由，被排除的 slug 仍保留后台编辑与 $footerPages。
            'cacheable' => env('NOVA_STATIC_FRONTEND_CACHEABLE', true),

            'enabled'    => env('NOVA_STATIC_FRONTEND', true),
            'view'       => 'nova-admin::static-page',
            'route_name' => 'pages.show',
            'except'     => [],
        ],
        'footer_views' => ['layouts.app'],
    ],

    /*
    |--------------------------------------------------------------------------
    | 前台页面缓存时长（秒）
    |--------------------------------------------------------------------------
    | 挂了 CacheablePage（nova.public 中间件组、包自己的前台路由）的响应使用。
    | 浏览器用 max-age，CDN 用 s-maxage；ttl 设为 0 整体关闭。
    | 浏览器那份清不掉（副本在访客机器上）所以给 1 小时；
    | CDN 那份后台改动后会自动清（见下方 cloudflare），给满一天换命中率。
    | 默认不按自然日午夜截断（cap_at_end_of_day=false），避免全站边缘缓存在 00:00 同步过期引发雪崩；
    | 若页面含严格按自然日切换的内容，可将 cap_at_end_of_day 设为 true。
    */
    'page_cache' => [
        'ttl'                    => (int) env('PAGE_CACHE_TTL', 3600),
        'cdn_ttl'                => (int) env('PAGE_CACHE_CDN_TTL', 86400),
        'cap_at_end_of_day'      => (bool) env('PAGE_CACHE_CAP_AT_END_OF_DAY', false),
        'stale_while_revalidate' => (int) env('PAGE_CACHE_STALE_WHILE_REVALIDATE', 3600),
        'stale_if_error'         => (int) env('PAGE_CACHE_STALE_IF_ERROR', 86400),
        // 按路由名对带非空查询参数的请求收紧缓存时长，防止 /search?q= 随机词污染 CDN。
        // 示例：'search' => ['param' => 'q', 'max_age' => 60, 's_maxage' => 300]
        'query_short_cache'      => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Cloudflare 边缘缓存清理
    |--------------------------------------------------------------------------
    | 后台改广告位、站点设置、静态页、ads.txt / robots.txt 后自动清本站（APP_URL 的 host）缓存；
    | 项目自己的批量改动用 purge_edge_cache() 或 nova-admin:purge-edge-cache。
    | Token 由 webdeploy 部署时写入 .env，本包是公开仓库，不内置默认值。
    | Token 需要 Zone.Read（zone_id 留空时按域名自动查）+ Zone.Cache Purge 权限。
    */
    'cloudflare' => [
        'api_token'           => env('CLOUDFLARE_API_TOKEN', ''),
        'zone_id'             => env('CLOUDFLARE_ZONE_ID', ''),
        'auto_purge_cooldown' => (int) env('CLOUDFLARE_AUTO_PURGE_COOLDOWN', 60),
        'missing_zone_ttl'    => (int) env('CLOUDFLARE_MISSING_ZONE_TTL', 86400),
    ],

    /*
    |--------------------------------------------------------------------------
    | sitemap.xml
    |--------------------------------------------------------------------------
    | robots.txt 默认模板指向 /sitemap.xml，由本包路由输出（带 X-Robots-Tag: noindex；
    | 项目自带 sitemap 时置 enabled=false）。urls 为顶部静态条目；动态内容在项目
    | ServiceProvider::boot 注册（支持 priority 排序，越大越靠前；包内静态页默认 -100 置后）：
    |   Sitemap::register(fn () => Article::published()->cursor()
    |       ->map(fn ($a) => ['loc' => route('articles.show', $a), 'lastmod' => $a->updated_at]));
    | 定时预热可执行 php artisan nova-admin:build-sitemap（加锁原子覆盖缓存，无空窗）。
    */
    'sitemap' => [
        'enabled'     => true,
        'cache_store' => env('NOVA_SITEMAP_CACHE_STORE'),
        'cache_ttl'   => env('NOVA_SITEMAP_CACHE_TTL', 1800), // 秒；0 = 不缓存
        'cache_key'   => 'nova_admin:sitemap',
        'urls'        => [
            ['loc' => '/', 'changefreq' => 'daily', 'priority' => '1.0'],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | URL 治理（301 合并 / 410 下线 / Sitemap / Cloudflare 联动）
    |--------------------------------------------------------------------------
    | 单表 url_rules 统一维护 301 与 410，全局中间件在路由前 O(1) 缓存拦截。
    | 宿主站可通过 UrlGovernance::registerEloquent(...) 声明自有内容表（articles / games / tools 等），
    | 无需改动后台页面即可联动下线旧内容并清理保留正文内链。
    */
    'url_governance' => [
        'enabled'                 => true,
        'trailing_slash'          => false,
        // null = 按 app/Models 自动检测是否需接入 ContentAdapter；无本地内容表站可显式设 false 静音 doctor 告警
        'expect_content_adapters' => null,
        'cache_key'               => 'nova_admin:url_rules',
        'error_410_view'          => 'nova-admin::errors.410',
        'excluded_prefixes'       => ['admin', 'livewire', 'vendor', 'build', 'storage', 'images', 'up'],
    ],

    /*
    |--------------------------------------------------------------------------
    | 计划任务与队列任务页面
    |--------------------------------------------------------------------------
    | enabled 为总开关；site_ops / queue_jobs 可单独关闭其中一个页面（例如宿主保留定制页）。
    | site_ops_widgets / queue_jobs_widgets 为页面顶部统计卡片 Widget 类名列表。
    | hidden_run_commands 为隐藏「立即执行」按钮的命令名或前缀（如 'queue:work'）。
    | schedule_labels 可按命令名补充中文说明：['sitemap:build' => '重建 XML Sitemap']。
    | 自定义 Sitemap 重建与删队列前回调可在宿主 ServiceProvider::boot() 调用：
    |   SiteOpsPage::rebuildSitemapUsing(...) / SiteOpsPage::sitemapSummaryUsing(...)
    |   QueueJobsPage::beforeDeleting(...)
    */
    'ops_pages' => [
        'enabled'             => true,
        'site_ops'            => true,
        'queue_jobs'          => true,
        'site_ops_widgets'    => [],
        'queue_jobs_widgets'  => [],
        'hidden_run_commands' => [],
        'schedule_labels'     => [
            'nova-admin:build-sitemap' => '重建 XML Sitemap',
            'sitemap:build'            => '重建 XML Sitemap',
            'scheduler:heartbeat'      => 'Scheduler 心跳',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | 站点设置页的上传限制
    |--------------------------------------------------------------------------
    | max_size 单位 KB，0 = 不限制（交给 PHP upload_max_filesize 兜底）。
    | favicon 默认不收 SVG：SVG 可内嵌脚本，且部分浏览器标签页支持不稳定；
    | 站点确需 SVG 时在 accepted_types 里加回 'image/svg+xml'。
    */
    'site_settings' => [
        'favicon' => [
            'accepted_types' => ['image/x-icon', 'image/png'],
            'max_size'       => 1024,
        ],
        'logo' => [
            'max_size' => 2048,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | 站点设置默认值
    |--------------------------------------------------------------------------
    | install 时写入 site_configs；站点设置页未保存过的字段也用它预填。
    */
    'site_defaults' => [
        'site_name'           => env('NOVA_SITE_NAME', env('APP_NAME', 'Laravel')),
        'subtitle'            => env('NOVA_SITE_SUBTITLE', 'A useful website for visitors'),
        'copyright'           => env('NOVA_SITE_COPYRIGHT', '© '.env('APP_NAME', 'Laravel')),
        'contact_email'       => env('NOVA_CONTACT_EMAIL', 'logan.luo@adsnova.cn'),
        'meta_title_template' => env('NOVA_META_TITLE_TEMPLATE', '{title} | {site_name}'),
        'meta_description'    => env('NOVA_META_DESCRIPTION', 'Clear, useful information and tools for visitors.'),
        'meta_keywords'       => env('NOVA_META_KEYWORDS', ''),
        'favicon_path'        => null,
        'logo_path'           => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | 默认管理员（AdminUserSeeder 读取）
    |--------------------------------------------------------------------------
    */
    'admin' => [
        'default_name'     => env('NOVA_ADMIN_NAME', 'nova'),
        'default_email'    => env('NOVA_ADMIN_EMAIL', 'nova@example.com'),
        'default_password' => env('NOVA_ADMIN_PASSWORD', 'nova'),
        'login_field'      => env('NOVA_ADMIN_LOGIN_FIELD', 'name'), // name | username | email
    ],

    /*
    |--------------------------------------------------------------------------
    | 后台品牌 Logo 跳前台首页
    |--------------------------------------------------------------------------
    */
    'admin_brand' => [
        'logo_link_to_front' => true,
        'front_url'          => env('NOVA_FRONT_URL', '/'),
        'new_tab'            => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | 建站预设（webdeploy 发起建站时的下拉，如垂直领域、主题）
    |--------------------------------------------------------------------------
    | 默认空 = 不提供下拉。宿主登记后运行 nova-admin:export-site-presets 生成 site-presets.json 并提交，
    | doctor 校验文件与代码一致。键只能是小写字母与下划线，部署脚本把 WEBDEPLOY_PRESET_<KEY>
    | 写进 .env 的 NOVA_PRESET_<KEY>，initial 读它；首次 seed 用 site_preset('<key>') 取值，null 时走随机。
    |
    | 'vertical' => [
    |     'label'    => '垂直领域',
    |     'provider' => App\Support\VerticalPresetProvider::class,  // 实现 SitePresetProvider
    |     'initial'  => env('NOVA_PRESET_VERTICAL'),
    | ],
    */
    'site_presets' => [],

    /*
    |--------------------------------------------------------------------------
    | 后台语言
    |--------------------------------------------------------------------------
    */
    'locale' => env('NOVA_ADMIN_LOCALE', 'zh_CN'),

];
