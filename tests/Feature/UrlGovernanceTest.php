<?php

namespace Inova\NovaAdmin\Tests\Feature;

use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Panel;
use Filament\Schemas\Components\Text as FilamentText;
use Filament\Schemas\Schema as FilamentSchema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Inova\NovaAdmin\Concerns\RecordsGoneOnDelete;
use Inova\NovaAdmin\Concerns\SyncsUrlRules;
use Inova\NovaAdmin\Facades\UrlGovernance;
use Inova\NovaAdmin\Filament\Pages\SiteOpsPage;
use Inova\NovaAdmin\Filament\Resources\UrlRuleResource;
use Inova\NovaAdmin\Models\UrlRule;
use Inova\NovaAdmin\NovaAdminPlugin;
use Inova\NovaAdmin\NovaAdminServiceProvider;
use Inova\NovaAdmin\Services\EdgeCacheService;
use Inova\NovaAdmin\Services\SitemapService;
use Inova\NovaAdmin\Services\UrlGovernanceService;
use Inova\NovaAdmin\UrlGovernance\ContentAdapter;
use Orchestra\Testbench\TestCase;
use RuntimeException;
use ZipArchive;

class UrlGovernanceTest extends TestCase
{
    use RefreshDatabase;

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

    protected function setUp(): void
    {
        parent::setUp();
        $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');

        Schema::create('sample_guides', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('title');
            $table->longText('body_html')->nullable();
            $table->longText('body_text')->nullable();
            $table->string('status')->default('published');
            $table->string('retire_reason')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        SiteOpsPage::rebuildSitemapUsing(null);
        UrlGovernance::clearAdapters();
        UrlGovernance::forgetCache();
        parent::tearDown();
    }

    public function test_saved_paths_republish_rename_reverse_withdraw_and_delete_from_original(): void
    {
        $guide = LifecycleGuide::create(['title' => 'one', 'slug' => 'one', 'status' => 'draft']);
        UrlGovernance::saveRule('/guides/one', 410);
        $guide->update(['status' => 'published']);
        $this->assertDatabaseCount('url_rules', 0);
        $guide->update(['slug' => 'two']);
        $this->assertDatabaseHas('url_rules', ['source_path' => '/guides/one', 'target_path' => '/guides/two']);
        $guide->update(['slug' => 'one']);
        $this->assertDatabaseCount('url_rules', 1);
        $this->assertDatabaseHas('url_rules', ['source_path' => '/guides/two', 'target_path' => '/guides/one']);
        $guide->update(['slug' => 'three', 'status' => 'draft']);
        $this->assertDatabaseCount('url_rules', 0);
        $guide->update(['status' => 'published']);
        $guide->fill(['status' => 'draft', 'slug' => 'unsaved'])->delete();
        $this->assertDatabaseHas('url_rules', ['source_path' => '/guides/three', 'status_code' => 410]);
    }

    public function test_restore_rejects_live_or_alias_and_respects_outer_mute(): void
    {
        $guide = LifecycleGuide::create(['title' => 'one', 'slug' => 'one', 'status' => 'published']);
        UrlGovernance::registerEloquent(
            model: LifecycleGuide::class,
            findByPath: fn () => $guide,
            isLive: fn ($record) => $record->status === 'published',
            retire: fn () => null,
            restore: fn () => true,
        );
        $options = ['rebuild_sitemap' => false, 'purge_edge_cache' => false];
        $revoke = fn ($path) => UrlGovernance::revokeRules([UrlGovernance::saveRule($path, 410)], $options)['restored'];
        $this->assertSame(0, $revoke('/guides/one'));
        UrlRule::$muted = true;
        try {
            $guide->update(['slug' => 'two']);
            $this->assertDatabaseCount('url_rules', 0);
            $guide->update(['status' => 'archived']);
            $this->assertSame(0, $revoke('/guides/one'));
            $this->assertSame(1, $revoke('/guides/two/'));
            $this->assertTrue(UrlRule::$muted);
        } finally {
            UrlRule::$muted = false;
        }
    }

    public function test_historical_slash_on_html_is_found_without_changing_canonical_url(): void
    {
        $this->assertSame(['/a.html', '/a.html/'], UrlGovernance::pathVariants('/a.html'));
        $this->assertSame('/a.html', UrlRule::normalizePath('/a.html/', true));
        $this->assertSame(['/'], UrlGovernance::pathVariants('/'));
    }

    public function test_fallback_500_renders_without_database(): void
    {
        config(['app.debug' => false]);
        $queries = [];
        Route::get('/test-failure', function () use (&$queries) {
            DB::connection()->beforeExecuting(function ($sql) use (&$queries) {
                $queries[] = $sql;
            });
            abort(500);
        });
        $this->get('/test-failure')->assertStatus(500)->assertSee('Service unavailable');
        $this->assertSame([], $queries);
    }

    public function test_path_cleanup_distinguishes_source_rules_and_incoming_redirects(): void
    {
        DB::table('url_rules')->insert([
            ['source_path' => '/page', 'status_code' => 410, 'target_path' => null],
            ['source_path' => '/page/', 'status_code' => 410, 'target_path' => null],
            ['source_path' => '/old', 'status_code' => 301, 'target_path' => '/page/'],
            ['source_path' => '/other', 'status_code' => 301, 'target_path' => '/keep'],
        ]);
        $this->assertTrue(UrlGovernance::isGoverned('/page'));
        $this->assertSame(0, UrlGovernance::removeSourceRules('/'));
        $this->assertSame(2, UrlGovernance::removeSourceRules('https://demo.example.com/Page?ref=1'));
        $this->assertFalse(UrlGovernance::isGoverned('/page/'));
        $this->assertTrue(UrlGovernance::isGoverned('/old'));
        $this->assertSame(1, UrlGovernance::removeRedirectsTargeting('/page'));
        $this->assertFalse(UrlGovernance::isGoverned('/old'));
        $this->assertSame(0, UrlGovernance::removeRedirectsTargeting('/page/'));
        $this->assertTrue(UrlGovernance::isGoverned('/other'));
    }

    public function test_plugin_registers_url_rule_resource_and_respects_disable_flag(): void
    {
        $panel = Panel::make()->id('admin');
        NovaAdminPlugin::make()->register($panel);
        $this->assertContains(UrlRuleResource::class, $panel->getResources());

        config()->set('nova-admin.url_governance.enabled', false);
        $panelOff = Panel::make()->id('admin-off');
        NovaAdminPlugin::make()->register($panelOff);
        $this->assertNotContains(UrlRuleResource::class, $panelOff->getResources());
    }

    public function test_middleware_serves_single_hop_301_and_direct_410_without_ads(): void
    {
        Route::get('/guides/kept-guide', fn () => response('kept ok', 200));

        $svc = app(UrlGovernanceService::class);
        $svc->saveRule('/guides/old-guide/', 301, '/guides/kept-guide', 'duplicate');
        $svc->saveRule('/guides/removed-guide/', 410, null, 'thin content');

        // 301：无论大小写/尾斜杠，单跳直达目标并保留 query
        $this->get('/Guides/Old-Guide/?utm=1')
            ->assertStatus(301)
            ->assertRedirect('http://localhost/guides/kept-guide?utm=1');

        // 410：无论有无尾斜杠，直接返回 HTTP 410 + noindex（非 404、非 200、不跳首页）
        $this->get('/guides/removed-guide')
            ->assertStatus(410)
            ->assertHeader('X-Robots-Tag', 'noindex')
            ->assertSee('Error 410')
            ->assertSee('noindex', false);

        $this->get('/GUIDES/REMOVED-GUIDE/')
            ->assertStatus(410);

        // 正常内容不受影响
        $this->get('/guides/kept-guide')->assertOk()->assertSee('kept ok');
    }

    public function test_preview_and_apply_with_custom_table_adapter_flattens_chains_rewrites_links_and_preserves_dates(): void
    {
        $oldPub = '2026-12-11 08:00:00';
        $keepPub = '2026-12-18 10:00:00';
        $keepUpd = '2026-12-19 12:00:00';

        DB::table('sample_guides')->insert([
            [
                'slug'         => 'old-dup',
                'title'        => 'Old Duplicate',
                'body_html'    => '<p>Old body</p>',
                'body_text'    => 'Old body',
                'status'       => 'published',
                'published_at' => $oldPub,
                'created_at'   => $oldPub,
                'updated_at'   => $oldPub,
            ],
            [
                'slug'         => 'kept-target',
                'title'        => 'Kept Target',
                'body_html'    => '<p>Self ref <a href="https://demo.example.com/guides/old-dup">self old</a> and <a href="/guides/thin-post/">thin link</a>.</p>',
                'body_text'    => 'Self ref self old and thin link.',
                'status'       => 'published',
                'published_at' => $keepPub,
                'created_at'   => $keepPub,
                'updated_at'   => $keepUpd,
            ],
            [
                'slug'         => 'thin-post',
                'title'        => 'Thin Post',
                'body_html'    => '<p>Short.</p>',
                'body_text'    => 'Short.',
                'status'       => 'published',
                'published_at' => $oldPub,
                'created_at'   => $oldPub,
                'updated_at'   => $oldPub,
            ],
            [
                'slug'         => 'other-kept',
                'title'        => 'Other Kept',
                'body_html'    => '<p>Read <a href="/guides/old-dup/">duplicate guide</a> and <a href="/guides/thin-post">thin guide</a>.</p>',
                'body_text'    => 'Read duplicate guide and thin guide.',
                'status'       => 'published',
                'published_at' => $keepPub,
                'created_at'   => $keepPub,
                'updated_at'   => $keepUpd,
            ],
        ]);

        // 历史已有指向 old-dup 与 thin-post 的旧 301
        UrlRule::create(['source_path' => '/guides/legacy-to-dup', 'status_code' => 301, 'target_path' => '/guides/old-dup']);
        UrlRule::create(['source_path' => '/guides/legacy-to-thin', 'status_code' => 301, 'target_path' => '/guides/thin-post']);

        // 注册非 articles 表（sample_guides）适配器
        UrlGovernance::registerEloquent(
            model: SampleGuideModel::class,
            findByPath: function (string $path) {
                $slug = str_starts_with($path, '/guides/') ? trim(substr($path, 8), '/') : null;

                return $slug ? SampleGuideModel::query()->where('slug', $slug)->first() : null;
            },
            isLive: fn (SampleGuideModel $g): bool => $g->status === 'published',
            retire: fn (SampleGuideModel $g, int $code, ?string $target, ?string $reason) => DB::table('sample_guides')
                ->where('id', $g->id)
                ->update([
                    'status'        => 'archived',
                    'retire_reason' => $reason,
                ]),
            name: '示例指南（sample_guides）',
            htmlColumn: 'body_html',
            textColumn: 'body_text',
            liveQuery: fn ($q) => $q->where('status', 'published'),
            pathOf: fn (object $row): string => '/guides/'.$row->slug,
            selectColumns: ['slug'],
        );

        app(SitemapService::class)->register(fn () => DB::table('sample_guides')
            ->where('status', 'published')
            ->get(['slug', 'published_at'])
            ->map(fn ($r) => ['loc' => '/guides/'.$r->slug, 'lastmod' => $r->published_at]));

        // 1. 校验冲突拦截（目标不存在）
        $bad = UrlGovernance::preview(
            [['source' => '/guides/old-dup', 'target' => '/guides/non-existent']],
            [],
        );
        $this->assertFalse($bad['ok']);
        $this->assertNotEmpty($bad['errors']);

        // 2. 正常 Dry-Run 预检
        $preview = UrlGovernance::preview(
            [['source' => 'https://demo.example.com/guides/old-dup/', 'target' => 'https://demo.example.com/guides/kept-target/']],
            [['source' => '/guides/thin-post/', 'reason' => '正文不足 750 词']],
        );
        $this->assertTrue($preview['ok']);
        $this->assertSame(1, $preview['redirect_count']);
        $this->assertSame(1, $preview['gone_count']);
        $this->assertSame(1, $preview['matched_301_sources']);
        $this->assertSame(1, $preview['matched_410_sources']);
        $this->assertSame(1, $preview['flatten_history_301']);
        $this->assertSame(1, $preview['convert_history_410']);
        $this->assertSame(2, $preview['link_rewrite_records']);
        $this->assertSame(2, $preview['link_rewrite_301']);
        $this->assertSame(2, $preview['link_rewrite_410']);

        // 3. 执行批量应用（含 Sitemap 与 Cloudflare 调用）
        $edge = $this->mock(EdgeCacheService::class);
        $edge->shouldReceive('purge')->once()->andReturnTrue();
        $edge->shouldReceive('purgeLater')->zeroOrMoreTimes();
        $edge->shouldReceive('flushPending')->zeroOrMoreTimes();

        $res = UrlGovernance::apply(
            [['source' => 'https://demo.example.com/guides/old-dup/', 'target' => 'https://demo.example.com/guides/kept-target/']],
            [['source' => '/guides/thin-post/', 'reason' => '正文不足 750 词']],
        );

        $this->assertTrue($res['cdn_purged']);
        $this->assertSame(1, $res['retired_301']);
        $this->assertSame(1, $res['retired_410']);

        // 历史链已拍平 & 指向 410 的历史 301 已转 410
        $this->assertDatabaseHas('url_rules', [
            'source_path' => '/guides/legacy-to-dup',
            'status_code' => 301,
            'target_path' => '/guides/kept-target',
        ]);
        $this->assertDatabaseHas('url_rules', [
            'source_path' => '/guides/legacy-to-thin',
            'status_code' => 410,
            'target_path' => null,
        ]);

        // 正文内链改写 + 防自链 + 不改动发布与更新时间
        $other = DB::table('sample_guides')->where('slug', 'other-kept')->first();
        $this->assertStringContainsString('href="/guides/kept-target"', (string) $other->body_html);
        $this->assertStringNotContainsString('thin-post', (string) $other->body_html);
        $this->assertStringContainsString('thin guide', (string) $other->body_html);
        $this->assertSame($keepPub, $other->published_at);
        $this->assertSame($keepUpd, $other->updated_at);

        $target = DB::table('sample_guides')->where('slug', 'kept-target')->first();
        $this->assertStringNotContainsString('<a ', (string) $target->body_html);
        $this->assertStringContainsString('self old', (string) $target->body_html);
        $this->assertStringContainsString('thin link', (string) $target->body_html);
        $this->assertSame($keepPub, $target->published_at);
        $this->assertSame($keepUpd, $target->updated_at);

        // Sitemap 已重建且仅剩保留文章
        $xml = app(SitemapService::class)->xml();
        $this->assertStringContainsString('/guides/kept-target', $xml);
        $this->assertStringContainsString('/guides/other-kept', $xml);
        $this->assertStringNotContainsString('/guides/old-dup', $xml);
        $this->assertStringNotContainsString('/guides/thin-post', $xml);
    }

    public function test_parser_reads_xlsx_and_text_and_cli_command_works(): void
    {
        $xlsxPath = sys_get_temp_dir().'/nova-url-gov-'.uniqid().'.xlsx';
        $this->createSampleXlsx($xlsxPath);

        try {
            $parsed = app(UrlGovernanceService::class)->parser()->parseXlsx($xlsxPath);
            $this->assertCount(1, $parsed['redirects']);
            $this->assertSame('https://demo.example.com/a/old/', $parsed['redirects'][0]['source']);
            $this->assertSame('https://demo.example.com/a/new/', $parsed['redirects'][0]['target']);
            $this->assertCount(1, $parsed['gones']);
            $this->assertSame('https://demo.example.com/b/gone/', $parsed['gones'][0]['source']);
            $this->assertSame('内容跑题', $parsed['gones'][0]['reason']);

            $this->artisan('url:govern', ['--file' => $xlsxPath, '--dry-run' => true])->assertSuccessful();
            $this->assertSame(0, UrlRule::count());

            $this->artisan('url:govern', ['--file' => $xlsxPath, '--apply' => true, '--no-purge' => true])->assertSuccessful();
            $this->assertDatabaseHas('url_rules', ['source_path' => '/a/old', 'status_code' => 301, 'target_path' => '/a/new']);
            $this->assertDatabaseHas('url_rules', ['source_path' => '/b/gone', 'status_code' => 410, 'reason' => '内容跑题']);
        } finally {
            @unlink($xlsxPath);
        }

        // 文本解析验证
        $textParsed = app(UrlGovernanceService::class)->parser()->parseText(
            "# 注释行\n/old-1 -> /new-1\n/old-2, /new-2",
            "/gone-1, 太短\n/gone-2"
        );
        $this->assertCount(2, $textParsed['redirects']);
        $this->assertCount(2, $textParsed['gones']);
        $this->assertSame('太短', $textParsed['gones'][0]['reason']);
    }

    public function test_records_gone_on_delete_trait_auto_creates_410_without_overwriting_301(): void
    {
        $live = SampleGuideModel::create([
            'slug'   => 'deleted-live',
            'title'  => 'Deleted Live',
            'status' => 'published',
        ]);
        $live->delete();

        $this->assertDatabaseHas('url_rules', [
            'source_path' => '/guides/deleted-live',
            'status_code' => 410,
        ]);

        // 已有 301 规则时，删除旧文不覆盖为 410
        UrlRule::create(['source_path' => '/guides/merged-live', 'status_code' => 301, 'target_path' => '/guides/kept']);
        $merged = SampleGuideModel::create([
            'slug'   => 'merged-live',
            'title'  => 'Merged Live',
            'status' => 'published',
        ]);
        $merged->delete();

        $this->assertDatabaseHas('url_rules', [
            'source_path' => '/guides/merged-live',
            'status_code' => 301,
            'target_path' => '/guides/kept',
        ]);
    }

    public function test_records_gone_on_delete_trait_supports_backed_enum_status_cast(): void
    {
        $published = SampleEnumGuideModel::create([
            'slug'   => 'enum-published',
            'title'  => 'Enum Published',
            'status' => SampleGuideStatus::Published,
        ]);
        $published->delete();

        $this->assertDatabaseHas('url_rules', [
            'source_path' => '/guides/enum-published',
            'status_code' => 410,
        ]);

        // 草稿与归档删除不自动写 410
        foreach ([
            ['slug' => 'enum-draft', 'status' => SampleGuideStatus::Draft],
            ['slug' => 'enum-archived', 'status' => SampleGuideStatus::Archived],
        ] as $row) {
            $item = SampleEnumGuideModel::create([
                'slug'   => $row['slug'],
                'title'  => $row['slug'],
                'status' => $row['status'],
            ]);
            $item->delete();

            $this->assertDatabaseMissing('url_rules', [
                'source_path' => '/guides/'.$row['slug'],
            ]);
        }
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

    public function test_save_rule_blocks_cycles_and_410_targets_and_flattens_multi_hop_targets(): void
    {
        $svc = app(UrlGovernanceService::class);

        // 1. 目标已指向 C：保存 A -> B 时自动拍平为 A -> C
        $svc->saveRule('/guides/b', 301, '/guides/c');
        $ruleA = $svc->saveRule('/guides/a', 301, '/guides/b');
        $this->assertSame('/guides/c', $ruleA->target_path);

        // 2. 两跳环路：库里已有 B -> C，禁止保存 C -> B
        try {
            $svc->saveRule('/guides/c', 301, '/guides/b');
            $this->fail('两跳环路应被拦截');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('循环跳转', $e->getMessage());
        }

        // 3. 三跳环路：库里已有 D -> E、E -> F（直接插库模拟未拍平历史链），禁止保存 F -> D
        DB::table('url_rules')->insert([
            ['source_path' => '/guides/d', 'status_code' => 301, 'target_path' => '/guides/e', 'created_at' => now(), 'updated_at' => now()],
            ['source_path' => '/guides/e', 'status_code' => 301, 'target_path' => '/guides/f', 'created_at' => now(), 'updated_at' => now()],
        ]);
        try {
            $svc->saveRule('/guides/f', 301, '/guides/d');
            $this->fail('三跳环路应被拦截');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('循环跳转', $e->getMessage());
        }

        // 4. 目标本身是 410：禁止指向 410 死链
        $svc->saveRule('/guides/gone', 410);
        try {
            $svc->saveRule('/guides/x', 301, '/guides/gone');
            $this->fail('指向 410 死链应被拦截');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('410', $e->getMessage());
        }

        // 5. 目标链条末端是 410：同样禁止
        DB::table('url_rules')->insert([
            'source_path' => '/guides/stale-hop',
            'status_code' => 301,
            'target_path' => '/guides/gone',
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);
        try {
            $svc->saveRule('/guides/y', 301, '/guides/stale-hop');
            $this->fail('间接指向 410 死链应被拦截');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('410', $e->getMessage());
        }
    }

    public function test_single_rule_saved_and_deleted_invalidate_sitemap_cache(): void
    {
        $sitemap = app(SitemapService::class);
        $sitemap->xml();
        $this->assertNotNull($sitemap->cachedXml());

        $rule = UrlRule::create(['source_path' => '/guides/one', 'status_code' => 410]);
        $this->assertNull($sitemap->cachedXml());

        $sitemap->xml();
        $this->assertNotNull($sitemap->cachedXml());
        app(UrlGovernanceService::class)->saveRule('/guides/one', 301, '/guides/two', ignoreId: $rule->id);
        $this->assertNull($sitemap->cachedXml());

        $sitemap->xml();
        $this->assertNotNull($sitemap->cachedXml());
        $rule->delete();
        $this->assertNull($sitemap->cachedXml());

        // sitemap.enabled = false 时不触碰包内 Sitemap 缓存
        $sitemap->xml();
        config()->set('nova-admin.sitemap.enabled', false);
        $rule2 = UrlRule::create(['source_path' => '/guides/three', 'status_code' => 410]);
        $this->assertNotNull($sitemap->cachedXml());
        $rule2->delete();
        $this->assertNotNull($sitemap->cachedXml());
    }

    public function test_after_link_rewrite_runs_only_post_commit_and_only_for_updated_adapters(): void
    {
        $idOld = DB::table('sample_guides')->insertGetId([
            'slug'      => 'old-post',
            'title'     => 'Old',
            'body_html' => '<p>Old</p>',
            'status'    => 'published',
        ]);
        $idKept = DB::table('sample_guides')->insertGetId([
            'slug'      => 'kept-post',
            'title'     => 'Kept',
            'body_html' => '<p>Kept</p>',
            'status'    => 'published',
        ]);
        $idLinker = DB::table('sample_guides')->insertGetId([
            'slug'      => 'linker-post',
            'title'     => 'Linker',
            'body_html' => '<p>See <a href="/guides/old-post">old</a>.</p>',
            'status'    => 'published',
        ]);

        $callbackCalls = [];
        $noopCalls = 0;

        UrlGovernance::registerEloquent(
            model: SampleGuideModel::class,
            findByPath: fn (string $p) => str_starts_with($p, '/guides/')
                ? SampleGuideModel::query()->where('slug', trim(substr($p, 8), '/'))->first()
                : null,
            isLive: fn (SampleGuideModel $g): bool => $g->status === 'published',
            retire: fn (SampleGuideModel $g) => DB::table('sample_guides')->where('id', $g->id)->update(['status' => 'archived']),
            htmlColumn: 'body_html',
            liveQuery: fn ($q) => $q->where('status', 'published'),
            pathOf: fn (object $row): string => '/guides/'.$row->slug,
            selectColumns: ['slug'],
            afterLinkRewrite: function (array $updatedIds, array $stats) use (&$callbackCalls): void {
                $callbackCalls[] = [
                    'ids'      => $updatedIds,
                    'stats'    => $stats,
                    'tx_level' => DB::transactionLevel(),
                ];
            },
        );

        // 第二个适配器无任何匹配记录，回调不应触发
        UrlGovernance::registerAdapter(new ContentAdapter(
            name: '空命中适配器',
            findByPath: fn () => null,
            isLive: fn () => false,
            retire: fn () => null,
            rewriteLinks: fn () => ['records' => 0, 'links_301' => 0, 'links_410' => 0, 'updated_ids' => []],
            afterLinkRewrite: function () use (&$noopCalls): void {
                $noopCalls++;
            },
        ));

        // 1. Dry-Run 预检不触发 afterLinkRewrite
        $preview = UrlGovernance::preview([['source' => '/guides/old-post', 'target' => '/guides/kept-post']], []);
        $this->assertTrue($preview['ok']);
        $this->assertSame([], $callbackCalls);
        $this->assertSame(0, $noopCalls);

        // 2. 事务中途异常回滚时不触发 afterLinkRewrite
        UrlGovernance::registerAdapter(new ContentAdapter(
            name: '触发回滚的适配器',
            findByPath: fn () => null,
            isLive: fn () => false,
            retire: fn () => null,
            rewriteLinks: function (array $r, array $g, bool $dryRun): array {
                if (! $dryRun) {
                    throw new RuntimeException('boom inside transaction');
                }

                return ['records' => 0, 'links_301' => 0, 'links_410' => 0];
            },
        ));

        try {
            UrlGovernance::apply([['source' => '/guides/old-post', 'target' => '/guides/kept-post']], [], ['purge_edge_cache' => false]);
            $this->fail('事务异常应抛出');
        } catch (RuntimeException $e) {
            $this->assertSame('boom inside transaction', $e->getMessage());
        }
        $this->assertSame([], $callbackCalls);
        $this->assertSame('published', DB::table('sample_guides')->where('id', $idOld)->value('status'));

        // 移除故障适配器后正常执行：事务提交后精确触发一次（tx_level === 0）
        $adapters = array_slice(UrlGovernance::adapters(), 0, 2);
        UrlGovernance::clearAdapters();
        foreach ($adapters as $a) {
            UrlGovernance::registerAdapter($a);
        }

        $baseTxLevel = DB::transactionLevel();

        UrlGovernance::apply(
            [['source' => '/guides/old-post', 'target' => '/guides/kept-post']],
            [],
            ['purge_edge_cache' => false, 'rebuild_sitemap' => false],
        );

        $this->assertCount(1, $callbackCalls);
        $this->assertSame([$idLinker], $callbackCalls[0]['ids']);
        $this->assertSame(['records' => 1, 'links_301' => 1, 'links_410' => 0], $callbackCalls[0]['stats']);
        $this->assertSame($baseTxLevel, $callbackCalls[0]['tx_level']);
        $this->assertSame(0, $noopCalls);
        $this->assertNotSame($idKept, $idLinker);
    }

    public function test_revoke_rules_restores_content_rebuilds_sitemap_and_queues_edge_purge(): void
    {
        $this->assertFalse(UrlGovernance::supportsRestore());

        DB::table('sample_guides')->insert([
            ['slug' => 'restorable-1', 'title' => 'R1', 'status' => 'archived', 'retire_reason' => '410'],
            ['slug' => 'restorable-2', 'title' => 'R2', 'status' => 'archived', 'retire_reason' => '301'],
        ]);

        $restoredRules = [];
        UrlGovernance::registerEloquent(
            model: SampleGuideModel::class,
            findByPath: fn (string $p) => str_starts_with($p, '/guides/')
                ? SampleGuideModel::query()->where('slug', trim(substr($p, 8), '/'))->first()
                : null,
            isLive: fn (SampleGuideModel $g): bool => $g->status === 'published',
            retire: fn (SampleGuideModel $g) => DB::table('sample_guides')->where('id', $g->id)->update(['status' => 'archived']),
            restore: function (SampleGuideModel $g, UrlRule $rule) use (&$restoredRules): void {
                $restoredRules[] = [$g->slug, $rule->source_path, $rule->status_code];
                DB::table('sample_guides')->where('id', $g->id)->update(['status' => 'published', 'retire_reason' => null]);
            },
        );
        $this->assertTrue(UrlGovernance::supportsRestore());

        $rule1 = UrlRule::create(['source_path' => '/guides/restorable-1', 'status_code' => 410, 'reason' => 'thin']);
        $rule2 = UrlRule::create(['source_path' => '/guides/restorable-2', 'status_code' => 301, 'target_path' => '/guides/kept']);

        $sitemapPurgeFlags = [];
        SiteOpsPage::rebuildSitemapUsing(function (bool $purge) use (&$sitemapPurgeFlags): string {
            $sitemapPurgeFlags[] = $purge;

            return '自建 Sitemap 已重建';
        }, managesEdgeCache: true);

        $edge = $this->mock(EdgeCacheService::class);
        $edge->shouldReceive('purgeLater')->once()->with('url_rule_revoked');
        $edge->shouldReceive('flushPending')->zeroOrMoreTimes();

        // 1. 撤销并恢复内容：rebuildSitemap 收到 purgeEdgeCache=false，整站 purgeLater 排队一次
        $res1 = UrlGovernance::revokeRules([$rule1], ['restore_content' => true, 'rebuild_sitemap' => true, 'purge_edge_cache' => true]);
        $this->assertSame(1, $res1['revoked']);
        $this->assertSame(1, $res1['restored']);
        $this->assertSame('自建 Sitemap 已重建', $res1['sitemap_message']);
        $this->assertTrue($res1['cdn_purged']);
        $this->assertDatabaseMissing('url_rules', ['id' => $rule1->id]);
        $this->assertFalse(UrlGovernance::isGoverned('/guides/restorable-1'));
        $this->assertSame('published', DB::table('sample_guides')->where('slug', 'restorable-1')->value('status'));
        $this->assertSame([['restorable-1', '/guides/restorable-1', 410]], $restoredRules);

        // 2. 撤销但不恢复内容、也不清整站缓存：rebuildSitemap 收到 purgeEdgeCache=true
        $res2 = UrlGovernance::revokeRules([$rule2], ['restore_content' => false, 'rebuild_sitemap' => true, 'purge_edge_cache' => false]);
        $this->assertSame(1, $res2['revoked']);
        $this->assertSame(0, $res2['restored']);
        $this->assertFalse($res2['cdn_purged']);
        $this->assertDatabaseMissing('url_rules', ['id' => $rule2->id]);
        $this->assertSame('archived', DB::table('sample_guides')->where('slug', 'restorable-2')->value('status'));
        $this->assertSame([false, true], $sitemapPurgeFlags);
    }

    public function test_url_rule_resource_configures_edit_sitemap_rebuild_and_revoke_restore_toggle(): void
    {
        $table = UrlRuleResource::table(new Table($this->createMock(\Filament\Tables\Contracts\HasTable::class)));
        $recordActions = $table->getRecordActions();
        $toolbarActions = $table->getToolbarActions();

        /** @var EditAction $editAction */
        $editAction = collect($recordActions)->first(fn ($a) => $a instanceof EditAction);
        /** @var DeleteAction $deleteAction */
        $deleteAction = collect($recordActions)->first(fn ($a) => $a instanceof DeleteAction);
        /** @var DeleteBulkAction $bulkAction */
        $bulkAction = collect($toolbarActions)->first(fn ($a) => $a instanceof DeleteBulkAction);

        $this->assertNotNull($editAction);
        $this->assertNotNull($deleteAction);
        $this->assertNotNull($bulkAction);

        // 无 restore 适配器时，撤销确认弹窗不含 restore_content 开关
        $this->assertSame([], $deleteAction->getSchema(FilamentSchema::make())?->getComponents() ?? []);
        $this->assertSame([], $bulkAction->getSchema(FilamentSchema::make())?->getComponents() ?? []);

        // 注册 restore 适配器后，单条与批量撤销弹窗均含 restore_content 开关且默认 true
        DB::table('sample_guides')->insert([
            ['slug' => 'ui-restore-1', 'title' => 'U1', 'status' => 'archived'],
            ['slug' => 'ui-restore-2', 'title' => 'U2', 'status' => 'archived'],
        ]);
        UrlGovernance::registerEloquent(
            model: SampleGuideModel::class,
            findByPath: fn (string $p) => str_starts_with($p, '/guides/')
                ? SampleGuideModel::query()->where('slug', trim(substr($p, 8), '/'))->first()
                : null,
            isLive: fn (SampleGuideModel $g): bool => $g->status === 'published',
            retire: fn () => null,
            restore: fn (SampleGuideModel $g) => DB::table('sample_guides')->where('id', $g->id)->update(['status' => 'published']),
        );

        $singleComponents = $deleteAction->getSchema(FilamentSchema::make())?->getComponents() ?? [];
        $bulkComponents = $bulkAction->getSchema(FilamentSchema::make())?->getComponents() ?? [];
        $this->assertCount(1, $singleComponents);
        $this->assertCount(1, $bulkComponents);
        $this->assertInstanceOf(Toggle::class, $singleComponents[0]);
        $this->assertSame('restore_content', $singleComponents[0]->getName());
        $this->assertTrue($singleComponents[0]->getDefaultState());
        $this->assertInstanceOf(Toggle::class, $bulkComponents[0]);
        $this->assertSame('restore_content', $bulkComponents[0]->getName());
        $this->assertTrue($bulkComponents[0]->getDefaultState());

        // 验证单条 EditAction 保存后会触发 SiteOpsPage::runRebuildSitemap(purgeEdgeCache: false)
        $rebuiltWith = [];
        SiteOpsPage::rebuildSitemapUsing(function (bool $purge) use (&$rebuiltWith): string {
            $rebuiltWith[] = $purge;

            return 'ok';
        }, managesEdgeCache: true);

        $rule = UrlRule::create(['source_path' => '/guides/edit-me', 'status_code' => 410]);
        $editAction->record($rule);
        $updated = $editAction->process(null, [
            'record' => $rule,
            'data'   => [
                'source_path' => '/guides/edit-me',
                'status_code' => 301,
                'target_path' => '/guides/new-home',
                'reason'      => 'changed',
            ],
        ]);

        $this->assertInstanceOf(UrlRule::class, $updated);
        $this->assertSame('/guides/new-home', $updated->target_path);
        $this->assertSame([false], $rebuiltWith);

        // 验证编辑态表单锁定 source_path 只读并显示提示；新建态可编辑且无提示
        $livewire = new class extends \Livewire\Component implements \Filament\Schemas\Contracts\HasSchemas
        {
            use \Filament\Schemas\Concerns\InteractsWithSchemas;
        };

        $createSchema = UrlRuleResource::form(FilamentSchema::make($livewire));
        $createSource = collect($createSchema->getComponents(withHidden: true))->first(fn ($c) => $c instanceof TextInput && $c->getName() === 'source_path');
        $this->assertInstanceOf(TextInput::class, $createSource);
        $this->assertFalse($createSource->isDisabled());
        $this->assertSame([], $createSource->getChildSchema(TextInput::BELOW_CONTENT_SCHEMA_KEY)?->getComponents() ?? []);

        $editSchema = UrlRuleResource::form(FilamentSchema::make($livewire)->record($rule));
        $editSource = collect($editSchema->getComponents(withHidden: true))->first(fn ($c) => $c instanceof TextInput && $c->getName() === 'source_path');
        $this->assertInstanceOf(TextInput::class, $editSource);
        $this->assertTrue($editSource->isDisabled());
        $editHelperComponents = $editSource->getChildSchema(TextInput::BELOW_CONTENT_SCHEMA_KEY)?->getComponents() ?? [];
        $this->assertCount(1, $editHelperComponents);
        $this->assertInstanceOf(FilamentText::class, $editHelperComponents[0]);
        $this->assertSame('更换源路径或需联动下线/清理内链请先撤销后重新单篇处理', $editHelperComponents[0]->getContent());

        // Filament 禁用字段提交时省略 source_path 键，EditAction::using 仍应取 $record->source_path 正常保存
        $updatedWithoutSource = $editAction->process(null, [
            'record' => $rule->fresh(),
            'data'   => [
                'status_code' => 410,
                'target_path' => null,
                'reason'      => 'switched to 410',
            ],
        ]);
        $this->assertInstanceOf(UrlRule::class, $updatedWithoutSource);
        $this->assertSame('/guides/edit-me', $updatedWithoutSource->source_path);
        $this->assertSame(410, $updatedWithoutSource->status_code);
        $this->assertNull($updatedWithoutSource->target_path);

        // 验证单条 DeleteAction 与批量 DeleteBulkAction 经由 revokeRules 联动恢复内容
        $r1 = UrlRule::create(['source_path' => '/guides/ui-restore-1', 'status_code' => 410]);
        $r2 = UrlRule::create(['source_path' => '/guides/ui-restore-2', 'status_code' => 410]);

        $this->assertTrue($deleteAction->process(null, ['record' => $r1, 'data' => ['restore_content' => true]]));
        $this->assertDatabaseMissing('url_rules', ['id' => $r1->id]);
        $this->assertSame('published', DB::table('sample_guides')->where('slug', 'ui-restore-1')->value('status'));

        $bulkAction->process(null, ['records' => collect([$r2]), 'data' => ['restore_content' => true]]);
        $this->assertDatabaseMissing('url_rules', ['id' => $r2->id]);
        $this->assertSame('published', DB::table('sample_guides')->where('slug', 'ui-restore-2')->value('status'));
        $this->assertSame([false, false, false, false], $rebuiltWith);
    }

    public function test_preview_and_apply_resolve_cross_batch_chains_and_validate_final_target(): void
    {
        DB::table('sample_guides')->insert([
            ['slug' => 'a', 'title' => 'A', 'status' => 'published'],
            ['slug' => 'b', 'title' => 'B', 'status' => 'archived'],
            ['slug' => 'c', 'title' => 'C', 'status' => 'published'],
        ]);

        UrlGovernance::registerEloquent(
            model: SampleGuideModel::class,
            findByPath: fn (string $p) => str_starts_with($p, '/guides/')
                ? SampleGuideModel::query()->where('slug', trim(substr($p, 8), '/'))->first()
                : null,
            isLive: fn (SampleGuideModel $g): bool => $g->status === 'published',
            retire: fn (SampleGuideModel $g) => DB::table('sample_guides')->where('id', $g->id)->update(['status' => 'archived']),
        );

        // 历史已有 B -> C
        UrlRule::create(['source_path' => '/guides/b', 'status_code' => 301, 'target_path' => '/guides/c']);

        // 1. 跨批 A -> B 自动拍平为 A -> C，且 validate_targets 校验最终目标 C（即使 B 已下线也应通过）
        $preview = UrlGovernance::preview(
            [['source' => '/guides/a', 'target' => '/guides/b']],
            [],
        );
        $this->assertTrue($preview['ok']);
        $this->assertSame('/guides/c', $preview['redirects'][0]['target']);
        $this->assertNotEmpty($preview['warnings']);
        $this->assertStringContainsString('/guides/c', implode(' ', $preview['warnings']));

        // 2. 当最终目标 C 不在线（即使中间跳 B 在线），validate_targets 仍校验拍平后的 C 并阻断
        DB::table('sample_guides')->where('slug', 'b')->update(['status' => 'published']);
        DB::table('sample_guides')->where('slug', 'c')->update(['status' => 'archived']);
        $badPreview = UrlGovernance::preview(
            [['source' => '/guides/a', 'target' => '/guides/b']],
            [],
        );
        $this->assertFalse($badPreview['ok']);
        $this->assertStringContainsString('/guides/c', implode(' ', $badPreview['errors']));

        // 恢复 C 上线后执行 apply，落库为单跳 A -> C
        DB::table('sample_guides')->where('slug', 'c')->update(['status' => 'published']);
        UrlGovernance::apply(
            [['source' => '/guides/a', 'target' => '/guides/b']],
            [],
            ['rebuild_sitemap' => false, 'purge_edge_cache' => false],
        );
        $this->assertDatabaseHas('url_rules', [
            'source_path' => '/guides/a',
            'status_code' => 301,
            'target_path' => '/guides/c',
        ]);
    }

    public function test_preview_blocks_cross_batch_410_targets_and_cycles_unless_overwritten_in_batch(): void
    {
        // 1. 跨批指向历史 410：阻断
        UrlRule::create(['source_path' => '/guides/gone-b', 'status_code' => 410]);
        $goneBlocked = UrlGovernance::preview(
            [['source' => '/guides/a', 'target' => '/guides/gone-b']],
            [],
        );
        $this->assertFalse($goneBlocked['ok']);
        $this->assertStringContainsString('410', implode(' ', $goneBlocked['errors']));

        // 1b. 本批同时将 gone-b 改写为 301 -> /guides/c 时不误报，自动拍平 A -> C
        $goneOverwritten = UrlGovernance::preview(
            [
                ['source' => '/guides/a', 'target' => '/guides/gone-b'],
                ['source' => '/guides/gone-b', 'target' => '/guides/c'],
            ],
            [],
        );
        $this->assertTrue($goneOverwritten['ok']);
        $this->assertSame('/guides/c', $goneOverwritten['redirects'][0]['target']);

        // 2. 跨批环路：历史 B -> A，本批 A -> B -> 阻断
        UrlRule::create(['source_path' => '/guides/cycle-b', 'status_code' => 301, 'target_path' => '/guides/cycle-a']);
        $cycleBlocked = UrlGovernance::preview(
            [['source' => '/guides/cycle-a', 'target' => '/guides/cycle-b']],
            [],
        );
        $this->assertFalse($cycleBlocked['ok']);
        $this->assertStringContainsString('循环跳转', implode(' ', $cycleBlocked['errors']));

        // 2b. 本批同时改写 B -> C 时不误报环路，自动拍平 A -> C
        $cycleResolved = UrlGovernance::preview(
            [
                ['source' => '/guides/cycle-a', 'target' => '/guides/cycle-b'],
                ['source' => '/guides/cycle-b', 'target' => '/guides/cycle-c'],
            ],
            [],
        );
        $this->assertTrue($cycleResolved['ok']);
        $this->assertSame('/guides/cycle-c', $cycleResolved['redirects'][0]['target']);
    }

    public function test_trailing_slash_variants_deduplicate_and_flatten_legacy_rules_without_duplicates(): void
    {
        // 模拟历史在 trailing_slash=false 下写入的无尾斜杠记录
        config()->set('nova-admin.url_governance.trailing_slash', false);
        DB::table('url_rules')->insert([
            ['source_path' => '/foo', 'status_code' => 301, 'target_path' => '/old-canon', 'created_at' => now(), 'updated_at' => now()],
            ['source_path' => '/legacy-to-foo', 'status_code' => 301, 'target_path' => '/foo', 'created_at' => now(), 'updated_at' => now()],
            ['source_path' => '/legacy-to-gone', 'status_code' => 301, 'target_path' => '/bar', 'created_at' => now(), 'updated_at' => now()],
            ['source_path' => '/bar', 'status_code' => 301, 'target_path' => '/old-canon', 'created_at' => now(), 'updated_at' => now()],
        ]);

        // 切换为 trailing_slash=true 后批量导入 /foo/ -> /new-canon/、/old/ -> /foo/ 与 /bar/ -> 410
        config()->set('nova-admin.url_governance.trailing_slash', true);
        UrlGovernance::forgetCache();

        $preview = UrlGovernance::preview(
            [
                ['source' => '/foo/', 'target' => '/new-canon/'],
                ['source' => '/old/', 'target' => '/foo/'],
            ],
            [
                ['source' => '/bar/', 'reason' => '下线'],
            ],
        );
        $this->assertTrue($preview['ok']);
        $this->assertSame(1, $preview['flatten_history_301']);
        $this->assertSame(1, $preview['convert_history_410']);

        $res = UrlGovernance::apply(
            [
                ['source' => '/foo/', 'target' => '/new-canon/'],
                ['source' => '/old/', 'target' => '/foo/'],
            ],
            [
                ['source' => '/bar/', 'reason' => '下线'],
            ],
            ['rebuild_sitemap' => false, 'purge_edge_cache' => false],
        );

        $this->assertSame(1, $res['flattened_history']);
        $this->assertSame(1, $res['converted_history']);

        // 无重复变体行：/foo 已被规范化覆盖为 /foo/，/bar 已覆盖为 /bar/
        $this->assertSame(1, DB::table('url_rules')->whereIn('source_path', ['/foo', '/foo/'])->count());
        $this->assertSame(1, DB::table('url_rules')->whereIn('source_path', ['/bar', '/bar/'])->count());
        $this->assertDatabaseHas('url_rules', ['source_path' => '/foo/', 'status_code' => 301, 'target_path' => '/new-canon/']);
        $this->assertDatabaseHas('url_rules', ['source_path' => '/old/', 'status_code' => 301, 'target_path' => '/new-canon/']);
        $this->assertDatabaseHas('url_rules', ['source_path' => '/legacy-to-foo', 'status_code' => 301, 'target_path' => '/new-canon/']);
        $this->assertDatabaseHas('url_rules', ['source_path' => '/bar/', 'status_code' => 410, 'target_path' => null]);
        $this->assertDatabaseHas('url_rules', ['source_path' => '/legacy-to-gone', 'status_code' => 410, 'target_path' => null]);

        // 历史同时残留 /dup 与 /dup/ 两条变体行时，saveRule 与 apply 均先删多余变体再更新，不报 UNIQUE 冲突
        DB::table('url_rules')->insert([
            ['source_path' => '/dup', 'status_code' => 301, 'target_path' => '/a/', 'created_at' => now(), 'updated_at' => now()],
            ['source_path' => '/dup/', 'status_code' => 301, 'target_path' => '/b/', 'created_at' => now(), 'updated_at' => now()],
        ]);
        $saved = app(UrlGovernanceService::class)->saveRule('/dup/', 301, '/final/');
        $this->assertSame('/dup/', $saved->source_path);
        $this->assertSame('/final/', $saved->target_path);
        $this->assertSame(1, DB::table('url_rules')->whereIn('source_path', ['/dup', '/dup/'])->count());
    }

    public function test_revoke_rules_does_not_increment_restored_when_restore_callback_returns_false(): void
    {
        DB::table('sample_guides')->insert([
            ['slug' => 'guard-skip', 'title' => 'Skip', 'status' => 'draft'],
            ['slug' => 'guard-ok', 'title' => 'Ok', 'status' => 'archived'],
        ]);

        UrlGovernance::registerEloquent(
            model: SampleGuideModel::class,
            findByPath: fn (string $p) => str_starts_with($p, '/guides/')
                ? SampleGuideModel::query()->where('slug', trim(substr($p, 8), '/'))->first()
                : null,
            isLive: fn (SampleGuideModel $g): bool => $g->status === 'published',
            retire: fn () => null,
            restore: function (SampleGuideModel $g): bool {
                if ($g->status !== 'archived') {
                    return false;
                }
                DB::table('sample_guides')->where('id', $g->id)->update(['status' => 'published']);

                return true;
            },
        );

        $ruleSkip = UrlRule::create(['source_path' => '/guides/guard-skip', 'status_code' => 410]);
        $resSkip = UrlGovernance::revokeRules([$ruleSkip], [
            'restore_content'  => true,
            'rebuild_sitemap'  => false,
            'purge_edge_cache' => false,
        ]);
        $this->assertSame(1, $resSkip['revoked']);
        $this->assertSame(0, $resSkip['restored']);
        $this->assertSame('draft', DB::table('sample_guides')->where('slug', 'guard-skip')->value('status'));

        // 批量混合场景：1 条返回 false、1 条返回 true -> revoked=2, restored=1
        $ruleSkip2 = UrlRule::create(['source_path' => '/guides/guard-skip', 'status_code' => 410]);
        $ruleOk = UrlRule::create(['source_path' => '/guides/guard-ok', 'status_code' => 410]);
        $resMix = UrlGovernance::revokeRules([$ruleSkip2, $ruleOk], [
            'restore_content'  => true,
            'rebuild_sitemap'  => false,
            'purge_edge_cache' => false,
        ]);
        $this->assertSame(2, $resMix['revoked']);
        $this->assertSame(1, $resMix['restored']);
        $this->assertSame('published', DB::table('sample_guides')->where('slug', 'guard-ok')->value('status'));
    }

    public function test_preview_link_rewrite_excludes_retiring_sources_and_matches_apply_counts(): void
    {
        DB::table('sample_guides')->insert([
            [
                'slug'      => 'retiring-301',
                'title'     => 'Retiring 301',
                'body_html' => '<p>Links to <a href="/guides/retiring-410">gone</a> and <a href="/guides/retiring-301">self</a>.</p>',
                'status'    => 'published',
            ],
            [
                'slug'      => 'retiring-410',
                'title'     => 'Retiring 410',
                'body_html' => '<p>Links to <a href="/guides/retiring-301">old 301</a>.</p>',
                'status'    => 'published',
            ],
            [
                'slug'      => 'kept-target',
                'title'     => 'Kept Target',
                'body_html' => '<p>Clean target.</p>',
                'status'    => 'published',
            ],
            [
                'slug'      => 'kept-linker',
                'title'     => 'Kept Linker',
                'body_html' => '<p>See <a href="/guides/retiring-301">moved</a> and <a href="/guides/retiring-410">gone</a>.</p>',
                'status'    => 'published',
            ],
        ]);

        UrlGovernance::registerEloquent(
            model: SampleGuideModel::class,
            findByPath: fn (string $p) => str_starts_with($p, '/guides/')
                ? SampleGuideModel::query()->where('slug', trim(substr($p, 8), '/'))->first()
                : null,
            isLive: fn (SampleGuideModel $g): bool => $g->status === 'published',
            retire: fn (SampleGuideModel $g) => DB::table('sample_guides')->where('id', $g->id)->update(['status' => 'archived']),
            htmlColumn: 'body_html',
            liveQuery: fn ($q) => $q->where('status', 'published'),
            pathOf: fn (object $row): string => '/guides/'.$row->slug,
            selectColumns: ['slug'],
        );

        $redirects = [['source' => '/guides/retiring-301', 'target' => '/guides/kept-target']];
        $gones = [['source' => '/guides/retiring-410', 'reason' => 'thin']];

        // 1. retire_content=false 时不下线源文章，预检包含所有存活文章（3 篇）
        $previewNoRetire = UrlGovernance::preview($redirects, $gones, ['retire_content' => false]);
        $this->assertTrue($previewNoRetire['ok']);
        $this->assertSame(3, $previewNoRetire['link_rewrite_records']);

        // 2. 默认 retire_content=true 时，预检排除即将下线的 retiring-301 与 retiring-410，仅计入 kept-linker（1 篇）
        $preview = UrlGovernance::preview($redirects, $gones);
        $this->assertTrue($preview['ok']);
        $this->assertSame(1, $preview['link_rewrite_records']);
        $this->assertSame(1, $preview['link_rewrite_301']);
        $this->assertSame(1, $preview['link_rewrite_410']);

        // 3. 实际 apply() 的统计与预检完全一致
        $applied = UrlGovernance::apply($redirects, $gones, [
            'rebuild_sitemap'  => false,
            'purge_edge_cache' => false,
        ]);
        $this->assertSame($preview['link_rewrite_records'], $applied['link_rewrite_records']);
        $this->assertSame($preview['link_rewrite_301'], $applied['link_rewrite_301']);
        $this->assertSame($preview['link_rewrite_410'], $applied['link_rewrite_410']);
    }

    public function test_records_gone_on_delete_converts_pointing_redirects_and_preserves_existing_redirect_variants(): void
    {
        config()->set('nova-admin.url_governance.trailing_slash', true);

        $live = SampleGuideModel::query()->create(['title' => 'Deleted Target', 'slug' => 'deleted-target', 'status' => 'published']);
        $redirected = SampleGuideModel::query()->create(['title' => 'Already Merged', 'slug' => 'already-merged', 'status' => 'published']);

        // 历史 301（无尾斜杠目标变体）指向即将删除的已上线文章（用 DB::table 模拟开启 trailing_slash 前遗留数据）
        DB::table('url_rules')->insert([
            'source_path' => '/guides/old-pointer/',
            'status_code' => UrlRule::STATUS_REDIRECT,
            'target_path' => '/guides/deleted-target',
            'reason'      => 'merged earlier',
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        // 即将删除的文章本身已有历史无尾斜杠 301 规则，删除时不应被 410 覆盖
        DB::table('url_rules')->insert([
            'source_path' => '/guides/already-merged',
            'status_code' => UrlRule::STATUS_REDIRECT,
            'target_path' => '/guides/canonical-target/',
            'reason'      => 'canonicalized',
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        // 预热缓存，验证删除后缓存同步失效
        $this->assertSame(UrlRule::STATUS_REDIRECT, UrlGovernance::rulesMap()['/guides/old-pointer']['code'] ?? null);

        $live->delete();
        $redirected->delete();

        $this->assertDatabaseHas('url_rules', [
            'source_path' => '/guides/deleted-target/',
            'status_code' => UrlRule::STATUS_GONE,
            'target_path' => null,
        ]);
        $this->assertDatabaseHas('url_rules', [
            'source_path' => '/guides/old-pointer/',
            'status_code' => UrlRule::STATUS_GONE,
            'target_path' => null,
        ]);
        $this->assertDatabaseHas('url_rules', [
            'source_path' => '/guides/already-merged',
            'status_code' => UrlRule::STATUS_REDIRECT,
            'target_path' => '/guides/canonical-target/',
        ]);

        $map = UrlGovernance::rulesMap();
        $this->assertSame(UrlRule::STATUS_GONE, $map['/guides/deleted-target']['code'] ?? null);
        $this->assertSame(UrlRule::STATUS_GONE, $map['/guides/old-pointer']['code'] ?? null);
        $this->assertSame(UrlRule::STATUS_REDIRECT, $map['/guides/already-merged']['code'] ?? null);
    }

    public function test_record_gone_batch_respects_muted_mode_skips_redirects_and_converts_pointing_301s(): void
    {
        UrlRule::query()->create([
            'source_path' => '/article/10',
            'status_code' => UrlRule::STATUS_REDIRECT,
            'target_path' => '/article/20',
            'reason'      => 'old merge',
        ]);
        UrlRule::query()->create([
            'source_path' => '/article/30',
            'status_code' => UrlRule::STATUS_REDIRECT,
            'target_path' => '/article/99',
            'reason'      => 'keep redirect',
        ]);

        UrlRule::$muted = true;
        try {
            $result = UrlGovernance::recordGone(['/article/20', '/article/30', '/article/20/', '/'], 'archive_hard_dirty');
        } finally {
            UrlRule::$muted = false;
        }

        $this->assertSame(['written' => 1, 'converted_redirects' => 1], $result);
        $this->assertDatabaseHas('url_rules', [
            'source_path' => '/article/20',
            'status_code' => UrlRule::STATUS_GONE,
            'target_path' => null,
            'reason'      => 'archive_hard_dirty',
        ]);
        $this->assertDatabaseHas('url_rules', [
            'source_path' => '/article/10',
            'status_code' => UrlRule::STATUS_GONE,
            'target_path' => null,
        ]);
        $this->assertDatabaseHas('url_rules', [
            'source_path' => '/article/30',
            'status_code' => UrlRule::STATUS_REDIRECT,
            'target_path' => '/article/99',
        ]);
        $this->assertSame(UrlRule::STATUS_GONE, UrlGovernance::rulesMap()['/article/10']['code'] ?? null);
    }

    protected function createSampleXlsx(string $path): void
    {
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="301合并" sheetId="1" r:id="rId1"/><sheet name="410下线" sheetId="2" r:id="rId2"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/></Relationships>');

        $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
            .'<row r="1"><c r="A1" t="inlineStr"><is><t>旧 URL（删掉）</t></is></c><c r="B1" t="inlineStr"><is><t>旧标题</t></is></c><c r="C1" t="inlineStr"><is><t>跳转到（保留的那篇）</t></is></c></row>'
            .'<row r="2"><c r="A2" t="inlineStr"><is><t>https://demo.example.com/a/old/</t></is></c><c r="B2" t="inlineStr"><is><t>Old Title</t></is></c><c r="C2" t="inlineStr"><is><t>https://demo.example.com/a/new/</t></is></c></row>'
            .'</sheetData></worksheet>');

        $zip->addFromString('xl/worksheets/sheet2.xml', '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
            .'<row r="1"><c r="A1" t="inlineStr"><is><t>URL</t></is></c><c r="B1" t="inlineStr"><is><t>标题</t></is></c><c r="G1" t="inlineStr"><is><t>原因</t></is></c></row>'
            .'<row r="2"><c r="A2" t="inlineStr"><is><t>https://demo.example.com/b/gone/</t></is></c><c r="B2" t="inlineStr"><is><t>Gone Title</t></is></c><c r="G2" t="inlineStr"><is><t>内容跑题</t></is></c></row>'
            .'</sheetData></worksheet>');

        $zip->close();
    }
}

class SampleGuideModel extends Model
{
    use RecordsGoneOnDelete;

    protected $table = 'sample_guides';

    protected $guarded = [];

    public function urlGovernancePath(): ?string
    {
        return '/guides/'.$this->slug;
    }
}

enum SampleGuideStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Archived = 'archived';
}

class SampleEnumGuideModel extends Model
{
    use RecordsGoneOnDelete;

    protected $table = 'sample_guides';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => SampleGuideStatus::class,
        ];
    }

    public function urlGovernancePath(): ?string
    {
        return '/guides/'.$this->slug;
    }
}

class LifecycleGuide extends Model
{
    use SyncsUrlRules;

    protected $table = 'sample_guides';

    protected $guarded = [];

    public function urlGovernancePath(): ?string
    {
        return '/guides/'.$this->slug;
    }
}
