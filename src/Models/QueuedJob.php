<?php

namespace Inova\NovaAdmin\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * jobs 表的只读视图模型，仅供后台「队列任务」页面使用。
 */
class QueuedJob extends Model
{
    protected $table = 'jobs';

    public $timestamps = false;

    protected $guarded = ['*'];

    public function getJobNameAttribute(): string
    {
        return class_basename(self::jobClass($this->payload));
    }

    public static function jobClass(?string $payload): string
    {
        $decoded = json_decode((string) $payload, true);

        return $decoded['displayName'] ?? $decoded['data']['commandName'] ?? $decoded['job'] ?? 'Unknown';
    }

    public static function prettyPayload(?string $payload): string
    {
        $decoded = json_decode((string) $payload, true);

        return $decoded === null
            ? (string) $payload
            : (string) json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
