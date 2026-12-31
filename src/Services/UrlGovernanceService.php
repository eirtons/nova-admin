<?php

namespace Inova\NovaAdmin\Services;

use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inova\NovaAdmin\Filament\Pages\SiteOpsPage;
use Inova\NovaAdmin\Models\UrlRule;
use Inova\NovaAdmin\UrlGovernance\ContentAdapter;
use RuntimeException;

/**
 * 通用 URL 治理编排服务：
 * - 单表 url_rules 统一管 301 合并与 410 下线，自动拍平历史跳转链；
 * - 通过 ContentAdapter 解耦不同站点的内容表（articles / games / tools 等），
 *   支持自动下线旧内容、清理保留正文内链（不触碰发布/更新时间）；
 * - 一站式串联：Dry-Run 预检 → 事务落库 → 刷规则缓存 → 重建 Sitemap → 清 Cloudflare 缓存。
 */
class UrlGovernanceService
{
    /** @var list<ContentAdapter> */
    protected array $adapters = [];

    public function __construct(
        protected UrlRuleImportParser $parser,
    ) {}

    public function registerAdapter(ContentAdapter $adapter): void
    {
        $this->adapters[] = $adapter;
    }

    /**
     * 便捷注册 Eloquent / 数据库表适配器，免去宿主手写内链改写正则。
     *
     * @param  class-string  $model
     * @param  Closure(string): mixed  $findByPath
     * @param  Closure(mixed): bool  $isLive
     * @param  Closure(mixed, int, ?string, ?string): void  $retire
     * @param  (Closure(Builder): void)|null  $liveQuery
     * @param  (Closure(object): ?string)|null  $pathOf
     * @param  array<int, string>  $selectColumns
     * @param  (Closure(array<int, int|string>, array{records: int, links_301: int, links_410: int}): void)|null  $afterLinkRewrite
     * @param  (Closure(mixed, UrlRule): (bool|void))|null  $restore
     */
    public function registerEloquent(
        string $model,
        Closure $findByPath,
        Closure $isLive,
        Closure $retire,
        ?string $name = null,
        ?string $htmlColumn = null,
        ?string $textColumn = null,
        ?Closure $liveQuery = null,
        ?Closure $pathOf = null,
        array $selectColumns = [],
        ?Closure $afterLinkRewrite = null,
        ?Closure $restore = null,
    ): void {
        $instance = new $model;
        $table = $instance->getTable();
        $idColumn = $instance->getKeyName();

        $this->registerAdapter(new ContentAdapter(
            name: $name ?: (class_basename($model)."（{$table}）"),
            findByPath: $findByPath,
            isLive: $isLive,
            retire: $retire,
            table: $table,
            idColumn: $idColumn,
            htmlColumn: $htmlColumn,
            textColumn: $textColumn,
            liveQuery: $liveQuery,
            pathOf: $pathOf,
            selectColumns: $selectColumns,
            afterLinkRewrite: $afterLinkRewrite,
            restore: $restore,
        ));
    }

    public function clearAdapters(): void
    {
        $this->adapters = [];
    }

    /** @return list<ContentAdapter> */
    public function adapters(): array
    {
        return $this->adapters;
    }

    public function hasContentAdapters(): bool
    {
        return $this->adapters !== [];
    }

    public function supportsLinkRewrite(): bool
    {
        foreach ($this->adapters as $adapter) {
            if ($adapter->supportsLinkRewrite()) {
                return true;
            }
        }

        return false;
    }

    public function supportsRestore(): bool
    {
        foreach ($this->adapters as $adapter) {
            if ($adapter->restore !== null) {
                return true;
            }
        }

        return false;
    }

    public function parser(): UrlRuleImportParser
    {
        return $this->parser;
    }

    /**
     * 供前端中间件读取的全量规则映射（以无尾斜杠小写路径为键，O(1) 命中）。
     *
     * @return array<string, array{code: int, target: ?string, source: string}>
     */
    public function rulesMap(): array
    {
        // 事务内只读本连接的视图，不能复用或发布未提交的快照。
        if (DB::transactionLevel() > 0) {
            return $this->readRules();
        }

        $key = (string) config('nova-admin.url_governance.cache_key', 'nova_admin:url_rules');
        $local = app('nova-admin.url-rule-snapshots');
        $slot = $key.':'.(int) config('nova-admin.url_governance.trailing_slash', false);
        if (isset($local[$slot])) {
            return $local[$slot];
        }

        // 先取得代号再查库。失效时淘汰代号，晚到的旧读者只能回填旧键。
        $generation = Cache::rememberForever($key.':generation', static fn () => bin2hex(random_bytes(16)));
        $map = Cache::remember($key.':'.$generation, 3600, fn () => $this->readRules());

        // 动态对齐当前 trailing_slash 配置，兼容存量库/旧缓存中历史写入的 target_path
        foreach ($map as $matchKey => $entry) {
            if (filled($entry['target'] ?? null)) {
                $map[$matchKey]['target'] = UrlRule::normalizePath((string) $entry['target']);
            }
        }

        return $local[$slot] = $map;
    }

    private function readRules(): array
    {
        if (! Schema::hasTable('url_rules')) {
            return [];
        }

        $rules = [];
        foreach (UrlRule::query()->get(['source_path', 'status_code', 'target_path']) as $rule) {
            $matchKey = UrlRule::matchKey($rule->source_path);
            if ($matchKey === null) {
                continue;
            }
            $rules[$matchKey] = [
                'code'   => (int) $rule->status_code,
                'target' => filled($rule->target_path) ? UrlRule::normalizePath((string) $rule->target_path) : null,
                'source' => $rule->source_path,
            ];
        }

        return $rules;
    }

