<?php

namespace Inova\NovaAdmin\Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inova\NovaAdmin\Models\AdSpot;
use Inova\NovaAdmin\NovaAdminServiceProvider;
use Inova\NovaAdmin\Services\AdService;
use Orchestra\Testbench\TestCase;

class AdComponentTest extends TestCase
{
    use RefreshDatabase;

    protected function getPackageProviders($app): array
    {
        return [NovaAdminServiceProvider::class];
    }

    public function test_body_ad_is_rendered_in_a_centered_container(): void
    {
        $this->app->instance(AdService::class, new class extends AdService
        {
            public function body(string $position): string
            {
                return '<ins data-position="'.$position.'"></ins>';
            }
        });

        $html = Blade::render('<x-ad-body position="home_banner1" />');

        $this->assertStringContainsString('width: 100% !important', $html);
        $this->assertStringContainsString('text-align: center !important', $html);
        $this->assertStringContainsString('contain: layout;', $html);
        $this->assertStringContainsString('min-height: 250px !important;', $html);
        $this->assertStringContainsString('<ins data-position="home_banner1"></ins>', $html);
        $this->assertStringContainsString('class="ad"', $html);
    }

    public function test_ad_slot_min_height_and_contain_can_be_overridden_per_position_or_disabled(): void
    {
        $this->fakeBody();

        config([
            'nova-admin.ad_slot.min_height' => ['home_banner1' => '90px', 'default' => '280px'],
            'nova-admin.ad_slot.contain' => 'content',
        ]);

        $banner1 = Blade::render('<x-ad-body position="home_banner1" />');
        $banner2 = Blade::render('<x-ad-body position="home_banner2" />');
        $this->assertStringContainsString('min-height: 90px !important;', $banner1);
        $this->assertStringContainsString('contain: content;', $banner1);
        $this->assertStringContainsString('min-height: 280px !important;', $banner2);

        config([
            'nova-admin.ad_slot.min_height' => null,
            'nova-admin.ad_slot.contain' => null,
        ]);
        $plain = Blade::render('<x-ad-body position="home_banner1" />');
        $this->assertStringNotContainsString('min-height:', $plain);
        $this->assertStringNotContainsString('contain:', $plain);
    }

    // GPT 的固定宽度 __container__ 是块级元素，text-align 居中不了，要靠这段样式；一页只需一份
    public function test_centering_style_is_emitted_once_per_request(): void
    {
        $this->fakeBody();

        $html = Blade::render('<x-ad-body position="home_banner1" /><x-ad-body position="home_banner2" />');

        $this->assertSame(1, substr_count($html, '<style>'));
        $this->assertStringContainsString('.ad iframe,.ad [id$="__container__"]{margin-left:auto!important;margin-right:auto!important}', $html);
        $this->assertStringContainsString('.ad [id$="__container__"]{text-align:center!important}', $html);
        $this->assertLessThan(strpos($html, 'class="ad"'), strpos($html, '<style>'));
    }

    // 浮层位自己定位，不套包装，也不需要居中样式
    public function test_bare_body_ad_does_not_emit_centering_style(): void
    {
        $this->fakeBody();

        $this->assertStringNotContainsString('<style>', Blade::render('<x-ad-body position="anchor" :wrapper="false" />'));
    }

    // 项目 publish 覆盖 ad-slot 视图后，居中样式仍由组件输出
    public function test_centering_style_survives_an_overridden_slot_view(): void
    {
        $this->fakeBody();
        $dir = sys_get_temp_dir().'/nova-ad-slot-'.uniqid();
        mkdir($dir.'/components', 0777, true);
        file_put_contents($dir.'/components/ad-slot.blade.php', '<div class="ad custom">{!! $html !!}</div>');
        $this->app['view']->prependNamespace('nova-admin', $dir);

        $html = Blade::render('<x-ad-body position="home_banner1" />');

        $this->assertStringContainsString('<div class="ad custom">', $html);
        $this->assertStringContainsString('<style>', $html);
    }

    private function fakeBody(): void
    {
        $this->app->instance(AdService::class, new class extends AdService
        {
            public function body(string $position): string
            {
                return '<ins data-position="'.$position.'"></ins>';
            }
        });
    }

