<?php

namespace Inova\NovaAdmin\Tests\Unit;

use Illuminate\Filesystem\Filesystem;
use Inova\NovaAdmin\Testing\PackageBoundary;
use PHPUnit\Framework\TestCase;

class PackageBoundaryTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir().'/nova-boundary-'.bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
        foreach (['app', 'routes', 'config', 'resources/views/errors', 'vendor/inova/nova-admin/src', 'vendor/inova/nova-rewrite/src'] as $dir) {
            mkdir($this->root.'/'.$dir, 0700, true);
        }
        $this->write('composer.json', '{"require":{"inova/nova-admin":"*","inova/nova-rewrite":"*"}}');
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->root);
    }

    private function write(string $path, string $code): void
    {
        file_put_contents($this->root.'/'.$path, $code);
    }

    public function test_reports_each_regression_with_location_and_package_alternative(): void
    {
        $this->write('app/Post.php', <<<'CODE'
        <?php
        namespace App;
        use Inova\NovaAdmin\Facades\UrlGovernance as Rules;
        use Inova\NovaAdmin\Models\UrlRule as Rule;
        use Inova\NovaRewrite\Support\UrlNormalizer as Base;
        use Illuminate\Support\Facades\View;
        use Illuminate\Support\ViewErrorBag;
        class Post extends \Illuminate\Database\Eloquent\Model {
            public function urlGovernancePath() { return $this->slug; }
            public static function booted() {
                static::saved(fn ($post) => Rules::removeSourceRules($post->slug));
                Rule::query()->where('source_path', '/abc')->first();
                \Illuminate\Support\Facades\DB::table('article_redirects')->get();
                View::share('errors', new ViewErrorBag());
            }
        }
        class UrlNormalizer extends Base {}
        enum WorkStatus: string { case Pending = 'pending'; }
        CODE);
        $this->write('routes/console.php', <<<'CODE'
        <?php
        Article::query()->published()->update(['went_live_at' => now()]);
        CODE);
        $issues = PackageBoundary::violations($this->root);
        $this->assertCount(8, $issues);
        foreach (['SyncsUrlRules', 'removeSourceRules', 'pathVariants', 'article_redirects', 'ViewErrorBag', 'UrlNormalizer', 'WorkStatus'] as $hint) {
            $this->assertMatchesRegularExpression('/app\/Post.php:\d+ .*'.$hint.'/', implode("\n", $issues));
        }
        $this->assertMatchesRegularExpression('/routes\/console.php:2 .*ScheduledPublication/', implode("\n", $issues));
    }

    public function test_detects_copied_methods_lists_and_fallback_view_despite_comments_and_formatting(): void
    {
        $method = <<<'CODE'
        public function normalize(string $url): string {
            $parts = parse_url(trim($url));
            if (!is_array($parts) || !isset($parts['host'])) { return ''; }
            return strtolower($parts['host']).'/'.trim($parts['path'] ?? '', '/');
        }
        CODE;
        $this->write('vendor/inova/nova-rewrite/src/Normalizer.php', '<?php class Normalizer {'.$method.'}');
        $this->write('app/Copy.php', '<?php class Copy {'.str_replace('normalize(', "other( /* copy */ ", str_replace('parse_url(', 'parse_url( /* input */ ', $method)).'}');
        $list = "['alpha', 'bravo', 'charlie', 'delta', 'echo', 'foxtrot', 'golf', 'hotel', 'india', 'juliet']";
        $this->write('vendor/inova/nova-rewrite/src/Rules.php', '<?php class Rules {const TERMS = '.$list.';}');
        $this->write('config/nova-rewrite.php', "<?php return ['terms' => $list];");
        $this->write('resources/views/errors/500.blade.php', "{{-- local --}}\n".file_get_contents(dirname(__DIR__, 2).'/resources/fallback/errors/500.blade.php'));
        $issues = PackageBoundary::violations($this->root);
        $this->assertCount(3, $issues);
        $this->assertStringContainsString('Normalizer.php', implode("\n", $issues));
        $this->assertStringContainsString('Rules.php', implode("\n", $issues));
        $this->assertStringContainsString('500.blade.php', implode("\n", $issues));
    }

    public function test_detects_thin_wrappers_but_allows_real_extensions(): void
    {
        $this->write('app/Services.php', <<<'CODE'
        <?php
        namespace App\Services;
        use Inova\NovaRewrite\Pipeline\HtmlAssembler;
        use Inova\NovaRewrite\Collect\StockImageProcessor as Processor;
        use Inova\NovaRewrite\Support\UrlNormalizer as Url;
        class HtmlCleaner {
            public function __construct(private HtmlAssembler $assembler) {}
            public function clean($html) { return $this->assembler->clean($html); }
        }
        class StockImageProcessor {
            public function process($binary) {
                $processor = new Processor();
                return $processor->processBinary($binary)['path'];
            }
        }
        class DuplicateCheckService {
            public function normalizeUrl($url) { return Url::normalize($url); }
        }
        CODE);
        $issues = PackageBoundary::violations($this->root);
        $this->assertCount(3, $issues);
        foreach (['HtmlAssembler', 'StockImageProcessor', 'UrlNormalizer'] as $hint) {
            $this->assertStringContainsString($hint, implode("\n", $issues));
        }
    }

    public function test_does_not_execute_code_or_flag_business_specific_extensions(): void
    {
        $this->write('app/Extensions.php', <<<'CODE'
        <?php
        namespace App;
        use Inova\NovaAdmin\Concerns\SyncsUrlRules as Sync;
        use Inova\NovaAdmin\Facades\UrlGovernance;
        use Inova\NovaRewrite\Pipeline\HtmlAssembler;
        use Inova\NovaRewrite\Support\UrlNormalizer;
        // DB::table('article_gones'); Article::query()->update(['went_live_at' => now()]);
        class Article extends \Illuminate\Database\Eloquent\Model {
            use Sync;
            public function urlGovernancePath() { return $this->slug; }
            public static function booted() { static::saved(fn () => purge_edge_cache('article')); }
        }
        class HtmlCleaner {
            public function clean($html) {
                if (str_contains($html, '<img')) { return media($html); }
                return app(HtmlAssembler::class)->clean($html);
            }
        }
        enum WorkStatus: string { case Open = 'open'; }
        class LocalUrl {
            public function normalizeUrl($url) {
                $url = applySiteRules($url);
                return UrlNormalizer::normalize($url);
            }
        }
        class Fetch extends \Inova\NovaRewrite\Collect\Fetch {
            public function resolve($url) { return UrlNormalizer::normalize(parent::resolve($url)); }
        }
        UrlGovernance::removeSourceRules('/a');
        \Inova\NovaAdmin\Models\UrlRule::query()->where('target_path', 'like', '/prefix%')->get();
        Other::where('source_path', '/abc')->first();
        Article::create(['went_live_at' => now()]);
        Article::query()->update(['went_live_at' => null]);
        echo 'article_path_redirects';
        throw new \Exception('do not execute');
        CODE);
        $this->write('resources/views/errors/500.blade.php', 'custom');
        $this->write('config/nova-admin.php', '<?php return ["sitemap" => ["enabled" => false]];');
        $this->write('ignored.php', '<?php class Broken {');
        $this->assertSame([], PackageBoundary::violations($this->root));
    }

    public function test_rejects_direct_writes_even_when_the_builder_is_chained(): void
    {
        $this->write('routes/console.php', <<<'CODE'
        <?php
        use Inova\NovaAdmin\Models\UrlRule as R;
        R::query()->whereKey(42)->delete();
        R::create(['source_path' => '/a']);
        \Illuminate\Support\Facades\DB::table('url_rules')->insert([]);
        CODE);
        $issues = PackageBoundary::violations($this->root);
        $this->assertCount(3, $issues);
        $this->assertStringContainsString('UrlRule::delete', implode("\n", $issues));
        $this->assertStringContainsString('UrlRule::create', implode("\n", $issues));
        $this->assertStringContainsString('url_rules', implode("\n", $issues));
    }

    public function test_unparseable_host_code_fails_with_relative_file_name(): void
    {
        $this->write('app/Invalid.php', '<?php class Broken {');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('app/Invalid.php');
        PackageBoundary::violations($this->root);
    }

    public function test_admin_only_host_does_not_apply_rewrite_rules(): void
    {
        $this->write('composer.json', '{"require":{"inova/nova-admin":"*"}}');
        $this->write('app/WorkStatus.php', '<?php enum WorkStatus: string {case Pending = "pending";}');
        $this->assertSame([], PackageBoundary::violations($this->root));
    }
}
