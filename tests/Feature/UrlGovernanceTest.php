<?php

namespace Inova\NovaAdmin\Tests\Feature;

use Filament\Panel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Inova\NovaAdmin\Concerns\RecordsGoneOnDelete;
use Inova\NovaAdmin\Facades\UrlGovernance;
use Inova\NovaAdmin\Filament\Resources\UrlRuleResource;
use Inova\NovaAdmin\Models\UrlRule;
use Inova\NovaAdmin\NovaAdminPlugin;
use Inova\NovaAdmin\NovaAdminServiceProvider;
use Inova\NovaAdmin\Services\EdgeCacheService;
use Inova\NovaAdmin\Services\SitemapService;
use Inova\NovaAdmin\Services\UrlGovernanceService;
use Orchestra\Testbench\TestCase;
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
        UrlGovernance::clearAdapters();
        UrlGovernance::forgetCache();
        parent::tearDown();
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