    public function test_empty_body_ad_does_not_render_a_container(): void
    {
        $this->app->instance(AdService::class, new class extends AdService
        {
            public function body(string $position): string
            {
                return '';
            }
        });

        $this->assertSame('', Blade::render('<x-ad-body position="home_banner1" />'));
    }

    public function test_unknown_body_ad_position_does_not_render_a_container_in_debug_mode(): void
    {
        config([
            'app.debug' => true,
            'nova-admin.ad_positions' => [],
        ]);

        $this->assertSame('', app(AdService::class)->body('unknown'));
        $this->assertSame('', Blade::render('<x-ad-body position="unknown" />'));
    }

    public function test_body_ad_without_wrapper_is_rendered_bare(): void
    {
        $this->app->instance(AdService::class, new class extends AdService
        {
            public function body(string $position): string
            {
                return '<ins data-position="'.$position.'"></ins>';
            }
        });

        $html = Blade::render('<x-ad-body position="anchor" :wrapper="false" />');

        $this->assertSame('<ins data-position="anchor"></ins>', $html);
    }

    public function test_whitespace_only_body_ad_does_not_render_a_container(): void
    {
        $this->app->instance(AdService::class, new class extends AdService
        {
            public function body(string $position): string
            {
                return "  \n\t ";
            }
        });

        $this->assertSame('', Blade::render('<x-ad-body position="home_banner1" />'));
        $this->assertSame('', Blade::render('<x-ad-body position="home_banner1" :wrapper="false" />'));
    }

    public function test_head_ad_is_rendered_without_a_container(): void
    {
        $this->app->instance(AdService::class, new class extends AdService
        {
            public function head(string $position): string
            {
                return '<script data-position="'.$position.'"></script>';
            }
        });

        $html = Blade::render('<x-ad-head position="global_head" />');

        $this->assertSame('<script data-position="global_head"></script>', $html);
    }

    public function test_empty_head_ad_does_not_render_anything(): void
    {
        $this->app->instance(AdService::class, new class extends AdService
        {
            public function head(string $position): string
            {
                return '';
            }
        });

        $this->assertSame('', Blade::render('<x-ad-head position="global_head" />'));
    }

    public function test_whitespace_only_ad_code_does_not_render_a_container(): void
    {
        $this->app->instance(AdService::class, new class extends AdService
        {
            public function body(string $position): string
            {
                return "  \n\t ";
            }
        });

        $this->assertSame('', trim(Blade::render('<x-ad-body position="home_banner1" />')));
    }

    public function test_project_can_override_the_ad_slot_wrapper_view(): void
    {
        view()->prependNamespace('nova-admin', $dir = sys_get_temp_dir().'/'.uniqid('nova-admin-views-', true));
        mkdir($dir.'/components', 0777, true);
        file_put_contents(
            $dir.'/components/ad-slot.blade.php',
            '<aside class="ad-slot" data-ad-position="{{ $position }}">{!! $html !!}</aside>',
        );

        $this->app->instance(AdService::class, new class extends AdService
        {
            public function body(string $position): string
            {
                return '<ins></ins>';
            }
        });

        $html = Blade::render('<x-ad-body position="home_banner1" />');

        $this->assertStringContainsString('<aside class="ad-slot" data-ad-position="home_banner1">', $html);
        $this->assertStringNotContainsString('width: 100% !important', $html);
    }

    public function test_all_active_spots_are_fetched_in_a_single_query(): void
    {
        AdSpot::query()->create(['position' => 'home_banner1', 'body_code' => '<i>1</i>', 'is_active' => true]);
        AdSpot::query()->create(['position' => 'home_banner2', 'body_code' => '<i>2</i>', 'is_active' => true]);

        $ads = app(AdService::class);
        $queries = 0;
        \Illuminate\Support\Facades\DB::listen(function () use (&$queries) {
            $queries++;
        });

        $this->assertSame('<i>1</i>', $ads->body('home_banner1'));
        $this->assertSame('<i>2</i>', $ads->body('home_banner2'));
        $this->assertSame(1, $queries);
    }

    public function test_ad_changes_are_visible_without_clearing_cache(): void
    {
        $ad = AdSpot::query()->create([
            'position' => 'home_banner1',
            'body_code' => '<div>old</div>',
            'is_active' => true,
        ]);

        $this->assertSame('<div>old</div>', app(AdService::class)->body('home_banner1'));

        $ad->update(['body_code' => '<div>new</div>']);

        $this->assertSame('<div>new</div>', app(AdService::class)->body('home_banner1'));
    }

