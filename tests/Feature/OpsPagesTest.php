<?php

namespace Inova\NovaAdmin\Tests\Feature;

use Filament\Panel;
use Illuminate\Support\Facades\Cache;
use Inova\NovaAdmin\Filament\Pages\QueueJobsPage;
use Inova\NovaAdmin\Filament\Pages\SiteOpsPage;
use Inova\NovaAdmin\Jobs\RunScheduledCommand;
use Inova\NovaAdmin\Models\FailedJob;
use Inova\NovaAdmin\Models\QueuedJob;
use Inova\NovaAdmin\NovaAdminPlugin;
use Inova\NovaAdmin\NovaAdminServiceProvider;
use Inova\NovaAdmin\Services\ScheduleMonitor;
use InvalidArgumentException;
use Orchestra\Testbench\TestCase;

class OpsPagesTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [NovaAdminServiceProvider::class];
    }

    public function test_plugin_registers_ops_pages_by_default_and_respects_disable_flag(): void
    {
        $panel = Panel::make()->id('admin');
        NovaAdminPlugin::make()->register($panel);

        $this->assertContains(SiteOpsPage::class, $panel->getPages());
        $this->assertContains(QueueJobsPage::class, $panel->getPages());

        config()->set('nova-admin.ops_pages.enabled', false);
        $panelDisabled = Panel::make()->id('admin-disabled');
        NovaAdminPlugin::make()->register($panelDisabled);

        $this->assertNotContains(SiteOpsPage::class, $panelDisabled->getPages());
        $this->assertNotContains(QueueJobsPage::class, $panelDisabled->getPages());
    }

    public function test_schedule_monitor_parses_command_name_and_heartbeat_state(): void
    {
        $this->assertSame('sitemap:build', ScheduleMonitor::name("'/usr/bin/php' 'artisan' sitemap:build"));
        $this->assertSame('content:collect --rss', ScheduleMonitor::name('php artisan content:collect --rss'));

        Cache::forget(ScheduleMonitor::CACHE_PREFIX.ScheduleMonitor::HEARTBEAT);
        $this->assertNull(ScheduleMonitor::schedulerAlive());

        Cache::forever(ScheduleMonitor::CACHE_PREFIX.ScheduleMonitor::HEARTBEAT, [
            'finished_at' => now()->subMinutes(5)->toIso8601String(),
        ]);
        $this->assertTrue(ScheduleMonitor::schedulerAlive());

        Cache::forever(ScheduleMonitor::CACHE_PREFIX.ScheduleMonitor::HEARTBEAT, [
            'finished_at' => now()->subMinutes(15)->toIso8601String(),
        ]);
        $this->assertFalse(ScheduleMonitor::schedulerAlive());
    }

    public function test_run_scheduled_command_rejects_unlisted_command(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new RunScheduledCommand('migrate:fresh --force');
    }

    public function test_queued_and_failed_job_accessors(): void
    {
        $queued = new QueuedJob;
        $queued->payload = json_encode(['displayName' => 'App\\Jobs\\SendEmail']);
        $this->assertSame('SendEmail', $queued->job_name);
        $this->assertStringContainsString('SendEmail', QueuedJob::prettyPayload($queued->payload));

        $failed = new FailedJob;
        $failed->payload = $queued->payload;
        $failed->exception = "RuntimeException: Boom\n#0 /app/test.php";
        $this->assertSame('SendEmail', $failed->job_name);
        $this->assertSame('RuntimeException: Boom', $failed->exception_summary);
    }
}
