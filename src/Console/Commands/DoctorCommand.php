<?php

namespace Inova\NovaAdmin\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Inova\NovaAdmin\Filament\Pages\SiteOpsPage;
use Inova\NovaAdmin\Services\AdService;
use Inova\NovaAdmin\Services\UrlGovernanceService;
use Inova\NovaAdmin\SitePresets\SitePresetService;

class DoctorCommand extends Command
{
    protected $signature = 'nova-admin:doctor {--strict : 严格模式：缺失模板内容位或业务模型未注册 URL 治理适配器也判失败（CI 用）}';

    protected $description = '自检 nova-admin 配置一致性、模板广告渲染点、URL 治理与 Sitemap 接线及建站预设清单';

    public function handle(): int
    {
        $failed = ! $this->checkProtocolMap();
        $failed = ! $this->checkTemplates() || $failed;
        $failed = ! $this->checkSitePresets() || $failed;
        $failed = ! $this->checkUrlGovernanceAndSitemap() || $failed;

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    protected function checkProtocolMap(): bool
    {
        $positions = (array) config('nova-admin.ad_positions', []);
        $map = (array) config('nova-admin.ads_protocol.position_map', []);

        // 映射目标必须都是已启用的广告位，否则平台一勾到就整体导入失败
        $broken = [];
        foreach ($map as $key => $target) {
            if (! array_key_exists($target, $positions)) {
                $broken[] = "协议键 {$key} 映射的广告位 {$target} 未在 ad_positions 中启用";
            }
        }

        if ($broken !== []) {
            foreach ($broken as $line) {
                $this->error($line);
            }

            $this->line("修法：把缺失的位补回 ad_positions；确实不用的位在 position_map 里也写成 false。");

            return false;
        }

        $this->info('广告位配置一致（'.count($map).' 个协议键全部命中）。');

        return true;
    }

    /**
     * 内容位由各页面模板放置，包无法代劳：扫描模板里的 <x-ad-head> / <x-ad-body>。
     * 以下直接判失败：只放了一半的位（广告永远不展示）、动态 :position（静态检查失效）、
     * 引用了未启用的位（AdService 不会输出）。完全没放的位可能是预留位，默认只警告。
     */
    protected function checkTemplates(): bool
    {
        $found = ['head' => [], 'body' => []];
        $errors = [];
        $enabled = (array) config('nova-admin.ad_positions', []);

        foreach ($this->bladeFiles() as $file) {
            $source = File::get($file);
            $name = ltrim(str_replace(base_path(), '', $file), DIRECTORY_SEPARATOR);

            if (preg_match('/<x-ad-(?:head|body)\b[^>]*\s:position\s*=/', $source)) {
                $errors[] = "{$name} 用了动态 :position，广告位必须写成字面量 position=\"...\"";
            }

            preg_match_all('/<x-ad-(head|body)\b[^>]*?\sposition\s*=\s*["\']([^"\']+)["\']/', $source, $matches, PREG_SET_ORDER);

            foreach ($matches as [, $side, $position]) {
                $found[$side][$position] = true;

                if (! array_key_exists($position, $enabled)) {
                    $errors[] = "{$name} 引用的广告位 {$position} 未在 ad_positions 中启用";
                }
            }
        }

        $halfPaired = [];
        $missing = [];
        foreach (AdService::contentPositions() as $position) {
            $head = isset($found['head'][$position]);
            $body = isset($found['body'][$position]);

            if ($head xor $body) {
                $halfPaired[] = $position.'（缺 '.($head ? '<x-ad-body>' : '<x-ad-head>').'）';
            } elseif (! $head && ! $body) {
                $missing[] = $position;
            }
        }

        foreach ($halfPaired as $line) {
            $errors[] = "内容位 {$line}：head 与 body 必须成对，否则广告永远不展示";
        }

        foreach (array_unique($errors) as $line) {
            $this->error($line);
        }

        if ($missing !== []) {
            $message = '以下内容位在模板中没有渲染点，后台填了代码也不会展示：'.implode(', ', $missing);
            $this->option('strict') ? $this->error($message) : $this->warn($message);
        }

        if ($errors === [] && $missing === []) {
            $this->info('模板广告渲染点完整。');
        }

        return $errors === [] && ($missing === [] || ! $this->option('strict'));
    }

    /**
     * site-presets.json 是 webdeploy 下拉的唯一来源：与代码不一致时，部署系统里要么选不到新领域 / 主题，
     * 要么选了项目不认识的值导致部署失败。
     */
    protected function checkSitePresets(): bool
    {
        $presets = app(SitePresetService::class);
        $exists = is_file($presets->path());
        $fix = '修法：运行 php artisan nova-admin:export-site-presets 并提交 '.SitePresetService::FILE.'。';

        if ($presets->definitions() === []) {
            if ($exists) {
                $this->error('未登记建站预设，但仓库里还有 '.SitePresetService::FILE.'，webdeploy 会继续给出下拉。');
                $this->line($fix);

                return false;
            }

            return true;
        }

        if (! $exists || file_get_contents($presets->path()) !== $presets->encode()) {
            $this->error(SitePresetService::FILE.($exists ? ' 与代码中的建站预设清单不一致。' : ' 不存在。'));
            $this->line($fix);

            return false;
        }

        $this->info('建站预设清单与代码一致（'.implode(', ', array_keys($presets->definitions())).'）。');

        return true;
    }

    /**
     * 自检 URL 治理与 Sitemap 接线（零数据库连接，兼容无库 CI）：
     * 1. trailing_slash 与 URL 生成器一致；
     * 2. 关闭包内 Sitemap 时是否接入 SiteOpsPage::rebuildSitemapUsing()；
     * 3. 存在业务模型时是否注册 UrlGovernance ContentAdapter（默认 WARN，--strict 升 ERROR）；
     * 4. ad_disabled_views 必须保留 410 禁广告视图，防列表整体覆盖挤掉默认值。
     */
    protected function checkUrlGovernanceAndSitemap(): bool
    {
        $ok = true;
        $hasWarn = false;
        $urlGovEnabled = (bool) config('nova-admin.url_governance.enabled', true);

        // 门禁 1：尾斜杠 URL 生成器与 url_governance.trailing_slash 一致性
        if ($urlGovEnabled) {
            $probePath = (string) parse_url(url('/_nova-doctor-probe'), PHP_URL_PATH);
            if (str_ends_with($probePath, '/') && ! config('nova-admin.url_governance.trailing_slash', false)) {
                $this->error('URL 生成器输出带尾斜杠路径，但 nova-admin.url_governance.trailing_slash 为 false，会导致 301 重定向多一跳。');
                $this->line('修法：在 config/nova-admin.php 中将 url_governance.trailing_slash 设为 true。');
                $ok = false;
            }
        }

        // 门禁 2：关闭包内 Sitemap 时检查 SiteOpsPage::rebuildSitemapUsing() 接线
        if (
            ! config('nova-admin.sitemap.enabled', true)
            && config('nova-admin.ops_pages.enabled', true)
            && config('nova-admin.ops_pages.site_ops', true)
            && ! SiteOpsPage::hasCustomRebuildSitemap()
        ) {
            if ($this->hasSitemapRoute()) {
                $this->error('已关闭包内 Sitemap 且存在 /sitemap.xml 路由，但未注册 SiteOpsPage::rebuildSitemapUsing()，后台重建按钮与 URL 治理联动将失效。');
                $this->line('修法：在 AppServiceProvider::boot() 中调用 SiteOpsPage::rebuildSitemapUsing(...)；分片站请传 managesEdgeCache: true。');
                $ok = false;
            } else {
                $this->warn('已关闭包内 Sitemap 且未注册 SiteOpsPage::rebuildSitemapUsing()（未检测到 /sitemap.xml 路由）。');
                $hasWarn = true;
            }
        }

        // 门禁 3：存在业务模型时检查是否注册 UrlGovernance ContentAdapter
        if (
            $urlGovEnabled
            && ! app(UrlGovernanceService::class)->hasContentAdapters()
            && config('nova-admin.url_governance.expect_content_adapters') !== false
        ) {
            $businessModels = $this->businessModelNames();
            if ($businessModels !== []) {
                $message = '已启用 URL 治理且检测到业务模型（'.implode(', ', $businessModels).'），但未注册任何 UrlGovernance ContentAdapter（批量治理不会下线旧内容或清理正文内链）。';
                if ($this->option('strict')) {
                    $this->error($message);
                    $ok = false;
                } else {
                    $this->warn($message);
                    $hasWarn = true;
                }
                $this->line('修法：在 AppServiceProvider::boot() 中调用 UrlGovernance::registerEloquent(...)；若本站无本地内容表，请在 config/nova-admin.php 设 url_governance.expect_content_adapters => false。');
            }
        }

        // 门禁 4：410 错误页禁投广告契约（防 ad_disabled_views 列表整体覆盖挤掉包内默认值）
        if ($urlGovEnabled) {
            $disabledViews = (array) config('nova-admin.ad_disabled_views', []);
            $missing410Views = array_values(array_diff(['errors::410', 'nova-admin::errors.410'], $disabledViews));
            if ($missing410Views !== []) {
                $this->error('已启用 URL 治理，但 nova-admin.ad_disabled_views 缺少 410 禁广告视图：'.implode(', ', $missing410Views).'（覆盖列表配置会整体替换默认值，可能导致 410 下线页违规出广告）。');
                $this->line("修法：在 config/nova-admin.php 的 ad_disabled_views 中保留 'errors::410' 与 'nova-admin::errors.410'。");
                $ok = false;
            }
        }

        if ($ok && ! $hasWarn) {
            $this->info('URL 治理与 Sitemap 接线配置一致。');
        }

        return $ok;
    }

    protected function hasSitemapRoute(): bool
    {
        foreach (Route::getRoutes() as $route) {
            if (trim($route->uri(), '/') === 'sitemap.xml') {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    protected function businessModelNames(): array
    {
        $dir = app_path('Models');
        if (! is_dir($dir)) {
            return [];
        }

        $names = [];
        foreach (File::allFiles($dir) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            if ($file->getRelativePathname() === 'User.php') {
                continue;
            }
            $names[] = $file->getFilenameWithoutExtension();
        }
        sort($names);

        return $names;
    }

    /** @return list<string> */
    protected function bladeFiles(): array
    {
        $files = [];

        foreach ((array) config('view.paths', [resource_path('views')]) as $path) {
            if (! is_dir($path)) {
                continue;
            }

            foreach (File::allFiles($path) as $file) {
                if (str_ends_with($file->getFilename(), '.blade.php')) {
                    $files[] = $file->getPathname();
                }
            }
        }

        return $files;
    }
}
