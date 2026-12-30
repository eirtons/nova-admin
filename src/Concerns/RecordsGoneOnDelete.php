<?php

namespace Inova\NovaAdmin\Concerns;

use BackedEnum;
use Inova\NovaAdmin\Models\UrlRule;

/**
 * 可选 Trait：挂在宿主内容模型上后，当已上线记录被直接删除且尚未配置 301 重定向时，
 * 自动写入一条 410 url_rules 记录，避免后台手动删稿制造 404。
 *
 * 宿主模型只需实现 public function urlGovernancePath(): ?string
 * 并可按需覆盖 public function isLiveForUrlGovernance(): bool。
 */
trait RecordsGoneOnDelete
{
    public static function bootRecordsGoneOnDelete(): void
    {
        static::deleted(function (self $model): void {
            if (! $model->isLiveForUrlGovernance()) {
                return;
            }

            $path = $model->urlGovernancePath();
            if ($path === null) {
                return;
            }

            $normalized = UrlRule::normalizePath($path);
            if ($normalized === null || $normalized === '/') {
                return;
            }

            $exists = UrlRule::query()
                ->where('source_path', $normalized)
                ->where('status_code', UrlRule::STATUS_REDIRECT)
                ->exists();

            if ($exists) {
                return;
            }

            UrlRule::query()->updateOrCreate(
                ['source_path' => $normalized],
                ['status_code' => UrlRule::STATUS_GONE, 'target_path' => null, 'reason' => 'deleted'],
            );
        });
    }

    public function isLiveForUrlGovernance(): bool
    {
        if (method_exists($this, 'isLive')) {
            return (bool) $this->isLive();
        }

        $status = $this->getOriginal('status') ?? $this->getAttribute('status');
        if ($status instanceof BackedEnum) {
            $status = $status->value;
        }

        return $status === 'published';
    }

    abstract public function urlGovernancePath(): ?string;
}