    /**
     * 判断指定路径或完整 URL 是否已被登记为 301 / 410 治理规则（供 Sitemap 过滤等场景复用）。
     */
    public function isGoverned(string $pathOrUrl): bool
    {
        if (! config('nova-admin.url_governance.enabled', true)) {
            return false;
        }

        $matchKey = UrlRule::matchKey($pathOrUrl);
        if ($matchKey === null) {
            return false;
        }

        try {
            return isset($this->rulesMap()[$matchKey]);
        } catch (\Throwable) {
            return false;
        }
    }

    public function forgetCache(): void
    {
        $key = (string) config('nova-admin.url_governance.cache_key', 'nova_admin:url_rules');
        $invalidate = static function () use ($key): void {
            app()->forgetInstance('nova-admin.url-rule-snapshots');
            $generation = Cache::get($key.':generation');
            if ($generation !== null) {
                Cache::forget($key.':generation');
                Cache::forget($key.':'.$generation);
            }
            Cache::forget($key); // 兼容升级期间仍使用单键的旧进程。
        };
        if (DB::transactionLevel() > 0) {
            DB::afterCommit($invalidate);
        } else {
            $invalidate();
        }
    }

    /** 内容重新上线时只移除占用现址的规则，不触发撤销治理时的内容恢复回调。 */
    public function removeSourceRules(string $path): int
    {
        return $this->removePathRules($path, false);
    }

    /** 内容临时撤回草稿时，仅清除跳向该地址的 301。 */
    public function removeRedirectsTargeting(string $path): int
    {
        return $this->removePathRules($path, true);
    }

    private function removePathRules(string $path, bool $incoming): int
    {
        $normalized = UrlRule::normalizePath($path);
        if ($normalized === null || $normalized === '/') {
            return 0;
        }

        $variants = $this->pathVariants($normalized);
        $query = UrlRule::query();
        if ($incoming) {
            $query->where('status_code', UrlRule::STATUS_REDIRECT)->whereIn('target_path', $variants);
        } else {
            $query->whereIn('source_path', $variants);
        }

        $deleted = $query->delete();
        if ($deleted > 0) {
            if (UrlRule::$muted) {
                $this->forgetCache();
            } else {
                UrlRule::invalidate('url_rule_deleted');
            }
        }

        return $deleted;
    }

    /**
     * 单条规则写入/更新（供 Filament 表单使用），自动校验环路与 410 死链、拍平多跳链、清缓存与 CDN。
     */
    public function saveRule(string $sourceInput, int $statusCode, ?string $targetInput = null, ?string $reason = null, ?int $ignoreId = null): UrlRule
    {
        $source = UrlRule::normalizePath($sourceInput);
        if ($source === null || $source === '/') {
            throw new RuntimeException('源路径无效（不能留空或为根路径 /）。');
        }

        $sourceKey = UrlRule::matchKey($source);
        $target = null;
        if ($statusCode === UrlRule::STATUS_REDIRECT) {
            $target = UrlRule::normalizePath((string) $targetInput);
            if ($target === null) {
                throw new RuntimeException('301 规则必须填写有效的目标路径。');
            }
            if ($sourceKey === UrlRule::matchKey($target)) {
                throw new RuntimeException("禁止自跳转：{$source}");
            }
        }

        return DB::transaction(function () use ($source, $sourceKey, $statusCode, $target, $reason, $ignoreId): UrlRule {
            if ($statusCode === UrlRule::STATUS_REDIRECT && $target !== null) {
                $existingByKey = [];
                foreach (UrlRule::query()->get(['id', 'source_path', 'status_code', 'target_path']) as $existing) {
                    $existingKey = UrlRule::matchKey($existing->source_path);
                    if ($existingKey === null) {
                        continue;
                    }
                    if ($ignoreId !== null && (int) $existing->id === $ignoreId) {
                        continue;
                    }
                    if ($existingKey === $sourceKey) {
                        continue;
                    }
                    $existingByKey[$existingKey] = [
                        'code'   => (int) $existing->status_code,
                        'target' => filled($existing->target_path) ? UrlRule::normalizePath((string) $existing->target_path) : null,
                    ];
                }

                $visited = [$sourceKey => true];
                $cursor = $target;
                while (true) {
                    $cursorKey = UrlRule::matchKey($cursor);
                    if ($cursorKey === null) {
                        throw new RuntimeException('301 规则必须填写有效的目标路径。');
                    }
                    if (isset($visited[$cursorKey])) {
                        throw new RuntimeException("301 存在循环跳转：{$source} → {$cursor}");
                    }
                    if (! isset($existingByKey[$cursorKey])) {
                        break;
                    }

                    $next = $existingByKey[$cursorKey];
                    if ($next['code'] === UrlRule::STATUS_GONE) {
                        throw new RuntimeException("301 目标路径已被标记为 410 下线，不能指向死链：{$cursor}");
                    }
                    if ($next['code'] === UrlRule::STATUS_REDIRECT && filled($next['target'])) {
                        $visited[$cursorKey] = true;
                        $cursor = (string) $next['target'];
                        continue;
                    }

                    break;
                }

                $target = $cursor;
            }

            $sourceVariants = $this->pathVariants($source);
            $rule = $this->upsertRuleByVariants($source, $statusCode, $target, $reason, $ignoreId);

            // 拍平已有指向该源路径的 301 规则（兼容历史带/不带尾斜杠写法）
            if ($statusCode === UrlRule::STATUS_REDIRECT && $target !== null) {
                UrlRule::query()
                    ->where('status_code', UrlRule::STATUS_REDIRECT)
                    ->whereIn('target_path', $sourceVariants)
                    ->where('id', '!=', $rule->id)
                    ->update(['target_path' => $target, 'updated_at' => now()]);
            } elseif ($statusCode === UrlRule::STATUS_GONE) {
                UrlRule::query()
                    ->where('status_code', UrlRule::STATUS_REDIRECT)
                    ->whereIn('target_path', $sourceVariants)
                    ->where('id', '!=', $rule->id)
                    ->update(['status_code' => UrlRule::STATUS_GONE, 'target_path' => null, 'updated_at' => now()]);
            }

            $this->forgetCache();

            return $rule;
        });
    }

