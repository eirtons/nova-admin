<?php

namespace Inova\NovaAdmin\Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Inova\NovaAdmin\NovaAdminServiceProvider;
use Inova\NovaAdmin\Services\AdService;
use Orchestra\Testbench\TestCase;

class PublicDefaultsTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [NovaAdminServiceProvider::class];
    }

    public function test_noindex_outside_production_injects_header_in_staging_and_skips_in_production_and_testing(): void
    {
        Route::middleware('nova.public')->get('/seo-probe', fn () => 'ok');
        Route::middleware('nova.public')->get('/seo-custom', fn () => response('ok')->header('X-Robots-Tag', 'noindex, follow'));

        // testing 环境默认不介入，避免影响宿主针对可收录页的断言
        $this->get('/seo-probe')->assertOk()->assertHeaderMissing('X-Robots-Tag');

        // staging / local 非生产环境自动注入 noindex, nofollow
        $this->app['env'] = 'staging';
        $this->get('/seo-probe')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        // 已有 X-Robots-Tag 时保留原值不覆盖
        $this->get('/seo-custom')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, follow');

        // 关闭开关时不输出
        config(['nova-admin.seo.noindex_outside_production' => false]);
        $this->get('/seo-probe')->assertOk()->assertHeaderMissing('X-Robots-Tag');

        // 生产环境不注入
        config(['nova-admin.seo.noindex_outside_production' => true]);
        $this->app['env'] = 'production';
        $this->get('/seo-probe')->assertOk()->assertHeaderMissing('X-Robots-Tag');
    }

    public function test_ad_slot_emits_position_class_and_respects_margin_and_min_height_config(): void
    {
        $mock = \Mockery::mock(AdService::class);
        $mock->shouldReceive('body')->with('home_banner1')->andReturn('<ins>ad-1</ins>');
        $mock->shouldReceive('body')->with('detail_banner1')->andReturn('<ins>ad-2</ins>');
        $this->app->instance(AdService::class, $mock);

        config([
            'nova-admin.ad_slot.margin'     => '24px auto',
            'nova-admin.ad_slot.min_height' => [
                'home_banner1' => '250px',
            ],
        ]);

        $homeHtml = Blade::render('<x-ad-body position="home_banner1" />');
        $this->assertStringContainsString('class="ad" data-ad-position="home_banner1"', $homeHtml);
        $this->assertStringContainsString('margin: 24px auto !important;', $homeHtml);
        $this->assertStringContainsString('min-height: 250px !important;', $homeHtml);

        $detailHtml = Blade::render('<x-ad-body position="detail_banner1" />');
        $this->assertStringContainsString('class="ad" data-ad-position="detail_banner1"', $detailHtml);
        $this->assertStringNotContainsString('min-height:', $detailHtml);
    }

    public function test_zero_dependency_error_500_view_renders_cleanly(): void
    {
        $html = view('nova-admin::errors.500')->render();

        $this->assertStringContainsString('<title>Internal Server Error</title>', $html);
        $this->assertStringContainsString('<meta name="robots" content="noindex">', $html);
        $this->assertStringNotContainsString('site_setting', $html);
    }
}
