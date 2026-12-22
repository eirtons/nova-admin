<?php

namespace Inova\NovaAdmin\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Artisan;
use Inova\NovaAdmin\Services\ScheduleMonitor;
use InvalidArgumentException;

/**
 * 后台手动触发定时任务（仅允许调度清单里的命令，防任意命令注入与重复入队）。
 */
class RunScheduledCommand implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 1800;

    public int $tries = 1;

    public int $uniqueFor = 1800;

    public string $command = '';

    public function __construct(string $command)
    {
        throw_unless(
            in_array($command, array_column(ScheduleMonitor::tasks(), 'name'), true),
            InvalidArgumentException::class,
            "不在调度清单里：{$command}"
        );

        $this->command = $command;
    }

    public function uniqueId(): string
    {
        return $this->command;
    }

    public function handle(): void
    {
        Artisan::call($this->command);
    }
}