    /**
     * 轻量写入单条或批量 410 下线规则，跳过已存在 301（含尾斜杠变体）的路径，
     * 并同步将历史指向这些路径的 301 规则转为 410，避免形成 301 → 410 死跳转。
     *
     * 全程尊重 UrlRule::$muted（批量归档场景可外层置 true 抑制单条 CDN 清理事件），
     * 有写入或转换时统一清空本地规则缓存。
     *
     * @param  string|iterable<int|string, string>  $paths
     * @return array{written: int, converted_redirects: int}
     */
    public function recordGone(string|iterable $paths, string $reason = 'deleted'): array
    {
        $items = is_string($paths) ? [$paths] : $paths;

        $uniqueByKey = [];
        foreach ($items as $rawPath) {
            if (! is_string($rawPath)) {
                continue;
            }
            $normalized = UrlRule::normalizePath($rawPath);
            if ($normalized === null || $normalized === '/') {
                continue;
            }
            $matchKey = UrlRule::matchKey($normalized);
            if ($matchKey === null || isset($uniqueByKey[$matchKey])) {
                continue;
            }
            $uniqueByKey[$matchKey] = $normalized;
        }

        if ($uniqueByKey === []) {
            return ['written' => 0, 'converted_redirects' => 0];
        }

        $written = 0;
        $converted = 0;
        $now = now();

        foreach (array_chunk($uniqueByKey, 100, true) as $chunk) {
            $variantsByKey = [];
            $allVariants = [];
            foreach ($chunk as $matchKey => $path) {
                $variants = $this->pathVariants($path);
                $variantsByKey[$matchKey] = $variants;
                foreach ($variants as $variant) {
                    $allVariants[$variant] = $variant;
                }
            }

            $existingRedirectKeys = [];
            if ($allVariants !== []) {
                $existingRedirects = UrlRule::query()
                    ->where('status_code', UrlRule::STATUS_REDIRECT)
                    ->whereIn('source_path', array_values($allVariants))
                    ->pluck('source_path');

                foreach ($existingRedirects as $existingPath) {
                    $existingKey = UrlRule::matchKey((string) $existingPath);
                    if ($existingKey !== null) {
                        $existingRedirectKeys[$existingKey] = true;
                    }
                }
            }

            $writtenVariants = [];
            foreach ($chunk as $matchKey => $path) {
                if (isset($existingRedirectKeys[$matchKey])) {
                    continue;
                }

                $this->upsertRuleByVariants($path, UrlRule::STATUS_GONE, null, $reason);
                $written++;

                foreach ($variantsByKey[$matchKey] as $variant) {
                    $writtenVariants[$variant] = $variant;
                }
            }

            if ($writtenVariants !== []) {
                $converted += UrlRule::query()
                    ->where('status_code', UrlRule::STATUS_REDIRECT)
                    ->whereIn('target_path', array_values($writtenVariants))
                    ->update([
                        'status_code' => UrlRule::STATUS_GONE,
                        'target_path' => null,
                        'updated_at'  => $now,
                    ]);
            }
        }

        if ($written > 0 || $converted > 0) {
            $this->forgetCache();
        }

        return [
            'written'             => $written,
            'converted_redirects' => $converted,
        ];
    }

    /**
     * 撤销单条或批量 301 / 410 规则，可选同步恢复站内内容并重建 Sitemap、清理边缘缓存。
     *
     * @param  iterable<int, UrlRule>  $rules
     * @param  array{
     *     restore_content?: bool,
     *     rebuild_sitemap?: bool,
     *     purge_edge_cache?: bool
     * }  $options
     * @return array{revoked: int, restored: int, sitemap_message: ?string, cdn_purged: bool}
     */
    public function revokeRules(iterable $rules, array $options = []): array
    {
        $ruleList = [];
        foreach ($rules as $rule) {
            if ($rule instanceof UrlRule) {
                $ruleList[] = $rule;
            }
        }

        if ($ruleList === []) {
            return [
                'revoked'         => 0,
                'restored'        => 0,
                'sitemap_message' => null,
                'cdn_purged'      => false,
            ];
        }

        $restoreContent = (bool) ($options['restore_content'] ?? true) && $this->supportsRestore();
        $rebuildSitemap = (bool) ($options['rebuild_sitemap'] ?? true);
        $purgeEdgeCache = (bool) ($options['purge_edge_cache'] ?? true);

        $revoked = 0;
        $restored = 0;

        $wasMuted = UrlRule::$muted;
        UrlRule::$muted = true;
        try {
            DB::transaction(function () use ($ruleList, $restoreContent, &$revoked, &$restored): void {
                foreach ($ruleList as $rule) {
                    if (! $rule->delete()) {
                        continue;
                    }
                    $revoked++;

                    if ($restoreContent && ($found = $this->locateContent($rule->source_path)) !== null && $found['adapter']->restore !== null) {
                        if (($found['adapter']->restore)($found['record'], $rule) !== false) {
                            $restored++;
                        }
                    }
                }
            });
        } finally {
            UrlRule::$muted = $wasMuted;
        }

        $this->forgetCache();

        $sitemapMessage = null;
        $cdnPurged = false;

        if ($revoked > 0) {
            if ($rebuildSitemap && SiteOpsPage::shouldShowRebuildSitemap()) {
                $sitemapMessage = SiteOpsPage::runRebuildSitemap(purgeEdgeCache: ! $purgeEdgeCache);
            } elseif (config('nova-admin.sitemap.enabled', true)) {
                app(SitemapService::class)->forget();
            }

            if ($purgeEdgeCache) {
                app(EdgeCacheService::class)->purgeLater('url_rule_revoked');
                $cdnPurged = true;
            }
        }

        return [
            'revoked'         => $revoked,
            'restored'        => $restored,
            'sitemap_message' => $sitemapMessage,
            'cdn_purged'      => $cdnPurged,
        ];
    }

