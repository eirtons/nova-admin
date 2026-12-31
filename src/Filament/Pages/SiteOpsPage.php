<?php

namespace Inova\NovaAdmin\Filament\Pages;

use BackedEnum;
use Closure;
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
use Inova\NovaAdmin\Services\EdgeCacheService;
use Inova\NovaAdmin\Services\ScheduleMonitor;
use Inova\NovaAdmin\Services\SitemapService;
use UnitEnum;

/**
 * 计划任务：定时任务上次运行结果与 scheduler 心跳、手动入队执行、一键清边缘缓存、重建 Sitemap。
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

    /** @var (Closure(bool): (string|void))|(Closure(): (string|void))|null */
    protected static ?Closure $rebuildSitemapUsing = null;

    protected static bool $rebuildSitemapManagesEdgeCache = false;

    /** @var (Closure(): ?string)|null */
    protected static ?Closure $sitemapSummaryUsing = null;

    /**
     * 注册自定义「重建 Sitemap」回调（兼容 sitemap.enabled = false 的分片/静态站点）。
     *
     * @param  (Closure(bool): (string|void))|(Closure(): (string|void))|null  $callback
     * @param  bool  $managesEdgeCache  为 true 表示回调自行按传入的 $purgeEdgeCache 清理边缘缓存，包层不再重复清 /sitemap.xml
     */
    public static function rebuildSitemapUsing(?Closure $callback, bool $managesEdgeCache = false): void
    {
        self::$rebuildSitemapUsing = $callback;
        self::$rebuildSitemapManagesEdgeCache = $callback !== null && $managesEdgeCache;
    }

    public static function hasCustomRebuildSitemap(): bool
    {
        return self::$rebuildSitemapUsing !== null;
    }

    /**
     * 注册 Sitemap 摘要文案回调，拼接在副标题右侧。
     *
     * @param  (Closure(): ?string)|null  $callback
     */
    public static function sitemapSummaryUsing(?Closure $callback): void
    {
        self::$sitemapSummaryUsing = $callback;
    }

    public static function shouldShowRebuildSitemap(): bool
    {
        return self::$rebuildSitemapUsing !== null || (bool) config('nova-admin.sitemap.enabled', true);
    }

    /** 执行已注册的 Sitemap 重建回调或包内 SitemapService，供计划任务与 URL 治理共用。 */
    public static function runRebuildSitemap(bool $purgeEdgeCache = true): string
    {
        if (self::$rebuildSitemapUsing !== null) {
            $result = (self::$rebuildSitemapUsing)($purgeEdgeCache);

            if (! self::$rebuildSitemapManagesEdgeCache && $purgeEdgeCache) {
                app(EdgeCacheService::class)->purgeUrls([app(SitemapService::class)->url()], 'sitemap');
            }

            return is_string($result) && $result !== '' ? $result : 'Sitemap 已重建';
        }

        $svc = app(SitemapService::class);
        $count = $svc->rebuild();

        if ($purgeEdgeCache) {
            app(EdgeCacheService::class)->purgeUrls([$svc->url()], 'sitemap');
        }

        return "Sitemap 已重建（{$count} 个 URL）";
    }

    public static function isRunHidden(string $command): bool
    {
        foreach ((array) config('nova-admin.ops_pages.hidden_run_commands', []) as $pattern) {
            if ($pattern !== '' && ($command === $pattern || str_starts_with($command, $pattern))) {
                return true;
            }
        }

        return false;
    }

    public static function getNavigationBadge(): ?string
    {
        return ScheduleMonitor::schedulerAlive() === false ? '停摆' : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    protected function getHeaderWidgets(): array
    {
        return (array) config('nova-admin.ops_pages.site_ops_widgets', []);
    }

    public function getSubheading(): string
    {
        $alive = ScheduleMonitor::schedulerAlive();
        $scheduler = match ($alive) {
            true => 'Scheduler 正常',
            false => 'Scheduler 超过 11 分钟未运行任务，请检查调度进程',
            null => 'Scheduler 尚无运行记录（刚部署时正常，5 分钟内出现）',
        };

        $summary = self::$sitemapSummaryUsing ? trim((string) (self::$sitemapSummaryUsing)()) : '';

        return $summary !== '' ? $scheduler.' ｜ '.$summary : $scheduler;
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
                    ->hidden(fn (array $record): bool => self::isRunHidden($record['name']))
                    ->action(function (array $record): void {
                        RunScheduledCommand::dispatch($record['name']);
                        Notification::make()->title("{$record['name']} 已加入队列")->success()->send();
                    }),
            ])
            ->headerActions($this->siteOpsHeaderActions())
            ->paginated(false);
    }

    /** @return list<Action> */
    protected function siteOpsHeaderActions(): array
    {
        $actions = [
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
        ];

        if (self::shouldShowRebuildSitemap()) {
            $actions[] = Action::make('sitemap')->label('重建 Sitemap')->icon(Heroicon::OutlinedMap)
                ->action(function (): void {
                    $title = self::runRebuildSitemap();
                    $body = self::$sitemapSummaryUsing ? (self::$sitemapSummaryUsing)() : null;
                    Notification::make()
                        ->title($title)
                        ->body(is_string($body) && $body !== '' ? $body : null)
                        ->success()
                        ->send();
                });
        }

        return $actions;
    }
}
