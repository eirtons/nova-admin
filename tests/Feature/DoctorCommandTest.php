<?php

namespace Inova\NovaAdmin\Tests\Feature;

use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Inova\NovaAdmin\Facades\UrlGovernance;
use Inova\NovaAdmin\Filament\Pages\SiteOpsPage;
use Inova\NovaAdmin\NovaAdminServiceProvider;
use Inova\NovaAdmin\UrlGovernance\ContentAdapter;
use Orchestra\Testbench\TestCase;

class DoctorCommandTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [NovaAdminServiceProvider::class];
    }

    protected function tearDown(): void
    {
        SiteOpsPage::rebuildSitemapUsing(null);
        UrlGovernance::clearAdapters();
        parent::tearDown();
    }

    public function test_it_passes_on_the_shipped_config(): void
    {
        $this->artisan('nova-admin:doctor')->assertExitCode(0);
    }

    public function test_it_fails_when_a_mapped_position_was_deleted_from_ad_positions(): void
    {
        // 站点裁剪 ad_positions 却没同步 position_map，正是平台下发失败的成因
        config()->set('nova-admin.ad_positions', ['global_head' => '全局 Head']);

        $this->artisan('nova-admin:doctor')
            ->expectsOutputToContain('未在 ad_positions 中启用')
            ->assertExitCode(1);
    }

    protected function withViews(array $views): void
    {
        $dir = sys_get_temp_dir().'/nova-doctor-'.uniqid();
        foreach ($views as $name => $contents) {
            File::ensureDirectoryExists(dirname($dir.'/'.$name));
            File::put($dir.'/'.$name, $contents);
        }

        config()->set('view.paths', [$dir]);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($dir));
    }

    public function test_half_paired_content_position_fails(): void
    {
        $this->withViews(['home.blade.php' => '<x-ad-head position="home_banner1" />']);

        $this->artisan('nova-admin:doctor')
            ->expectsOutputToContain('home_banner1（缺 <x-ad-body>）')
            ->assertExitCode(1);
    }

    public function test_missing_content_positions_only_warn_unless_strict(): void
    {
        $this->withViews(['home.blade.php' => '<x-ad-head position="home_banner1" /><x-ad-body position="home_banner1" />']);

        $this->artisan('nova-admin:doctor')
            ->expectsOutputToContain('没有渲染点')
            ->assertExitCode(0);

        $this->artisan('nova-admin:doctor --strict')->assertExitCode(1);
    }

    public function test_complete_templates_pass_strict(): void
    {
        $tags = '';
        foreach (['home_banner1', 'home_banner2', 'detail_banner1', 'detail_banner2', 'category_banner1', 'category_banner2'] as $position) {
            $tags .= "<x-ad-head position=\"{$position}\" />\n<x-ad-body position=\"{$position}\" />\n";
        }
        // 布局级位与 global_head 由布局组件输出，不要求出现在模板里
        $this->withViews(['layouts/app.blade.php' => '<x-ad-layout-head />', 'home.blade.php' => $tags]);

        $this->artisan('nova-admin:doctor --strict')
            ->expectsOutputToContain('模板广告渲染点完整')
            ->assertExitCode(0);
    }

    public function test_dynamic_position_fails(): void
    {
        $this->withViews(['home.blade.php' => '<x-ad-head :position="$slot" /><x-ad-body :position="$slot" />']);

        $this->artisan('nova-admin:doctor')
            ->expectsOutputToContain('动态 :position')
            ->assertExitCode(1);
    }

    public function test_unknown_position_in_template_fails(): void
    {
        $this->withViews(['home.blade.php' => '<x-ad-head position="ghost" /><x-ad-body position="ghost" />']);

        $this->artisan('nova-admin:doctor')
            ->expectsOutputToContain('引用的广告位 ghost 未在 ad_positions 中启用')
            ->assertExitCode(1);
    }

    public function test_trailing_slash_url_generator_mismatch_fails_doctor(): void
    {
        $this->app->extend('url', function (UrlGenerator $url) {
            return new class(Route::getRoutes(), $url->getRequest()) extends UrlGenerator
            {
                public function to($path, $extra = [], $secure = null)
                {
                    return rtrim(parent::to($path, $extra, $secure), '/').'/';
                }
            };
        });

        config()->set('nova-admin.url_governance.trailing_slash', false);
        $this->artisan('nova-admin:doctor')
            ->expectsOutputToContain('url_governance.trailing_slash 为 false')
            ->assertExitCode(1);

        config()->set('nova-admin.url_governance.trailing_slash', true);
        $this->artisan('nova-admin:doctor')->assertExitCode(0);

        config()->set('nova-admin.url_governance.trailing_slash', false);
        config()->set('nova-admin.url_governance.enabled', false);
        $this->artisan('nova-admin:doctor')->assertExitCode(0);
    }

    public function test_disabled_package_sitemap_requires_custom_rebuild_callback_when_sitemap_route_exists(): void
    {
        config()->set('nova-admin.sitemap.enabled', false);

        // 存在 /sitemap.xml 路由且未注册回调 → ERROR
        $this->artisan('nova-admin:doctor')
            ->expectsOutputToContain('存在 /sitemap.xml 路由')
            ->assertExitCode(1);

        // 注册 rebuildSitemapUsing 后通过
        SiteOpsPage::rebuildSitemapUsing(fn () => 'ok');
        $this->artisan('nova-admin:doctor')->assertExitCode(0);

        // 取消回调且路由表不含 /sitemap.xml → 仅 WARN 不失败
        SiteOpsPage::rebuildSitemapUsing(null);
        Route::setRoutes(new RouteCollection);
        $this->artisan('nova-admin:doctor')
            ->expectsOutputToContain('未检测到 /sitemap.xml 路由')
            ->assertExitCode(0);
    }

    public function test_business_models_without_content_adapters_warn_and_fail_strict(): void
    {
        $tmpApp = sys_get_temp_dir().'/nova-doctor-app-'.uniqid();
        File::ensureDirectoryExists($tmpApp.'/Models');
        File::put($tmpApp.'/Models/User.php', "<?php\nclass User {}\n");
        $this->app->useAppPath($tmpApp);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($tmpApp));

        // 仅 User.php 时不触发（零误报）
        $this->artisan('nova-admin:doctor')->assertExitCode(0);

        // 存在业务模型 Article.php 且未注册适配器：默认 WARN，--strict 失败
        File::put($tmpApp.'/Models/Article.php', "<?php\nclass Article {}\n");
        $this->artisan('nova-admin:doctor')
            ->expectsOutputToContain('检测到业务模型（Article）')
            ->assertExitCode(0);

        // 补齐模板渲染点以便隔离验证 --strict 仅因缺少适配器失败
        $tags = '';
        foreach (['home_banner1', 'home_banner2', 'detail_banner1', 'detail_banner2', 'category_banner1', 'category_banner2'] as $position) {
            $tags .= "<x-ad-head position=\"{$position}\" /><x-ad-body position=\"{$position}\" />";
        }
        $this->withViews(['home.blade.php' => $tags]);

        $this->artisan('nova-admin:doctor --strict')
            ->expectsOutputToContain('检测到业务模型（Article）')
            ->assertExitCode(1);

        // 显式 expect_content_adapters => false 可静音
        config()->set('nova-admin.url_governance.expect_content_adapters', false);
        $this->artisan('nova-admin:doctor --strict')->assertExitCode(0);

        // 注册 ContentAdapter 后通过
        config()->set('nova-admin.url_governance.expect_content_adapters', null);
        UrlGovernance::registerAdapter(new ContentAdapter(
            name: 'Articles',
            findByPath: fn () => null,
            isLive: fn () => false,
            retire: fn () => null,
        ));
        $this->artisan('nova-admin:doctor --strict')->assertExitCode(0);
    }

    public function test_ad_disabled_views_must_include_410_views_when_url_governance_enabled(): void
    {
        // 宿主列表覆盖 ad_disabled_views 挤掉 410 视图 → ERROR
        config()->set('nova-admin.ad_disabled_views', ['pages.show', 'errors::404']);
        $this->artisan('nova-admin:doctor')
            ->expectsOutputToContain('缺少 410 禁广告视图：errors::410, nova-admin::errors.410')
            ->assertExitCode(1);

        // 只保留其中一个仍判 ERROR
        config()->set('nova-admin.ad_disabled_views', ['pages.show', 'errors::404', 'errors::410']);
        $this->artisan('nova-admin:doctor')
            ->expectsOutputToContain('缺少 410 禁广告视图：nova-admin::errors.410')
            ->assertExitCode(1);

        // 两个都在即通过
        config()->set('nova-admin.ad_disabled_views', ['pages.show', 'errors::404', 'errors::410', 'nova-admin::errors.410']);
        $this->artisan('nova-admin:doctor')->assertExitCode(0);

        // 关闭 URL 治理时不检查
        config()->set('nova-admin.ad_disabled_views', ['pages.show', 'errors::404']);
        config()->set('nova-admin.url_governance.enabled', false);
        $this->artisan('nova-admin:doctor')->assertExitCode(0);
    }
}