    /**
     * 预检（Dry-Run）：校验冲突、链式跳转、目标存活、历史拍平条数与保留正文内链影响，不写库。
     *
     * @param  list<array{source: string, target: string, reason?: ?string}>  $rawRedirects
     * @param  list<array{source: string, reason?: ?string}>  $rawGones
     * @param  array{retire_content?: bool, rewrite_links?: bool, validate_targets?: bool}  $options
     * @return array<string, mixed>
     */
    public function preview(array $rawRedirects, array $rawGones, array $options = []): array
    {
        $retireContent = (bool) ($options['retire_content'] ?? true) && $this->hasContentAdapters();
        $rewriteLinks = (bool) ($options['rewrite_links'] ?? true) && $this->supportsLinkRewrite();
        $validateTargets = (bool) ($options['validate_targets'] ?? true) && $this->hasContentAdapters();

        $errors = [];
        $warnings = [];
        $redirects = []; // source_path => ['source' => ..., 'target' => ..., 'reason' => ...]
        $gones = [];     // source_path => ['source' => ..., 'reason' => ...]

        // 检测清单中是否包含与当前站点 APP_URL 不同的域名（醒目提醒，防跨站误传）
        $appHost = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        $foreignHosts = [];
        $checkHost = static function (string $raw) use ($appHost, &$foreignHosts): void {
            if ($appHost === '' || ! preg_match('#^https?://#i', $raw)) {
                return;
            }
            $h = strtolower((string) parse_url($raw, PHP_URL_HOST));
            if ($h !== '' && $h !== $appHost) {
                $foreignHosts[$h] = true;
            }
        };

        foreach ($rawRedirects as $item) {
            $checkHost((string) ($item['source'] ?? ''));
            $checkHost((string) ($item['target'] ?? ''));
            $source = UrlRule::normalizePath((string) ($item['source'] ?? ''));
            $target = UrlRule::normalizePath((string) ($item['target'] ?? ''));
            $reason = isset($item['reason']) && trim((string) $item['reason']) !== '' ? trim((string) $item['reason']) : null;

            if ($source === null || $source === '/') {
                $errors[] = '301 存在无效源路径（空或根路径 /）。';
                continue;
            }
            if ($target === null) {
                $errors[] = "301 源路径 {$source} 缺少有效目标路径。";
                continue;
            }
            if (UrlRule::matchKey($source) === UrlRule::matchKey($target)) {
                $errors[] = "301 存在自跳转：{$source}";
                continue;
            }
            if (isset($redirects[$source]) && $redirects[$source]['target'] !== $target) {
                $errors[] = "301 源路径冲突（重复指向不同目标）：{$source}";
                continue;
            }
            $redirects[$source] = ['source' => $source, 'target' => $target, 'reason' => $reason];
        }

        foreach ($rawGones as $item) {
            $checkHost((string) ($item['source'] ?? ''));
            $source = UrlRule::normalizePath((string) ($item['source'] ?? ''));
            $reason = isset($item['reason']) && trim((string) $item['reason']) !== '' ? trim((string) $item['reason']) : null;

            if ($source === null || $source === '/') {
                $errors[] = '410 存在无效路径（空或根路径 /）。';
                continue;
            }
            if (isset($redirects[$source])) {
                $errors[] = "路径同时出现在 301 与 410 清单中：{$source}";
                continue;
            }
            $gones[$source] = ['source' => $source, 'reason' => $reason];
        }

        if ($foreignHosts !== []) {
            $warnings[] = '清单包含与当前站点（'.$appHost.'）不一致的域名：'.implode('、', array_keys($foreignHosts)).'，请确认未上传错站点。';
        }

        // 合并历史 url_rules（先剔除本批覆盖的所有 301/410 源路径）与本批规则，统一做同批与跨批链式解析
        $batchSourceKeys = [];
        $effectiveByKey = [];
        foreach ($redirects as $source => $entry) {
            $sourceKey = UrlRule::matchKey($source);
            if ($sourceKey !== null) {
                $batchSourceKeys[$sourceKey] = true;
                $effectiveByKey[$sourceKey] = [
                    'code'   => UrlRule::STATUS_REDIRECT,
                    'target' => $entry['target'],
                    'batch'  => true,
                ];
            }
        }
        foreach ($gones as $source => $_) {
            $sourceKey = UrlRule::matchKey($source);
            if ($sourceKey !== null) {
                $batchSourceKeys[$sourceKey] = true;
                $effectiveByKey[$sourceKey] = [
                    'code'   => UrlRule::STATUS_GONE,
                    'target' => null,
                    'batch'  => true,
                ];
            }
        }

        if (Schema::hasTable('url_rules')) {
            foreach (UrlRule::query()->orderBy('id')->get(['source_path', 'status_code', 'target_path']) as $existing) {
                $existingKey = UrlRule::matchKey($existing->source_path);
                if ($existingKey === null || isset($batchSourceKeys[$existingKey])) {
                    continue;
                }
                $effectiveByKey[$existingKey] = [
                    'code'   => (int) $existing->status_code,
                    'target' => filled($existing->target_path) ? UrlRule::normalizePath((string) $existing->target_path) : null,
                    'batch'  => false,
                ];
            }
        }

        foreach ($redirects as $source => $entry) {
            $sourceKey = UrlRule::matchKey($source);
            $visited = $sourceKey !== null ? [$sourceKey => true] : [];
            $cursor = $entry['target'];
            $hops = 0;
            $crossedHistory = false;
            $hasError = false;

            while (true) {
                $cursorKey = UrlRule::matchKey($cursor);
                if ($cursorKey === null) {
                    break;
                }
                if (isset($visited[$cursorKey])) {
                    $errors[] = "301 存在循环跳转：{$source} → {$cursor}";
                    $hasError = true;
                    break;
                }
                if (! isset($effectiveByKey[$cursorKey])) {
                    break;
                }

                $next = $effectiveByKey[$cursorKey];
                if ($next['code'] === UrlRule::STATUS_GONE) {
                    $errors[] = $next['batch']
                        ? "301 目标同时位于 410 下线清单中：{$source} → {$cursor}"
                        : "301 目标路径已被标记为 410 下线，不能指向死链：{$source} → {$cursor}";
                    $hasError = true;
                    break;
                }

                if ($next['code'] === UrlRule::STATUS_REDIRECT && filled($next['target'])) {
                    $visited[$cursorKey] = true;
                    if (! $next['batch']) {
                        $crossedHistory = true;
                    }
                    $cursor = (string) $next['target'];
                    $hops++;
                    continue;
                }

                break;
            }

            if (! $hasError && $hops > 0) {
                $warnings[] = $crossedHistory
                    ? "已自动拍平跨批多跳链：{$source} → {$cursor}"
                    : "已自动拍平同批多跳链：{$source} → {$cursor}";
                $redirects[$source]['target'] = $cursor;
            }
        }

        // 统计历史 url_rules 中将被拍平的旧跳转（按路径变体匹配，兼容历史无尾斜杠记录）
        $flattenRedirectCount = 0;
        $convertToGoneCount = 0;
        if (Schema::hasTable('url_rules')) {
            if ($redirects !== []) {
                $redirectSourceVariants = [];
                foreach (array_keys($redirects) as $src) {
                    foreach ($this->pathVariants($src) as $variant) {
                        $redirectSourceVariants[$variant] = true;
                    }
                }
                $variantList = array_keys($redirectSourceVariants);
                $flattenRedirectCount = UrlRule::query()
                    ->where('status_code', UrlRule::STATUS_REDIRECT)
                    ->whereIn('target_path', $variantList)
                    ->whereNotIn('source_path', $variantList)
                    ->count();
            }
            if ($gones !== []) {
                $goneSourceVariants = [];
                foreach (array_keys($gones) as $src) {
                    foreach ($this->pathVariants($src) as $variant) {
                        $goneSourceVariants[$variant] = true;
                    }
                }
                $variantList = array_keys($goneSourceVariants);
                $convertToGoneCount = UrlRule::query()
                    ->where('status_code', UrlRule::STATUS_REDIRECT)
                    ->whereIn('target_path', $variantList)
                    ->whereNotIn('source_path', $variantList)
                    ->count();
            }
        }

        // 宿主内容适配器核对（命中数量 + 301 目标存活检查）
        $matched301Sources = 0;
        $matched410Sources = 0;
        $missing301Targets = [];

        if ($this->hasContentAdapters()) {
            $candidates = $retireContent ? $this->retirementCandidates($redirects, $gones) : [];
            foreach ($redirects as $source => $entry) {
                if (isset($candidates[$source])) {
                    $matched301Sources++;
                }
                if ($validateTargets) {
                    $found = $this->locateContent($entry['target']);
                    if ($found === null || ! ($found['adapter']->isLive)($found['record'])) {
                        $missing301Targets[] = $entry['target'];
                    }
                }
            }
            foreach ($gones as $source => $_) {
                if (isset($candidates[$source])) {
                    $matched410Sources++;
                }
            }
        }

        foreach (array_values(array_unique($missing301Targets)) as $missingTarget) {
            $errors[] = "301 目标内容不存在或未上线：{$missingTarget}";
        }

        // 预检正文内链影响（下线源内容时同步排除本批待下线文章自身，与 apply() 保持一致）
        $linkStats = ['records' => 0, 'links_301' => 0, 'links_410' => 0];
        if ($rewriteLinks && ($redirects !== [] || $gones !== [])) {
            $redirectMap = [];
            foreach ($redirects as $s => $e) {
                $redirectMap[$s] = $e['target'];
            }
            $excludedMatchKeys = $retireContent ? $batchSourceKeys : [];
            $linkStats = $this->runLinkRewrite($redirectMap, array_keys($gones), dryRun: true, excludedMatchKeys: $excludedMatchKeys);
        }

        return [
            'ok'                    => $errors === [],
            'errors'                => $errors,
            'warnings'              => $warnings,
            'redirects'             => array_values($redirects),
            'gones'                 => array_values($gones),
            'redirect_count'        => count($redirects),
            'gone_count'            => count($gones),
            'matched_301_sources'   => $matched301Sources,
            'matched_410_sources'   => $matched410Sources,
            'flatten_history_301'   => $flattenRedirectCount,
            'convert_history_410'   => $convertToGoneCount,
            'link_rewrite_records'  => $linkStats['records'],
            'link_rewrite_301'      => $linkStats['links_301'],
            'link_rewrite_410'      => $linkStats['links_410'],
            'has_content_adapters'  => $this->hasContentAdapters(),
            'supports_link_rewrite' => $this->supportsLinkRewrite(),
        ];
    }

