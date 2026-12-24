<?php

namespace Inova\NovaAdmin\Facades;

use Closure;
use Illuminate\Support\Facades\Facade;
use Inova\NovaAdmin\Services\UrlGovernanceService;
use Inova\NovaAdmin\UrlGovernance\ContentAdapter;

/**
 * @method static void registerAdapter(ContentAdapter $adapter)
 * @method static void registerEloquent(string $model, Closure $findByPath, Closure $isLive, Closure $retire, ?string $name = null, ?string $htmlColumn = null, ?string $textColumn = null, ?Closure $liveQuery = null, ?Closure $pathOf = null, array $selectColumns = [])
 * @method static void clearAdapters()
 * @method static list<ContentAdapter> adapters()
 * @method static bool hasContentAdapters()
 * @method static bool supportsLinkRewrite()
 * @method static array preview(array $rawRedirects, array $rawGones, array $options = [])
 * @method static array apply(array $rawRedirects, array $rawGones, array $options = [])
 * @method static void forgetCache()
 *
 * @see \Inova\NovaAdmin\Services\UrlGovernanceService
 */
class UrlGovernance extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return UrlGovernanceService::class;
    }
}
