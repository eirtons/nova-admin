<?php

namespace Inova\NovaAdmin\UrlGovernance;

use Closure;
use Inova\NovaAdmin\Models\UrlRule;

/**
 * 宿主站内容适配器：屏蔽不同站点的表名（articles / games / tools / countries 等）、
 * URL 结构与下线字段差异，让 nova-admin 的 URL 治理模块无需耦合任何业务模型。
 */
class ContentAdapter
{
    public readonly ?Closure $restore;

    /**
     * @param  string  $name  展示名称（如「文章（articles）」）
     * @param  Closure(string): mixed  $findByPath  按规范化路径查找单条内容记录（未找到返回 null）
     * @param  Closure(mixed): bool  $isLive  判断目标内容当前是否上线可见（用于校验 301 目标）
     * @param  Closure(mixed, int, ?string, ?string): void  $retire  下线旧内容（严禁修改 published_at）
     * @param  (Closure(array<string, string>, array<int, string>, bool): array{records: int, links: int})|null  $rewriteLinks  自定义正文内链改写回调
     * @param  ?string  $table  可选：声明数据库表名后配合 htmlColumn 自动提供通用正文内链清理
     * @param  string  $idColumn  主键列名，默认 id
     * @param  ?string  $htmlColumn  正文 HTML 列名（null 表示该内容无正文内链，跳过内链清理）
     * @param  ?string  $textColumn  可选纯文本列名，改写 htmlColumn 后同步重算
     * @param  (Closure(\Illuminate\Database\Query\Builder): void)|null  $liveQuery  过滤仍在库存活的内容行
     * @param  (Closure(object): ?string)|null  $pathOf  返回单行规范化路径，用于防止 301 改写后生成自链
     * @param  array<int, string>  $selectColumns  查询行时需要附带的列（供 pathOf 使用）
     * @param  (Closure(array<int, int|string>, array{records: int, links_301: int, links_410: int}): void)|null  $afterLinkRewrite  事务提交后且本适配器实际改写 ≥1 条记录时触发，供宿主精准清正文渲染缓存
     * @param  (Closure(mixed, \Inova\NovaAdmin\Models\UrlRule): (bool|void))|null  $restore  撤销 301 / 410 规则时联动恢复站内对应内容（返回 false 表示未实际恢复，不计入 restored）
     */
    public function __construct(
        public readonly string $name,
        public readonly Closure $findByPath,
        public readonly Closure $isLive,
        public readonly Closure $retire,
        public readonly ?Closure $rewriteLinks = null,
        public readonly ?string $table = null,
        public readonly string $idColumn = 'id',
        public readonly ?string $htmlColumn = null,
        public readonly ?string $textColumn = null,
        public readonly ?Closure $liveQuery = null,
        public readonly ?Closure $pathOf = null,
        public readonly array $selectColumns = [],
        public readonly ?Closure $afterLinkRewrite = null,
        ?Closure $restore = null,
    ) {
        // 在适配器入口统一守卫，直接调用和批量撤销走同一条恢复路径。
        $this->restore = $restore === null ? null : static function (mixed $record, UrlRule $rule) use ($restore, $isLive, $pathOf) {
            if ($isLive($record)) {
                return false;
            }

            if (is_object($record) && (method_exists($record, 'urlGovernancePath') || $pathOf !== null)) {
                $path = method_exists($record, 'urlGovernancePath') ? $record->urlGovernancePath() : $pathOf($record);
                if (blank($path) || UrlRule::matchKey($path) !== UrlRule::matchKey($rule->source_path)) {
                    return false;
                }
            }

            return $restore($record, $rule);
        };
    }

    public function supportsLinkRewrite(): bool
    {
        return $this->rewriteLinks !== null || ($this->table !== null && $this->htmlColumn !== null);
    }
}
