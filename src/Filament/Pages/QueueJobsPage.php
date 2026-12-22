<?php

namespace Inova\NovaAdmin\Filament\Pages;

use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\HtmlString;
use Inova\NovaAdmin\Models\FailedJob;
use Inova\NovaAdmin\Models\QueuedJob;
use UnitEnum;

/**
 * 队列任务（合并「待执行/执行中」与「失败任务」两个 Tab）。
 */
class QueueJobsPage extends Page implements HasActions, HasSchemas, HasTable
{
    use InteractsWithActions;
    use InteractsWithSchemas;
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static string|UnitEnum|null $navigationGroup = '系统';

    protected static ?int $navigationSort = 10;

    protected static ?string $navigationLabel = '队列任务';

    protected static ?string $title = '队列任务';

    protected static ?string $slug = 'queue-jobs';

    protected string $view = 'nova-admin::filament.pages.queue-jobs';

    public string $tab = 'pending';

    /** @var (Closure(iterable<QueuedJob>): void)|null */
    protected static ?Closure $beforeDeletingUsing = null;

    /**
     * 注册删除待执行任务前的回调（单条删除与「清空待执行任务」都会触发）。
     * 典型用途：把被删写稿任务对应的文章/选题从 queued 退回 pending。
     *
     * @param  (Closure(iterable<QueuedJob>): void)|null  $callback
     */
    public static function beforeDeleting(?Closure $callback): void
    {
        self::$beforeDeletingUsing = $callback;
    }

    /** @param  iterable<QueuedJob>  $jobs */
    public static function runBeforeDeleting(iterable $jobs): void
    {
        if (self::$beforeDeletingUsing !== null) {
            (self::$beforeDeletingUsing)($jobs);
        }
    }

    public static function getNavigationBadge(): ?string
    {
        try {
            $failed = FailedJob::query()->count();
            if ($failed > 0) {
                return (string) $failed;
            }

            return (string) QueuedJob::query()->count() ?: null;
        } catch (\Throwable) {
            return null;
        }
    }

    public static function getNavigationBadgeColor(): ?string
    {
        try {
            return FailedJob::query()->count() > 0 ? 'danger' : 'info';
        } catch (\Throwable) {
            return 'gray';
        }
    }

    protected function getHeaderWidgets(): array
    {
        return (array) config('nova-admin.ops_pages.queue_jobs_widgets', []);
    }

    public function getPendingCountProperty(): int
    {
        try {
            return QueuedJob::query()->count();
        } catch (\Throwable) {
            return 0;
        }
    }

    public function getFailedCountProperty(): int
    {
        try {
            return FailedJob::query()->count();
        } catch (\Throwable) {
            return 0;
        }
    }

    public function switchTab(string $tab): void
    {
        $this->tab = $tab === 'failed' ? 'failed' : 'pending';
        $this->resetTable();
    }

    public function table(Table $table): Table
    {
        return $this->tab === 'failed'
            ? $this->failedTable($table)
            : $this->pendingTable($table);
    }

