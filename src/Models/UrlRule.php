<?php

namespace Inova\NovaAdmin\Models;

use Illuminate\Database\Eloquent\Model;
use Inova\NovaAdmin\Services\EdgeCacheService;
use Inova\NovaAdmin\Services\SitemapService;
use Inova\NovaAdmin\Services\UrlGovernanceService;

class UrlRule extends Model
{
    public const STATUS_REDIRECT = 301;

    public const STATUS_GONE = 410;

    /** 批量执行期间静默单条事件，由编排服务在末尾统一清缓存与 CDN。 */
    public static bool $muted = false;

    protected $table = 'url_rules';

    protected $fillable = [
        'source_path',
        'status_code',
        'target_path',
        'reason',
    ];

    protected function casts(): array
    {
        return [
            'status_code' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $rule): void {
            $source = self::normalizePath((string) $rule->source_path);
            if ($source !== null) {
                $rule->source_path = $source;
            }

            if ((int) $rule->status_code === self::STATUS_GONE) {
                $rule->target_path = null;
            } elseif (filled($rule->target_path)) {
                $target = self::normalizePath((string) $rule->target_path);
                if ($target !== null) {
                    $rule->target_path = $target;
                }
            }
        });

        static::saved(function (): void {
            if (self::$muted) {
                return;
            }
            app(UrlGovernanceService::class)->forgetCache();
            if (config('nova-admin.sitemap.enabled', true)) {
                app(SitemapService::class)->forget();
            }
            app(EdgeCacheService::class)->purgeLater('url_rule_changed');
        });

        static::deleted(function (): void {
            if (self::$muted) {
                return;
            }
            app(UrlGovernanceService::class)->forgetCache();
            if (config('nova-admin.sitemap.enabled', true)) {
                app(SitemapService::class)->forget();
            }
            app(EdgeCacheService::class)->purgeLater('url_rule_deleted');
        });
    }

    /**
     * 将完整 URL 或相对路径归一化为标准小写路径（不带 query / fragment）。
     * 尾斜杠策略读取 nova-admin.url_governance.trailing_slash；带扩展名路径不强补尾斜杠。
     */
    public static function normalizePath(string $input, ?bool $trailingSlash = null): ?string
    {
        $raw = trim($input);
        if ($raw === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $raw)) {
            $parsed = parse_url($raw, PHP_URL_PATH);
            $raw = is_string($parsed) ? $parsed : '/';
        } else {
            // 剥离 query 与 fragment
            $raw = (string) preg_replace('/[?#].*$/', '', $raw);
        }

        $collapsed = (string) preg_replace('#/+#', '/', $raw);
        $trimmed = trim($collapsed, '/');

        if ($trimmed === '') {
            return '/';
        }

        $lower = strtolower($trimmed);
        $useTrailingSlash = $trailingSlash ?? (bool) config('nova-admin.url_governance.trailing_slash', false);
        $lastSegment = basename($lower);
        $hasExtension = str_contains($lastSegment, '.');

        return '/'.$lower.($useTrailingSlash && ! $hasExtension ? '/' : '');
    }

    /** 忽略尾斜杠差异后的匹配键，保证带/不带尾斜杠请求都能命中规则。 */
    public static function matchKey(string $path): ?string
    {
        $normalized = self::normalizePath($path, trailingSlash: false);

        return $normalized;
    }
}