    /**
     * 事务执行批量 301 / 410 治理 + 下线旧内容 + 清理保留文内链 + 重建 Sitemap + 清 Cloudflare。
     *
     * @param  list<array{source: string, target: string, reason?: ?string}>  $rawRedirects
     * @param  list<array{source: string, reason?: ?string}>  $rawGones
     * @param  array{
     *     retire_content?: bool,
     *     rewrite_links?: bool,
     *     validate_targets?: bool,
     *     rebuild_sitemap?: bool,
     *     purge_edge_cache?: bool
     * }  $options
     * @return array<string, mixed>
     */
    public function apply(array $rawRedirects, array $rawGones, array $options = []): array
    {
        $plan = $this->preview($rawRedirects, $rawGones, $options);
        if (! $plan['ok']) {
            throw new RuntimeException('预检未通过：'.implode('；', array_slice($plan['errors'], 0, 5)));
        }

        $retireContent = (bool) ($options['retire_content'] ?? true) && $this->hasContentAdapters();
        $rewriteLinks = (bool) ($options['rewrite_links'] ?? true) && $this->supportsLinkRewrite();
        $rebuildSitemap = (bool) ($options['rebuild_sitemap'] ?? true);
        $purgeEdgeCache = (bool) ($options['purge_edge_cache'] ?? true);

        $retired301 = 0;
        $retired410 = 0;
        $flattenedHistory = 0;
        $convertedHistory = 0;
        $linkStats = ['records' => 0, 'links_301' => 0, 'links_410' => 0];

        $now = now();
        $wasMuted = UrlRule::$muted;
        UrlRule::$muted = true;
        try {
            DB::transaction(function () use (
                $plan,
                $retireContent,
                $rewriteLinks,
                $now,
                &$retired301,
                &$retired410,
                &$flattenedHistory,
                &$convertedHistory,
                &$linkStats,
            ): void {
                $redirectMap = [];
                $candidates = $retireContent ? $this->retirementCandidates($plan['redirects'], $plan['gones']) : [];

                foreach ($plan['redirects'] as $entry) {
                    $source = $entry['source'];
                    $target = $entry['target'];
                    $reason = $entry['reason'] ?? "301 合并至 {$target}";
                    $redirectMap[$source] = $target;

                    $sourceVariants = $this->pathVariants($source);
                    $this->upsertRuleByVariants($source, UrlRule::STATUS_REDIRECT, $target, $reason);

                    // 拍平历史上指向该源路径的 301（兼容历史带/不带尾斜杠写法），保持严格单跳
                    $flattenedHistory += DB::table('url_rules')
                        ->where('status_code', UrlRule::STATUS_REDIRECT)
                        ->whereIn('target_path', $sourceVariants)
                        ->whereNotIn('source_path', $sourceVariants)
                        ->update(['target_path' => $target, 'updated_at' => $now]);

                    if (isset($candidates[$source])) {
                        $found = $candidates[$source];
                        ($found['adapter']->retire)($found['record'], UrlRule::STATUS_REDIRECT, $target, $reason);
                        $retired301++;
                    }
                }

                $gonePaths = [];
                foreach ($plan['gones'] as $entry) {
                    $source = $entry['source'];
                    $reason = $entry['reason'] ?? '410 下线';
                    $gonePaths[] = $source;

                    $sourceVariants = $this->pathVariants($source);
                    $this->upsertRuleByVariants($source, UrlRule::STATUS_GONE, null, $reason);

                    // 历史上指向该 410 路径的 301 一并转为 410（兼容历史带/不带尾斜杠写法），杜绝死跳转
                    $convertedHistory += DB::table('url_rules')
                        ->where('status_code', UrlRule::STATUS_REDIRECT)
                        ->whereIn('target_path', $sourceVariants)
                        ->whereNotIn('source_path', $sourceVariants)
                        ->update([
                            'status_code' => UrlRule::STATUS_GONE,
                            'target_path' => null,
                            'reason'      => $reason,
                            'updated_at'  => $now,
                        ]);

                    if (isset($candidates[$source])) {
                        $found = $candidates[$source];
                        ($found['adapter']->retire)($found['record'], UrlRule::STATUS_GONE, null, $reason);
                        $retired410++;
                    }
                }

                if ($rewriteLinks && ($redirectMap !== [] || $gonePaths !== [])) {
                    $linkStats = $this->runLinkRewrite($redirectMap, $gonePaths, dryRun: false);
                }
            });
        } finally {
            UrlRule::$muted = $wasMuted;
        }

        $this->forgetCache();

        foreach ($linkStats['after_callbacks'] ?? [] as $item) {
            ($item['callback'])($item['ids'], $item['stats']);
        }

        $sitemapMessage = null;
        if ($rebuildSitemap && SiteOpsPage::shouldShowRebuildSitemap()) {
            $sitemapMessage = SiteOpsPage::runRebuildSitemap(purgeEdgeCache: ! $purgeEdgeCache);
        }

        $cdnPurged = false;
        if ($purgeEdgeCache) {
            $cdnPurged = app(EdgeCacheService::class)->purge('url governance batch');
        }

        return [
            'redirect_count'       => $plan['redirect_count'],
            'gone_count'           => $plan['gone_count'],
            'retired_301'          => $retired301,
            'retired_410'          => $retired410,
            'flattened_history'    => $flattenedHistory,
            'converted_history'    => $convertedHistory,
            'link_rewrite_records' => $linkStats['records'],
            'link_rewrite_301'     => $linkStats['links_301'],
            'link_rewrite_410'     => $linkStats['links_410'],
            'sitemap_message'      => $sitemapMessage,
            'cdn_purged'           => $cdnPurged,
            'warnings'             => $plan['warnings'],
        ];
    }

