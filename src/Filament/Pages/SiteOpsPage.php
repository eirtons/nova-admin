<?php

namespace Inova\NovaAdmin\Filament\Pages;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;
use Inova\NovaAdmin\Jobs\RunScheduledCommand;
use Inova\NovaAdmin\Services\ScheduleMonitor;
use Inova\NovaAdmin\Services\SitemapService;
use UnitEnum;

/**
 * 站点运维：定时任务上次运行结果与 scheduler 心跳、手动入队执行、一键清边缘缓存、重建 Sitemap。
 */
class SiteOpsPage extends Page implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedWrenchScrewdriver;

    protected static string|UnitEnum|null $navigationGroup = '系统';

    protected static ?int $navigationSort = 5;

    protected static ?string $navigationLabel = '计划任务';

    protected static ?string $title = '计划任务';

    protected static ?string $slug = 'site-ops';

    protected string $view = 'nova-admin::filament.pages.table';

    public static function getNavigationBadge(): ?string
    {
        return ScheduleMonitor::schedulerAlive() === false ? '停摆' : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public function getSubheading(): string
    {
        $alive = ScheduleMonitor::schedulerAlive();
        $scheduler = match ($alive) {
            true => 'Scheduler 正常',
            false => 'Scheduler 超过 11 分钟未运行任务，请检查调度进程',
            null => 'Scheduler 尚无运行记录（刚部署时正常，5 分钟内出现）',
        };

        return $scheduler;
    }

    public function table(Table $table): Table
    {
        $labels = (array) config('nova-admin.ops_pages.schedule_labels', []);

        return $table
            ->records(fn () => collect(ScheduleMonitor::tasks())->mapWithKeys(fn ($t) => [$t['name'] => $t + ScheduleMonitor::last($t['name'])])->all())
            ->columns([
                TextColumn::make('name')->label('任务')->description(fn (array $record) => $labels[$record['name']] ?? null),
                TextColumn::make('expression')->label('周期（cron）'),
                TextColumn::make('status')->label('上次结果')->badge()->placeholder('未运行')
                    ->formatStateUsing(fn ($state) => ['ok' => '成功', 'failed' => '失败', 'running' => '运行中'][$state] ?? $state)
                    ->color(fn ($state) => ['ok' => 'success', 'failed' => 'danger', 'running' => 'info'][$state] ?? 'gray')
                    ->description(fn (array $record) => $record['error'] ?? null),
                TextColumn::make('finished_at')->label('上次完成')->placeholder('—')
                    ->formatStateUsing(fn ($state) => Carbon::parse($state)->timezone(config('app.timezone'))->format('m-d H:i').'（'.Carbon::parse($state)->diffForHumans().'）'),
                TextColumn::make('runtime')->label('耗时')->placeholder('—')->formatStateUsing(fn ($state) => $state.' 秒'),
                TextColumn::make('next_due')->label('下次执行'),
            ])
            ->recordActions([
                Action::make('run')->label('立即执行')->icon(Heroicon::OutlinedPlay)->requiresConfirmation()
                    ->modalDescription('在队列里执行一次，不影响原定周期')
                    ->action(function (array $record): void {
                        RunScheduledCommand::dispatch($record['name']);
                        Notification::make()->title("{$record['name']} 已加入队列")->success()->send();
                    }),
            ])
            ->headerActions([
                Action::make('purge')->label('清边缘缓存')->icon(Heroicon::OutlinedCloud)->requiresConfirmation()
                    ->modalDescription('立即清空 Cloudflare 上本站域名的整页缓存')
                    ->action(function (): void {
                        $ok = purge_edge_cache('后台计划任务手动清理', now: true);
                        $ok
                            ? Notification::make()->title('已清空边缘缓存')->success()->send()
                            : Notification::make()->title('没有清理')->body(app()->environment('local', 'testing')
                                ? '当前 APP_ENV='.app()->environment().'，边缘缓存只在生产环境清理。'
                                : '未配置 CLOUDFLARE_API_TOKEN 或请求失败，见系统日志。')->warning()->send();
                    }),
                Action::make('sitemap')->label('重建 Sitemap')->icon(Heroicon::OutlinedMap)
                    ->action(function (): void {
                        $svc = app(SitemapService::class);
                        $svc->forget();
                        $svc->xml();
                        Notification::make()->title('Sitemap 已重建')->success()->send();
                    }),
            ])
            ->paginated(false);
    }
}
