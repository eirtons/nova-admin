<?php

namespace Inova\NovaAdmin\Services;

use Illuminate\Console\Events\ScheduledBackgroundTaskFinished;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Events\ScheduledTaskStarting;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

/**
 * 定时任务运行记录与心跳监控（供后台「站点运维」展示）：
 * 监听 Laravel 调度事件记入缓存，正确处理 runInBackground 任务。
 */
class ScheduleMonitor
{
    public const HEARTBEAT = 'scheduler:heartbeat';

    public const CACHE_PREFIX = 'nova_admin:schedule_run:';

    public static function listen(): void
    {
        Event::listen(ScheduledTaskStarting::class, fn ($e) => self::put($e->task, [
            'started_at' => now()->toIso8601String(),
            'status' => 'running',
        ]));

        // 后台任务的 ScheduledTaskFinished 仅代表启动进程，真正的退出码由 schedule:finish 回传。
        Event::listen(ScheduledTaskFinished::class, function ($e): void {
            if (! $e->task->runInBackground) {
                self::finish($e->task, $e->runtime);
            }
        });

        Event::listen(ScheduledBackgroundTaskFinished::class, function ($e): void {
            $start = self::last(self::name((string) ($e->task->command ?? $e->task->description)))['started_at'] ?? null;
            self::finish($e->task, $start ? Carbon::parse($start)->diffInSeconds(now()) : null);
        });

        Event::listen(ScheduledTaskFailed::class, fn ($e) => self::put($e->task, [
            'finished_at' => now()->toIso8601String(),
            'status' => 'failed',
            'error' => mb_strimwidth($e->exception->getMessage(), 0, 200, '…'),
        ]));
    }

    /** "'/usr/bin/php' 'artisan' sitemap:build" / "php artisan sitemap:build" → "sitemap:build" */
    public static function name(string $command): string
    {
        return preg_match('/artisan[\'"]?\s+(.+)$/', $command, $m) ? trim($m[1]) : trim($command);
    }

    /** @return array<string, mixed> */
    public static function last(string $name): array
    {
        return (array) Cache::get(self::CACHE_PREFIX.$name, []);
    }

    /** @return list<array{name: string, expression: string, next_due: string}> */
    public static function tasks(): array
    {
        Artisan::call('schedule:list', ['--json' => true]);

        return collect(json_decode(Artisan::output(), true) ?: [])->map(fn ($t) => [
            'name' => self::name((string) ($t['command'] ?? $t['description'] ?? '')),
            'expression' => (string) ($t['expression'] ?? ''),
            'next_due' => (string) ($t['next_due_date_human'] ?? ''),
        ])->values()->all();
    }

    /** 心跳超过 11 分钟视为 scheduler 未正常运行；从未记录时返回 null。 */
    public static function schedulerAlive(): ?bool
    {
        $at = self::last(self::HEARTBEAT)['finished_at'] ?? null;

        return $at === null ? null : now()->diffInMinutes($at, true) <= 11;
    }

    private static function finish(ScheduledEvent $task, ?float $runtime): void
    {
        self::put($task, [
            'finished_at' => now()->toIso8601String(),
            'runtime' => $runtime === null ? null : round($runtime, 1),
            'status' => ($task->exitCode ?? 0) === 0 ? 'ok' : 'failed',
            'exit_code' => $task->exitCode,
        ]);
    }

    /** @param array<string, mixed> $data */
    private static function put(ScheduledEvent $task, array $data): void
    {
        $key = self::CACHE_PREFIX.self::name((string) ($task->command ?? $task->description));
        Cache::forever($key, ($data['status'] ?? null) === 'running' ? $data : array_merge((array) Cache::get($key, []), $data));
    }
}