    /**
     * 返回路径的规范变体（原始值、无尾斜杠、带尾斜杠去重），兼容历史规则表存量写法。
     *
     * @return list<string>
     */
    public function pathVariants(string $path): array
    {
        $base = UrlRule::matchKey($path);

        return array_values(array_unique(array_filter(
            [
                $path,
                $base,
                $base !== null && $base !== '/' ? $base.'/' : null,
            ],
            static fn (?string $v): bool => $v !== null && $v !== '',
        )));
    }

    /**
     * 按路径变体去重并写入/更新规则，避免历史无尾斜杠记录与规范路径并存或触发 UNIQUE 冲突。
     */
    protected function upsertRuleByVariants(
        string $source,
        int $statusCode,
        ?string $target,
        ?string $reason,
        ?int $ignoreId = null,
    ): UrlRule {
        $variants = $this->pathVariants($source);
        $normalizedReason = $reason !== null && trim($reason) !== '' ? trim($reason) : null;

        if ($ignoreId !== null) {
            $rule = UrlRule::query()->findOrFail($ignoreId);
            UrlRule::query()
                ->whereIn('source_path', $variants)
                ->where('id', '!=', $rule->id)
                ->delete();
        } else {
            $matches = UrlRule::query()
                ->whereIn('source_path', $variants)
                ->orderBy('id')
                ->get();

            if ($matches->isNotEmpty()) {
                $rule = $matches->firstWhere('source_path', $source) ?? $matches->first();
                $duplicateIds = $matches
                    ->where('id', '!=', $rule->id)
                    ->pluck('id')
                    ->all();

                if ($duplicateIds !== []) {
                    UrlRule::query()->whereIn('id', $duplicateIds)->delete();
                }
            } else {
                $rule = new UrlRule;
            }
        }

        $rule->source_path = $source;
        $rule->status_code = $statusCode;
        $rule->target_path = $statusCode === UrlRule::STATUS_REDIRECT ? $target : null;
        $rule->reason = $normalizedReason;
        $rule->save();

        return $rule;
    }

