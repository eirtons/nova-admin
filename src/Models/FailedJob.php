<?php

namespace Inova\NovaAdmin\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * failed_jobs 表的只读视图模型，仅供后台「失败任务」页面使用。
 */
class FailedJob extends Model
{
    protected $table = 'failed_jobs';

    public $timestamps = false;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['failed_at' => 'datetime'];
    }

    public function getJobNameAttribute(): string
    {
        return class_basename(QueuedJob::jobClass($this->payload));
    }

    public function getExceptionSummaryAttribute(): string
    {
        $first = trim((string) (preg_split('/\r\n|\r|\n/', (string) $this->exception)[0] ?? ''));

        return $first === '' ? 'Unknown exception' : mb_strimwidth($first, 0, 180, '...');
    }
}