    /**
     * 对异常信息做 LIKE 通配符转义（%、_、!），避免搜特殊字符时误匹配。
     */
    public static function escapeLike(string $search): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
    }

    protected function pendingTable(Table $table): Table
    {
        return $table
            ->query(QueuedJob::query())
            ->defaultSort('id', 'desc')
            ->poll('10s')
            ->columns([
                TextColumn::make('id')->label('ID')->sortable(),
                TextColumn::make('queue')->label('队列')->badge(),
                TextColumn::make('job_name')->label('任务'),
                TextColumn::make('attempts')->label('尝试次数'),
                TextColumn::make('reserved_at')
                    ->label('状态')
                    ->badge()
                    ->state(fn (QueuedJob $record): string => $record->reserved_at ? '执行中' : '等待中')
                    ->color(fn (string $state): string => $state === '执行中' ? 'info' : 'gray'),
                TextColumn::make('available_at')->label('可执行时间')->formatStateUsing(fn ($state) => self::time($state)),
                TextColumn::make('created_at')->label('入队时间')->formatStateUsing(fn ($state) => self::time($state)),
            ])
            ->filters([
                SelectFilter::make('queue')->label('队列')->options(fn () => QueuedJob::query()->distinct()->pluck('queue', 'queue')->all()),
            ])
            ->recordActions([
                Action::make('payload')
                    ->label('详情')
                    ->modalSubmitAction(false)
                    ->modalContent(fn (QueuedJob $record) => new HtmlString('<pre style="white-space:pre-wrap;font-size:12px;max-height:60vh;overflow:auto">'.e(QueuedJob::prettyPayload($record->payload)).'</pre>')),
                Action::make('delete')
                    ->label('删除')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(function (QueuedJob $record): void {
                        self::runBeforeDeleting([$record]);
                        $record->delete();
                        Notification::make()->title('已删除任务')->success()->send();
                    }),
            ])
            ->headerActions([
                Action::make('clear')
                    ->label('清空待执行任务')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription(self::$beforeDeletingUsing !== null
                        ? '删除全部尚未开始执行的任务并触发业务释放回调，正在执行的任务不受影响'
                        : '删除全部尚未开始执行的任务，正在执行的任务不受影响')
                    ->action(function (): void {
                        if (self::$beforeDeletingUsing !== null) {
                            $jobs = QueuedJob::query()->whereNull('reserved_at')->get();
                            self::runBeforeDeleting($jobs);
                            $count = $jobs->count();
                            QueuedJob::query()->whereKey($jobs->modelKeys())->delete();
                        } else {
                            $count = QueuedJob::query()->whereNull('reserved_at')->delete();
                        }
                        Notification::make()->title("已清空 {$count} 个待执行任务")->success()->send();
                    }),
            ])
            ->emptyStateHeading('队列为空');
    }

    protected function failedTable(Table $table): Table
    {
        return $table
            ->query(FailedJob::query())
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('id')->label('ID')->sortable(),
                TextColumn::make('queue')->label('队列')->badge(),
                TextColumn::make('job_name')->label('任务'),
                TextColumn::make('exception_summary')
                    ->label('异常')
                    ->wrap()
                    ->searchable(query: fn ($query, string $search) => $query->whereRaw("exception LIKE ? ESCAPE '!'", [self::escapeLike($search)])),
                TextColumn::make('failed_at')->label('失败时间')->dateTime('Y-m-d H:i:s')->sortable(),
            ])
            ->filters([
                SelectFilter::make('queue')->label('队列')->options(fn () => FailedJob::query()->distinct()->pluck('queue', 'queue')->all()),
            ])
            ->recordActions([
                Action::make('detail')
                    ->label('详情')
                    ->modalSubmitAction(false)
                    ->modalContent(fn (FailedJob $record) => new HtmlString(
                        '<pre style="white-space:pre-wrap;font-size:12px;max-height:30vh;overflow:auto">'.e((string) $record->exception).'</pre>'
                        .'<pre style="white-space:pre-wrap;font-size:12px;max-height:30vh;overflow:auto;margin-top:1rem">'.e(QueuedJob::prettyPayload($record->payload)).'</pre>'
                    )),
                Action::make('retry')
                    ->label('重试')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->action(function (FailedJob $record): void {
                        Artisan::call('queue:retry', ['id' => [$record->uuid]]);
                        Notification::make()->title('失败任务已重新投递到队列')->success()->send();
                    }),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkAction::make('retry')
                    ->label('批量重试')
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->action(function (Collection $records): void {
                        Artisan::call('queue:retry', ['id' => $records->pluck('uuid')->all()]);
                        Notification::make()->title("已重新投递 {$records->count()} 个失败任务")->success()->send();
                    })
                    ->deselectRecordsAfterCompletion(),
                DeleteBulkAction::make(),
            ])
            ->headerActions([
                Action::make('flush')
                    ->label('清空全部')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(function (): void {
                        $count = FailedJob::count();
                        Artisan::call('queue:flush');
                        Notification::make()->title("已清空 {$count} 个失败任务")->success()->send();
                    }),
            ])
            ->emptyStateHeading('没有失败任务');
    }

    private static function time(mixed $timestamp): string
    {
        return $timestamp ? Carbon::createFromTimestamp((int) $timestamp)->timezone(config('app.timezone'))->format('Y-m-d H:i:s') : '-';
    }
}