    /**
     * 在覆盖历史规则前解析源内容。宿主可能沿旧 301 找到正文，不能让新规则把目标误当成下线对象。
     *
     * @return array<string, array{adapter: ContentAdapter, record: mixed}>
     */
    private function retirementCandidates(array $redirects, array $gones): array
    {
        $targets = [];
        foreach ($redirects as $entry) {
            $targets[UrlRule::matchKey($entry['target'])] = true;
        }

        $candidates = [];
        foreach (array_merge($redirects, $gones) as $entry) {
            $found = $this->locateContent($entry['source']);
            if ($found === null) {
                continue;
            }

            $record = $found['record'];
            if ($targets !== [] && is_object($record)) {
                $path = method_exists($record, 'urlGovernancePath')
                    ? $record->urlGovernancePath()
                    : $found['adapter']->pathOf?->__invoke($record);
                if ($path !== null && isset($targets[UrlRule::matchKey($path)])) {
                    continue;
                }
            }

            $candidates[$entry['source']] = $found;
        }

        return $candidates;
    }

    /** @return ?array{adapter: ContentAdapter, record: mixed} */
    protected function locateContent(string $path): ?array
    {
        foreach ($this->adapters as $adapter) {
            $record = ($adapter->findByPath)($path);
            if ($record !== null) {
                return ['adapter' => $adapter, 'record' => $record];
            }
        }

        return null;
    }

