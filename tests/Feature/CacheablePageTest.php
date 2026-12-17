<?php

namespace Inova\NovaAdmin\Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Inova\NovaAdmin\NovaAdminServiceProvider;
use Orchestra\Testbench\TestCase;

class CacheablePageTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [NovaAdminServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->app['env'] = 'production';
        Route::middleware('nova.public')->get('/cache-probe', fn () => 'ok');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_default_cache_control_does_not_cap_at_midnight_and_emits_stale_directives(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-01 23:55:00'));

        $response = $this->get('/cache-probe')->assertOk();

        $this->assertTrue($response->headers->hasCacheControlDirective('public'));
        $this->assertSame('3600', $response->headers->getCacheControlDirective('max-age'));
        $this->assertSame('86400', $response->headers->getCacheControlDirective('s-maxage'));
        $this->assertSame('3600', $response->headers->getCacheControlDirective('stale-while-revalidate'));
        $this->assertSame('86400', $response->headers->getCacheControlDirective('stale-if-error'));
    }

    public function test_cap_at_end_of_day_opt_in_caps_s_maxage_with_floor(): void
    {
        config(['nova-admin.page_cache.cap_at_end_of_day' => true]);

        Carbon::setTestNow(Carbon::parse('2026-06-01 23:00:00'));
        $response = $this->get('/cache-probe')->assertOk();
        $this->assertSame('3599', $response->headers->getCacheControlDirective('s-maxage'));

        // 临近午夜保留 300 秒下限
        Carbon::setTestNow(Carbon::parse('2026-06-01 23:59:00'));
        $nearMidnight = $this->get('/cache-probe')->assertOk();
        $this->assertSame('300', $nearMidnight->headers->getCacheControlDirective('s-maxage'));
    }

    public function test_stale_directives_follow_config_and_omit_when_zero(): void
    {
        config([
            'nova-admin.page_cache.stale_while_revalidate' => 120,
            'nova-admin.page_cache.stale_if_error'         => 600,
        ]);

        $custom = $this->get('/cache-probe')->assertOk();
        $this->assertSame('120', $custom->headers->getCacheControlDirective('stale-while-revalidate'));
        $this->assertSame('600', $custom->headers->getCacheControlDirective('stale-if-error'));

        config([
            'nova-admin.page_cache.stale_while_revalidate' => 0,
            'nova-admin.page_cache.stale_if_error'         => 0,
        ]);

        $disabled = $this->get('/cache-probe')->assertOk();
        $this->assertFalse($disabled->headers->hasCacheControlDirective('stale-while-revalidate'));
        $this->assertFalse($disabled->headers->hasCacheControlDirective('stale-if-error'));
    }
}