    public function test_clearing_all_ad_spots_flushes_ad_service_cache(): void
    {
        AdSpot::query()->create([
            'position' => 'home_banner1',
            'body_code' => '<div>old</div>',
            'is_active' => true,
        ]);

        $this->assertSame('<div>old</div>', app(AdService::class)->body('home_banner1'));

        $this->assertSame(1, AdSpot::clearAll());
        $this->assertSame('', app(AdService::class)->body('home_banner1'));
    }

    public function test_active_spots_are_cached_across_requests_and_flushed_on_model_events(): void
    {
        $spot = AdSpot::query()->create([
            'position' => 'home_banner1',
            'body_code' => '<div>v1</div>',
            'is_active' => true,
        ]);

        $queries = 0;
        \Illuminate\Support\Facades\DB::listen(function () use (&$queries) {
            $queries++;
        });

        $this->assertSame('<div>v1</div>', app(AdService::class)->body('home_banner1'));
        $this->assertSame(1, $queries);
        $this->assertTrue(\Illuminate\Support\Facades\Cache::has(AdService::CACHE_KEY));

        // 模拟下一次请求的新实例：命中跨请求缓存，不再查库
        $this->assertSame('<div>v1</div>', (new AdService)->body('home_banner1'));
        $this->assertSame(1, $queries);

        // 模型更新与删除事件同步清理 memo 与底层缓存
        $spot->update(['body_code' => '<div>v2</div>']);
        $this->assertFalse(\Illuminate\Support\Facades\Cache::has(AdService::CACHE_KEY));
        $this->assertSame('<div>v2</div>', (new AdService)->body('home_banner1'));

        $spot->delete();
        $this->assertFalse(\Illuminate\Support\Facades\Cache::has(AdService::CACHE_KEY));
        $this->assertSame('', (new AdService)->body('home_banner1'));
    }

    public function test_ad_service_returns_empty_before_migrations_without_caching_failure(): void
    {
        \Illuminate\Support\Facades\Schema::drop('ad_spots');
        app(AdService::class)->flush();

        $this->assertSame('', app(AdService::class)->body('home_banner1'));
        $this->assertFalse(\Illuminate\Support\Facades\Cache::has(AdService::CACHE_KEY));
    }

    protected function fakeAds(): void
    {
        $this->app->instance(AdService::class, new class extends AdService
        {
            public function head(string $position): string
            {
                return '<script data-position="'.$position.'"></script>';
            }

            public function body(string $position): string
            {
                return '<ins data-position="'.$position.'"></ins>';
            }
        });
    }

    public function test_layout_head_renders_layout_positions_then_global_head_last(): void
    {
        $this->fakeAds();
        config(['nova-admin.ad_layout_positions' => ['anchor' => true, 'side_rail' => true, 'interstitial' => false]]);

        $html = Blade::render('<x-ad-layout-head />');

        $this->assertStringContainsString('data-position="anchor"', $html);
        $this->assertStringContainsString('data-position="side_rail"', $html);
        $this->assertStringNotContainsString('data-position="interstitial"', $html);
        $this->assertStringEndsWith('<script data-position="global_head"></script>', trim($html));
    }

    public function test_disabled_layout_ads_keep_only_global_head(): void
    {
        $this->fakeAds();

        $html = trim(Blade::render('<x-ad-layout-head :enabled="false" />'));

        $this->assertSame('<script data-position="global_head"></script>', $html);
    }

    public function test_layout_body_is_never_wrapped(): void
    {
        $this->fakeAds();

        $html = Blade::render('<x-ad-layout-body />');

        $this->assertStringContainsString('<ins data-position="anchor"></ins>', $html);
        $this->assertStringContainsString('<ins data-position="interstitial"></ins>', $html);
        $this->assertStringNotContainsString('text-align: center', $html);
        $this->assertStringEndsWith('<ins data-position="global_head"></ins>', trim($html));
    }

    public function test_content_positions_exclude_layout_positions_and_global_head(): void
    {
        $this->assertSame(
            ['home_banner1', 'home_banner2', 'detail_banner1', 'detail_banner2', 'category_banner1', 'category_banner2'],
            AdService::contentPositions(),
        );
    }
}