    /**
     * 在所有支持内链清理的适配器中扫描/改写保留正文内链（不触碰 published_at / updated_at）。
     *
     * @param  array<string, string>  $redirectMap  source_path => target_path
     * @param  list<string>  $gonePaths
     * @param  array<string, bool>  $excludedMatchKeys  预检时排除本批待下线源内容自身
     * @return array{
     *     records: int,
     *     links_301: int,
     *     links_410: int,
     *     after_callbacks: list<array{callback: Closure, ids: list<int|string>, stats: array{records: int, links_301: int, links_410: int}}>
     * }
     */
    protected function runLinkRewrite(array $redirectMap, array $gonePaths, bool $dryRun, array $excludedMatchKeys = []): array
    {
        $totals = ['records' => 0, 'links_301' => 0, 'links_410' => 0];
        $afterCallbacks = [];

        // 以 matchKey 建立快速查找表，兼容正文中带/不带尾斜杠的链接写法
        $redirectLookup = [];
        foreach ($redirectMap as $src => $tgt) {
            $k = UrlRule::matchKey($src);
            if ($k !== null) {
                $redirectLookup[$k] = $tgt;
            }
        }
        $goneLookup = [];
        foreach ($gonePaths as $gp) {
            $k = UrlRule::matchKey($gp);
            if ($k !== null) {
                $goneLookup[$k] = true;
            }
        }

        $appHost = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        $baseHost = preg_replace('/^www\./i', '', $appHost) ?: '';

        foreach ($this->adapters as $adapter) {
            if (! $adapter->supportsLinkRewrite()) {
                continue;
            }

            if ($adapter->rewriteLinks !== null) {
                $res = ($adapter->rewriteLinks)($redirectMap, $gonePaths, $dryRun);
                $adapterStats = [
                    'records'   => (int) ($res['records'] ?? 0),
                    'links_301' => (int) ($res['links_301'] ?? ($res['links'] ?? 0)),
                    'links_410' => (int) ($res['links_410'] ?? 0),
                ];
                $totals['records'] += $adapterStats['records'];
                $totals['links_301'] += $adapterStats['links_301'];
                $totals['links_410'] += $adapterStats['links_410'];

                $updatedIds = isset($res['updated_ids']) && is_array($res['updated_ids'])
                    ? array_values($res['updated_ids'])
                    : [];
                if (! $dryRun && $adapter->afterLinkRewrite !== null && $updatedIds !== []) {
                    $afterCallbacks[] = [
                        'callback' => $adapter->afterLinkRewrite,
                        'ids'      => $updatedIds,
                        'stats'    => $adapterStats,
                    ];
                }
                continue;
            }

            if ($adapter->table === null || $adapter->htmlColumn === null || ! Schema::hasTable($adapter->table)) {
                continue;
            }

            $columns = array_values(array_unique(array_filter(array_merge(
                [$adapter->idColumn, $adapter->htmlColumn],
                $adapter->selectColumns,
            ))));

            $query = DB::table($adapter->table)->select($columns)->orderBy($adapter->idColumn);
            if ($adapter->liveQuery !== null) {
                ($adapter->liveQuery)($query);
            }

            $adapterIds = [];
            $adapterStats = ['records' => 0, 'links_301' => 0, 'links_410' => 0];

            $query->chunkById(200, function ($rows) use (
                $adapter,
                $redirectLookup,
                $goneLookup,
                $excludedMatchKeys,
                $baseHost,
                $dryRun,
                &$totals,
                &$adapterIds,
                &$adapterStats,
            ): void {
                foreach ($rows as $row) {
                    $htmlCol = $adapter->htmlColumn;
                    $body = (string) ($row->{$htmlCol} ?? '');
                    if ($body === '' || stripos($body, '<a') === false) {
                        continue;
                    }

                    $selfKey = null;
                    if ($adapter->pathOf !== null) {
                        $selfPath = ($adapter->pathOf)($row);
                        $selfKey = is_string($selfPath) ? UrlRule::matchKey($selfPath) : null;
                    }

                    if ($selfKey !== null && isset($excludedMatchKeys[$selfKey])) {
                        continue;
                    }

                    $hit301 = 0;
                    $hit410 = 0;

                    $rewritten = preg_replace_callback(
                        '#<a\b([^>]*)>(.*?)</a>#is',
                        function (array $m) use ($redirectLookup, $goneLookup, $baseHost, $selfKey, &$hit301, &$hit410): string {
                            $attrs = $m[1];
                            $inner = $m[2];

                            if (! preg_match('/\bhref\s*=\s*(["\'])([^"\']+)\1/i', $attrs, $hm)) {
                                return $m[0];
                            }

                            $parsed = $this->parseInternalHref(trim($hm[2]), $baseHost);
                            if ($parsed === null) {
                                return $m[0];
                            }

                            $key = $parsed['match_key'];

                            if (isset($goneLookup[$key])) {
                                $hit410++;

                                return $inner;
                            }

                            if (isset($redirectLookup[$key])) {
                                $hit301++;
                                $targetPath = $redirectLookup[$key];
                                if ($selfKey !== null && UrlRule::matchKey($targetPath) === $selfKey) {
                                    return $inner; // 防止改写后出现文章指向自身
                                }

                                $newHref = $parsed['prefix'].$targetPath.$parsed['suffix'];
                                $newAttrs = preg_replace_callback(
                                    '/(\bhref\s*=\s*)(["\'])([^"\']+)\2/i',
                                    static fn (array $am): string => $am[1].$am[2].$newHref.$am[2],
                                    $attrs,
                                    1
                                );

                                return '<a'.(is_string($newAttrs) ? $newAttrs : $attrs).'>'.$inner.'</a>';
                            }

                            return $m[0];
                        },
                        $body
                    );

                    if (($hit301 > 0 || $hit410 > 0) && is_string($rewritten) && $rewritten !== $body) {
                        $totals['records']++;
                        $totals['links_301'] += $hit301;
                        $totals['links_410'] += $hit410;

                        $adapterStats['records']++;
                        $adapterStats['links_301'] += $hit301;
                        $adapterStats['links_410'] += $hit410;

                        if (! $dryRun) {
                            $update = [$htmlCol => $rewritten];
                            if ($adapter->textColumn !== null) {
                                $plain = html_entity_decode(strip_tags(str_replace('>', '> ', $rewritten)), ENT_QUOTES | ENT_HTML5);
                                $update[$adapter->textColumn] = trim((string) preg_replace('/\s+/u', ' ', $plain));
                            }
                            // 直接走 Query Builder，避免触碰 published_at / updated_at
                            DB::table($adapter->table)
                                ->where($adapter->idColumn, $row->{$adapter->idColumn})
                                ->update($update);

                            $adapterIds[] = $row->{$adapter->idColumn};
                        }
                    }
                }
            }, $adapter->idColumn);

            if (! $dryRun && $adapter->afterLinkRewrite !== null && $adapterIds !== []) {
                $afterCallbacks[] = [
                    'callback' => $adapter->afterLinkRewrite,
                    'ids'      => $adapterIds,
                    'stats'    => $adapterStats,
                ];
            }
        }

        return $totals + ['after_callbacks' => $afterCallbacks];
    }

    /** @return ?array{prefix: string, match_key: string, suffix: string} */
    protected function parseInternalHref(string $href, string $baseHost): ?array
    {
        if ($href === '' || str_starts_with($href, '#') || str_starts_with($href, 'mailto:') || str_starts_with($href, 'javascript:')) {
            return null;
        }

        $prefix = '';
        $rest = $href;

        if (preg_match('#^(https?://([^/]+))(/.*)$#i', $href, $m)) {
            $host = strtolower(preg_replace('/^www\./i', '', $m[2]) ?: $m[2]);
            if ($baseHost === '' || $host !== $baseHost) {
                return null;
            }
            $prefix = $m[1];
            $rest = $m[3];
        } elseif (! str_starts_with($href, '/')) {
            return null;
        }

        $suffix = '';
        if (preg_match('/^([^?#]*)(.*)$/', $rest, $sm)) {
            $rawPath = $sm[1];
            $suffix = $sm[2];
        } else {
            $rawPath = $rest;
        }

        $matchKey = UrlRule::matchKey($rawPath);
        if ($matchKey === null || $matchKey === '/') {
            return null;
        }

        return [
            'prefix'    => $prefix,
            'match_key' => $matchKey,
            'suffix'    => $suffix,
        ];
    }
}
