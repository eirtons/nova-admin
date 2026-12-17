<?php

namespace Inova\NovaAdmin\Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inova\NovaAdmin\Models\SiteConfig;
use Inova\NovaAdmin\NovaAdminServiceProvider;
use Inova\NovaAdmin\Services\SiteConfigService;
use Orchestra\Testbench\TestCase;

class SiteConfigServiceTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [NovaAdminServiceProvider::class];
    }

    public function test_get_returns_default_before_migrations_run_without_caching_failure(): void
    {
        $service = $this->app->make(SiteConfigService::class);

        $this->assertSame('Laravel', $service->get('site_name', 'Laravel'));
        $this->assertFalse(Cache::has(SiteConfigService::CACHE_KEY));

        // 迁移后即便绕过模型事件直接入库，也不应被之前的异常态缓存卡住
        $this->artisan('migrate')->assertExitCode(0);
        DB::table('site_configs')->insert([
            'key'   => 'site_name',
            'value' => 'Recovered Site',
            'type'  => 'string',
        ]);

        $this->assertSame('Recovered Site', $service->get('site_name', 'Laravel'));
    }

    public function test_multiple_keys_are_loaded_in_a_single_query_and_cached_across_requests(): void
    {
        $this->artisan('migrate')->assertExitCode(0);

        $service = $this->app->make(SiteConfigService::class);
        $service->set('site_name', 'NewsFlow', 'string');
        $service->set('feature_enabled', true, 'boolean');
        $service->set('max_items', 25, 'integer');
        $service->set('social_links', ['x' => 'https://x.com/test'], 'json');
        $service->set('nullable_key', null, 'string');
        $service->flush();

        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });

        $this->assertSame('NewsFlow', $service->get('site_name'));
        $this->assertTrue($service->get('feature_enabled'));
        $this->assertSame(25, $service->get('max_items'));
        $this->assertSame(['x' => 'https://x.com/test'], $service->get('social_links'));
        $this->assertNull($service->get('nullable_key', 'fallback'));
        $this->assertSame('default_a', $service->get('missing_key', 'default_a'));
        $this->assertSame('default_b', $service->get('missing_key', 'default_b'));
        $this->assertSame(1, $queries);

        // 新建实例模拟下一次请求，应直接命中跨请求缓存（0 SQL）
        $nextRequest = new SiteConfigService;
        $this->assertSame('NewsFlow', $nextRequest->get('site_name'));
        $this->assertSame(25, $nextRequest->get('max_items'));
        $this->assertSame(1, $queries);
    }

    public function test_set_forget_and_model_events_invalidate_cache_immediately(): void
    {
        $this->artisan('migrate')->assertExitCode(0);

        $service = $this->app->make(SiteConfigService::class);
        $service->set('site_name', 'Initial');
        $this->assertSame('Initial', $service->get('site_name'));
        $this->assertTrue(Cache::has(SiteConfigService::CACHE_KEY));

        // set() 立即失效缓存
        $service->set('site_name', 'Updated');
        $this->assertFalse(Cache::has(SiteConfigService::CACHE_KEY));
        $this->assertSame('Updated', $service->get('site_name'));
        $this->assertSame('Updated', (new SiteConfigService)->get('site_name'));

        // 模型 saved 事件立即失效缓存
        $model = SiteConfig::query()->where('key', 'site_name')->firstOrFail();
        $model->update(['value' => 'FromModel']);
        $this->assertFalse(Cache::has(SiteConfigService::CACHE_KEY));
        $this->assertSame('FromModel', $service->get('site_name'));
        $this->assertSame('FromModel', (new SiteConfigService)->get('site_name'));

        // 模型 created / deleted 事件立即失效缓存
        $extra = SiteConfig::query()->create(['key' => 'tagline', 'value' => 'Hello', 'type' => 'string']);
        $this->assertSame('Hello', $service->get('tagline'));

        $extra->delete();
        $this->assertFalse(Cache::has(SiteConfigService::CACHE_KEY));
        $this->assertSame('gone', $service->get('tagline', 'gone'));

        // forget() 批量删除也立即失效缓存
        $service->forget('site_name');
        $this->assertFalse(Cache::has(SiteConfigService::CACHE_KEY));
        $this->assertSame('fallback', $service->get('site_name', 'fallback'));
        $this->assertSame('fallback', (new SiteConfigService)->get('site_name', 'fallback'));
    }

    public function test_service_falls_back_gracefully_when_cache_is_not_bound(): void
    {
        $this->artisan('migrate')->assertExitCode(0);

        DB::table('site_configs')->insert([
            'key'   => 'site_name',
            'value' => 'NoCacheSite',
            'type'  => 'string',
        ]);

        $this->app->offsetUnset('cache');

        $service = new SiteConfigService;
        $this->assertSame('NoCacheSite', $service->get('site_name'));

        $service->flush();
        $this->assertSame('NoCacheSite', $service->get('site_name'));
    }
}
