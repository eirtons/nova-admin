<?php

namespace Inova\NovaAdmin\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Inova\NovaAdmin\Models\AdSpot;

class AdService
{
    public const CACHE_KEY = 'nova_admin:active_ad_spots';

    protected const CACHE_TTL = 3600;

    /** @var array<string, array{head_code: ?string, body_code: ?string}>|null */
    protected ?array $activeSpots = null;

    /** 广告位有写入时必须调用，同步清 memo、底层缓存与请求内状态。 */
    public function flush(): void
    {
        $this->activeSpots = null;

        if (! $this->hasCache()) {
            return;
        }

        try {
            Cache::memo()->forget(self::CACHE_KEY);
            Cache::forget(self::CACHE_KEY);
        } catch (QueryException) {
            // database 缓存表尚未迁移时忽略
        }
    }

    public function body(string $position): string
    {
        return $this->code($position, 'body_code');
    }

    public function head(string $position): string
    {
        return $this->code($position, 'head_code');
    }

    public static function globalHeadPosition(): string
    {
        return (string) config('nova-admin.ads_protocol.global_head_key', 'global_head');
    }

    /** 布局级位（值为真的 ad_layout_positions），不含 global_head。 */
    public static function layoutPositions(): array
    {
        return array_values(array_diff(
            array_keys(array_filter((array) config('nova-admin.ad_layout_positions', []))),
            [static::globalHeadPosition()],
        ));
    }

    /** 布局组件的输出顺序：global_head 必须最后，enabled=false 时只剩它。 */
    public static function layoutRenderOrder(bool $enabled): array
    {
        return [...($enabled ? static::layoutPositions() : []), static::globalHeadPosition()];
    }

    /** 内容位：由页面模板自行放置渲染点的位。 */
    public static function contentPositions(): array
    {
        return array_values(array_diff(
            array_keys((array) config('nova-admin.ad_positions', [])),
            [...static::layoutPositions(), static::globalHeadPosition()],
        ));
    }

    protected function code(string $position, string $column): string
    {
        if (! array_key_exists($position, (array) config('nova-admin.ad_positions', []))) {
            return '';
        }

        $spots = $this->loadActiveSpots();

        return trim((string) ($spots[$position][$column] ?? ''));
    }

    /**
     * 一次拉全所有启用广告位并跨请求缓存；首次迁移前空库等异常返回空数组且不缓存异常态。
     *
     * @return array<string, array{head_code: ?string, body_code: ?string}>
     */
    protected function loadActiveSpots(): array
    {
        if ($this->activeSpots !== null) {
            return $this->activeSpots;
        }

        if (! $this->hasCache()) {
            try {
                return $this->activeSpots = $this->fetchActiveSpotsFromDatabase();
            } catch (QueryException) {
                return [];
            }
        }

        $dbFailed = false;

        try {
            $cached = Cache::memo()->remember(
                self::CACHE_KEY,
                self::CACHE_TTL,
                function () use (&$dbFailed): array {
                    try {
                        return $this->fetchActiveSpotsFromDatabase();
                    } catch (QueryException $e) {
                        $dbFailed = true;

                        throw $e;
                    }
                },
            );

            return $this->activeSpots = is_array($cached) ? $cached : [];
        } catch (QueryException) {
            if ($dbFailed) {
                return [];
            }

            try {
                return $this->activeSpots = $this->fetchActiveSpotsFromDatabase();
            } catch (QueryException) {
                return [];
            }
        }
    }

    /**
     * @return array<string, array{head_code: ?string, body_code: ?string}>
     */
    protected function fetchActiveSpotsFromDatabase(): array
    {
        return AdSpot::query()
            ->where('is_active', true)
            ->get(['position', 'head_code', 'body_code'])
            ->keyBy('position')
            ->map(fn (AdSpot $spot) => [
                'head_code' => $spot->head_code,
                'body_code' => $spot->body_code,
            ])
            ->all();
    }

    protected function hasCache(): bool
    {
        return app()->bound('cache') && Cache::getFacadeApplication() !== null;
    }
}
