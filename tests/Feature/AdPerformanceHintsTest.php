<?php

namespace Inova\NovaAdmin\Tests\Feature;

use Illuminate\Support\Facades\Route;
use Inova\NovaAdmin\NovaAdminServiceProvider;
use Orchestra\Testbench\TestCase;

class AdPerformanceHintsTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [NovaAdminServiceProvider::class];
    }

    public function test_injects_primary_secondary_preconnect_and_script_preload_for_gpt(): void
    {
        Route::middleware('nova.public')->get('/gpt-page', function () {
            return response(
                '<!doctype html><html><head><link rel="stylesheet" href="/app.css">'
                .'<script async src="https://securepubads.g.doubleclick.net/tag/js/gpt.js" crossorigin="anonymous"></script>'
                .'</head><body>ok</body></html>',
                200,
                ['Content-Type' => 'text/html; charset=UTF-8']
            );
        });

        $res = $this->get('/gpt-page')->assertOk();
        $head = explode('</head>', $res->getContent(), 2)[0];
        $links = implode("\n", $res->headers->all('link'));

        $this->assertStringContainsString('<link rel="preconnect" href="https://securepubads.g.doubleclick.net" crossorigin>', $head);
        $this->assertStringContainsString('<link rel="preconnect" href="https://pagead2.googlesyndication.com" crossorigin>', $head);
        $this->assertStringContainsString('<link rel="preload" as="script" href="https://securepubads.g.doubleclick.net/tag/js/gpt.js" crossorigin="anonymous">', $head);
        $this->assertLessThan(
            strpos($head, '<script async src="https://securepubads.g.doubleclick.net/tag/js/gpt.js"'),
            strpos($head, '<link rel="preload" as="script" href="https://securepubads.g.doubleclick.net/tag/js/gpt.js"')
        );
        $this->assertStringContainsString('<https://securepubads.g.doubleclick.net>; rel=preconnect; crossorigin', $links);
        $this->assertStringContainsString('<https://pagead2.googlesyndication.com>; rel=preconnect; crossorigin', $links);
        $this->assertStringContainsString('<https://securepubads.g.doubleclick.net/tag/js/gpt.js>; rel=preload; as=script; crossorigin', $links);
    }

    public function test_injects_adsense_secondary_domain_and_merges_existing_link_headers_without_duplication(): void
    {
        Route::middleware('nova.public')->get('/adsense-page', function () {
            return response(
                '<!doctype html><html><head>'
                .'<link rel="stylesheet" href="/app.css">'
                .'<link rel="preconnect" href="https://pagead2.googlesyndication.com" crossorigin>'
                .'<script async src="https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=ca-pub-123" crossorigin="anonymous"></script>'
                .'</head><body>ok</body></html>',
                200,
                [
                    'Content-Type' => 'text/html; charset=UTF-8',
                    'Link'         => '</app.css>; rel=preload; as=style',
                ]
            );
        });

        $res = $this->get('/adsense-page')->assertOk();
        $head = explode('</head>', $res->getContent(), 2)[0];
        $links = implode("\n", $res->headers->all('link'));

        $this->assertSame(1, substr_count($head, 'rel="preconnect" href="https://pagead2.googlesyndication.com"'));
        $this->assertStringContainsString('<link rel="preconnect" href="https://googleads.g.doubleclick.net" crossorigin>', $head);
        $this->assertStringContainsString('<link rel="preload" as="script" href="https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=ca-pub-123" crossorigin="anonymous">', $head);
        $this->assertStringContainsString('</app.css>; rel=preload; as=style', $links);
        $this->assertStringContainsString('<https://googleads.g.doubleclick.net>; rel=preconnect; crossorigin', $links);
    }

    public function test_skips_pages_without_ads_or_when_disabled_and_ignores_unknown_hosts(): void
    {
        Route::middleware('nova.public')->get('/clean-page', function () {
            return response(
                '<!doctype html><html><head><script src="https://unknown.example.com/a.js"></script></head><body>ok</body></html>',
                200,
                ['Content-Type' => 'text/html; charset=UTF-8']
            );
        });

        $clean = $this->get('/clean-page')->assertOk();
        $this->assertStringNotContainsString('rel="preconnect"', $clean->getContent());
        $this->assertEmpty($clean->headers->all('link'));

        config(['nova-admin.ad_performance_hints.enabled' => false]);
        Route::middleware('nova.public')->get('/disabled-page', function () {
            return response(
                '<!doctype html><html><head><script async src="https://securepubads.g.doubleclick.net/tag/js/gpt.js"></script></head><body>ok</body></html>',
                200,
                ['Content-Type' => 'text/html; charset=UTF-8']
            );
        });

        $disabled = $this->get('/disabled-page')->assertOk();
        $this->assertStringNotContainsString('rel="preconnect"', $disabled->getContent());
        $this->assertEmpty($disabled->headers->all('link'));
    }

    public function test_emits_same_origin_critical_css_and_lcp_image_early_hints_before_ad_hints(): void
    {
        Route::middleware('nova.public')->get('/early-hints-page', function () {
            return response(
                '<!doctype html><html><head>'
                .'<link rel="preload" as="image" href="http://localhost/articles/1/hero.webp" '
                .'imagesrcset="http://localhost/articles/1/hero-sm.webp 320w, http://localhost/articles/1/hero.webp 800w" '
                .'imagesizes="(max-width: 767px) 100vw, 800px" fetchpriority="high">'
                .'<link rel="preload" as="image" href="https://external.example.com/offsite.webp">'
                .'<link rel="stylesheet" href="http://localhost/build/assets/app.css">'
                .'<link rel="stylesheet" href="/themes/solar/theme.css?v=2">'
                .'<link rel="stylesheet" href="/css/print.css" media="print">'
                .'<link rel="stylesheet" href="/vendor/filament/app.css">'
                .'<link rel="stylesheet" href="https://cdn.example.com/third.css">'
                .'<script async src="https://securepubads.g.doubleclick.net/tag/js/gpt.js" crossorigin="anonymous"></script>'
                .'</head><body>ok</body></html>',
                200,
                ['Content-Type' => 'text/html; charset=UTF-8']
            );
        });

        $res = $this->get('/early-hints-page')->assertOk();
        $links = implode("\n", $res->headers->all('link'));

        $this->assertStringContainsString(
            '</articles/1/hero.webp>; rel=preload; as=image; imagesrcset="/articles/1/hero-sm.webp 320w, /articles/1/hero.webp 800w"; imagesizes="(max-width: 767px) 100vw, 800px"; fetchpriority=high',
            $links
        );
        $this->assertStringContainsString('</build/assets/app.css>; rel=preload; as=style', $links);
        $this->assertStringContainsString('</themes/solar/theme.css?v=2>; rel=preload; as=style', $links);
        $this->assertStringNotContainsString('print.css', $links);
        $this->assertStringNotContainsString('/vendor/filament/app.css', $links);
        $this->assertStringNotContainsString('cdn.example.com', $links);
        $this->assertStringNotContainsString('external.example.com', $links);

        // LCP 首图与同源 CSS 必须排在广告域 preconnect 之前
        $this->assertLessThan(strpos($links, '</build/assets/app.css>'), strpos($links, '</articles/1/hero.webp>'));
        $this->assertLessThan(strpos($links, '<https://securepubads.g.doubleclick.net>'), strpos($links, '</themes/solar/theme.css?v=2>'));
    }

    public function test_same_origin_early_hints_respect_style_cap_and_disable_switch(): void
    {
        config(['nova-admin.ad_performance_hints.max_early_hint_styles' => 2]);

        Route::middleware('nova.public')->get('/many-styles', function () {
            return response(
                '<!doctype html><html><head>'
                .'<link rel="stylesheet" href="/css/a.css">'
                .'<link rel="stylesheet" href="/css/b.css">'
                .'<link rel="stylesheet" href="/css/c.css">'
                .'</head><body>ok</body></html>',
                200,
                ['Content-Type' => 'text/html; charset=UTF-8']
            );
        });

        $capped = implode("\n", $this->get('/many-styles')->assertOk()->headers->all('link'));
        $this->assertStringContainsString('</css/a.css>', $capped);
        $this->assertStringContainsString('</css/b.css>', $capped);
        $this->assertStringNotContainsString('</css/c.css>', $capped);

        config(['nova-admin.ad_performance_hints.same_origin_early_hints' => false]);
        $this->assertEmpty($this->get('/many-styles')->assertOk()->headers->all('link'));
    }

    public function test_deduplicates_duplicate_whitelisted_ad_scripts_in_head_and_preconnects_ssp(): void
    {
        Route::middleware('nova.public')->get('/dup-ssp', function () {
            return response(
                '<!doctype html><html><head>'
                .'<script async src="https://cdn.pubfuture-ssp.com/v2/unit/pt.js"></script>'
                .'<script>window.slot1 = 1;</script>'
                .'<script async src="https://cdn.pubfuture-ssp.com/v2/unit/pt.js"></script>'
                .'<script async src="https://cdn.pubfuture-ssp.com/v2/unit/pt.js"></script>'
                .'<script src="https://unknown.example.com/custom.js"></script>'
                .'<script src="https://unknown.example.com/custom.js"></script>'
                .'</head><body>ok</body></html>',
                200,
                ['Content-Type' => 'text/html; charset=UTF-8']
            );
        });

        $res = $this->get('/dup-ssp')->assertOk();
        $html = $res->getContent();
        $head = explode('</head>', $html, 2)[0];

        $this->assertSame(1, substr_count($head, 'https://cdn.pubfuture-ssp.com/v2/unit/pt.js'));
        $this->assertStringContainsString('<link rel="preconnect" href="https://cdn.pubfuture-ssp.com" crossorigin>', $head);
        // 非白名单脚本保持不动，防止误删宿主自定义脚本
        $this->assertSame(2, substr_count($head, 'https://unknown.example.com/custom.js'));
        $this->assertStringContainsString('window.slot1 = 1;', $head);
    }

    public function test_injects_moderate_speculation_rules_and_skips_when_already_present_or_disabled(): void
    {
        Route::middleware('nova.public')->get('/mpa-article', function () {
            return response(
                '<!doctype html><html><head><title>A</title></head><body><a href="/article/2">Next</a></body></html>',
                200,
                ['Content-Type' => 'text/html; charset=UTF-8']
            );
        });

        $html = $this->get('/mpa-article')->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, '<script type="speculationrules">'));
        $this->assertStringContainsString('"eagerness":"moderate"', $html);
        $this->assertStringContainsString('"/admin/*"', $html);
        $this->assertStringContainsString('"/search/*"', $html);

        Route::middleware('nova.public')->get('/custom-spec', function () {
            return response(
                '<!doctype html><html><head></head><body><script type="speculationrules">{"prefetch":[]}</script></body></html>',
                200,
                ['Content-Type' => 'text/html; charset=UTF-8']
            );
        });
        $this->assertSame(1, substr_count($this->get('/custom-spec')->assertOk()->getContent(), 'speculationrules'));

        config(['nova-admin.ad_performance_hints.speculation_rules' => false]);
        $this->assertStringNotContainsString('speculationrules', $this->get('/mpa-article')->assertOk()->getContent());
    }

    public function test_mutating_html_preserves_original_view_instance_for_assert_view_has(): void
    {
        Route::middleware('nova.public')->get('/view-response', function () {
            return view('nova-admin::errors.500', ['error' => null, 'country' => 'japan']);
        });

        $res = $this->get('/view-response')
            ->assertOk()
            ->assertViewIs('nova-admin::errors.500')
            ->assertViewHas('error', null)
            ->assertViewHas('country', 'japan');

        $this->assertStringContainsString('<script type="speculationrules">', $res->getContent());
    }
}
