<?php

namespace Inova\NovaAdmin\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Inova\NovaAdmin\Models\SiteConfig;

class SiteConfigService
{
    public const CACHE_KEY = 'nova_admin:site_configs';

    protected const CACHE_TTL = 3600;

    /** @var array<string, mixed> */
    protected array $resolved = [];

    /** @var array<string, array{value: ?string, type: string}>|null 容器未注册缓存时的请求内兜底 */
    protected ?array $records = null;

    public function get(string $key, mixed $default = null): mixed
    {
        // 单次请求里 site_name / meta 之类会被反复读取，命中即复用，避免重复类型转换。
        if (array_key_exists($key, $this->resolved)) {
            return $this->resolved[$key];
        }

        $all = $this->loadAll();

        if ($all === null || ! array_key_exists($key, $all)) {
            return $default;
        }

        return $this->resolved[$key] = $this->cast($all[$key]['value'], $all[$key]['type']);
    }

    public function set(string $key, mixed $value, ?string $type = null, ?string $group = null): void
    {
        $existing = SiteConfig::query()->where('key', $key)->first();

        $type = $type ?? $existing?->type ?? 'string';

        SiteConfig::query()->updateOrCreate(
            ['key' => $key],
            [
                'value' => $this->serialize($value, $type),
                'type'  => $type,
                'group' => $group ?? $existing?->group,
            ]
        );

        $this->flush();
    }

    public function forget(string $key): void
    {
        SiteConfig::query()->where('key', $key)->delete();

        // 批量删除不触发模型事件
        app(EdgeCacheService::class)->purgeLater('site_configs');

        $this->flush();
    }

    /** 配置有写入或删除时必须调用，同步清 memo、底层缓存与请求内状态。 */
    public function flush(): void
    {
        $this->resolved = [];
        $this->records = null;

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

    /**
     * 一次性拉取全表配置并跨请求缓存；首次迁移前空库等异常返回 null 且不缓存异常态。
     *
     * @return array<string, array{value: ?string, type: string}>|null
     */
    protected function loadAll(): ?array
    {
        if (! $this->hasCache()) {
            if ($this->records !== null) {
                return $this->records;
            }

            try {
                return $this->records = $this->fetchAllFromDatabase();
            } catch (QueryException) {
                return null;
            }
        }

        $dbFailed = false;

        try {
            $cached = Cache::memo()->remember(
                self::CACHE_KEY,
                self::CACHE_TTL,
                function () use (&$dbFailed): array {
                    try {
                        return $this->fetchAllFromDatabase();
                    } catch (QueryException $e) {
                        $dbFailed = true;

                        throw $e;
                    }
                },
            );

            return is_array($cached) ? $cached : null;
        } catch (QueryException) {
            if ($dbFailed) {
                // 首次部署迁移前，前台 helper 也应能用配置默认值正常渲染，且不缓存异常态。
                return null;
            }

            try {
                return $this->fetchAllFromDatabase();
            } catch (QueryException) {
                return null;
            }
        }
    }

    /**
     * @return array<string, array{value: ?string, type: string}>
     */
    protected function fetchAllFromDatabase(): array
    {
        return SiteConfig::query()
            ->get(['key', 'value', 'type'])
            ->mapWithKeys(fn (SiteConfig $row): array => [
                $row->key => [
                    'value' => $row->value,
                    'type'  => (string) ($row->type ?? 'string'),
                ],
            ])
            ->all();
    }

    protected function hasCache(): bool
    {
        return app()->bound('cache') && Cache::getFacadeApplication() !== null;
    }

    protected function cast(?string $value, string $type): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($type) {
            'boolean' => (bool) ((int) $value),
            'integer' => (int) $value,
            'json'    => json_decode($value, true),
            default   => $value,
        };
    }

    protected function serialize(mixed $value, string $type): ?string
    {
        if ($value === null) {
            return null;
        }

        return match ($type) {
            'boolean' => $value ? '1' : '0',
            'integer' => (string) (int) $value,
            'json'    => json_encode($value, JSON_UNESCAPED_UNICODE),
            default   => (string) $value,
        };
    }
}
