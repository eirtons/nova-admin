<?php

namespace Inova\NovaAdmin\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inova\NovaAdmin\Models\UrlRule;
use Inova\NovaAdmin\Services\UrlGovernanceService;

/**
 * 按保存前后的公开路径同步治理规则。批量 SQL 更新不会触发模型事件。
 * 永久下线或复写合并由宿主显式接管时，保留入链供后续 410 / 301 拍平。
 */
trait SyncsUrlRules
{
    use RecordsGoneOnDelete;

    public ?string $urlChangeReason = null;

    public static function bootSyncsUrlRules(): void
    {
        static::saved(function (self $model): void {
            $reason = $model->urlChangeReason;
            $model->urlChangeReason = null;
            if (UrlRule::$muted || ! $model->isDirty()) {
                return;
            }

            // 新旧快照均不沿用模型已加载的关系，避免外键变更后拼出错误路径。
            $before = $model->originalUrlModel();
            $after = $model->withoutRelations()->syncOriginal();
            $oldPath = $before->getKey() !== null ? $before->publicUrlPath() : null;
            $newPath = $after->publicUrlPath();
            if (UrlRule::matchKey((string) $oldPath) === UrlRule::matchKey((string) $newPath)
                || ! Schema::hasTable('url_rules')) {
                return;
            }

            $rules = app(UrlGovernanceService::class);
            if ($newPath === null) {
                if ($oldPath !== null && ! $after->preserveIncomingRedirects()) {
                    $rules->removeRedirectsTargeting($oldPath);
                }

                return;
            }

            DB::transaction(function () use ($rules, $oldPath, $newPath, $reason): void {
                $rules->removeSourceRules($newPath);
                if ($oldPath !== null) {
                    $rules->saveRule($oldPath, UrlRule::STATUS_REDIRECT, $newPath, $reason ?? 'URL changed');
                }
            });
        });
    }

    private function publicUrlPath(): ?string
    {
        $live = method_exists($this, 'isLive') ? $this->isLive() : $this->isLiveForUrlGovernance();

        return $live ? $this->urlGovernancePath() : null;
    }

    protected function preserveIncomingRedirects(): bool
    {
        return false;
    }
}
