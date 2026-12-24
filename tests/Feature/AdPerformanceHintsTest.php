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
}
