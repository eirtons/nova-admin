<?php

namespace Inova\NovaAdmin\Concerns;

use BackedEnum;
use Inova\NovaAdmin\Services\UrlGovernanceService;

/**
 * 可选 Trait：挂在宿主内容模型上后，当已上线记录被直接删除且尚未配置 301 重定向时，
 * 自动写入一条 410 url_rules 记录并同步将指向该路径的历史 301 转为 410，避免制造 404 或 301→410 死跳。
 *
 * 宿主模型只需实现 public function urlGovernancePath(): ?string
 * 并可按需覆盖 public function isLiveForUrlGovernance(): bool。
 */
trait RecordsGoneOnDelete
{
    public static function bootRecordsGoneOnDelete(): void
    {
        static::deleted(function (self $model): void {
            $model = $model->originalUrlModel();
            if (! $model->isLiveForUrlGovernance()) {
                return;
            }

            $path = $model->urlGovernancePath();
            if ($path === null) {
                return;
            }

            app(UrlGovernanceService::class)->recordGone($path, 'deleted');
        });
    }

    private function originalUrlModel(): static
    {
        return $this->newInstance([], true)->setRawAttributes($this->getRawOriginal(), true);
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
