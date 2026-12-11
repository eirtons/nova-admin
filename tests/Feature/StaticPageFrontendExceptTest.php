<?php

namespace Inova\NovaAdmin\Tests\Feature;

use Filament\Support\SupportServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Inova\NovaAdmin\Models\StaticPage;
use Inova\NovaAdmin\NovaAdminServiceProvider;
use Inova\NovaAdmin\Services\SitemapService;
use Livewire\LivewireServiceProvider;
use Orchestra\Testbench\TestCase;

class StaticPageFrontendExceptTest extends TestCase
{
    use RefreshDatabase;

    protected string $viewDir;

    protected function getPackageProviders($app): array
    {
        return [LivewireServiceProvider::class, SupportServiceProvider::class, NovaAdminServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        $app['config']->set('nova-admin.static_pages.frontend.enabled', true);
        $app['config']->set('nova-admin.static_pages.frontend.except', ['contact']);
        $app['config']->set('nova-admin.static_pages.footer_views', ['nova-except-test.footer']);
        $app['config']->set('nova-admin.sitemap.cache_ttl', 0);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->viewDir = sys_get_temp_dir().'/nova-admin-except-views-'.uniqid();
        File::ensureDirectoryExists($this->viewDir.'/nova-except-test');
        File::put($this->viewDir.'/nova-except-test/footer.blade.php', '{{ $footerPages->pluck(\'slug\')->implode(\',\') }}');
        View::addLocation($this->viewDir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->viewDir);

        parent::tearDown();
    }

    public function test_excluded_slug_is_not_registered_by_package_while_others_still_render(): void
    {
        StaticPage::create(['slug' => 'about', 'title' => 'About', 'content' => '<h1>About Us</h1><p>Hi</p>', 'is_active' => true]);
        StaticPage::create(['slug' => 'contact', 'title' => 'Contact', 'content' => '<h1>Contact</h1><p>Email us</p>', 'is_active' => true]);

        $this->get('/about')->assertOk()->assertSee('<h1>About Us</h1>', false);
        $this->get('/contact')->assertNotFound();
    }

    public function test_host_can_register_web_route_for_excluded_slug_without_conflict(): void
    {
        StaticPage::create(['slug' => 'contact', 'title' => 'Contact', 'content' => '<h1>Contact</h1><p>Intro</p>', 'is_active' => true]);

        Route::middleware('web')->get('/contact', function () {
            $page = static_page('contact');

            return response('custom-contact:'.$page->title.':'.csrf_token());
        })->name('pages.contact');

        $response = $this->get('/contact')
            ->assertOk()
            ->assertSee('custom-contact:Contact:');

        $this->assertNotEmpty($response->headers->getCookies());
    }

    public function test_excluded_slug_remains_in_footer_pages_in_preset_order(): void
    {
        StaticPage::create(['slug' => 'privacy-policy', 'title' => 'Privacy', 'content' => '', 'is_active' => true]);
        StaticPage::create(['slug' => 'contact', 'title' => 'Contact', 'content' => '', 'is_active' => true]);
        StaticPage::create(['slug' => 'about', 'title' => 'About', 'content' => '', 'is_active' => true]);

        $this->assertSame('about,contact,privacy-policy', trim(view('nova-except-test.footer')->render()));
    }

    public function test_excluded_slug_does_not_break_or_enter_package_static_sitemap(): void
    {
        StaticPage::create(['slug' => 'about', 'title' => 'About', 'content' => '<p>About</p>', 'is_active' => true]);
        StaticPage::create(['slug' => 'contact', 'title' => 'Contact', 'content' => '<p>Contact</p>', 'is_active' => true]);

        $xml = $this->app->make(SitemapService::class)->xml();

        $this->assertStringContainsString(url('/about'), $xml);
        $this->assertStringNotContainsString(url('/contact'), $xml);
    }
}
