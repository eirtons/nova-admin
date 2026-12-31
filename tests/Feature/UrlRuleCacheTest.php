<?php

namespace Inova\NovaAdmin\Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inova\NovaAdmin\Facades\UrlGovernance;
use Inova\NovaAdmin\Models\UrlRule;
use Inova\NovaAdmin\NovaAdminServiceProvider;
use Inova\NovaAdmin\Services\UrlGovernanceService;
use Orchestra\Testbench\TestCase;
use RuntimeException;

class UrlRuleCacheTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [NovaAdminServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.url', 'https://demo.example.com');
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver'   => 'sqlite',
            'database' => ':memory:',
            'prefix'   => '',
        ]);
    }

    // 必须能提交最外层事务，不能用 RefreshDatabase 的测试事务包住整个用例。
    protected function setUp(): void
    {
        parent::setUp();
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    }

    public function test_uncommitted_map_is_private_and_rollback_keeps_the_previous_map(): void
    {
        UrlGovernance::saveRule('/old', 410);
        $this->assertTrue(UrlGovernance::isGoverned('/old'));
        DB::beginTransaction();
        try {
            UrlGovernance::removeSourceRules('/old');
            $this->assertFalse(UrlGovernance::isGoverned('/old'));
        } finally {
            DB::rollBack();
        }
        $this->assertTrue(UrlGovernance::isGoverned('/old'));
        app()->forgetScopedInstances();
        $this->assertTrue(UrlGovernance::isGoverned('/old'));
    }

    public function test_late_reader_cannot_repopulate_the_current_generation_after_commit(): void
    {
        UrlGovernance::saveRule('/old', 410);
        $map = UrlGovernance::rulesMap();
        $key = config('nova-admin.url_governance.cache_key');
        $generation = Cache::get($key.':generation');
        $this->assertNotEmpty($generation);
        DB::transaction(function () use ($generation, $key) {
            DB::transaction(fn () => UrlGovernance::removeSourceRules('/old'));
            $this->assertSame($generation, Cache::get($key.':generation'));
            $this->assertFalse(UrlGovernance::isGoverned('/old'));
        });
        Cache::put($key.':'.$generation, $map, 3600);
        app()->forgetScopedInstances();
        $this->assertFalse(UrlGovernance::isGoverned('/old'));
        $this->assertNotSame($generation, Cache::get($key.':generation'));
    }

    public function test_new_job_drops_local_snapshot_without_losing_registered_service(): void
    {
        $service = app(UrlGovernanceService::class);
        UrlGovernance::saveRule('/old', 410);
        $this->assertTrue($service->isGoverned('/old'));
        DB::table('url_rules')->delete();
        Cache::forget(config('nova-admin.url_governance.cache_key').':generation');
        app()->forgetScopedInstances();
        $this->assertSame($service, app(UrlGovernanceService::class));
        $this->assertFalse($service->isGoverned('/old'));
    }

    public function test_is_governed_and_rules_map_request_cache(): void
    {
        UrlRule::create(['source_path' => '/guides/old-301', 'status_code' => 301, 'target_path' => '/guides/new']);
        UrlRule::create(['source_path' => '/guides/old-410', 'status_code' => 410]);

        $this->assertTrue(UrlGovernance::isGoverned('/guides/old-301'));
        $this->assertTrue(UrlGovernance::isGoverned('/Guides/Old-301/'));
        $this->assertTrue(UrlGovernance::isGoverned('https://demo.example.com/guides/old-410/?ref=1'));
        $this->assertFalse(UrlGovernance::isGoverned('/guides/new'));
        $this->assertFalse(UrlGovernance::isGoverned(''));

        // 请求内内存缓存生效：绕过模型直接删库与持久化缓存，未调 forgetCache 前仍命中内存缓存
        DB::table('url_rules')->where('source_path', '/guides/old-410')->delete();
        Cache::forget((string) config('nova-admin.url_governance.cache_key'));
        $this->assertTrue(UrlGovernance::isGoverned('/guides/old-410'));

        // 调用 forgetCache 后同步清空请求内缓存
        UrlGovernance::forgetCache();
        $this->assertFalse(UrlGovernance::isGoverned('/guides/old-410'));

        // 关闭开关时直接返回 false
        config()->set('nova-admin.url_governance.enabled', false);
        $this->assertFalse(UrlGovernance::isGoverned('/guides/old-301'));
        config()->set('nova-admin.url_governance.enabled', true);

        // 异常降级返回 false（不抛异常）
        $broken = new class(app(\Inova\NovaAdmin\Services\UrlRuleImportParser::class)) extends UrlGovernanceService
        {
            public function rulesMap(): array
            {
                throw new RuntimeException('cache down');
            }
        };
        $this->assertFalse($broken->isGoverned('/guides/old-301'));
    }

    public function test_rules_map_dynamically_normalizes_legacy_target_path_for_trailing_slash(): void
    {
        // 模拟历史在 trailing_slash=false 下写入的存量记录与旧持久化缓存
        config()->set('nova-admin.url_governance.trailing_slash', false);
        UrlRule::create(['source_path' => '/guides/legacy', 'status_code' => 301, 'target_path' => '/guides/canonical']);
        UrlRule::create(['source_path' => '/files/old.pdf', 'status_code' => 301, 'target_path' => '/files/new.pdf']);

        $before = UrlGovernance::rulesMap();
        $this->assertSame('/guides/canonical', $before['/guides/legacy']['target']);
        $this->assertSame('/files/new.pdf', $before['/files/old.pdf']['target']);

        // 后续站点开启 trailing_slash=true，即使持久化缓存未清、仅重新构造请求内状态，也会动态对齐尾斜杠
        config()->set('nova-admin.url_governance.trailing_slash', true);
        $freshService = new UrlGovernanceService(app(\Inova\NovaAdmin\Services\UrlRuleImportParser::class));
        $afterFromStaleCache = $freshService->rulesMap();
        $this->assertSame('/guides/canonical/', $afterFromStaleCache['/guides/legacy']['target']);
        $this->assertSame('/files/new.pdf', $afterFromStaleCache['/files/old.pdf']['target']);

        // 正常清缓存重读库同样单跳直达带尾斜杠目标
        UrlGovernance::forgetCache();
        $this->get('/guides/legacy')
            ->assertStatus(301)
            ->assertRedirect('http://localhost/guides/canonical/');
    }
}
