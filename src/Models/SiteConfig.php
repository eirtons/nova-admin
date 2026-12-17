<?php

namespace Inova\NovaAdmin\Models;

use Illuminate\Database\Eloquent\Model;
use Inova\NovaAdmin\Services\EdgeCacheService;
use Inova\NovaAdmin\Services\SiteConfigService;

class SiteConfig extends Model
{
    protected $table = 'site_configs';

    protected $fillable = [
        'key',
        'value',
        'type',
        'group',
        'description',
    ];

    protected static function booted(): void
    {
        // 站点名、SEO、ads.txt / robots.txt 都存在这里，保存/删除后同步清应用与边缘缓存
        static::saved(fn () => static::flushCaches());
        static::deleted(fn () => static::flushCaches());
    }

    protected static function flushCaches(): void
    {
        app(SiteConfigService::class)->flush();
        app(EdgeCacheService::class)->purgeLater('site_configs');
    }
}
